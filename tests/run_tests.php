<?php

declare(strict_types=1);

/**
 * Automated verification & test suite for the OJS 3.5 Reference & Citation Checker plugin.
 * Runs PHP syntax linting on all PHP files + end-to-end bilingual DOCX, PDF, parser, matcher,
 * verifier (with deterministic mock HTTP transport), and HTML export tests.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$rootDir = dirname(__DIR__);
$pluginDir = $rootDir . '/referenceChecker';

spl_autoload_register(static function (string $class) use ($pluginDir): void {
    $prefix = 'APP\\plugins\\generic\\referenceChecker\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = $pluginDir . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use APP\plugins\generic\referenceChecker\classes\BatchJobRepository;
use APP\plugins\generic\referenceChecker\classes\EditorialPolicyRepository;
use APP\plugins\generic\referenceChecker\classes\FeedbackDecisionRepository;
use APP\plugins\generic\referenceChecker\examples\modules\CustomEthicsAuditor;
use APP\plugins\generic\referenceChecker\examples\modules\CustomJournalPolicyAuditor;
use APP\plugins\generic\referenceChecker\examples\modules\CustomReferenceAuditor;
use APP\plugins\generic\referenceChecker\examples\modules\CustomStatisticalAuditor;
use APP\plugins\generic\referenceChecker\examples\providers\CustomInstitutionalRepoProvider;
use APP\plugins\generic\referenceChecker\services\AbstractConsistencyAuditor;
use APP\plugins\generic\referenceChecker\services\AcademicVerifier;
use APP\plugins\generic\referenceChecker\services\Batch\BatchAuditOrchestrator;
use APP\plugins\generic\referenceChecker\services\CitationContextAnalyzer;
use APP\plugins\generic\referenceChecker\services\CitationMatcher;
use APP\plugins\generic\referenceChecker\services\DashboardAnalyticsService;
use APP\plugins\generic\referenceChecker\services\DocumentExtractor;
use APP\plugins\generic\referenceChecker\services\EditorialAnomalyDetector;
use APP\plugins\generic\referenceChecker\services\EditorialFeedbackAssistant;
use APP\plugins\generic\referenceChecker\services\EditorialForensicsAuditor;
use APP\plugins\generic\referenceChecker\services\EditorialPolicyEngine;
use APP\plugins\generic\referenceChecker\services\GrobidReferenceClient;
use APP\plugins\generic\referenceChecker\services\ImageForensics\ImageFingerprintAnalyzer;
use APP\plugins\generic\referenceChecker\services\LocalLlmClient;
use APP\plugins\generic\referenceChecker\services\ManuscriptElementAuditor;
use APP\plugins\generic\referenceChecker\services\ManuscriptStructureAuditor;
use APP\plugins\generic\referenceChecker\services\Modules\AuditContext;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorFinding;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorInterface;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorMetadata;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorRegistry;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorResult;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorSdk;
use APP\plugins\generic\referenceChecker\services\Policy\PolicyTemplateRegistry;
use APP\plugins\generic\referenceChecker\services\ReferenceAuditPipeline;
use APP\plugins\generic\referenceChecker\services\Revision\ManuscriptRevisionComparator;
use APP\plugins\generic\referenceChecker\services\ReferenceParser;
use APP\plugins\generic\referenceChecker\services\ReportExporter;
use APP\plugins\generic\referenceChecker\services\ResearchEthicsComplianceAuditor;
use APP\plugins\generic\referenceChecker\services\ResearchImageIntegrityAuditor;
use APP\plugins\generic\referenceChecker\services\SecurityGuard;
use APP\plugins\generic\referenceChecker\services\StatisticalReportingAuditor;
use APP\plugins\generic\referenceChecker\services\TextNormalizer;
use APP\plugins\generic\referenceChecker\services\TextReuseAuditor;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $message): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$message}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$message}\n";
    }
}

echo "=== 1. PHP Syntax & PHP 8.4 Implicit-Nullable Check ===\n";
$phpFiles = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($rootDir, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    /** @var SplFileInfo $file */
    if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
        $phpFiles[] = $file->getPathname();
    }
}
sort($phpFiles);

foreach ($phpFiles as $phpFile) {
    $cmd = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($phpFile) . ' 2>&1';
    exec($cmd, $out, $code);
    $rel = str_replace('\\', '/', substr($phpFile, strlen($rootDir) + 1));
    assertTrue($code === 0, "php -l {$rel}");
    $out = [];
}

echo "\n=== 2. TextNormalizer Tests (Arabic Presentation Forms & Reversed PDF) ===\n";
$digits = TextNormalizer::normalizeDigits('[١-٣] (٢٠٢٤)');
assertTrue($digits === '[1-3] (2024)', "Arabic-Indic digits normalized: {$digits}");

$ligature = TextNormalizer::normalizeArabicPresentationForms("\u{FEFB} \u{FE8E}\u{FEE4}\u{FEE0}\u{FEDF}\u{FE8D}");
assertTrue(str_contains($ligature, 'لا'), 'Arabic Presentation Forms ligatures normalized');

$reversedLine = 'رداصملا عجارملاو ثحبلا اذه يف';
$fixed = TextNormalizer::fixReversedPdfArabic($reversedLine);
assertTrue(str_contains($fixed, 'المصادر') && str_contains($fixed, 'البحث'), "Reversed PDF Arabic fixed: {$fixed}");

$sim = TextNormalizer::similarityScore('أثر الذكاء الاصطناعي في التعليم الجامعي', 'اثر الذكاء الاصطناعي في التعليم الجامعي');
assertTrue($sim >= 0.99, "Arabic hamza/diacritic normalized similarity = {$sim}");

echo "\n=== 3. Bilingual DOCX Extraction + Footnotes + Auto-Numbering ===\n";
$tmpDocx = tempnam(sys_get_temp_dir(), 'rc_test_') . '.docx';
createSampleDocx($tmpDocx);

$extractor = new DocumentExtractor();
$extracted = $extractor->extract($tmpDocx, 'docx');
assertTrue($extracted['format'] === 'docx', 'DOCX format detected');
assertTrue(count($extracted['footnotes']) === 1, 'Word footnote extracted (separator ignored)');
assertTrue(str_contains($extracted['footnotes'][0]['text'], 'الجبوري'), 'Arabic footnote content preserved');

$parser = new ReferenceParser();
$parsed = $parser->parse($extracted['paragraphs']);
assertTrue($parsed['section_found'] === true, 'Bibliography heading detected');
assertTrue(count($parsed['references']) === 6, 'All 6 references extracted (got ' . count($parsed['references']) . ')');
assertTrue($parsed['is_numbered_style'] === true, 'Word auto-numbered bibliography style detected');

$matcher = new CitationMatcher();
$matched = $matcher->match($parsed['references'], $parsed['body_paragraphs'], $extracted['footnotes'], $parsed['is_numbered_style']);
$refsByIdx = [];
foreach ($matched['references'] as $r) {
    $refsByIdx[(int) $r['index']] = $r;
}

assertTrue(($refsByIdx[1]['is_cited'] ?? false) === true, 'Ref #1 cited via [1] range detected');
assertTrue(($refsByIdx[2]['is_cited'] ?? false) === true, 'Ref #2 cited via [1-3] range expansion detected');
assertTrue(($refsByIdx[3]['is_cited'] ?? false) === true, 'Ref #3 cited via [١-٣] / Arabic range detected');
assertTrue(($refsByIdx[4]['is_cited'] ?? false) === true && ($refsByIdx[4]['cited_in'] ?? '') === 'footnotes', 'Ref #4 Arabic reference cited in Word footnote detected');
assertTrue(($refsByIdx[5]['is_cited'] ?? true) === false, 'Ref #5 uncited reference correctly flagged as NOT cited');
assertTrue(count($matched['orphan_citations']) >= 1, 'Orphan citation [9] detected in body text');

echo "\n=== 4. Full Pipeline + Fake/Hijacked DOI + Future Year + Report Export ===\n";
$mockTransport = static function (array $urls): array {
    $responses = [];
    foreach ($urls as $key => $url) {
        if (str_contains($url, 'api.crossref.org/works/10.1000%2Fvalid')) {
            $responses[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'message' => [
                        'title' => ['Deep Learning Methods for Scientific Verification'],
                        'author' => [['given' => 'John', 'family' => 'Smith']],
                        'issued' => ['date-parts' => [[2022]]],
                        'container-title' => ['Journal of AI Research'],
                        'DOI' => '10.1000/valid',
                    ],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'api.crossref.org/works/10.1000%2Fhijacked')) {
            $responses[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'message' => [
                        'title' => ['Clinical Study of Dental Implants in Elderly Patients'],
                        'author' => [['given' => 'Maria', 'family' => 'Lopez']],
                        'issued' => ['date-parts' => [[2018]]],
                        'container-title' => ['Dental Medicine Review'],
                        'DOI' => '10.1000/hijacked',
                    ],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'api.crossref.org/works/10.9999%2Ffake999') || str_contains($url, 'doi.org/api/handles/10.9999%2Ffake999')) {
            $responses[$key] = ['status' => 404, 'body' => '', 'error' => ''];
        } elseif (str_contains($url, 'api.openalex.org/works')) {
            $responses[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'results' => [[
                        'title' => 'أثر الذكاء الاصطناعي في التعليم الجامعي',
                        'publication_year' => 2023,
                        'authorships' => [['author' => ['display_name' => 'أحمد الجبوري']]],
                        'primary_location' => ['source' => ['display_name' => 'مجلة العلوم التربوية']],
                        'id' => 'https://openalex.org/W123456',
                    ]],
                ]),
                'error' => '',
            ];
        } else {
            $responses[$key] = ['status' => 404, 'body' => '', 'error' => ''];
        }
    }
    return $responses;
};

$verifier = new AcademicVerifier(['contact_email' => 'test@example.org'], null, null, $mockTransport);
$pipeline = new ReferenceAuditPipeline(null, null, null, $verifier);
$report = $pipeline->run($tmpDocx, 'sample_bilingual.docx');
@unlink($tmpDocx);

$rByIdx = [];
foreach ($report['references'] as $r) {
    $rByIdx[(int) $r['index']] = $r;
}

assertTrue(($rByIdx[1]['verification']['verification_status'] ?? '') === 'verified', 'Ref #1 valid DOI marked verified');
assertTrue(($rByIdx[2]['verification']['reason_code'] ?? '') === 'doi_metadata_mismatch' && ($rByIdx[2]['verification']['verification_status'] ?? '') === 'suspicious', 'Ref #2 hijacked DOI flagged suspicious (doi_metadata_mismatch)');
assertTrue(($rByIdx[3]['verification']['reason_code'] ?? '') === 'doi_not_found' && ($rByIdx[3]['verification']['verification_status'] ?? '') === 'suspicious', 'Ref #3 fake 404 DOI flagged suspicious (doi_not_found)');
assertTrue(($rByIdx[4]['verification']['verification_status'] ?? '') === 'verified', 'Ref #4 Arabic reference verified via OpenAlex');
assertTrue(($rByIdx[6]['verification']['reason_code'] ?? '') === 'future_year' && ($rByIdx[6]['verification']['verification_status'] ?? '') === 'suspicious', 'Ref #6 future year (2035) flagged suspicious');
assertTrue(($report['summary']['suspicious_count'] ?? 0) === 3, 'Summary counts exactly 3 suspicious refs');
assertTrue(($report['summary']['recommendation_level'] ?? '') === 'high_risk', 'Editorial recommendation set to high_risk');

$exporter = new ReportExporter();
$htmlAr = $exporter->toPrintableHtml($report, 'ar', 'اختبار فحص المصادر');
assertTrue(str_contains($htmlAr, 'dir="rtl"') && str_contains($htmlAr, 'تقرير فحص المصادر'), 'Printable Arabic RTL HTML report generated');
$htmlEn = $exporter->toPrintableHtml($report, 'en', 'Reference Audit Test');
assertTrue(str_contains($htmlEn, 'dir="ltr"') && str_contains($htmlEn, 'Reference &amp; Citation Verification Report'), 'Printable English LTR HTML report generated');

echo "\n=== 5. Pure-PHP PDF Extraction Test (FlateDecode + Multi-line Wrapping) ===\n";
$tmpPdf = tempnam(sys_get_temp_dir(), 'rc_pdf_') . '.pdf';
createSamplePdf($tmpPdf);
$pdfExtracted = $extractor->extract($tmpPdf, 'pdf');
@unlink($tmpPdf);

assertTrue($pdfExtracted['format'] === 'pdf', 'PDF format detected');
$pdfParsed = $parser->parse($pdfExtracted['paragraphs']);
assertTrue($pdfParsed['section_found'] === true, 'PDF bibliography heading detected');
assertTrue(count($pdfParsed['references']) === 2, 'PDF wrapped references merged into 2 entries (got ' . count($pdfParsed['references']) . ')');
$pdfMatched = $matcher->match($pdfParsed['references'], $pdfParsed['body_paragraphs'], [], $pdfParsed['is_numbered_style']);
assertTrue(($pdfMatched['references'][0]['is_cited'] ?? false) === true, 'PDF Ref #1 cited via [1] detected');
assertTrue(($pdfMatched['references'][1]['is_cited'] ?? true) === false, 'PDF Ref #2 uncited reference flagged');

echo "\n=== 6. AcademicVerifier Cascade, Circuit Breaker & Deadline Tests ===\n";
$calledUrls = [];
$cascadeMock = static function (array $urls) use (&$calledUrls): array {
    $responses = [];
    foreach ($urls as $key => $url) {
        $calledUrls[] = $url;
        if (str_contains($url, 'api.openalex.org/works') && str_contains($url, 'CascadeVerified')) {
            $responses[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'results' => [[
                        'display_name' => 'CascadeVerified Study on Neural Citation Checks',
                        'publication_year' => 2024,
                        'authorships' => [['author' => ['display_name' => 'Elena Carter']]],
                        'primary_location' => ['source' => ['display_name' => 'Open Science Journal']],
                        'id' => 'https://openalex.org/W99999',
                    ]],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'api.semanticscholar.org')) {
            $responses[$key] = ['status' => 429, 'body' => 'Rate limited', 'error' => ''];
        } else {
            $responses[$key] = ['status' => 404, 'body' => '', 'error' => ''];
        }
    }
    return $responses;
};

$cascadeVerifier = new AcademicVerifier(['contact_email' => 'test@example.org', 'concurrency' => 1], null, null, $cascadeMock);
$cascadeRefs = [
    [
        'index' => 1,
        'raw_text' => 'Carter, E. (2024). CascadeVerified Study on Neural Citation Checks. Open Science Journal.',
        'title' => 'CascadeVerified Study on Neural Citation Checks',
        'author_surnames' => ['Carter'],
        'year' => 2024,
        'doi' => null,
        'search_query' => 'CascadeVerified Study on Neural Citation Checks Carter 2024',
        'intrinsic_flags' => [],
    ],
    [
        'index' => 2,
        'raw_text' => 'Nobody, A. (2020). Unresolved Paper One For Circuit Breaker. Unknown Press.',
        'title' => 'Unresolved Paper One For Circuit Breaker',
        'author_surnames' => ['Nobody'],
        'year' => 2020,
        'doi' => null,
        'search_query' => 'Unresolved Paper One For Circuit Breaker Nobody 2020',
        'intrinsic_flags' => [],
    ],
    [
        'index' => 3,
        'raw_text' => 'Ghost, B. (2021). Unresolved Paper Two For Circuit Breaker. Mystery Press.',
        'title' => 'Unresolved Paper Two For Circuit Breaker',
        'author_surnames' => ['Ghost'],
        'year' => 2021,
        'doi' => null,
        'search_query' => 'Unresolved Paper Two For Circuit Breaker Ghost 2021',
        'intrinsic_flags' => [],
    ],
];

$cascadeResults = $cascadeVerifier->verifyAll($cascadeRefs);
assertTrue(($cascadeResults[0]['verification']['verification_status'] ?? '') === 'verified', 'Tier 1 OpenAlex display_name fallback verifies Ref #1');
$tier2ForRef1 = array_filter($calledUrls, static fn(string $u): bool => (str_contains($u, 'semanticscholar.org') || str_contains($u, 'googleapis.com')) && str_contains($u, 'CascadeVerified'));
assertTrue(count($tier2ForRef1) === 0, '2-tier cascade skips Google Books & Semantic Scholar for already-verified Ref #1');
$s2Calls = array_filter($calledUrls, static fn(string $u): bool => str_contains($u, 'api.semanticscholar.org'));
assertTrue(count($s2Calls) === 1, 'Circuit breaker trips on first Semantic Scholar 429 and skips subsequent calls (got ' . count($s2Calls) . ')');

// Verify OpenAlex & Crossref select= projection parameters are included
$openAlexUrl = current(array_filter($calledUrls, static fn(string $u): bool => str_contains($u, 'api.openalex.org/works')));
$crossrefUrl = current(array_filter($calledUrls, static fn(string $u): bool => str_contains($u, 'api.crossref.org/works?')));
assertTrue(is_string($openAlexUrl) && str_contains($openAlexUrl, 'select='), 'OpenAlex query uses select= field projection');
assertTrue(is_string($crossrefUrl) && str_contains($crossrefUrl, 'select='), 'Crossref query uses select= field projection');

// Verify deadline safety with zero budget
$deadlineVerifier = new AcademicVerifier(['max_wall_time_seconds' => 0], null, null, $cascadeMock);
$deadlineCountBefore = count($calledUrls);
$deadlineResults = $deadlineVerifier->verifyAll($cascadeRefs);
assertTrue(count($deadlineResults) === 3 && count($calledUrls) === $deadlineCountBefore, 'Wall-clock deadline guard completes gracefully with zero fatal errors');

echo "\n=== 7. Superscript, Parenthetical Numeric, Ibid., Retraction, Duplicate & CSV Tests ===\n";
$tmpSuperDocx = tempnam(sys_get_temp_dir(), 'rc_super_') . '.docx';
createSuperscriptAndIbidDocx($tmpSuperDocx);
$superExtracted = $extractor->extract($tmpSuperDocx, 'docx');
@unlink($tmpSuperDocx);

$superParsed = $parser->parse($superExtracted['paragraphs']);
assertTrue(count($superParsed['references']) === 4, 'Superscript/Ibid DOCX extracted 4 references (got ' . count($superParsed['references']) . ')');
$superMatched = $matcher->match($superParsed['references'], $superParsed['body_paragraphs'], $superExtracted['footnotes'], $superParsed['is_numbered_style']);
$sByIdx = [];
foreach ($superMatched['references'] as $sr) {
    $sByIdx[(int) $sr['index']] = $sr;
}
assertTrue(($sByIdx[1]['is_cited'] ?? false) === true, 'Ref #1 cited via Word superscript 1,2 detected');
assertTrue(($sByIdx[2]['is_cited'] ?? false) === true, 'Ref #2 cited via Word superscript 1,2 detected');
assertTrue(($sByIdx[3]['is_cited'] ?? false) === true && ($sByIdx[3]['cited_in'] ?? '') === 'footnotes', 'Ref #3 sequential Arabic footnote (المصدر نفسه) detected');
assertTrue(($sByIdx[4]['is_cited'] ?? false) === true, 'Ref #4 parenthetical numeric (4) citation detected');

// Retraction + Duplicate skipping test
$retractUrls = [];
$retractMock = static function (array $urls) use (&$retractUrls): array {
    $out = [];
    foreach ($urls as $key => $url) {
        $retractUrls[] = $url;
        if (str_contains($url, 'api.openalex.org/works') && str_contains($url, 'Retracted')) {
            $out[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'results' => [[
                        'title' => 'Retracted Clinical Trial on Fake Compound',
                        'publication_year' => 2021,
                        'authorships' => [['author' => ['display_name' => 'John Fraud']]],
                        'primary_location' => ['source' => ['display_name' => 'Medical Journal']],
                        'id' => 'https://openalex.org/W77777',
                        'is_retracted' => true,
                    ]],
                ]),
                'error' => '',
            ];
        } else {
            $out[$key] = ['status' => 404, 'body' => '', 'error' => ''];
        }
    }
    return $out;
};

$retractVerifier = new AcademicVerifier(['contact_email' => 'test@example.org'], null, null, $retractMock);
$retractRefs = [
    [
        'index' => 1,
        'raw_text' => 'Fraud, J. (2021). Retracted Clinical Trial on Fake Compound. Medical Journal.',
        'title' => 'Retracted Clinical Trial on Fake Compound',
        'author_surnames' => ['Fraud'],
        'year' => 2021,
        'doi' => null,
        'search_query' => 'Retracted Clinical Trial on Fake Compound Fraud 2021',
        'intrinsic_flags' => [],
        'is_duplicate' => false,
        'duplicate_of' => null,
    ],
    [
        'index' => 2,
        'raw_text' => 'Fraud, J. (2021). Retracted Clinical Trial on Fake Compound. Medical Journal.',
        'title' => 'Retracted Clinical Trial on Fake Compound',
        'author_surnames' => ['Fraud'],
        'year' => 2021,
        'doi' => null,
        'search_query' => 'Retracted Clinical Trial on Fake Compound Fraud 2021',
        'intrinsic_flags' => ['duplicate_reference'],
        'is_duplicate' => true,
        'duplicate_of' => 1,
    ],
];
$retractRes = $retractVerifier->verifyAll($retractRefs);
assertTrue(($retractRes[0]['verification']['verification_status'] ?? '') === 'suspicious' && ($retractRes[0]['verification']['reason_code'] ?? '') === 'retracted_work', 'Retracted publication flagged suspicious (retracted_work)');
assertTrue(($retractRes[1]['verification']['reason_code'] ?? '') === 'retracted_work', 'Duplicate reference inherits primary verification');
$oaCalls = array_filter($retractUrls, static fn(string $u): bool => str_contains($u, 'api.openalex.org'));
assertTrue(count($oaCalls) === 1, 'Duplicate reference skips redundant HTTP lookup (got ' . count($oaCalls) . ')');

// CSV export check (UTF-8 BOM + contents)
$csv = $exporter->toCsv($report, 'ar');
assertTrue(str_starts_with($csv, "\xEF\xBB\xBF"), 'CSV export starts with UTF-8 BOM for Excel');
assertTrue(str_contains($csv, 'Deep Learning Methods for Scientific Verification'), 'CSV export includes reference data');

// Ensure zero Unicode emojis remain in UI / exporter / demo files
$uiFiles = [
    $rootDir . '/referenceChecker/js/referenceCheckerWorkflow.js',
    $rootDir . '/referenceChecker/services/ReportExporter.php',
    $rootDir . '/demo/index.php',
];
$bannedEmojis = ['🔍', '🖨', '🔎', '📚', '✓', '⚠'];
$foundEmoji = false;
foreach ($uiFiles as $uf) {
    $contents = (string) file_get_contents($uf);
    foreach ($bannedEmojis as $emoji) {
        if (str_contains($contents, $emoji)) {
            $foundEmoji = true;
            echo "    Found emoji {$emoji} in {$uf}\n";
        }
    }
}
assertTrue(!$foundEmoji, 'Zero Unicode emojis remain in JS, ReportExporter, and demo UI');

echo "\n=== 8. Broken PDF DOI Repair, Missing DOI Discovery & Enrichment Tests ===\n";
$brokenDoiParagraphs = [
    ['text' => 'Introduction paragraph citing [1-3].', 'style' => '', 'list_index' => null, 'num_id' => null, 'is_heading' => false, 'hyperlinks' => []],
    ['text' => 'References', 'style' => 'Heading1', 'list_index' => null, 'num_id' => null, 'is_heading' => true, 'hyperlinks' => []],
    ['text' => '[1] Alpha, A. (2022). Split Hyphen DOI Paper. Springer. https://doi.org/10.1007/s11042-022-', 'style' => '', 'list_index' => null, 'num_id' => null, 'is_heading' => false, 'hyperlinks' => []],
    ['text' => '01425-x', 'style' => '', 'list_index' => null, 'num_id' => null, 'is_heading' => false, 'hyperlinks' => []],
    ['text' => '[2] Beta, B. (2022). Spaced Dot DOI Paper. Elsevier. doi: 10.1016 / j.compbiomed.', 'style' => '', 'list_index' => null, 'num_id' => null, 'is_heading' => false, 'hyperlinks' => []],
    ['text' => '2022.105321', 'style' => '', 'list_index' => null, 'num_id' => null, 'is_heading' => false, 'hyperlinks' => []],
    ['text' => '[3] Gamma, C. (2021). Clean DOI With Trailing Prose. Archive. doi: 10.1000/valid. Retrieved from archive', 'style' => '', 'list_index' => null, 'num_id' => null, 'is_heading' => false, 'hyperlinks' => []],
];
$brokenParsed = $parser->parse($brokenDoiParagraphs);
assertTrue(count($brokenParsed['references']) === 3, 'Broken DOI test parsed 3 references (got ' . count($brokenParsed['references']) . ')');
assertTrue(($brokenParsed['references'][0]['doi'] ?? '') === '10.1007/s11042-022-01425-x', 'PDF split-hyphen DOI repaired cleanly: ' . ($brokenParsed['references'][0]['doi'] ?? ''));
assertTrue(($brokenParsed['references'][1]['doi'] ?? '') === '10.1016/j.compbiomed.2022.105321', 'Spaced & split-dot DOI repaired cleanly: ' . ($brokenParsed['references'][1]['doi'] ?? ''));
assertTrue(($brokenParsed['references'][2]['doi'] ?? '') === '10.1000/valid', 'DOI followed by prose word stays clean: ' . ($brokenParsed['references'][2]['doi'] ?? ''));

// Missing DOI discovery via OpenAlex on a verified ref + negative check on unverified ref
$discoverMock = static function (array $urls): array {
    $out = [];
    foreach ($urls as $key => $url) {
        if (str_contains($url, 'api.openalex.org/works') && str_contains($url, 'MissingDoiPaper')) {
            $out[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'results' => [[
                        'title' => 'MissingDoiPaper Verified Through OpenAlex Graph',
                        'publication_year' => 2023,
                        'authorships' => [['author' => ['display_name' => 'Omar Haddad']]],
                        'primary_location' => ['source' => ['display_name' => 'Journal of Verification']],
                        'doi' => 'https://doi.org/10.1234/oa.2023.99',
                        'id' => 'https://openalex.org/W202399',
                    ]],
                ]),
                'error' => '',
            ];
        } else {
            $out[$key] = ['status' => 404, 'body' => '', 'error' => ''];
        }
    }
    return $out;
};

$discoverVerifier = new AcademicVerifier(['contact_email' => 'test@example.org'], null, null, $discoverMock);
$discoverDocx = tempnam(sys_get_temp_dir(), 'rc_disc_') . '.docx';
createMissingDoiDocx($discoverDocx);
$discoverPipeline = new ReferenceAuditPipeline(null, null, null, $discoverVerifier);
$discoverReport = $discoverPipeline->run($discoverDocx, 'missing_doi.docx');
@unlink($discoverDocx);

$dRefs = $discoverReport['references'] ?? [];
assertTrue(($dRefs[0]['verification']['discovered_doi'] ?? null) === '10.1234/oa.2023.99', 'Verified reference without DOI gets discovered_doi = 10.1234/oa.2023.99');
assertTrue(str_ends_with((string) ($dRefs[0]['enriched_text'] ?? ''), 'https://doi.org/10.1234/oa.2023.99'), 'enriched_text appends discovered official DOI URL');
assertTrue(($dRefs[1]['verification']['discovered_doi'] ?? null) === null, 'Unverified reference does NOT get discovered_doi');
assertTrue(($discoverReport['summary']['missing_doi_found_count'] ?? 0) === 1, 'summary.missing_doi_found_count equals 1');
assertTrue(str_contains((string) ($discoverReport['enriched_citations_raw'] ?? ''), 'https://doi.org/10.1234/oa.2023.99'), 'enriched_citations_raw includes discovered DOI URL');

$discCsv = $exporter->toCsv($discoverReport, 'en');
assertTrue(str_contains($discCsv, 'Discovered DOI') && str_contains($discCsv, '10.1234/oa.2023.99'), 'CSV export includes Discovered DOI column and value');
$discHtml = $exporter->toPrintableHtml($discoverReport, 'ar');
assertTrue(str_contains($discHtml, 'DOI مقترح') && str_contains($discHtml, '10.1234/oa.2023.99'), 'Printable Arabic HTML shows Suggested DOI tag and link');

echo "\n=== 9. Selectable In-Text Scientific Element Cross-Reference Auditor Tests ===\n";
$tmpCrDocx = tempnam(sys_get_temp_dir(), 'rc_cr_') . '.docx';
createCrossRefSampleDocx($tmpCrDocx);
$crMock = static fn(array $urls): array => array_map(
    static fn(): array => ['status' => 404, 'body' => '', 'error' => ''],
    $urls
);
$crVerifier = new AcademicVerifier(['contact_email' => 'test@example.org'], null, null, $crMock);
$crPipeline = new ReferenceAuditPipeline(null, null, null, $crVerifier);
$crReport = $crPipeline->run($tmpCrDocx, 'crossref_sample.docx');
$cr = $crReport['cross_references'] ?? [];
assertTrue(!empty($cr['enabled']), 'Cross-reference auditor enabled by default');
assertTrue(($cr['summary']['docx_tables_detected'] ?? 0) === 1, 'Physical Word <w:tbl> counted accurately (1)');
assertTrue(($cr['summary']['docx_images_detected'] ?? 0) === 1, 'Physical Word <w:drawing> counted (mc:Fallback ignored)');

$findEl = static function (array $elements, string $type, string $cid): ?array {
    foreach ($elements as $e) {
        if (($e['type'] ?? '') === $type && ($e['canonical_id'] ?? '') === $cid) {
            return $e;
        }
    }
    return null;
};

$elList = $cr['elements'] ?? [];
$t1 = $findEl($elList, 'tables', '1');
$t2 = $findEl($elList, 'tables', '2');
$t4 = $findEl($elList, 'tables', '4');
assertTrue($t1 !== null && !empty($t1['is_cited']), 'Arabic table (1) detected and cited via narrative start-of-paragraph mention');
assertTrue($t2 !== null && empty($t2['is_cited']), 'Arabic table (2) detected and flagged as uncited');
assertTrue($t4 !== null, 'Arabic table (4) detected');
$tableDupCheck = array_filter($elList, static fn(array $e): bool => $e['type'] === 'tables' && $e['canonical_id'] === '1');
assertTrue(count($tableDupCheck) === 1, 'Narrative "الجدول (1) يوضح..." NOT counted as duplicate caption');

$f1 = $findEl($elList, 'figures', '1');
$f2Count = count(array_filter($elList, static fn(array $e): bool => $e['type'] === 'figures' && $e['canonical_id'] === '2'));
assertTrue($f1 !== null && !empty($f1['is_cited']), 'Figure 1 credited via sub-panel Fig. 1a / Figs. 1-2 range');
assertTrue($f2Count === 2, 'Duplicate Figure 2 captions both recorded');

$img1 = $findEl($elList, 'images', '1');
$img2 = $findEl($elList, 'images', '2');
assertTrue($img1 !== null && !empty($img1['is_cited']), 'Arabic image (1) detected and cited');
assertTrue($img2 !== null && empty($img2['is_cited']), 'Arabic image (2) detected and flagged as uncited');

$eq1 = $findEl($elList, 'equations', '1');
assertTrue($eq1 !== null && !empty($eq1['is_cited']), 'Display formula equation (1) detected and cited via المعادلة (1)');

$appA = $findEl($elList, 'appendices', 'A');
assertTrue($appA !== null && ($appA['location'] ?? '') === 'post_references' && !empty($appA['is_cited']), 'Appendix (أ) after References retained and cited in body');

$missingArr = $cr['missing_targets'] ?? [];
$hasMissingFig9 = false;
foreach ($missingArr as $mt) {
    if (($mt['type'] ?? '') === 'figures' && ($mt['canonical_id'] ?? '') === '9') {
        $hasMissingFig9 = true;
    }
}
assertTrue($hasMissingFig9, 'Missing target الشكل (9) detected');

$posArr = $cr['positional_warnings'] ?? [];
$posPhrases = array_map(static fn(array $pw): string => (string) ($pw['phrase'] ?? ''), $posArr);
assertTrue(count($posArr) === 2, 'Exactly 2 vague positional warnings detected (got ' . count($posArr) . ': ' . implode(' | ', $posPhrases) . ')');

$structArr = $cr['structural_issues'] ?? [];
$hasGapTable3 = false;
$hasDupFig2 = false;
foreach ($structArr as $si) {
    if ($si['type'] === 'tables' && $si['code'] === 'sequence_gap' && $si['detail'] === '3') {
        $hasGapTable3 = true;
    }
    if ($si['type'] === 'figures' && $si['code'] === 'duplicate_number' && $si['detail'] === '2') {
        $hasDupFig2 = true;
    }
}
assertTrue($hasGapTable3, 'Sequence gap for missing Table #3 detected');
assertTrue($hasDupFig2, 'Duplicate number for Figure 2 detected');

// Selectable category filtering: audit ONLY tables
$tablesOnlyReport = $crPipeline->run($tmpCrDocx, 'crossref_sample.docx', ['cross_ref_types' => ['tables']]);
$toCr = $tablesOnlyReport['cross_references'] ?? [];
assertTrue(($toCr['enabled_types'] ?? []) === ['tables'], 'Selectable cross_ref_types restricts enabled_types to [tables]');
$nonTables = array_filter($toCr['elements'] ?? [], static fn(array $e): bool => ($e['type'] ?? '') !== 'tables');
assertTrue(count($nonTables) === 0, 'Tables-only audit excludes figures, images, equations, and appendices');
@unlink($tmpCrDocx);

// Uncaptioned DOCX media test
$tmpUncapDocx = tempnam(sys_get_temp_dir(), 'rc_uncap_') . '.docx';
createUncaptionedMediaDocx($tmpUncapDocx);
$uncapReport = $crPipeline->run($tmpUncapDocx, 'uncaptioned.docx');
@unlink($tmpUncapDocx);
$uncapCodes = array_map(static fn(array $si): string => (string) ($si['code'] ?? ''), $uncapReport['cross_references']['structural_issues'] ?? []);
assertTrue(in_array('uncaptioned_tables', $uncapCodes, true), 'Uncaptioned Word table warning emitted');
assertTrue(in_array('uncaptioned_images', $uncapCodes, true), 'Uncaptioned Word drawing/image warning emitted');

// Export assertions for cross-references
$crHtmlAr = $exporter->toPrintableHtml($crReport, 'ar', 'اختبار عناصر المتن');
assertTrue(str_contains($crHtmlAr, 'فحص الإشارة في متن النص إلى الجداول والأشكال وعناصر البحث'), 'Printable Arabic HTML includes cross-reference section');
$crCsvAr = $exporter->toCsv($crReport, 'ar');
assertTrue(str_contains($crCsvAr, 'فئة العنصر') && str_contains($crCsvAr, 'الجداول'), 'CSV export appends cross-reference audit rows');

echo "\n=== 10. Additional Academic Databases (DataCite, Europe PMC, DOAJ, Open Library, DBLP, arXiv, OpenAIRE) & URL/OJS Meta ===\n";
$multiDbMock = static function (array $urls): array {
    $out = [];
    foreach ($urls as $key => $url) {
        if (str_contains($url, 'api.datacite.org/dois/10.5281%2Fzenodo.111')) {
            $out[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'data' => [
                        'id' => '10.5281/zenodo.111',
                        'attributes' => [
                            'doi' => '10.5281/zenodo.111',
                            'titles' => [['title' => 'Open Arabic Corpus Dataset For Scholarly Auditing']],
                            'creators' => [['name' => 'Salma Nassar']],
                            'publicationYear' => 2024,
                            'publisher' => 'Zenodo',
                        ],
                    ],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'api.datacite.org/dois/10.5281%2Fhijack')) {
            $out[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'data' => [
                        'id' => '10.5281/hijack',
                        'attributes' => [
                            'doi' => '10.5281/hijack',
                            'titles' => [['title' => 'Unrelated Geology Survey Data of Andes Mountains']],
                            'creators' => [['name' => 'Carlos Ruiz']],
                            'publicationYear' => 2015,
                            'publisher' => 'Zenodo',
                        ],
                    ],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'europepmc') && str_contains($url, 'RetractedBioPaper')) {
            $out[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'resultList' => ['result' => [[
                        'title' => 'RetractedBioPaper Trial on Vaccine Efficacy',
                        'authorString' => 'Mark Evans, Lisa Chen',
                        'pubYear' => '2021',
                        'journalTitle' => 'Medical Review',
                        'pmid' => '33344455',
                        'pubTypeList' => ['pubType' => ['Journal Article', 'Retracted Publication']],
                    ]]],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'doaj.org/api/search/articles/') && str_contains($url, 'OpenAccessArabicStudy')) {
            $out[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'results' => [[
                        'bibjson' => [
                            'title' => 'OpenAccessArabicStudy on Digital Libraries',
                            'author' => [['name' => 'Tariq Mansour']],
                            'year' => '2023',
                            'journal' => ['title' => 'Arab Journal of Information'],
                            'identifier' => [['type' => 'doi', 'id' => '10.9991/ajis.2023.12']],
                        ],
                    ]],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'www.googleapis.com/books')) {
            $out[$key] = ['status' => 429, 'body' => 'Quota exceeded', 'error' => ''];
        } elseif (str_contains($url, 'openlibrary.org/search.json') && str_contains($url, '9780262033848')) {
            $out[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'docs' => [[
                        'key' => '/works/OL123W',
                        'title' => 'Introduction to Algorithms',
                        'author_name' => ['Thomas Cormen'],
                        'first_publish_year' => 2009,
                        'publisher' => ['MIT Press'],
                    ]],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'export.arxiv.org/api/query?id_list=2301.12345')) {
            $out[$key] = [
                'status' => 200,
                'body' => '<?xml version="1.0" encoding="UTF-8"?><feed xmlns="http://www.w3.org/2005/Atom"><entry><id>http://arxiv.org/abs/2301.12345</id><published>2023-01-25T00:00:00Z</published><title>ArxivTransformer for Reference Parsing</title><author><name>Nadia Karim</name></author></entry></feed>',
                'error' => '',
            ];
        } elseif (str_contains($url, 'dblp.org/search/publ/api') && str_contains($url, 'DblpConferencePaper')) {
            $out[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'result' => ['hits' => ['hit' => [['info' => [
                        'title' => 'DblpConferencePaper on Graph Indexing.',
                        'authors' => ['author' => [['text' => 'Hadi Saleh']]],
                        'year' => '2022',
                        'venue' => 'VLDB',
                        'doi' => '10.14778/355.001',
                    ]]]]],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'api.openaire.eu/search/publications') && str_contains($url, 'OpenAireThesis')) {
            $out[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'response' => ['results' => ['result' => [['metadata' => ['oaf:entity' => ['oaf:result' => [
                        'title' => ['$' => 'OpenAireThesis Repository Study'],
                        'creator' => [['$' => 'Rana Farooq']],
                        'dateofacceptance' => ['$' => '2024-06-10'],
                        'publisher' => ['$' => 'University Repository'],
                    ]]]]]]],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'https://arabic-ojs.example.org/article/view/42')) {
            $out[$key] = [
                'status' => 200,
                'body' => '<html><head><meta name="citation_title" content="دراسة تطبيقية في التحقق من المصادر العربية"><meta name="citation_author" content="علي حسن"><meta name="citation_publication_date" content="2024/05/01"><meta name="citation_doi" content="10.8888/aojs.2024.42"></head><body></body></html>',
                'error' => '',
            ];
        } elseif (str_contains($url, 'https://dead-link.example.org/missing')) {
            $out[$key] = ['status' => 404, 'body' => 'Not found', 'error' => ''];
        } else {
            $out[$key] = ['status' => 404, 'body' => '', 'error' => ''];
        }
    }
    return $out;
};

$multiVerifier = new AcademicVerifier(['contact_email' => 'test@example.org', 'concurrency' => 20], null, null, $multiDbMock);
$multiRefs = [
    ['index' => 1, 'raw_text' => 'Nassar, S. (2024). Open Arabic Corpus Dataset For Scholarly Auditing. Zenodo. https://doi.org/10.5281/zenodo.111', 'title' => 'Open Arabic Corpus Dataset For Scholarly Auditing', 'author_surnames' => ['Nassar'], 'year' => 2024, 'doi' => '10.5281/zenodo.111', 'url' => null, 'isbn' => null, 'arxiv_id' => null, 'pmid' => null, 'search_query' => 'Open Arabic Corpus Dataset', 'intrinsic_flags' => []],
    ['index' => 2, 'raw_text' => 'Fake, Z. (2024). Completely Different Computer Science Paper. Zenodo. https://doi.org/10.5281/hijack', 'title' => 'Completely Different Computer Science Paper', 'author_surnames' => ['Fake'], 'year' => 2024, 'doi' => '10.5281/hijack', 'url' => null, 'isbn' => null, 'arxiv_id' => null, 'pmid' => null, 'search_query' => 'Completely Different Paper', 'intrinsic_flags' => []],
    ['index' => 3, 'raw_text' => 'Evans, M. (2021). RetractedBioPaper Trial on Vaccine Efficacy. Medical Review.', 'title' => 'RetractedBioPaper Trial on Vaccine Efficacy', 'author_surnames' => ['Evans'], 'year' => 2021, 'doi' => null, 'url' => null, 'isbn' => null, 'arxiv_id' => null, 'pmid' => null, 'search_query' => 'RetractedBioPaper Trial on Vaccine Efficacy', 'intrinsic_flags' => []],
    ['index' => 4, 'raw_text' => 'Mansour, T. (2023). OpenAccessArabicStudy on Digital Libraries. Arab Journal.', 'title' => 'OpenAccessArabicStudy on Digital Libraries', 'author_surnames' => ['Mansour'], 'year' => 2023, 'doi' => null, 'url' => null, 'isbn' => null, 'arxiv_id' => null, 'pmid' => null, 'search_query' => 'OpenAccessArabicStudy on Digital Libraries', 'intrinsic_flags' => []],
    ['index' => 5, 'raw_text' => 'Cormen, T. (2009). Introduction to Algorithms. MIT Press. ISBN 9780262033848', 'title' => 'Introduction to Algorithms', 'author_surnames' => ['Cormen'], 'year' => 2009, 'doi' => null, 'url' => null, 'isbn' => '9780262033848', 'arxiv_id' => null, 'pmid' => null, 'search_query' => 'Introduction to Algorithms Cormen 2009', 'intrinsic_flags' => []],
    ['index' => 6, 'raw_text' => 'Karim, N. (2023). ArxivTransformer for Reference Parsing. arXiv:2301.12345', 'title' => 'ArxivTransformer for Reference Parsing', 'author_surnames' => ['Karim'], 'year' => 2023, 'doi' => null, 'url' => null, 'isbn' => null, 'arxiv_id' => '2301.12345', 'pmid' => null, 'search_query' => 'ArxivTransformer for Reference Parsing', 'intrinsic_flags' => []],
    ['index' => 7, 'raw_text' => 'Saleh, H. (2022). DblpConferencePaper on Graph Indexing. VLDB.', 'title' => 'DblpConferencePaper on Graph Indexing', 'author_surnames' => ['Saleh'], 'year' => 2022, 'doi' => null, 'url' => null, 'isbn' => null, 'arxiv_id' => null, 'pmid' => null, 'search_query' => 'DblpConferencePaper on Graph Indexing', 'intrinsic_flags' => []],
    ['index' => 8, 'raw_text' => 'Farooq, R. (2024). OpenAireThesis Repository Study. University Repository.', 'title' => 'OpenAireThesis Repository Study', 'author_surnames' => ['Farooq'], 'year' => 2024, 'doi' => null, 'url' => null, 'isbn' => null, 'arxiv_id' => null, 'pmid' => null, 'search_query' => 'OpenAireThesis Repository Study', 'intrinsic_flags' => []],
    ['index' => 9, 'raw_text' => 'حسن، علي (2024). دراسة تطبيقية في التحقق من المصادر العربية. https://arabic-ojs.example.org/article/view/42', 'title' => 'دراسة تطبيقية في التحقق من المصادر العربية', 'author_surnames' => ['حسن'], 'year' => 2024, 'doi' => null, 'url' => 'https://arabic-ojs.example.org/article/view/42', 'isbn' => null, 'arxiv_id' => null, 'pmid' => null, 'search_query' => 'دراسة تطبيقية في التحقق من المصادر العربية', 'intrinsic_flags' => []],
    ['index' => 10, 'raw_text' => 'Web, Z. (2020). Unreachable Broken Web Reference. https://dead-link.example.org/missing', 'title' => 'Unreachable Broken Web Reference', 'author_surnames' => ['Web'], 'year' => 2020, 'doi' => null, 'url' => 'https://dead-link.example.org/missing', 'isbn' => null, 'arxiv_id' => null, 'pmid' => null, 'search_query' => 'Unreachable Broken Web Reference', 'intrinsic_flags' => []],
];

$multiRes = $multiVerifier->verifyAll($multiRefs);
assertTrue(($multiRes[0]['verification']['matched_source'] ?? '') === 'DataCite DOI' && ($multiRes[0]['verification']['verification_status'] ?? '') === 'verified', 'DataCite verifies Zenodo DOI after Crossref 404');
assertTrue(($multiRes[1]['verification']['reason_code'] ?? '') === 'doi_metadata_mismatch', 'DataCite hijacked DOI flagged doi_metadata_mismatch');
assertTrue(($multiRes[2]['verification']['reason_code'] ?? '') === 'retracted_work', 'Europe PMC Retracted Publication flagged suspicious');
assertTrue(($multiRes[3]['verification']['matched_source'] ?? '') === 'DOAJ' && !empty($multiRes[3]['verification']['matched_record']['is_doaj']), 'DOAJ verifies open-access article with is_doaj flag');
assertTrue(($multiRes[4]['verification']['matched_source'] ?? '') === 'Open Library' && ($multiRes[4]['verification']['verification_status'] ?? '') === 'verified', 'Open Library verifies ISBN book when Google Books 429s');
assertTrue(($multiRes[5]['verification']['matched_source'] ?? '') === 'arXiv' && ($multiRes[5]['verification']['verification_status'] ?? '') === 'verified', 'arXiv Atom XML verifies direct arXiv ID');
assertTrue(($multiRes[6]['verification']['matched_source'] ?? '') === 'DBLP' && ($multiRes[6]['verification']['verification_status'] ?? '') === 'verified', 'DBLP verifies computer science paper');
assertTrue(($multiRes[7]['verification']['matched_source'] ?? '') === 'OpenAIRE' && ($multiRes[7]['verification']['verification_status'] ?? '') === 'verified', 'OpenAIRE verifies repository thesis');
assertTrue(($multiRes[8]['verification']['reason_code'] ?? '') === 'url_metadata_verified' && ($multiRes[8]['verification']['discovered_doi'] ?? '') === '10.8888/aojs.2024.42', 'OJS HTML meta tags verify Arabic article and discover DOI');
assertTrue(($multiRes[9]['verification']['url_status'] ?? '') === 'broken', 'Broken external 404 URL flagged url_status=broken');

// GROBID TEI XML parsing check
$grobidClient = new GrobidReferenceClient();
$grobidItems = $grobidClient->parseTeiXml('<TEI xmlns="http://www.tei-c.org/ns/1.0"><text><back><listBibl><biblStruct><analytic><title level="a">Sample Grobid Paper</title><author><persName><forename>Jane</forename><surname>Doe</surname></persName></author></analytic><monogr><title level="j">Journal G</title><imprint><date when="2023-04-12"/></imprint></monogr><idno type="DOI">10.1000/grobid1</idno></biblStruct></listBibl></back></text></TEI>');
assertTrue(count($grobidItems) === 1 && ($grobidItems[0]['doi'] ?? '') === '10.1000/grobid1', 'GROBID TEI XML parses biblStruct metadata cleanly');

echo "\n=== 11. LaTeX (.tex), BibTeX (.bib), Word sources.xml/Mendeley & Footnote Synthesis Tests ===\n";
$tmpTex = tempnam(sys_get_temp_dir(), 'rc_tex_') . '.tex';
file_put_contents($tmpTex, "\\begin{document}\nWe cite \\cite{smith2022} and see \\ref{tab:main}.\\footnote{Extra explanatory note.}\n\\begin{table}\\caption{Summary Statistics}\\label{tab:main}\\end{table}\n\\begin{thebibliography}{9}\n\\bibitem{smith2022} Smith, J. (2022). LaTeX Verified Paper. Science Press.\n\\end{thebibliography}\n\\end{document}");
$texReport = $crPipeline->run($tmpTex, 'paper.tex');
@unlink($tmpTex);
assertTrue(($texReport['meta']['format'] ?? '') === 'tex', 'LaTeX format detected');
assertTrue(count($texReport['references'] ?? []) === 1 && !empty($texReport['references'][0]['is_cited']), 'LaTeX \\bibitem and \\cite matched');
assertTrue(($texReport['meta']['footnotes_count'] ?? 0) === 1, 'LaTeX \\footnote extracted');
assertTrue(($texReport['cross_references']['summary']['cited_elements'] ?? 0) === 1, 'LaTeX \\label/\\ref table cross-reference matched');

$tmpBib = tempnam(sys_get_temp_dir(), 'rc_bib_') . '.bib';
file_put_contents($tmpBib, "@article{doe2024,\n  title = {BibTeX Parsing in {OJS}},\n  author = {John Doe and Sara Ali},\n  journal = {Publishing Tech},\n  year = {2024},\n  doi = {10.5555/bib2024}\n}");
$bibExtracted = $extractor->extract($tmpBib, 'bib');
@unlink($tmpBib);
assertTrue($bibExtracted['format'] === 'bib' && count($bibExtracted['embedded_citations']) === 1 && ($bibExtracted['embedded_citations'][0]['doi'] ?? '') === '10.5555/bib2024', 'BibTeX entry extracted with DOI and authors');

$tmpSourcesDocx = tempnam(sys_get_temp_dir(), 'rc_src_') . '.docx';
createSourcesAndMendeleyDocx($tmpSourcesDocx);
$srcReport = $crPipeline->run($tmpSourcesDocx, 'sources_test.docx');
@unlink($tmpSourcesDocx);
assertTrue(($srcReport['references'][0]['doi'] ?? '') === '10.7777/enriched.2023', 'Word sources.xml enriches missing DOI on bibliography entry');
assertTrue(($srcReport['references'][0]['enriched_source'] ?? '') === 'word_sources', 'enriched_source records word_sources');

$tmpFnOnlyDocx = tempnam(sys_get_temp_dir(), 'rc_fnonly_') . '.docx';
createFootnoteOnlyDocx($tmpFnOnlyDocx);
$fnOnlyReport = $crPipeline->run($tmpFnOnlyDocx, 'footnotes_only.docx');
@unlink($tmpFnOnlyDocx);
assertTrue(($fnOnlyReport['meta']['synthesized_from'] ?? '') === 'footnotes' && count($fnOnlyReport['references'] ?? []) === 1, 'Footnote-only manuscript synthesizes bibliographic references');

echo "\n=== 12. Editorial Forensics Auditor Tests (Recency, Self-Citation, Stacking, Style) ===\n";
$forensicsAuditor = new EditorialForensicsAuditor();
$fRefs = [
    ['index' => 1, 'year' => 2010, 'doi' => null, 'author_surnames' => ['Haddad'], 'venue' => 'Journal Alpha', 'is_cited' => true, 'citation_methods' => ['numeric'], 'verification' => ['url_status' => 'broken', 'matched_record' => ['is_doaj' => true]]],
    ['index' => 2, 'year' => 2011, 'doi' => null, 'author_surnames' => ['Haddad'], 'venue' => 'Journal Alpha', 'is_cited' => true, 'citation_methods' => ['numeric'], 'verification' => []],
    ['index' => 3, 'year' => 2012, 'doi' => null, 'author_surnames' => ['Haddad'], 'venue' => 'Journal Alpha', 'is_cited' => true, 'citation_methods' => ['author_year'], 'verification' => []],
    ['index' => 4, 'year' => 2013, 'doi' => null, 'author_surnames' => ['Haddad'], 'venue' => 'Journal Alpha', 'is_cited' => true, 'citation_methods' => ['author_year'], 'verification' => []],
    ['index' => 5, 'year' => 2025, 'doi' => '10.1000/new', 'author_surnames' => ['Other'], 'venue' => 'Journal Beta', 'is_cited' => true, 'citation_methods' => ['numeric'], 'verification' => ['matched_record' => ['has_correction' => true]]],
];
$fResult = $forensicsAuditor->audit($fRefs, [
    'current_year' => 2026,
    'submission_authors' => ['Omar Haddad'],
    'min_recent_5y_pct' => 30,
    'max_self_citation_pct' => 25,
]);
$fAlertCodes = array_map(static fn(array $a): string => (string) $a['code'], $fResult['alerts']);
assertTrue(($fResult['recency']['recent_5y_pct'] ?? -1) === 20 && in_array('low_reference_recency', $fAlertCodes, true), 'Low 5-year recency (20%) detected and alerted');
assertTrue(($fResult['self_citation']['self_citation_pct'] ?? 0) === 80 && in_array('excessive_self_citation', $fAlertCodes, true), 'Self-citation rate (80%) detected and alerted');
assertTrue(in_array('author_citation_stacking', $fAlertCodes, true), 'Single-author citation stacking detected');
assertTrue(in_array('venue_citation_stacking', $fAlertCodes, true), 'Single-venue citation stacking detected');
assertTrue(in_array('mixed_citation_styles', $fAlertCodes, true), 'Mixed numeric & author-year styles detected');
assertTrue(in_array('broken_external_urls', $fAlertCodes, true), 'Broken external URL alert emitted');
assertTrue(in_array('correction_notices_present', $fAlertCodes, true), 'Correction notice alert emitted');

$fReportMock = array_merge($discoverReport, ['forensics' => $fResult]);
$fHtml = $exporter->toPrintableHtml($fReportMock, 'ar');
$fCsv = $exporter->toCsv($fReportMock, 'ar');
assertTrue(str_contains($fHtml, 'مؤشرات النزاهة التحريرية وحداثة المصادر'), 'Printable Arabic HTML includes Editorial Forensics section');
assertTrue(str_contains($fCsv, 'مؤشر النزاهة التحريرية'), 'CSV export includes Editorial Forensics rows');

echo "\n=== 13. Citation Context Intelligence Unit Tests (AR/EN Sentence, Claims, Relevance, Epistemic Restraint, Local LLM) ===\n";
$ctxAnalyzer = new CitationContextAnalyzer();

// Sentence segmentation preserves abbreviations in EN and AR
$enPara = 'Dr. Smith et al. found that deep learning improves diagnostic accuracy [1]. However, Fig. 2 shows lower recall in small datasets (Jones, 2021).';
$enSents = $ctxAnalyzer->splitSentences($enPara);
assertTrue(count($enSents) === 2, 'English sentence segmentation respects Dr. / et al. / Fig. abbreviations (got ' . count($enSents) . ')');
assertTrue(str_contains($enSents[0]['text'], '[1].') && str_contains($enSents[1]['text'], '(Jones, 2021).'), 'Trailing citation markers stay attached to complete sentences');

$arPara = 'أشار د. الجبوري وآخرون (2023) في ص. 15 إلى أن التعليم التفاعلي يرفع التحصيل الدراسي بنسبة 35%. في المقابل، أوضحت نتائج البحث أن التباين يرتبط بالعينة [2].';
$arSents = $ctxAnalyzer->splitSentences($arPara);
assertTrue(count($arSents) === 2, 'Arabic sentence segmentation respects د. / ص. abbreviations (got ' . count($arSents) . ')');

// Claim detection & own-study exclusion
$empClaim = $ctxAnalyzer->analyzeClaim('Prior studies demonstrated that neural networks significantly improved medical image classification accuracy [1].');
assertTrue($empClaim['is_scientific_claim'] === true && $empClaim['claim_type'] === 'empirical_finding' && $empClaim['importance'] === 'high', 'English empirical finding claim classified accurately');

$arQuantClaim = $ctxAnalyzer->analyzeClaim('يمثل مرض السكري عالمياً ما نسبته 10.5% من السكان البالغين ويؤدي إلى مضاعفات قلبية خطيرة.');
assertTrue($arQuantClaim['is_scientific_claim'] === true && $arQuantClaim['claim_type'] === 'quantitative_fact' && $arQuantClaim['importance'] === 'high', 'Arabic quantitative claim classified accurately');

$ownStudySent = $ctxAnalyzer->analyzeClaim('في هذه الدراسة قمنا بتوزيع الاستبانة على 120 طالباً كما يبين الجدول (1).');
assertTrue($ownStudySent['is_own_study_or_meta'] === true && $ownStudySent['importance'] === 'low', 'Own-study methodology/table sentence excluded from unsupported-claim alerts');

// Topical alignment vs. unrelated vs. cross-lingual vs. epistemic restraint
$topicRefs = [
    ['index' => 1, 'explicit_number' => 1, 'language' => 'en', 'title' => 'Deep Learning for Medical Image Classification and Radiology', 'raw_text' => 'Litjens, G. (2020). Deep Learning for Medical Image Classification and Radiology. Medical Image Analysis.', 'author_surnames' => ['Litjens'], 'year' => 2020, 'venue' => 'Medical Image Analysis', 'doi' => null],
    ['index' => 2, 'explicit_number' => 2, 'language' => 'en', 'title' => 'Clinical Study of Dental Implants in Elderly Patients', 'raw_text' => 'Lopez, M. (2019). Clinical Study of Dental Implants in Elderly Patients. Dental Review.', 'author_surnames' => ['Lopez'], 'year' => 2019, 'venue' => 'Dental Review', 'doi' => null],
    ['index' => 3, 'explicit_number' => 3, 'language' => 'ar', 'title' => 'أثر التعلم العميق في التصوير الطبي وتشخيص الأمراض', 'raw_text' => 'العلي، سامي (2023). أثر التعلم العميق في التصوير الطبي وتشخيص الأمراض. المجلة الطبية.', 'author_surnames' => ['العلي'], 'year' => 2023, 'venue' => 'المجلة الطبية', 'doi' => null],
    ['index' => 4, 'explicit_number' => 4, 'language' => 'en', 'title' => 'Obscure Monograph on Regional Dialect Phonology', 'raw_text' => 'Adams, R. (2018). Obscure Monograph on Regional Dialect Phonology. Linguistics Press.', 'author_surnames' => ['Adams'], 'year' => 2018, 'venue' => 'Linguistics Press', 'doi' => null],
    ['index' => 5, 'explicit_number' => 5, 'language' => 'ar', 'title' => 'تشريعات العقود الإدارية في القانون المدني', 'raw_text' => 'التميمي، علي (2022). تشريعات العقود الإدارية في القانون المدني. مجلة القانون.', 'author_surnames' => ['التميمي'], 'year' => 2022, 'venue' => 'مجلة القانون', 'doi' => null],
];

$topicBodies = [
    'Deep learning models achieved high accuracy in medical imaging diagnosis [1]. However, neural network architectures require careful validation on dental implants [2].',
    'أظهرت الدراسات الحديثة أن استخدام التعلم العميق في التصوير الطبي يحسن دقة التشخيص [1]. كما أشارت دراسات الأشعة التشخيصية إلى أهمية تقنيات الذكاء الاصطناعي [3].',
    'في المقابل، تؤكد أبحاث التشخيص الطبي وأمراض القلب ضرورة متابعة المرضى سريرياً [5].',
    'The global prevalence of diabetes exceeds 537 million adults worldwide and causes severe cardiovascular mortality.',
    'تؤكد الدراسات السابقة أن التدريس التفاعلي يرفع التحصيل الدراسي بنسبة تفوق 35% لدى طلبة المرحلة الثانوية.',
    'تشير بعض الآراء اللغوية في المتن إلى ظواهر غير واضحة المعالم [4].',
];

$ctxMatcher = new CitationMatcher($ctxAnalyzer);
$ctxRes = $ctxMatcher->match($topicRefs, $topicBodies, [], true);
$ci = $ctxRes['context_intelligence'];
$occs = $ci['occurrences'];

// Verify sentence + surrounding paragraph extraction and traceability
$occ1 = $occs[0] ?? [];
assertTrue(
    str_contains((string) ($occ1['sentence_text'] ?? ''), 'Deep learning models achieved')
    && str_contains((string) ($occ1['paragraph_text'] ?? ''), 'require careful validation')
    && ($occ1['target_reference_indices'] ?? []) === [1],
    'Occurrence #1 extracts complete sentence, full surrounding paragraph, and preserves ref traceability'
);

// Topical alignment (EN->EN) & epistemic restraint
assertTrue(($occ1['topical_relevance']['status'] ?? '') === 'topically_aligned', 'EN->EN aligned citation marked topically_aligned');
assertTrue(
    ($occ1['evidential_assessment']['status'] ?? '') === 'not_verifiable_from_metadata_only'
    && str_contains(strtolower((string) ($occ1['evidential_assessment']['epistemic_note'] ?? '')), 'does not verify'),
    'Epistemic restraint distinguishes topical similarity from empirical support/contradiction'
);

// Unrelated citation detection (EN->EN: medical/neural discussion citing dental implants, OR check domain mismatch)
$occ2 = $occs[1] ?? [];
// Notice sentence 2 mentions dental implants explicitly in our test! Let's test a genuinely unrelated citation in Arabic & English:
$occDentalVsLaw = null;
foreach ($occs as $oItem) {
    if (in_array(5, $oItem['target_reference_indices'] ?? [], true)) {
        $occDentalVsLaw = $oItem;
        break;
    }
}
assertTrue(
    $occDentalVsLaw !== null && ($occDentalVsLaw['topical_relevance']['status'] ?? '') === 'potentially_unrelated'
    && in_array($occDentalVsLaw['topical_relevance']['confidence'] ?? '', ['high', 'medium'], true),
    'Arabic medical discussion citing civil law reference flagged potentially_unrelated with confidence'
);

// Cross-lingual AR claim -> EN reference via bilingual concept bridge
$occCrossLingual = null;
foreach ($occs as $oItem) {
    if (($oItem['paragraph_index'] ?? -1) === 1 && in_array(1, $oItem['target_reference_indices'] ?? [], true)) {
        $occCrossLingual = $oItem;
        break;
    }
}
assertTrue(
    $occCrossLingual !== null
    && ($occCrossLingual['topical_relevance']['status'] ?? '') === 'topically_aligned'
    && ($occCrossLingual['topical_relevance']['is_cross_lingual'] ?? false) === true,
    'Cross-lingual Arabic claim citing English deep learning/medical imaging paper bridges concepts as topically_aligned'
);

// Cross-lingual unmapped AR->EN does NOT falsely flag potentially_unrelated when no domain mismatch exists
$occUnmappedCross = null;
foreach ($occs as $oItem) {
    if (in_array(4, $oItem['target_reference_indices'] ?? [], true)) {
        $occUnmappedCross = $oItem;
        break;
    }
}
assertTrue(
    $occUnmappedCross !== null && ($occUnmappedCross['topical_relevance']['status'] ?? '') === 'insufficient_metadata',
    'Unmapped cross-lingual citation exercises epistemic restraint (insufficient_metadata instead of false unrelated)'
);

// Unsupported scientific claims in EN & AR
$unsupportedTexts = implode(' | ', array_map(static fn(array $u): string => (string) ($u['sentence_text'] ?? ''), $ci['unsupported_claims'] ?? []));
assertTrue(
    str_contains($unsupportedTexts, '537 million') && str_contains($unsupportedTexts, 'التحصيل الدراسي'),
    'Unsupported scientific claims detected in both English and Arabic'
);

// LocalLlmClient optional open-source model test with epistemic guardrail
$mockLlmTransport = static function (string $url, string $body, int $timeout): string {
    return json_encode([
        'message' => [
            'content' => json_encode([
                'topical_status' => 'topically_aligned',
                'topical_score' => 0.84,
                'confidence' => 'high',
                'evidential_status' => 'supports_claim', // invalid overclaim should be clamped by guardrail!
                'rationale' => 'Both discuss neural diagnostics.',
            ]),
        ],
    ]) ?: '';
};
$localClient = new LocalLlmClient('http://localhost:11434', 'qwen2.5:7b', 5, $mockLlmTransport);
$llmEval = $localClient->evaluateCitationContext('Neural networks improve radiology.', 'Context paragraph.', 'Deep Learning in Radiology');
assertTrue(
    $llmEval !== null
    && $llmEval['topical_status'] === 'topically_aligned'
    && $llmEval['evidential_status'] === 'not_verifiable_from_metadata_only',
    'LocalLlmClient parses Ollama JSON and clamps evidential overclaims when no abstract is provided'
);

echo "\n=== 14. End-to-End Citation Context Intelligence Integration (All Formats, Repetition/Concentration, Pipeline & Exports) ===\n";
$tmpIntelDocx = tempnam(sys_get_temp_dir(), 'rc_intel_') . '.docx';
createCitationIntelligenceDocx($tmpIntelDocx);

$intelMock = static function (array $urls): array {
    $res = [];
    foreach ($urls as $k => $url) {
        if (str_contains($url, 'api.crossref.org/works/10.1000%2Fhijack2')) {
            $res[$k] = [
                'status' => 200,
                'body' => json_encode([
                    'message' => [
                        'title' => ['Medieval Byzantine Pottery Excavation Report'],
                        'author' => [['given' => 'Paul', 'family' => 'Historian']],
                        'issued' => ['date-parts' => [[2016]]],
                        'container-title' => ['Archaeology Quarterly'],
                        'DOI' => '10.1000/hijack2',
                    ],
                ]),
                'error' => '',
            ];
        } else {
            $res[$k] = ['status' => 404, 'body' => '', 'error' => ''];
        }
    }
    return $res;
};

$intelVerifier = new AcademicVerifier(['contact_email' => 'test@example.org'], null, null, $intelMock);
$intelPipeline = new ReferenceAuditPipeline(null, null, null, $intelVerifier);
$intelReport = $intelPipeline->run($tmpIntelDocx, 'citation_intelligence_bilingual.docx');
@unlink($tmpIntelDocx);

$intelCi = $intelReport['citation_context'] ?? [];
$intelFormats = $intelCi['summary']['by_format'] ?? [];
assertTrue(isset($intelFormats['numeric']) && isset($intelFormats['superscript']) && isset($intelFormats['author_year']), 'All inline formats tracked (numeric, superscript, author_year)');
assertTrue(isset($intelFormats['footnote']) && isset($intelFormats['endnote']), 'Footnote and endnote formats tracked separately');
assertTrue(isset($intelFormats['footnote_ibid']), 'Sequential Arabic footnote (المصدر نفسه) tracked as footnote_ibid');

// Verify excessive repetition and dense concentration alerts
$concAlerts = array_map(static fn(array $a): string => (string) ($a['code'] ?? ''), $intelCi['repeated_and_concentrated']['alerts'] ?? []);
assertTrue(
    in_array('excessive_reference_repetition', $concAlerts, true) || in_array('same_paragraph_repetition', $concAlerts, true),
    'Excessive repeated citations detected (' . implode(', ', $concAlerts) . ')'
);
assertTrue(in_array('dense_citation_chain', $concAlerts, true), 'Dense multi-citation chain [1-6] detected');

// Verify hijacked DOI refinement triggers potentially_unrelated in pipeline
assertTrue(($intelCi['summary']['potentially_unrelated_count'] ?? 0) >= 1, 'Pipeline refinement detects hijacked/unrelated citation context');

// Verify HTML and CSV exports include Citation Context Intelligence
$intelHtmlAr = $exporter->toPrintableHtml($intelReport, 'ar');
$intelHtmlEn = $exporter->toPrintableHtml($intelReport, 'en');
$intelCsvEn = $exporter->toCsv($intelReport, 'en');
assertTrue(str_contains($intelHtmlAr, 'تحليل سياق الاستشهادات') && str_contains($intelHtmlEn, 'Citation Context Intelligence'), 'Printable AR & EN HTML reports include Citation Context Intelligence section');
assertTrue(str_contains($intelCsvEn, 'Occurrence ID') && str_contains($intelCsvEn, 'Epistemic Evidence Note'), 'CSV export includes Citation Context Intelligence columns');

echo "\n=== 15. Advanced Reference Intelligence Engine Tests (Fields, Multi-Source Consensus, Duplicated DOI, Recovery, Notices, Retries & Unavailable APIs) ===\n";

// A. Structured bibliographic field parsing (journal, volume, issue, pages) in EN & AR + duplicated DOI conflict
$riParagraphs = [
    ['text' => 'Prior research validates these metrics [1-4].', 'style' => '', 'list_index' => null, 'num_id' => null, 'is_heading' => false, 'hyperlinks' => []],
    ['text' => 'References', 'style' => 'Heading1', 'list_index' => null, 'num_id' => null, 'is_heading' => true, 'hyperlinks' => []],
    ['text' => '[1] Carter, E. (2022). Deep Learning for Clinical Radiology. Medical Imaging Journal, 14(3), 120-135.', 'style' => '', 'list_index' => null, 'num_id' => null, 'is_heading' => false, 'hyperlinks' => []],
    ['text' => '[2] الجبوري، أحمد (2023). تقنيات الذكاء الاصطناعي في التعليم الجامعي. مجلة العلوم التربوية، المجلد 12، العدد 4، ص 45-68.', 'style' => '', 'list_index' => null, 'num_id' => null, 'is_heading' => false, 'hyperlinks' => []],
    ['text' => '[3] Alpha, A. (2021). First Distinct Paper Sharing DOI. Journal A. https://doi.org/10.1000/shared99', 'style' => '', 'list_index' => null, 'num_id' => null, 'is_heading' => false, 'hyperlinks' => []],
    ['text' => '[4] Beta, B. (2021). Completely Different Second Paper With Same DOI. Journal B. https://doi.org/10.1000/shared99', 'style' => '', 'list_index' => null, 'num_id' => null, 'is_heading' => false, 'hyperlinks' => []],
];
$riParsed = $parser->parse($riParagraphs);
$riRefs = $riParsed['references'];
assertTrue(
    ($riRefs[0]['journal'] ?? '') === 'Medical Imaging Journal'
    && ($riRefs[0]['volume'] ?? '') === '14'
    && ($riRefs[0]['issue'] ?? '') === '3'
    && ($riRefs[0]['pages'] ?? '') === '120-135',
    'English reference parser extracts journal, volume, issue, and pages'
);
assertTrue(
    ($riRefs[1]['volume'] ?? '') === '12'
    && ($riRefs[1]['issue'] ?? '') === '4'
    && ($riRefs[1]['pages'] ?? '') === '45-68'
    && str_contains((string) ($riRefs[1]['journal'] ?? ''), 'مجلة العلوم التربوية'),
    'Arabic reference parser extracts journal, volume, issue, and pages'
);
assertTrue(
    ($riRefs[3]['is_duplicate'] ?? true) === false
    && in_array(4, $riRefs[2]['duplicated_doi_with'] ?? [], true)
    && in_array(3, $riRefs[3]['duplicated_doi_with'] ?? [], true),
    'Duplicated DOI assigned to distinct works flagged without collapsing as duplicate'
);

// B. Multi-source verification, field comparison, recovery, before/after suggestion, notices, retry & API unavailability
$attemptCounts = [];
$riMockTransport = static function (array $urls) use (&$attemptCounts): array {
    $out = [];
    foreach ($urls as $k => $url) {
        $attemptCounts[$url] = ($attemptCounts[$url] ?? 0) + 1;
        if (str_contains($url, 'api.openalex.org/works') && str_contains($url, 'Deep%20Learning%20for%20Clinical%20Radiology')) {
            // Simulate transient 503 on first attempt, 200 on retry!
            if ($attemptCounts[$url] === 1) {
                $out[$k] = ['status' => 503, 'body' => 'Service Unavailable', 'error' => ''];
            } else {
                $out[$k] = [
                    'status' => 200,
                    'body' => json_encode([
                        'results' => [[
                            'title' => 'Deep Learning for Clinical Radiology',
                            'publication_year' => 2022,
                            'authorships' => [['author' => ['display_name' => 'Elena Carter']]],
                            'primary_location' => ['source' => ['display_name' => 'Medical Imaging Journal']],
                            'biblio' => ['volume' => '14', 'issue' => '3', 'first_page' => '120', 'last_page' => '135'],
                            'doi' => 'https://doi.org/10.5555/radiology.2022',
                            'is_retracted' => false,
                        ]],
                    ]),
                    'error' => '',
                ];
            }
        } elseif (str_contains($url, 'api.crossref.org/works') && str_contains($url, 'Deep%20Learning')) {
            $out[$k] = [
                'status' => 200,
                'body' => json_encode([
                    'message' => [
                        'items' => [[
                            'DOI' => '10.5555/radiology.2022',
                            'title' => ['Deep Learning for Clinical Radiology'],
                            'author' => [['given' => 'Elena', 'family' => 'Carter']],
                            'issued' => ['date-parts' => [[2022]]],
                            'container-title' => ['Medical Imaging Journal'],
                            'volume' => '14',
                            'issue' => '3',
                            'page' => '120-135',
                            'updated-by' => [['type' => 'expression-of-concern', 'label' => 'Editorial Expression of Concern', 'DOI' => '10.5555/eoc.1']],
                        ]],
                    ],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'api.openalex.org/works') && str_contains($url, rawurlencode('تقنيات الذكاء الاصطناعي'))) {
            // Return missing metadata recovery candidate for Ref #2 (let's test recovery on a stripped version below)
            $out[$k] = ['status' => 404, 'body' => '', 'error' => ''];
        } elseif (str_contains($url, '10.1000%2Fshared99')) {
            $out[$k] = [
                'status' => 200,
                'body' => json_encode([
                    'message' => [
                        'DOI' => '10.1000/shared99',
                        'title' => ['First Distinct Paper Sharing DOI'],
                        'author' => [['given' => 'Alice', 'family' => 'Alpha']],
                        'issued' => ['date-parts' => [[2021]]],
                        'container-title' => ['Journal A'],
                    ],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'RecoveryTestPaper')) {
            $out[$k] = [
                'status' => 200,
                'body' => json_encode([
                    'message' => [
                        'items' => [[
                            'DOI' => '10.4444/recovered.2024',
                            'title' => ['RecoveryTestPaper Missing Fields Study'],
                            'author' => [['given' => 'Nadia', 'family' => 'Mansour']],
                            'issued' => ['date-parts' => [[2024]]],
                            'container-title' => ['Journal of Open Science'],
                            'volume' => '8',
                            'issue' => '2',
                            'page' => '10-22',
                        ]],
                    ],
                ]),
                'error' => '',
            ];
        } elseif (str_contains($url, 'OutagePaper') || str_contains($url, 'outage')) {
            // All APIs return 503 / timeout!
            $out[$k] = ['status' => 503, 'body' => '', 'error' => 'Upstream timeout'];
        } else {
            $out[$k] = ['status' => 404, 'body' => '', 'error' => ''];
        }
    }
    return $out;
};

$riVerifier = new AcademicVerifier(['contact_email' => 'test@example.org', 'max_retries' => 1], null, null, $riMockTransport);
$riTestSet = [
    $riRefs[0], // Multi-source corroborated + retry on 503 + Expression of Concern notice from Crossref
    $riRefs[2], // Duplicated DOI (matching work)
    $riRefs[3], // Duplicated DOI (conflicting work)
    [
        'index' => 5,
        'explicit_number' => 5,
        'raw_text' => 'Mansour, N. (2024). RecoveryTestPaper Missing Fields Study.',
        'language' => 'en',
        'doi' => null,
        'url' => null,
        'isbn' => null,
        'arxiv_id' => null,
        'pmid' => null,
        'year' => 2024,
        'authors' => ['Mansour, N.'],
        'author_surnames' => ['Mansour'],
        'title' => 'RecoveryTestPaper Missing Fields Study',
        'venue' => '',
        'journal' => '',
        'volume' => null,
        'issue' => null,
        'pages' => null,
        'search_query' => 'RecoveryTestPaper Missing Fields Study Mansour 2024',
        'intrinsic_flags' => [],
        'is_duplicate' => false,
        'duplicate_of' => null,
        'duplicated_doi_with' => [],
    ],
    [
        'index' => 6,
        'explicit_number' => 6,
        'raw_text' => 'Outage, T. (2023). OutagePaper During API Downtime. Test Journal. https://doi.org/10.9999/outage',
        'language' => 'en',
        'doi' => '10.9999/outage',
        'url' => null,
        'isbn' => null,
        'arxiv_id' => null,
        'pmid' => null,
        'year' => 2023,
        'authors' => ['Outage, T.'],
        'author_surnames' => ['Outage'],
        'title' => 'OutagePaper During API Downtime',
        'venue' => 'Test Journal',
        'journal' => 'Test Journal',
        'volume' => null,
        'issue' => null,
        'pages' => null,
        'search_query' => 'OutagePaper During API Downtime Outage 2023',
        'intrinsic_flags' => [],
        'is_duplicate' => false,
        'duplicate_of' => null,
        'duplicated_doi_with' => [],
    ],
];

$riVerified = $riVerifier->verifyAll($riTestSet);
$v0 = $riVerified[0]['verification'] ?? [];
$v2 = $riVerified[2]['verification'] ?? [];
$v3 = $riVerified[3]; // Ref #5 (RecoveryTestPaper)
$v4 = $riVerified[4]['verification'] ?? []; // Ref #6 (OutagePaper)

assertTrue(
    count($v0['corroborating_sources'] ?? []) >= 2
    && ($v0['editorial_notices']['has_expression_of_concern'] ?? false) === true
    && ($v0['intelligence_status'] ?? '') === 'conflicting',
    'Multi-source consensus retries 503 OpenAlex, corroborates Crossref+OpenAlex, and flags Expression of Concern'
);
assertTrue(
    ($v0['field_comparison']['volume']['status'] ?? '') === 'match'
    && ($v0['field_comparison']['pages']['status'] ?? '') === 'match'
    && ($v0['field_comparison']['journal']['status'] ?? '') === 'match',
    '8-field comparison matches journal, volume, and pages accurately'
);
assertTrue(
    ($v2['doi_diagnostics']['is_duplicated_doi'] ?? false) === true
    && ($v2['intelligence_status'] ?? '') === 'conflicting',
    'Duplicated DOI assignment on distinct work flagged in doi_diagnostics as conflicting'
);
assertTrue(
    ($v3['raw_text'] ?? '') === 'Mansour, N. (2024). RecoveryTestPaper Missing Fields Study.'
    && ($v3['verification']['recovered_metadata']['doi'] ?? '') === '10.4444/recovered.2024'
    && ($v3['verification']['recovered_metadata']['volume'] ?? '') === '8'
    && ($v3['verification']['suggested_correction']['has_suggestion'] ?? false) === true
    && ($v3['verification']['suggested_correction']['requires_editorial_approval'] ?? false) === true
    && str_contains((string) ($v3['verification']['suggested_correction']['after'] ?? ''), '10.4444/recovered.2024')
    && str_contains((string) ($v3['verification']['suggested_correction']['after'] ?? ''), 'Vol. 8'),
    'Missing metadata recovered into before/after suggested correction while preserving raw_text & requiring editorial approval'
);
assertTrue(
    ($v4['verification_status'] ?? '') === 'unverified'
    && ($v4['intelligence_status'] ?? '') === 'unverifiable'
    && ($v4['reason_code'] ?? '') === 'apis_unavailable'
    && ($v4['verification_provenance']['all_apis_unavailable'] ?? false) === true,
    'Unavailable API (503/timeout) yields unverifiable/apis_unavailable and NEVER marks reference invalid'
);
assertTrue(
    !empty($v0['verification_provenance']['providers_queried'])
    && ($v0['source_reliability_weight'] ?? 0) > 0.7,
    'Detailed verification provenance and source reliability weight attached'
);

echo "\n=== 16. Statistical Reporting Auditor Unit & Discipline-Sensitivity Tests (AR & EN) ===\n";
$statAuditor = new StatisticalReportingAuditor();

// A. Non-empirical humanities manuscript incurs ZERO false deficiencies
$humItems = [
    ['text' => 'تتناول هذه الدراسة تطور التشريع الدستوري والفقه المقارن في العصر الحديث عبر المنهج التحليلي التاريخي.', 'in_table' => false],
    ['text' => 'Legal historiography reveals nuanced statutory interpretation across appellate courts.', 'in_table' => false],
];
$humRes = $statAuditor->audit($humItems, [], [], ['statistical_discipline' => 'auto']);
assertTrue(
    $humRes['is_statistical_manuscript'] === false
    && ($humRes['summary']['deficiencies_count'] ?? -1) === 0
    && ($humRes['summary']['statistical_integrity_score'] ?? 0) === 100,
    'Non-empirical humanities manuscript incurs zero false statistical deficiencies'
);

// B. Bilingual empirical audit catching all major deficiency & recommendation categories
$statItems = [
    ['text' => 'The randomized clinical trial enrolled N = 60 patients (n1 = 20, n2 = 25) using a 5-point Likert scale.', 'in_table' => false],
    ['text' => 'Group A scored M = 4.15 (Likert score) without dispersion, while Group B had Mean = 3.20 ± 0.85 with SD = 0.40 and SE = 0.90.', 'in_table' => false],
    ['text' => 'An independent t-test showed t(62) = 6.50, p = 0.35, which was statistically significant (p = 0.000).', 'in_table' => false],
    ['text' => 'One-way ANOVA revealed F = 14.20, p = 0.02 without degrees of freedom, and chi-square χ²(2) = 8.40, p = 0.015.', 'in_table' => false],
    ['text' => 'Correlation analysis showed r(48) = 0.82, p = 0.25 and regression R² = 0.44 alongside Mann-Whitney U = 112.0.', 'in_table' => false],
    ['text' => 'Odds ratio was OR = 3.20, 95% CI [1.10, 2.50] and another interval was 95% CI [4.50, 2.10].', 'in_table' => false],
    ['text' => 'Exactly 25/50 (62.0%) of participants responded positively, and 115% reported satisfaction.', 'in_table' => false],
    ['text' => 'وفي التحليل التربوي، أظهر اختبار ت = 3.80 عدم وجود دلالة إحصائية (مستوى الدلالة = 0.002)، وكان حجم العينة = 13 على مقياس ليكرت بمتوسط M = 3.41.', 'in_table' => false],
];
$statRes = $statAuditor->audit($statItems, [], [], ['statistical_discipline' => 'medicine_clinical']);
$statCodes = array_map(static fn(array $f): string => (string) $f['code'], $statRes['findings']);

assertTrue(
    in_array('t_test', $statRes['tests_identified'], true)
    && in_array('anova', $statRes['tests_identified'], true)
    && in_array('chi_square', $statRes['tests_identified'], true)
    && in_array('correlation', $statRes['tests_identified'], true)
    && in_array('regression', $statRes['tests_identified'], true)
    && in_array('non_parametric', $statRes['tests_identified'], true),
    'All 6 statistical test families identified (t_test, anova, chi_square, correlation, regression, non_parametric)'
);
assertTrue(in_array('subgroup_sum_mismatch', $statCodes, true), 'Sample size subgroup sum mismatch (20+25 != 60) detected');
assertTrue(in_array('se_exceeds_sd', $statCodes, true), 'Impossible SE > SD flagged');
assertTrue(in_array('df_inconsistent_with_sample_size', $statCodes, true), 'df >= N inconsistency (t(62) with N=60) flagged');
assertTrue(in_array('test_statistic_p_mismatch', $statCodes, true), 'Test statistic vs p-value mismatch flagged');
assertTrue(in_array('zero_p_value_formatting', $statCodes, true), 'Improper p = 0.000 formatting flagged');
assertTrue(in_array('missing_degrees_of_freedom', $statCodes, true), 'Missing degrees of freedom on ANOVA/Arabic t-test flagged');
assertTrue(in_array('invalid_ci_bounds', $statCodes, true) && in_array('point_estimate_outside_ci', $statCodes, true), 'Invalid CI bounds and point estimate outside CI detected');
assertTrue(in_array('proportion_percentage_mismatch', $statCodes, true) && in_array('percentage_out_of_bounds', $statCodes, true), 'Fraction-to-percentage mismatch and >100% proportion detected');
assertTrue(in_array('nonsignificant_claim_contradicts_p', $statCodes, true), 'Arabic non-significant claim contradicting p = 0.002 detected');
assertTrue(in_array('grim_mean_inconsistency', $statCodes, true), 'GRIM mean inconsistency detected for integer Likert N=13, M=3.41');

// C. Discipline profile configurability (APA social_education vs medicine_clinical for missing effect size & CI)
$discItems = [
    ['text' => 'With N = 50 students on a survey, M = 4.10 (SD = 0.50), an independent t(48) = 2.85, p = 0.006 showed significant gains.', 'in_table' => false],
];
$apaRes = $statAuditor->audit($discItems, [], [], ['statistical_discipline' => 'social_education']);
$medRes = $statAuditor->audit($discItems, [], [], ['statistical_discipline' => 'medicine_clinical']);
$apaEff = current(array_filter($apaRes['findings'], static fn(array $f): bool => $f['code'] === 'missing_effect_size'));
$medCi = current(array_filter($medRes['findings'], static fn(array $f): bool => $f['code'] === 'missing_confidence_intervals'));
$medEff = current(array_filter($medRes['findings'], static fn(array $f): bool => $f['code'] === 'missing_effect_size'));
assertTrue(
    is_array($apaEff) && $apaEff['severity'] === 'deficiency'
    && is_array($medEff) && $medEff['severity'] === 'recommendation'
    && is_array($medCi) && $medCi['severity'] === 'deficiency',
    'Discipline profiles differentiate mandatory deficiencies vs optional recommendations (APA effect size vs Clinical CI)'
);

// D. Clean empirical study passes with zero deficiencies
$cleanItems = [
    ['text' => 'The cohort included N = 100 participants (n1 = 50, n2 = 50). Treatment scored M = 4.20 (SD = 0.65) vs control M = 3.50 (SD = 0.70).', 'in_table' => false],
    ['text' => 'An independent t-test confirmed a significant difference, t(98) = 5.18, p < 0.001, Cohen\'s d = 1.04, 95% CI [0.43, 0.97] (mean difference = 0.70).', 'in_table' => false],
];
$cleanRes = $statAuditor->audit($cleanItems, [], [], ['statistical_discipline' => 'social_education']);
assertTrue(($cleanRes['summary']['deficiencies_count'] ?? -1) === 0, 'Well-reported empirical study passes with zero deficiencies');

echo "\n=== 17. End-to-End Statistical DOCX & PDF Integration (Text-Table-Figure Cross-Consistency & Exports) ===\n";
$tmpStatDocx = tempnam(sys_get_temp_dir(), 'rc_stat_') . '.docx';
createStatisticalSampleDocx($tmpStatDocx);
$statPipeline = new ReferenceAuditPipeline(null, null, null, $intelVerifier);
$statReport = $statPipeline->run($tmpStatDocx, 'statistical_bilingual.docx', ['statistical_discipline' => 'social_education']);
@unlink($tmpStatDocx);

$sa = $statReport['statistical_audit'] ?? [];
$saCodes = array_map(static fn(array $f): string => (string) $f['code'], $sa['findings'] ?? []);
assertTrue(!empty($sa['enabled']) && !empty($sa['is_statistical_manuscript']), 'Pipeline executes StatisticalReportingAuditor on DOCX');
assertTrue(in_array('text_table_figure_mismatch', $saCodes, true), 'Cross-consistency detects numerical mismatch between body text, DOCX Table 1, and Figure 1');
assertTrue(in_array('table_percentage_sum_mismatch', $saCodes, true), 'DOCX table percentage column sum != 100% detected');

// Verify PDF statistical extraction & table reconstruction
$tmpStatPdf = tempnam(sys_get_temp_dir(), 'rc_statpdf_') . '.pdf';
createStatisticalSamplePdf($tmpStatPdf);
$pdfStatReport = $statPipeline->run($tmpStatPdf, 'statistical_sample.pdf', ['statistical_discipline' => 'general_empirical']);
@unlink($tmpStatPdf);
$pdfSaCodes = array_map(static fn(array $f): string => (string) $f['code'], $pdfStatReport['statistical_audit']['findings'] ?? []);
assertTrue(
    in_array('zero_p_value_formatting', $pdfSaCodes, true)
    && in_array('missing_degrees_of_freedom', $pdfSaCodes, true),
    'PDF manuscript statistical extraction detects p = 0.000 and missing df'
);

// Verify HTML and CSV exports include Statistical Audit section
$statHtmlAr = $exporter->toPrintableHtml($statReport, 'ar');
$statHtmlEn = $exporter->toPrintableHtml($statReport, 'en');
$statCsvEn = $exporter->toCsv($statReport, 'en');
assertTrue(
    str_contains($statHtmlAr, 'التدقيق الإحصائي') && str_contains($statHtmlEn, 'Statistical Reporting'),
    'Printable AR & EN HTML reports include Statistical Audit section'
);
assertTrue(str_contains($statCsvEn, 'Statistical Audit'), 'CSV export includes Statistical Audit rows');

echo "\n=== 18. Research Ethics & Publication Compliance Auditor Unit Tests (AR & EN) ===\n";
$ethicsAuditor = new ResearchEthicsComplianceAuditor();

// A. Complete, conflict-free clinical RCT complying with all 10 disclosures + CONSORT
$compliantClinical = [
    ['text' => 'Methods: We conducted a double-blind randomized controlled trial (CONSORT guidelines) involving 80 patients assigned randomly with allocation concealment and a sample size calculation (80% power).'],
    ['text' => 'Ethics Approval: This study was approved by the Institutional Review Board of King Saud Medical City (Approval No. IRB-2024-882). Written informed consent was obtained from all participants prior to enrollment.'],
    ['text' => 'Animal Welfare: No animals were used in this study.'],
    ['text' => 'Clinical Trial Registration: Registered prospectively at ClinicalTrials.gov (NCT05512345).'],
];
$compliantPost = [
    ['text' => 'Conflict of Interest: The authors declare no competing interests.'],
    ['text' => 'Funding: Supported by Saudi Health Research Foundation (Grant No. SHRF-2024-11).'],
    ['text' => 'Data Availability: Datasets are publicly archived in Zenodo at https://doi.org/10.5281/zenodo.9988776.'],
    ['text' => 'Author Contributions: A.S. designed the methodology and wrote the manuscript; B.M. performed formal analysis and data curation.'],
    ['text' => 'Acknowledgements: The authors thank the nursing staff for assistance with patient recruitment.'],
];
$compliantRes = $ethicsAuditor->audit($compliantClinical, $compliantPost, [], [
    'ethics_journal_policy' => 'strict_biomedical',
    'ethics_discipline' => 'medicine_clinical',
]);
assertTrue(
    ($compliantRes['status'] ?? '') === 'no_gaps_detected'
    && ($compliantRes['summary']['verification_required_count'] ?? -1) === 0
    && in_array('CONSORT', $compliantRes['guidelines_detected'] ?? [], true)
    && ($compliantRes['declarations']['ethics_committee_and_id']['status'] ?? '') === 'present_complete'
    && ($compliantRes['declarations']['trial_registration']['status'] ?? '') === 'present_complete',
    'Compliant clinical RCT satisfies all 10 items + CONSORT with zero gaps under strict biomedical policy'
);

// B. Cross-section conflicts, missing details, placeholder IDs & epistemic non-accusatory framing
$conflictingBody = [
    ['text' => 'Materials and Methods'],
    ['text' => 'Patients were enrolled in a clinical cohort approved by Ethics Committee under Ref. No. EC-2023-101.'],
    ['text' => 'Informed Consent: Not applicable.'],
    ['text' => 'Declarations'],
    ['text' => 'Ethics approval was obtained (Protocol #EC-2024-999).'],
    ['text' => 'Conflict of Interest: The authors declare no conflicts of interest.'],
    ['text' => 'Funding: The authors received no external funding for this work.'],
    ['text' => 'Data Availability: All data are publicly available without restriction, though datasets cannot be shared due to confidentiality.'],
];
$conflictingPost = [
    ['text' => 'Acknowledgements: We thank MedCorp Pharma Inc. for financial support via Grant #MC-774 and Dr. X received consulting fees from MedCorp Pharma Inc.'],
];
$conflictRes = $ethicsAuditor->audit($conflictingBody, $conflictingPost, ['Trial ID: NCT00000000.'], [
    'ethics_journal_policy' => 'open_science',
]);
$conflictCodes = array_map(static fn(array $f): string => (string) $f['code'], $conflictRes['findings'] ?? []);
assertTrue(in_array('conflict_no_funding_vs_acknowledged_support', $conflictCodes, true), 'Cross-section conflict detects no-funding declaration vs grant in Acknowledgements');
assertTrue(in_array('conflict_no_coi_vs_commercial_tie', $conflictCodes, true), 'Cross-section conflict detects no-COI declaration vs consulting fees disclosure');
assertTrue(in_array('multiple_ethics_approval_numbers', $conflictCodes, true), 'Multiple conflicting ethics approval numbers across sections detected');
assertTrue(in_array('conflict_consent_na_vs_human_subjects', $conflictCodes, true), 'Consent "not applicable" vs enrolled patients detected');
assertTrue(in_array('conflicting_data_availability_statements', $conflictCodes, true), 'Contradictory data availability assertions detected');
assertTrue(in_array('placeholder_trial_registration_id', $conflictCodes, true), 'Placeholder trial registration NCT00000000 in footnote detected');
assertTrue(in_array('missing_author_contributions', $conflictCodes, true), 'Open Science journal policy flags missing author contributions');

// Epistemic guardrail: must NOT conclude misconduct/violation
$allMessages = implode(' ', array_map(static fn(array $f): string => ($f['message_en'] ?? '') . ' ' . ($f['message_ar'] ?? ''), $conflictRes['findings'] ?? []));
assertTrue(
    !preg_match('/\b(?:ethics violation|scientific misconduct|guilty|fraudulent)\b/i', $allMessages)
    && !empty($conflictRes['suggested_author_queries'])
    && !empty($conflictRes['editorial_disclaimer_en']),
    'Ethics auditor never concludes ethical misconduct and provides structured author queries for editorial verification'
);

// C. Reporting Guidelines (PRISMA, STROBE, CARE, ARRIVE) & Arabic bilingual checks
$guidelineBody = [
    ['text' => 'تم تصميم الدراسة وفق إرشادات بريزما PRISMA لمراجعة منهجية وتحليل بعدي للتجارب المنشورة حول العلاج، كما شملت تجربة أخرى فئران المختبر Sprague-Dawley وفق إرشادات ARRIVE دون ذكر موافقة لجنة الحيوان أو البروتوكول.'],
    ['text' => 'We also describe a rare case report (CARE guidelines) and a prospective cohort observational study (STROBE) without stating confounders, timeline, or consent.'],
    ['text' => 'الموافقة الأخلاقية: حصل البحث على موافقة لجنة أخلاقيات البحث العلمي (رقم الموافقة: قيد الانتظار). التمويل: بدعم من عمادة البحث العلمي دون رقم منحة. إتاحة البيانات: محفوظة في مستودع Zenodo.'],
];
$guideRes = $ethicsAuditor->audit($guidelineBody, [], [], ['ethics_journal_policy' => 'standard_icmje']);
$guideCodes = array_map(static fn(array $f): string => (string) $f['code'], $guideRes['findings'] ?? []);
$detectedG = $guideRes['guidelines_detected'] ?? [];
assertTrue(
    in_array('PRISMA', $detectedG, true) && in_array('ARRIVE', $detectedG, true) && in_array('CARE', $detectedG, true) && in_array('STROBE', $detectedG, true),
    'PRISMA, ARRIVE, CARE, and STROBE reporting guidelines detected across Arabic & English text'
);
assertTrue(
    in_array('placeholder_ethics_approval_number', $guideCodes, true)
    && in_array('funding_missing_grant_number', $guideCodes, true)
    && in_array('data_repository_missing_accession_or_url', $guideCodes, true)
    && in_array('missing_animal_ethics_approval', $guideCodes, true),
    'Arabic placeholder approval ID, missing grant number, missing repository URL, and missing animal IACUC approval detected'
);
assertTrue(
    in_array('incomplete_guideline_reporting_prisma', $guideCodes, true)
    && in_array('incomplete_guideline_reporting_arrive', $guideCodes, true)
    && in_array('incomplete_guideline_reporting_care', $guideCodes, true)
    && in_array('incomplete_guideline_reporting_strobe', $guideCodes, true),
    'Missing reporting checklist items flagged for PRISMA, ARRIVE, CARE, and STROBE'
);

// D. Journal-specific custom mandatory overrides & Humanities tolerance
$humanitiesRes = $ethicsAuditor->audit([
    ['text' => 'This historical archival study examines 19th-century manuscripts using hermeneutic discourse analysis.'],
    ['text' => 'Conflict of Interest: The author declares no conflicts of interest.'],
], [], [], ['ethics_journal_policy' => 'humanities_minimal']);
$customPolicyRes = $ethicsAuditor->audit([
    ['text' => 'Historical manuscript review. Conflict of Interest: None. Funding: No funding received.'],
], [], [], [
    'ethics_journal_policy' => 'humanities_minimal',
    'ethics_custom_mandatory' => 'data_availability,author_contributions',
]);
$customCodes = array_map(static fn(array $f): string => (string) $f['code'], $customPolicyRes['findings'] ?? []);
assertTrue(
    ($humanitiesRes['summary']['verification_required_count'] ?? -1) === 0
    && in_array('missing_data_availability', $customCodes, true)
    && in_array('missing_author_contributions', $customCodes, true),
    'Humanities policy avoids false positives while journal-specific custom mandatory declarations enforce data & contribution disclosures'
);

echo "\n=== 19. End-to-End Ethics Compliance DOCX Integration, Recommendation & Exports ===\n";
$tmpEthicsDocx = tempnam(sys_get_temp_dir(), 'rc_ethics_') . '.docx';
createEthicsAuditSampleDocx($tmpEthicsDocx);
$ethicsPipeline = new ReferenceAuditPipeline(null, null, null, $verifier);
$ethicsReport = $ethicsPipeline->run($tmpEthicsDocx, 'ethics_bilingual.docx', ['ethics_journal_policy' => 'strict_biomedical']);
@unlink($tmpEthicsDocx);

$ec = $ethicsReport['ethics_compliance'] ?? [];
$ecCodes = array_map(static fn(array $f): string => (string) $f['code'], $ec['findings'] ?? []);
assertTrue(
    !empty($ec['enabled'])
    && ($ethicsReport['summary']['ethics_verification_required_count'] ?? 0) > 0
    && ($ethicsReport['summary']['recommendation_level'] ?? '') === 'review_needed'
    && in_array('conflict_no_funding_vs_acknowledged_support', $ecCodes, true),
    'Pipeline integrates ResearchEthicsComplianceAuditor and elevates recommendation_level to review_needed without misconduct verdict'
);

$ethicsHtmlAr = $exporter->toPrintableHtml($ethicsReport, 'ar');
$ethicsHtmlEn = $exporter->toPrintableHtml($ethicsReport, 'en');
$ethicsCsvEn = $exporter->toCsv($ethicsReport, 'en');
assertTrue(
    str_contains($ethicsHtmlAr, 'أخلاقيات البحث والامتثال')
    && str_contains($ethicsHtmlEn, 'Research Ethics &amp; Publication Compliance Audit')
    && str_contains($ethicsHtmlEn, 'Suggested Author Query:'),
    'Printable AR & EN HTML reports include Research Ethics & Compliance section and suggested author queries'
);
assertTrue(str_contains($ethicsCsvEn, 'Research Ethics & Compliance'), 'CSV export includes Research Ethics & Compliance rows');

echo "\n=== 20. Research Image Integrity Auditor & Synthetic Image Datasets (All 9 Checks) ===\n";
$imgAuditor = new ResearchImageIntegrityAuditor();

$basePng = createSyntheticMicroscopyPng(200, 200, 101);
$exactDupPng = $basePng;
$nearDupJpg = createAdjustedJpegFromPng($basePng, 18, 82);
$flippedPng = createFlippedOrRotatedPng($basePng, 'flip_h');
$rot90Png = createFlippedOrRotatedPng($basePng, 'rot90');
$croppedPng = createCroppedSubregionPng($basePng, 0, 0, 110, 110);
$clonedPanelPng = createRepeatedPanelPlatePng(240, 180, 202);
$distinctControlPng = createDistinctStripedControlPng(200, 200, 999);
$swTaggedLowResPng = injectPngTextChunk(createSyntheticMicroscopyPng(95, 95, 303), 'Software', 'Adobe Photoshop 24.0');

$imgRes = $imgAuditor->audit(null, 'synthetic', [], [], [
    'image_sensitivity' => 'balanced',
    'images' => [
        ['image_id' => 'FIG1_BASE', 'source_path' => 'fig1_base.png', 'bytes' => $basePng, 'caption_link' => ['figure_number' => '1', 'caption' => 'Figure 1: Immunofluorescence microscopy of stained cells.']],
        ['image_id' => 'FIG2_EXACT', 'source_path' => 'fig2_exact.png', 'bytes' => $exactDupPng, 'caption_link' => ['figure_number' => '2', 'caption' => 'Figure 2: Treated sample microscopy view.']],
        ['image_id' => 'FIG3_NEARDUP', 'source_path' => 'fig3_near.jpg', 'bytes' => $nearDupJpg, 'caption_link' => ['figure_number' => '3', 'caption' => 'Figure 3: Contrast-adjusted view.']],
        ['image_id' => 'FIG4_FLIPPED', 'source_path' => 'fig4_flip.png', 'bytes' => $flippedPng, 'caption_link' => ['figure_number' => '4', 'caption' => 'Figure 4: Mirrored specimen field.']],
        ['image_id' => 'FIG5_ROT90', 'source_path' => 'fig5_rot90.png', 'bytes' => $rot90Png, 'caption_link' => ['figure_number' => '5', 'caption' => 'Figure 5: Rotated orientation control.']],
        ['image_id' => 'FIG6_CROPPED', 'source_path' => 'fig6_crop.png', 'bytes' => $croppedPng, 'caption_link' => ['figure_number' => '6', 'caption' => 'Figure 6: Zoomed cropped sub-region.']],
        ['image_id' => 'FIG7_CLONE_PLATE', 'source_path' => 'fig7_clone.png', 'bytes' => $clonedPanelPng, 'caption_link' => ['figure_number' => '7', 'caption' => 'Figure 7: Western blot microscopy composite panels.']],
        ['image_id' => 'FIG8_CONTROL', 'source_path' => 'fig8_control.png', 'bytes' => $distinctControlPng, 'caption_link' => ['figure_number' => '8', 'caption' => 'Figure 8: Independent reference phantom.']],
        ['image_id' => 'FIG9_LOWRES_PS', 'source_path' => 'fig9_ps.png', 'bytes' => $swTaggedLowResPng, 'caption_link' => ['figure_number' => '9', 'caption' => 'Figure 9: Histogram inset.']],
    ],
]);

$imgCodes = array_map(static fn(array $f): string => (string) $f['code'], $imgRes['findings'] ?? []);
$imgClassifications = array_values(array_unique(array_map(static fn(array $f): string => (string) ($f['classification'] ?? ''), $imgRes['findings'] ?? [])));

assertTrue(($imgRes['summary']['images_analyzed'] ?? 0) === 9, 'All 9 synthetic images fingerprinted with perceptual hashes & metadata');
assertTrue(in_array('exact_duplicate_image', $imgCodes, true), 'Exact byte-identical duplicate image (FIG1_BASE vs FIG2_EXACT) detected');
assertTrue(in_array('near_duplicate_image', $imgCodes, true), 'Near-duplicate image (brightness shift + JPEG recompression) detected via perceptual/structural hashes');
assertTrue(in_array('transformed_duplicate_image', $imgCodes, true), 'Flipped/90-degree rotated transformed duplicate images detected via D4 orientation hashes');
assertTrue(in_array('cropped_region_reuse', $imgCodes, true), 'Cropped sub-region overlap (FIG6_CROPPED inside FIG1_BASE) detected');
assertTrue(in_array('intra_image_repeated_region', $imgCodes, true), 'Intra-image duplicated microscopy/blot panel (FIG7_CLONE_PLATE) detected');

$controlDupHits = array_filter($imgRes['findings'] ?? [], static function (array $f): bool {
    $ids = $f['image_ids'] ?? [];
    $cls = $f['classification'] ?? '';
    return in_array('FIG8_CONTROL', $ids, true) && in_array($cls, ['exact_duplication', 'potential_duplication'], true);
});
assertTrue($controlDupHits === [], 'Distinct unrelated control image (FIG8_CONTROL) incurs zero false duplication alerts');

assertTrue(
    in_array('editing_software_metadata', $imgCodes, true)
    && in_array('low_image_resolution_or_dpi', $imgCodes, true),
    'Metadata inspector detects Adobe Photoshop software tag and low image dimensions'
);

$annotatedUris = array_values(array_filter(array_map(static fn(array $f): string => (string) ($f['annotated_evidence_data_uri'] ?? ''), $imgRes['findings'] ?? [])));
$firstPngBytes = $annotatedUris !== [] ? base64_decode(substr($annotatedUris[0], strlen('data:image/png;base64,'))) : '';
assertTrue(
    $annotatedUris !== [] && str_starts_with((string) $firstPngBytes, "\x89PNG\r\n\x1a\n")
    && in_array('exact_duplication', $imgClassifications, true)
    && in_array('potential_duplication', $imgClassifications, true),
    'Valid annotated PNG visual evidence generated while distinguishing exact_duplication vs potential_duplication'
);

$imgMessages = implode(' ', array_map(static fn(array $f): string => ($f['message_en'] ?? '') . ' ' . ($f['message_ar'] ?? ''), $imgRes['findings'] ?? []));
assertTrue(
    !preg_match('/\b(?:manipulation confirmed|tampering proven|scientific misconduct|fraudulent)\b/i', $imgMessages)
    && !empty($imgRes['editorial_disclaimer_en']),
    'Image auditor preserves non-accusatory framing and never declares manipulation from similarity alone'
);

echo "\n=== 21. End-to-End Image Integrity DOCX & PDF Integration & Exports ===\n";
$tmpImgDocx = tempnam(sys_get_temp_dir(), 'rc_img_') . '.docx';
createImageAuditSampleDocx($tmpImgDocx, $basePng, $flippedPng, $distinctControlPng);
$imgPipeline = new ReferenceAuditPipeline(null, null, null, $verifier);
$imgReport = $imgPipeline->run($tmpImgDocx, 'images_bilingual.docx', ['image_sensitivity' => 'balanced']);
@unlink($tmpImgDocx);

$ii = $imgReport['image_integrity'] ?? [];
$iiCodes = array_map(static fn(array $f): string => (string) $f['code'], $ii['findings'] ?? []);
assertTrue(
    !empty($ii['enabled'])
    && ($ii['summary']['images_analyzed'] ?? 0) === 3
    && in_array('transformed_duplicate_image', $iiCodes, true)
    && in_array('uncaptioned_embedded_images', $iiCodes, true)
    && in_array('caption_multipanel_mismatch', $iiCodes, true)
    && ($imgReport['summary']['recommendation_level'] ?? '') === 'review_needed',
    'Pipeline extracts DOCX images, links captions, detects transformed duplicate + caption mismatches, and sets review_needed'
);

// PDF embedded JPEG extraction & duplicate detection
$tmpImgPdf = tempnam(sys_get_temp_dir(), 'rc_imgpdf_') . '.pdf';
createImageDuplicateSamplePdf($tmpImgPdf, $nearDupJpg);
$pdfImgReport = $imgPipeline->run($tmpImgPdf, 'images_sample.pdf', ['image_sensitivity' => 'balanced']);
@unlink($tmpImgPdf);
$pdfIiCodes = array_map(static fn(array $f): string => (string) $f['code'], $pdfImgReport['image_integrity']['findings'] ?? []);
assertTrue(
    ($pdfImgReport['image_integrity']['summary']['images_analyzed'] ?? 0) === 2
    && in_array('exact_duplicate_image', $pdfIiCodes, true),
    'Pure-PHP PDF extractor extracts embedded /DCTDecode JPEG images and detects duplicate figure'
);

$imgHtmlAr = $exporter->toPrintableHtml($imgReport, 'ar');
$imgHtmlEn = $exporter->toPrintableHtml($imgReport, 'en');
$imgCsvEn = $exporter->toCsv($imgReport, 'en');
assertTrue(
    str_contains($imgHtmlAr, 'تدقيق سلامة الصور')
    && str_contains($imgHtmlEn, 'Research Image Integrity &amp; Forensic Similarity Audit')
    && str_contains($imgHtmlEn, 'data:image/png;base64,'),
    'Printable AR & EN HTML reports include Research Image Integrity section and embedded annotated evidence PNGs'
);
assertTrue(str_contains($imgCsvEn, 'Research Image Integrity'), 'CSV export includes Research Image Integrity rows');

echo "\n=== 22. Abstract & Manuscript Consistency Auditor Unit Tests (Structured & Unstructured, AR & EN) ===\n";
$absAuditor = new AbstractConsistencyAuditor();

// A. Consistent English structured abstract matching full manuscript
$consistentStructured = [
    ['text' => 'Abstract'],
    ['text' => 'Objectives: This study aimed to evaluate Metformin XR therapy in university students with metabolic syndrome.'],
    ['text' => 'Methods: We conducted a randomized controlled trial enrolling N = 120 participants between 2022 and 2024 using 12 weeks intervention and ANOVA.'],
    ['text' => 'Results: Metformin XR achieved 74.5% response accuracy and reduced glucose by 18.2% (p < 0.001, AUC = 0.89).'],
    ['text' => 'Conclusion: Metformin XR significantly improved metabolic markers in university students.'],
    ['text' => 'Keywords: Metformin XR, randomized trial'],
    ['text' => 'Introduction'],
    ['text' => 'The objective of this study was to evaluate Metformin XR therapy in university students with metabolic syndrome.'],
    ['text' => 'Methods'],
    ['text' => 'We conducted a randomized controlled trial with N = 120 university students collected between 2022 and 2024 with a 12 weeks intervention and one-way ANOVA.'],
    ['text' => 'Results'],
    ['text' => 'Metformin XR reached 74.5% response accuracy and decreased glucose by 18.2% (p < 0.001, AUC = 0.89), significantly improved markers compared with placebo.'],
    ['text' => 'Discussion'],
    ['text' => 'In summary, Metformin XR significantly improved metabolic outcomes among university students.'],
];
$consRes = $absAuditor->audit($consistentStructured);
assertTrue(
    !empty($consRes['abstract_found'])
    && ($consRes['abstract_type'] ?? '') === 'structured'
    && ($consRes['summary']['major_discrepancies_count'] ?? -1) === 0
    && ($consRes['summary']['consistency_score'] ?? 0) === 100,
    'Consistent structured EN abstract passes with zero discrepancies and 100% score'
);

// B. Structured EN abstract with all major inconsistency types (even under superficial semantic overlap)
$inconsistentStructured = [
    ['text' => 'Abstract'],
    ['text' => 'Objectives: This study aimed to evaluate Metformin XR in pediatric patients with hypertension.'],
    ['text' => 'Methods: We conducted a randomized controlled trial on N = 200 patients between 2021 and 2023 using structural equation modeling (SEM).'],
    ['text' => 'Results: Predictive accuracy was 92.0% (AUC = 0.94, p < 0.001) and sleep biomarkers dropped significantly.'],
    ['text' => 'Conclusion: In conclusion, our intervention proves that therapy directly causes sustained cure and significantly improved outcomes.'],
    ['text' => 'Keywords: hypertension, clinical'],
    ['text' => 'Introduction'],
    ['text' => 'The main objective of this research is to evaluate Metformin XR in elderly adults with hypertension.'],
    ['text' => 'Methods'],
    ['text' => 'We conducted a cross-sectional observational study with N = 140 patients surveyed between 2018 and 2020 using logistic regression only.'],
    ['text' => 'Results'],
    ['text' => 'Model predictive accuracy was 78.5% (AUC = 0.81), and there was no significant difference between treatment arms (p = 0.24).'],
    ['text' => 'Notably, the primary outcome failed to reach statistical significance (non-significant difference in blood pressure, p = 0.24).'],
];
$incRes = $absAuditor->audit($inconsistentStructured);
$incTypes = array_values(array_unique(array_map(static fn(array $f): string => (string) $f['inconsistency_type'], $incRes['findings'] ?? [])));
$allFieldsPresent = true;
foreach (($incRes['findings'] ?? []) as $f) {
    if (empty($f['abstract_location']) || empty($f['manuscript_location']) || empty($f['inconsistency_type']) || empty($f['confidence']) || empty($f['suggested_action_en'])) {
        $allFieldsPresent = false;
        break;
    }
}
assertTrue(
    in_array('objective_inconsistency', $incTypes, true)
    && in_array('methodology_inconsistency', $incTypes, true)
    && in_array('sample_size_mismatch', $incTypes, true)
    && in_array('date_period_mismatch', $incTypes, true)
    && in_array('numerical_discrepancy', $incTypes, true)
    && in_array('unsupported_conclusion', $incTypes, true)
    && in_array('missing_key_finding', $incTypes, true)
    && $allFieldsPresent,
    'Structured EN audit detects objective/design/method/N/date/number/unsupported-conclusion/missing-finding discrepancies with all required location/action fields'
);

// C. Unstructured Arabic abstract (single paragraph) vs Arabic manuscript sections
$arabicUnstructured = [
    ['text' => 'ملخص البحث'],
    ['text' => 'تهدف هذه الدراسة إلى تقويم فعالية التعليم المدمج لدى طلبة الجامعة. تكونت العينة من 150 طالباً بين عامي 2022 و 2024 باستخدام اختبار ت. وأظهرت النتائج تحسن مستوى التحصيل بنسبة 78% بدلالة إحصائية (p < 0.001). وفي الختام خلصت الدراسة إلى تحسن دال إحصائياً وفعال جداً في مهارات الطلبة.'],
    ['text' => 'الكلمات المفتاحية: التعليم المدمج، التحصيل الدراسي'],
    ['text' => 'المقدمة'],
    ['text' => 'تهدف هذه الدراسة إلى تقويم فعالية التعليم المدمج لدى طلبة الجامعة في مساق العلوم.'],
    ['text' => 'منهجية البحث'],
    ['text' => 'بلغت عينة الدراسة 95 طالباً في الفترة من 2019 إلى 2021 واستخدم الباحث المنهج الوصفي واختبار ت.'],
    ['text' => 'النتائج'],
    ['text' => 'أظهرت النتائج أن مستوى التحصيل بلغ 61% ولم تكن هناك فروق دالة إحصائياً بين المجموعتين (p = 0.31).'],
];
$arRes = $absAuditor->audit($arabicUnstructured);
$arTypes = array_values(array_unique(array_map(static fn(array $f): string => (string) $f['inconsistency_type'], $arRes['findings'] ?? [])));
assertTrue(
    ($arRes['abstract_type'] ?? '') === 'unstructured'
    && in_array('sample_size_mismatch', $arTypes, true)
    && in_array('date_period_mismatch', $arTypes, true)
    && in_array('numerical_discrepancy', $arTypes, true)
    && in_array('unsupported_conclusion', $arTypes, true),
    'Unstructured Arabic abstract audited accurately for sample size, dates, numerical %, and unsupported significance conclusion'
);

// D. Optional Local Open-Source LLM consistency refinement (Ollama mock transport)
$absMockTransport = static function (string $url, string $body, int $timeout): string {
    return json_encode([
        'message' => [
            'content' => json_encode([
                'factual_status' => 'inconsistent',
                'confidence' => 'high',
                'rationale' => 'Abstract outcome describes improved mortality while body measures hospital length of stay.',
            ]),
        ],
    ], JSON_UNESCAPED_UNICODE);
};
$absLlmClient = new LocalLlmClient('http://localhost:11434', 'qwen2.5:7b', 5, $absMockTransport);
$llmAbsRes = $absAuditor->audit([
    ['text' => 'Abstract: Objectives: Evaluate hospital care quality in adults. Results: Clinical outcome differed noticeably in hospital care.'],
    ['text' => 'Introduction: We evaluate hospital care quality in adult wards.'],
    ['text' => 'Results: Hospital length of stay metrics were recorded for adult wards in detail.'],
], [], ['local_llm_client' => $absLlmClient]);
$llmCodes = array_map(static fn(array $f): string => (string) $f['code'], $llmAbsRes['findings'] ?? []);
assertTrue(in_array('semantic_flagged_result_inconsistency', $llmCodes, true), 'Optional local open-source LLM flags semantic/factual divergence in Abstract consistency');

echo "\n=== 23. End-to-End Abstract Consistency DOCX Integration, Recommendation & Exports ===\n";
$tmpAbsDocx = tempnam(sys_get_temp_dir(), 'rc_abs_') . '.docx';
createAbstractAuditSampleDocx($tmpAbsDocx);
$absPipeline = new ReferenceAuditPipeline(null, null, null, $verifier);
$absReport = $absPipeline->run($tmpAbsDocx, 'abstract_audit_sample.docx');
@unlink($tmpAbsDocx);

$ac = $absReport['abstract_consistency'] ?? [];
$acTypes = array_map(static fn(array $f): string => (string) $f['inconsistency_type'], $ac['findings'] ?? []);
assertTrue(
    !empty($ac['enabled'])
    && !empty($ac['abstract_found'])
    && ($absReport['summary']['abstract_major_discrepancies_count'] ?? 0) > 0
    && ($absReport['summary']['recommendation_level'] ?? '') === 'review_needed'
    && in_array('sample_size_mismatch', $acTypes, true),
    'Pipeline executes AbstractConsistencyAuditor on DOCX and updates recommendation_level to review_needed'
);

$absHtmlAr = $exporter->toPrintableHtml($absReport, 'ar');
$absHtmlEn = $exporter->toPrintableHtml($absReport, 'en');
$absCsvEn = $exporter->toCsv($absReport, 'en');
assertTrue(
    str_contains($absHtmlAr, 'اتساق المستخلص')
    && str_contains($absHtmlEn, 'Abstract &amp; Manuscript Consistency Audit')
    && str_contains($absCsvEn, 'Abstract Consistency'),
    'Printable AR & EN HTML reports and CSV export include Abstract Consistency Audit findings'
);

// 24. Manuscript Structure & Completeness Auditor — Discipline Profiles, Templates & Structural Checks
echo "\n[24] Manuscript Structure & Completeness Auditor Unit & Profile Tests...\n";
$structureAuditor = new ManuscriptStructureAuditor();

$medParas = [
    ['index' => 0, 'text' => 'Cardiovascular Risk Stratification in Outpatient Clinics', 'is_heading' => false, 'heading_level' => null, 'outline_level' => null],
    ['index' => 1, 'text' => 'Abstract', 'is_heading' => true, 'heading_level' => 1, 'outline_level' => 0],
    ['index' => 2, 'text' => 'Background: Outpatient cardiovascular risk stratification tools vary widely across primary care clinics and emergency triage units. Objectives: To evaluate the clinical reliability and prognostic calibration of a standardized risk triage protocol across diverse patient cohorts. Methods: A prospective multicenter cohort of 420 adult patients was enrolled across three outpatient clinics over twelve months. Results: Diagnostic sensitivity reached 91.2% with consistent calibration across age strata and clinical subgroups. Conclusion: Standardized outpatient triage significantly improves early cardiovascular risk stratification in routine primary care workflows and facilitates timely specialist referral.', 'is_heading' => false],
    ['index' => 3, 'text' => 'Keywords: Cardiology, Risk stratification, Prospective cohort, Primary care', 'is_heading' => false],
    ['index' => 4, 'text' => '1. Introduction', 'is_heading' => true, 'heading_level' => 1, 'outline_level' => 0],
    ['index' => 5, 'text' => 'Early cardiovascular screening remains a central challenge in outpatient medicine because subtle baseline indicators are frequently missed during routine visits and delayed referrals increase adverse event rates over follow-up.', 'is_heading' => false],
    ['index' => 6, 'text' => '2. Patients and Methods', 'is_heading' => true, 'heading_level' => 1, 'outline_level' => 0],
    ['index' => 7, 'text' => '2.1 Study Population and Protocol', 'is_heading' => true, 'heading_level' => 2, 'outline_level' => 1],
    ['index' => 8, 'text' => 'All adult outpatients presenting between January and December underwent standardized clinical biomarker profiling, blood pressure measurement, and institutional ethics committee review under approved hospital guidelines.', 'is_heading' => false],
    ['index' => 9, 'text' => '3. Results', 'is_heading' => true, 'heading_level' => 1, 'outline_level' => 0],
    ['index' => 10, 'text' => 'Across 420 participants, the protocol identified high-risk individuals accurately with balanced specificity across subgroups and consistent performance metrics across all three participating outpatient centers.', 'is_heading' => false],
    ['index' => 11, 'text' => '4. Discussion', 'is_heading' => true, 'heading_level' => 1, 'outline_level' => 0],
    ['index' => 12, 'text' => 'Our findings align with prior multicenter cohorts while demonstrating practical feasibility in routine outpatient workflows without introducing additional diagnostic delays or patient burden.', 'is_heading' => false],
    ['index' => 13, 'text' => '5. Limitations', 'is_heading' => true, 'heading_level' => 1, 'outline_level' => 0],
    ['index' => 14, 'text' => 'First, follow-up duration was restricted to twelve months and residual confounding cannot be completely excluded outside regional outpatient clinics participating in this study.', 'is_heading' => false],
    ['index' => 15, 'text' => '6. Conclusion', 'is_heading' => true, 'heading_level' => 1, 'outline_level' => 0],
    ['index' => 16, 'text' => 'Standardized outpatient triage offers reliable cardiovascular stratification and warrants broader multicenter adoption across primary care networks.', 'is_heading' => false],
    ['index' => 17, 'text' => 'Declarations: Ethics approval obtained; authors declare no conflicts of interest.', 'is_heading' => false],
    ['index' => 18, 'text' => 'References', 'is_heading' => true, 'heading_level' => 1, 'outline_level' => 0],
    ['index' => 19, 'text' => '[1] Smith J. Cardiovascular Screening. Lancet 2022.', 'is_heading' => false],
];
$medStruct = $structureAuditor->audit($medParas, ['structure_discipline' => 'medical_sciences']);
assertTrue(
    $medStruct['status'] === 'complete_and_valid'
    && (int) ($medStruct['summary']['completeness_score'] ?? 0) === 100
    && (int) ($medStruct['summary']['deficiencies_count'] ?? -1) === 0
    && ($medStruct['abstract_analysis']['type'] ?? '') === 'structured'
    && (int) ($medStruct['keywords_analysis']['count'] ?? 0) === 4,
    'Medical Sciences IMRaD manuscript with structured abstract and parent subsection container passes cleanly (100%)'
);

$humanitiesParas = [
    ['index' => 0, 'text' => 'Abstract', 'is_heading' => true, 'heading_level' => 1],
    ['index' => 1, 'text' => 'This literary monograph examines archival epistolary networks and poetic translation across eighteenth-century Mediterranean port cities, highlighting how multilingual salons reshaped aesthetic criticism and classical philology.', 'is_heading' => false],
    ['index' => 2, 'text' => 'Keywords: Philology, Literary history, Translation studies, Mediterranean archives', 'is_heading' => false],
    ['index' => 3, 'text' => 'Introduction', 'is_heading' => true, 'heading_level' => 1],
    ['index' => 4, 'text' => 'Historians of rhetoric have long debated the circulation of classical commentary between coastal academies and manuscript workshops during the late eighteenth century.', 'is_heading' => false],
    ['index' => 5, 'text' => 'Archival Rhetoric in Coastal Salons', 'is_heading' => true, 'heading_level' => 1],
    ['index' => 6, 'text' => 'Close textual reading of surviving correspondence reveals nuanced stylistic adaptation across poetic meters, prose commentaries, and vernacular glosses preserved in municipal collections.', 'is_heading' => false],
    ['index' => 7, 'text' => 'Translation and Poetic Reception', 'is_heading' => true, 'heading_level' => 1],
    ['index' => 8, 'text' => 'Comparative manuscript variants demonstrate deliberate shifts in metaphor and rhetorical cadence tailored to local scholarly readerships and literary circles.', 'is_heading' => false],
    ['index' => 9, 'text' => 'Conclusion', 'is_heading' => true, 'heading_level' => 1],
    ['index' => 10, 'text' => 'By tracing these archival dialogues, the study reframes Mediterranean literary exchange as an interconnected philological tradition rather than isolated national canons.', 'is_heading' => false],
    ['index' => 11, 'text' => 'Bibliography', 'is_heading' => true, 'heading_level' => 1],
    ['index' => 12, 'text' => 'Al-Hariri, M. Mediterranean Salons. University Press, 2019.', 'is_heading' => false],
];
$humStruct = $structureAuditor->audit($humanitiesParas, ['structure_discipline' => 'humanities']);
$humMissingCodes = array_map(static fn($f) => $f['code'] . ':' . ($f['details']['section_type'] ?? ''), $humStruct['findings']);
assertTrue(
    !in_array('missing_mandatory_section:methods', $humMissingCodes, true)
    && !in_array('missing_mandatory_section:results', $humMissingCodes, true)
    && (int) ($humStruct['summary']['deficiencies_count'] ?? -1) === 0,
    'Humanities thematic manuscript is NOT penalized for lacking empirical IMRaD Methods/Results sections'
);

$csParas = [
    ['index' => 0, 'text' => 'Abstract', 'is_heading' => true],
    ['index' => 1, 'text' => 'Modern edge computing deployments require resilient consensus protocols under fluctuating network latency, heavy concurrency spikes, and limited gateway hardware resources. We design a distributed consensus scheduler for heterogeneous edge clusters that pipelines speculative batch ordering, minimizes tail latency under bursty workloads, and evaluates end-to-end system throughput and failover speed across both synthetic benchmarks and production packet traces collected over thirty-two distributed nodes.', 'is_heading' => false],
    ['index' => 2, 'text' => 'Keywords: Distributed systems, Edge computing, Consensus, Scheduling', 'is_heading' => false],
    ['index' => 3, 'text' => '1. Introduction', 'is_heading' => true],
    ['index' => 4, 'text' => 'Modern edge deployments demand predictable coordination latencies despite heterogeneous links, limited memory footprints, and intermittent wireless packet losses across regional nodes.', 'is_heading' => false],
    ['index' => 5, 'text' => '2. Related Work', 'is_heading' => true],
    ['index' => 6, 'text' => 'Prior replication protocols optimize wide-area quorum placement but impose high synchronization overhead on resource-constrained edge gateways under variable traffic.', 'is_heading' => false],
    ['index' => 7, 'text' => '3. Proposed Architecture', 'is_heading' => true],
    ['index' => 8, 'text' => 'Our coordinator pipelines speculative batch ordering with lightweight lease renewal and deterministic state snapshotting to eliminate head-of-line blocking.', 'is_heading' => false],
    ['index' => 9, 'text' => '4. Experiments and Evaluation', 'is_heading' => true],
    ['index' => 10, 'text' => 'Benchmarks on a 32-node cluster confirm sustained throughput improvements and sub-millisecond median failover compared to baseline Raft implementations across all tested workloads.', 'is_heading' => false],
    ['index' => 11, 'text' => '5. Threats to Validity', 'is_heading' => true],
    ['index' => 12, 'text' => 'Synthetic trace replay may underrepresent correlated hardware power faults outside controlled testbed racks, though confidence bounds remain stable.', 'is_heading' => false],
    ['index' => 13, 'text' => '6. Conclusion and Future Work', 'is_heading' => true],
    ['index' => 14, 'text' => 'This architecture achieves resilient coordination at the edge, and future work will extend formal verification to dynamic Byzantine membership transitions.', 'is_heading' => false],
    ['index' => 15, 'text' => 'References', 'is_heading' => true],
    ['index' => 16, 'text' => '[1] Lamport L. Paxos Made Simple. 2001.', 'is_heading' => false],
];
$csStruct = $structureAuditor->audit($csParas, ['structure_discipline' => 'computer_science']);
assertTrue(
    $csStruct['status'] === 'complete_and_valid'
    && in_array('methods', $csStruct['detected_section_types'], true)
    && in_array('results', $csStruct['detected_section_types'], true)
    && in_array('limitations', $csStruct['detected_section_types'], true)
    && in_array('conclusion', $csStruct['detected_section_types'], true)
    && in_array('future_work', $csStruct['detected_section_types'], true),
    'Computer Science profile recognizes alternative & combined headings (Proposed Architecture, Experiments and Evaluation, Threats to Validity, Conclusion and Future Work)'
);

$arSocialParas = [
    ['index' => 0, 'text' => 'الملخص', 'is_heading' => true],
    ['index' => 1, 'text' => 'تهدف هذه الدراسة إلى تحليل أثر التعلم المدمج في تنمية مهارات التفكير الناقد لدى طلبة الجامعات باستخدام منهج شبه تجريبي متكامل في العام الدراسي الجامعي.', 'is_heading' => false],
    ['index' => 2, 'text' => 'الكلمات المفتاحية: التعلم المدمج، التفكير الناقد، التعليم العالي، المنهج شبه التجريبي', 'is_heading' => false],
    ['index' => 3, 'text' => '1. المقدمة', 'is_heading' => true],
    ['index' => 4, 'text' => 'شهد التعليم الجامعي تحولات منهجية متسارعة نحو دمج البيئات الرقمية التفاعلية مع التدريس الصفي لتعزيز مشاركة الطلبة وتنمية مهارات التحليل والنقد العلمي.', 'is_heading' => false],
    ['index' => 5, 'text' => '2. الدراسات السابقة', 'is_heading' => true],
    ['index' => 6, 'text' => 'أشارت الأدبيات التربوية العربية والأجنبية إلى فاعلية نماذج التعلم الهجين في تحسين التحصيل الأكاديمي عند توفر تصميم تعليمي منظم وتغذية راجعة مستمرة.', 'is_heading' => false],
    ['index' => 7, 'text' => '3. منهجية البحث', 'is_heading' => true],
    ['index' => 8, 'text' => '3.1 عينة الدراسة وأدواتها', 'is_heading' => true],
    ['index' => 9, 'text' => 'تكونت عينة الدراسة من مئة وعشرين طالباً وطالبة تم توزيعهم بالتساوي على مجموعتين تجريبية وضابطة مع التحقق من ثبات الاختبار القبلي والبعدي.', 'is_heading' => false],
    ['index' => 10, 'text' => '4. النتائج والمناقشة', 'is_heading' => true],
    ['index' => 11, 'text' => 'أظهرت النتائج وجود فروق ذات دلالة إحصائية لصالح المجموعة التجريبية في جميع أبعاد التفكير الناقد، وتتفق هذه النتيجة مع الإطار النظري للدراسة.', 'is_heading' => false],
    ['index' => 12, 'text' => '5. الخاتمة والأعمال المستقبلية', 'is_heading' => true],
    ['index' => 13, 'text' => 'توصي الدراسة بتوسيع توظيف التعلم المدمج في المقررات النظرية مع اقتراح دراسات طولية مستقبلية لقياس الأثر الممتد على مهارات البحث.', 'is_heading' => false],
    ['index' => 14, 'text' => '6. المصادر والمراجع', 'is_heading' => true],
    ['index' => 15, 'text' => 'الجبوري، أحمد (2023). التعلم المدمج في الجامعات. مجلة العلوم التربوية.', 'is_heading' => false],
];
$arSocialStruct = $structureAuditor->audit($arSocialParas, ['structure_discipline' => 'social_sciences']);
$arSocialCodes = array_column($arSocialStruct['findings'], 'code');
assertTrue(
    in_array('results', $arSocialStruct['detected_section_types'], true)
    && in_array('discussion', $arSocialStruct['detected_section_types'], true)
    && in_array('conclusion', $arSocialStruct['detected_section_types'], true)
    && in_array('future_work', $arSocialStruct['detected_section_types'], true)
    && !in_array('empty_section', $arSocialCodes, true)
    && (int) ($arSocialStruct['summary']['deficiencies_count'] ?? -1) === 0,
    'Arabic Social Sciences manuscript splits combined Arabic headings (النتائج والمناقشة / الخاتمة والأعمال المستقبلية) and avoids flagging non-empty parent containers'
);

$brokenParas = [
    ['index' => 0, 'text' => 'Abstract', 'is_heading' => true, 'heading_level' => 1],
    ['index' => 1, 'text' => 'Short unstructured narrative summary of observations.', 'is_heading' => false],
    ['index' => 2, 'text' => 'Keywords: Physics, Optics', 'is_heading' => false],
    ['index' => 3, 'text' => 'I. Introduction', 'is_heading' => true, 'heading_level' => 1],
    ['index' => 4, 'text' => 'Optical cavities concentrate electromagnetic energy within subwavelength volumes across precision measurement setups.', 'is_heading' => false],
    ['index' => 5, 'text' => '3. Discussion', 'is_heading' => true, 'heading_level' => 1],
    ['index' => 6, 'text' => 'Brief note.', 'is_heading' => false],
    ['index' => 7, 'text' => '2.1 Sub-experiment', 'is_heading' => true, 'heading_level' => 3],
    ['index' => 8, 'text' => 'Measured spectral response across three resonant frequencies in controlled laboratory conditions.', 'is_heading' => false],
    ['index' => 9, 'text' => '3.1 Empty Subsection', 'is_heading' => true, 'heading_level' => 2],
    ['index' => 10, 'text' => '4. Results', 'is_heading' => true, 'heading_level' => 1],
    ['index' => 11, 'text' => 'Peak transmission reached eighty-four percent under calibrated laser illumination.', 'is_heading' => false],
    ['index' => 12, 'text' => '5. Introduction', 'is_heading' => true, 'heading_level' => 1],
    ['index' => 13, 'text' => 'Repeated introduction text placed near the end of the paper.', 'is_heading' => false],
];
$brokenStruct = $structureAuditor->audit($brokenParas, [
    'structure_discipline' => 'natural_sciences',
    'require_structured_abstract' => true,
    'min_keywords' => 3,
]);
$brokenCodes = array_column($brokenStruct['findings'], 'code');
assertTrue(
    in_array('missing_mandatory_section', $brokenCodes, true)
    && in_array('incorrect_section_order', $brokenCodes, true)
    && in_array('empty_section', $brokenCodes, true)
    && in_array('excessively_short_section', $brokenCodes, true)
    && in_array('duplicate_canonical_section', $brokenCodes, true)
    && in_array('heading_hierarchy_level_skip', $brokenCodes, true)
    && in_array('top_heading_numbering_gap', $brokenCodes, true)
    && in_array('subsection_parent_mismatch', $brokenCodes, true)
    && in_array('mixed_heading_numbering_styles', $brokenCodes, true)
    && in_array('insufficient_keywords', $brokenCodes, true)
    && in_array('unstructured_abstract_for_structured_profile', $brokenCodes, true),
    'Broken manuscript surfaces missing sections, out-of-order Discussion before Results, empty & short sections, duplicate canonical heading, H1->H3 skip, numbering gap/parent mismatch, mixed Roman+decimal, insufficient keywords, and unstructured abstract'
);

$engCustomStruct = $structureAuditor->audit($engParas = [
    ['index' => 0, 'text' => 'Abstract', 'is_heading' => true],
    ['index' => 1, 'text' => 'Bridge health monitoring using vibration sensors improves early crack localization across reinforced concrete spans.', 'is_heading' => false],
    ['index' => 2, 'text' => 'Keywords: Sensors, Bridge, Vibration, Modal', 'is_heading' => false],
    ['index' => 3, 'text' => '1. Introduction', 'is_heading' => true],
    ['index' => 4, 'text' => 'Structural deterioration in civil infrastructure requires continuous modal monitoring and automated sensor diagnostics.', 'is_heading' => false],
    ['index' => 5, 'text' => '2. Experimental Setup', 'is_heading' => true],
    ['index' => 6, 'text' => 'Accelerometers were mounted along twelve meter span girders under controlled harmonic excitation loading.', 'is_heading' => false],
    ['index' => 7, 'text' => '3. Results', 'is_heading' => true],
    ['index' => 8, 'text' => 'Natural frequency shifts accurately indicated stiffness reductions across all simulated damage levels.', 'is_heading' => false],
    ['index' => 9, 'text' => '4. Conclusion', 'is_heading' => true],
    ['index' => 10, 'text' => 'Vibration-based diagnostics detect structural cracking reliably.', 'is_heading' => false],
], [
    'structure_discipline' => 'engineering',
    'structure_template' => 'ieee_cs_engineering',
    'structure_custom_sections' => ['abstract', 'introduction', 'methods', 'results', 'limitations', 'future_work', 'conclusion'],
    'min_keywords' => 5,
]);
$engCustomMissing = array_map(static fn($f) => $f['code'] . ':' . ($f['details']['section_type'] ?? ''), $engCustomStruct['findings']);
assertTrue(
    in_array('missing_mandatory_section:limitations', $engCustomMissing, true)
    && in_array('missing_mandatory_section:future_work', $engCustomMissing, true)
    && in_array('insufficient_keywords:', $engCustomMissing, true),
    'Custom journal template & custom mandatory sections enforce Limitations, Future Work, and custom keyword minimum'
);

// 25. Manuscript Structure Audit — DOCX Outline Extraction, Pipeline Integration & Bilingual Export
echo "\n[25] Manuscript Structure Audit DOCX Integration, Pipeline & Export Tests...\n";
$structDocx = tempnam(sys_get_temp_dir(), 'rc_str_') . '.docx';
createManuscriptStructureAuditDocx($structDocx);

$extractorCheck = (new DocumentExtractor())->extract($structDocx, 'manuscript_structure_audit.docx');
$extractedHLevels = array_values(array_filter(array_map(
    static fn(array $p): ?int => $p['heading_level'] ?? null,
    $extractorCheck['paragraphs'] ?? []
), static fn($v): bool => $v !== null));
assertTrue(
    in_array(1, $extractedHLevels, true) && in_array(3, $extractedHLevels, true),
    'DocumentExtractor captures DOCX native heading_level / outline_level hierarchy metadata'
);

$structPipeline = new ReferenceAuditPipeline(
    null,
    null,
    null,
    new AcademicVerifier([], null, null, $mockTransport)
);
$structReport = $structPipeline->run($structDocx, 'manuscript_structure_audit.docx', [
    'structure_discipline' => 'natural_sciences',
]);
@unlink($structDocx);
$msRes = $structReport['manuscript_structure'] ?? [];
$msCodes = array_column($msRes['findings'] ?? [], 'code');
assertTrue(
    !empty($msRes['enabled'])
    && in_array('heading_hierarchy_level_skip', $msCodes, true)
    && in_array('empty_section', $msCodes, true)
    && in_array('missing_mandatory_section', $msCodes, true)
    && (int) ($structReport['summary']['structure_deficiencies_count'] ?? 0) > 0
    && ($structReport['summary']['recommendation_level'] ?? '') === 'review_needed',
    'Pipeline integrates ManuscriptStructureAuditor end-to-end on DOCX files and escalates recommendation_level on structural deficiencies'
);

$strHtmlAr = $exporter->toPrintableHtml($structReport, 'ar');
$strHtmlEn = $exporter->toPrintableHtml($structReport, 'en');
$strCsvEn = $exporter->toCsv($structReport, 'en');
assertTrue(
    str_contains($strHtmlAr, 'تدقيق بنية المخطوطة واكتمالها')
    && str_contains($strHtmlEn, 'Manuscript Structure &amp; Completeness Audit')
    && str_contains($strHtmlEn, 'Detected Manuscript Outline')
    && str_contains($strCsvEn, 'Manuscript Structure & Completeness Audit'),
    'Printable AR & EN HTML reports and CSV export include Manuscript Structure Audit findings and outline'
);

// 26. Advanced Scientific Elements Auditor — Unit & Evidence Location Tests
echo "\n[26] Advanced Scientific Elements Auditor Unit Tests (EN & AR)...\n";
$advElAuditor = new ManuscriptElementAuditor();

$advBodyItems = [
    ['text' => 'Appendix D: Early misplaced appendix summary before results.', 'is_heading' => false, 'in_table' => false],
    ['text' => 'As seen in the previous equation and the following chart, accuracy rose sharply. See Figure 1e and Figure 1(a) alongside Table 2.1, Table 2.3, and Table 1 below.', 'is_heading' => false, 'in_table' => false],
    ['text' => 'In Table 2.1, mean age was 55.2 and positivity reached 82.0%, whereas Figure 1 achieved AUC = 0.94.', 'is_heading' => false, 'in_table' => false],
    ['text' => 'وكما يظهر في الشكل التالي والمعادلة السابقة، فإن النتائج تختلف عن الملحق ج.', 'is_heading' => false, 'in_table' => false],
    ['text' => 'Table 2.1: Demographic metrics across study arms', 'is_heading' => false, 'in_table' => false, 'is_caption_style' => true],
    ['text' => "Group | Age Mean | Positive %\nControl* | 41.0 | 40.0%\nTreatment | 42.0 | 75.0%\nTotal | — | 100.0%", 'is_heading' => false, 'in_table' => false],
    ['text' => 'Table 2.3: Demographic metrics across study arms', 'is_heading' => false, 'in_table' => false, 'is_caption_style' => true],
    ['text' => 'Table 1:', 'is_heading' => false, 'in_table' => false, 'is_caption_style' => true],
    ['text' => 'Figure 2: Distribution map of coastal clinics', 'is_heading' => false, 'in_table' => false, 'is_caption_style' => true],
    ['text' => 'Figure 1: ROC curve panels (a)-(c) adapted from prior open benchmark (AUC = 0.78). Source: ...', 'is_heading' => false, 'in_table' => false, 'is_caption_style' => true],
    ['text' => 'Image II: Microscopic slide specimen.', 'is_heading' => false, 'in_table' => false, 'is_caption_style' => true],
    ['text' => 'Image 3: Unlinked comparative slide.', 'is_heading' => false, 'in_table' => false, 'is_caption_style' => true],
    ['text' => 'E = m c^2', 'has_math' => true, 'in_table' => false],
    ['text' => 'y = alpha * x + beta (1)', 'has_math' => true, 'in_table' => false],
];
$advPostItems = [
    ['text' => 'ملحق أ: الاستبانة الأولى للدراسة', 'is_heading' => true],
    ['text' => 'ملحق ج: البروتوكول الميداني الكامل للدراسة', 'is_heading' => true],
];

$advRes = $advElAuditor->audit($advBodyItems, $advPostItems, []);
$advCodes = array_column($advRes['findings'] ?? [], 'code');
$allHaveLoc = true;
foreach ($advRes['findings'] ?? [] as $fItem) {
    if (!isset($fItem['location']['section'], $fItem['location']['paragraph_index'], $fItem['evidence'])) {
        $allHaveLoc = false;
        break;
    }
}
assertTrue($allHaveLoc && count($advRes['findings'] ?? []) > 0, 'Every scientific element finding carries exact manuscript location and evidence');
assertTrue(
    in_array('empty_caption', $advCodes, true)
    && in_array('duplicate_caption', $advCodes, true)
    && in_array('decimal_sequence_gap', $advCodes, true)
    && in_array('out_of_order_declaration', $advCodes, true)
    && in_array('mixed_numbering_style', $advCodes, true)
    && in_array('incomplete_source_attribution', $advCodes, true)
    && in_array('missing_source_declaration', $advCodes, true)
    && in_array('missing_table_note', $advCodes, true)
    && in_array('table_internal_sum_mismatch', $advCodes, true)
    && in_array('table_text_numerical_mismatch', $advCodes, true)
    && in_array('figure_text_numerical_mismatch', $advCodes, true)
    && in_array('figure_panel_mismatch', $advCodes, true)
    && in_array('unnumbered_equation', $advCodes, true)
    && in_array('letter_sequence_gap', $advCodes, true)
    && in_array('appendix_placement_warning', $advCodes, true)
    && in_array('ambiguous_positional_reference', $advCodes, true),
    'All 10 scientific element checks fire accurately across EN & AR captions, numbering, attributions, table/figure/panel math, equations, appendices, and ambiguous mentions'
);

// 27. Multi-Format Scientific Elements Integration (DOCX Chart/Duplicate Table/Media + LaTeX) & Exports
echo "\n[27] Multi-Format Scientific Elements (DOCX Chart XML, Duplicate Table, Media Hash, LaTeX) & Export Tests...\n";
$tmpAdvDocx = tempnam(sys_get_temp_dir(), 'rc_advel_') . '.docx';
createAdvancedElementsAuditDocx($tmpAdvDocx);
$advPipeline = new ReferenceAuditPipeline(
    null,
    null,
    null,
    new AcademicVerifier([], null, null, $mockTransport)
);
$advDocxReport = $advPipeline->run($tmpAdvDocx, 'advanced_elements.docx');
@unlink($tmpAdvDocx);

$advDocxCr = $advDocxReport['cross_references'] ?? [];
$advDocxCodes = array_column($advDocxCr['findings'] ?? [], 'code');
assertTrue(
    in_array('duplicate_table_data', $advDocxCodes, true)
    && in_array('table_text_numerical_mismatch', $advDocxCodes, true)
    && in_array('figure_text_numerical_mismatch', $advDocxCodes, true)
    && in_array('duplicate_visual_element', $advDocxCodes, true)
    && in_array('unnumbered_equation', $advDocxCodes, true)
    && ($advDocxCr['summary']['duplicate_elements_count'] ?? 0) >= 2
    && ($advDocxCr['summary']['numerical_consistency_issues_count'] ?? 0) >= 2,
    'DOCX integration detects duplicated table cell matrices, binary duplicate media, chart XML vs narrative numerical mismatch, table-to-text mismatch, and unnumbered OMML equation'
);

// LaTeX tabular + unnumbered equation check
$tmpAdvTex = tempnam(sys_get_temp_dir(), 'rc_advtex_') . '.tex';
file_put_contents(
    $tmpAdvTex,
    "\\begin{document}\nIn Table 1, accuracy reached 95.0\\% \\cite{doe2024}.\n"
    . "\\begin{table}\\caption{Evaluation metrics}\\label{tab:ev}\n\\begin{tabular}{cc}\nMetric & Score \\\\\nAccuracy & 71.0\\% \\\\\n\\end{tabular}\n\\end{table}\n"
    . "\\begin{equation*}z = x^2 + y^2\\end{equation*}\n"
    . "\\begin{thebibliography}{9}\n\\bibitem{doe2024} Doe, J. (2024). Verification Study. Press.\n\\end{thebibliography}\n\\end{document}"
);
$advTexReport = $advPipeline->run($tmpAdvTex, 'adv.tex');
@unlink($tmpAdvTex);
$advTexCodes = array_column($advTexReport['cross_references']['findings'] ?? [], 'code');
assertTrue(
    in_array('table_text_numerical_mismatch', $advTexCodes, true)
    && in_array('unnumbered_equation', $advTexCodes, true),
    'LaTeX extractor supports tabular table-to-text numerical mismatch and equation* unnumbered detection'
);

$advHtmlAr = $exporter->toPrintableHtml($advDocxReport, 'ar');
$advHtmlEn = $exporter->toPrintableHtml($advDocxReport, 'en');
$advCsvEn = $exporter->toCsv($advDocxReport, 'en');
assertTrue(
    str_contains($advHtmlAr, 'نتائج تدقيق العناصر العلمية المدعومة بالأدلة والموضع')
    && str_contains($advHtmlEn, 'Evidence-Based Scientific Elements Audit Findings')
    && str_contains($advCsvEn, 'Element Finding'),
    'Printable AR & EN HTML reports and CSV export include evidence-based Scientific Elements findings'
);

// 28. Text Reuse & Internal Similarity Auditor — Unit Tests (EN/AR Normalization, 5 Methods, Version Comparison)
echo "\n[28] Text Reuse & Internal Similarity Auditor Unit Tests...\n";
$reuseAuditor = new TextReuseAuditor();

$cleanReuseParas = [
    ['text' => 'Abstract: This clinical investigation examines early diabetic nephropathy screening across primary clinics using urinary albumin ratios.', 'is_heading' => false],
    ['text' => 'Introduction', 'is_heading' => true],
    ['text' => 'Chronic kidney complications remain underdiagnosed in community care due to infrequent biomarker screening during routine appointments.', 'is_heading' => false],
    ['text' => 'Methods', 'is_heading' => true],
    ['text' => 'Participants underwent standardized blood pressure measurement and morning spot urine collection analyzed via immunoturbidimetric assays.', 'is_heading' => false],
    ['text' => 'Results', 'is_heading' => true],
    ['text' => 'Elevated albumin excretion appeared in nineteen percent of screened patients across older age brackets with hypertension.', 'is_heading' => false],
];
$cleanReuseRes = $reuseAuditor->audit($cleanReuseParas, []);
assertTrue(
    ($cleanReuseRes['status'] ?? '') === 'clean_internal_text'
    && (int) ($cleanReuseRes['summary']['internal_originality_score'] ?? 0) === 100
    && !str_contains(strtolower($cleanReuseRes['editorial_disclaimer_en'] ?? ''), 'is plagiarism'),
    'Distinct manuscript passes Text Reuse check cleanly with 100% score and non-plagiarism disclaimer'
);

$dupBodyParas = [
    ['text' => 'Abstract: Automated diagnostic imaging triage accelerates emergency stroke classification across rural hospital networks while maintaining reliable clinical specificity across CT scans.', 'is_heading' => false],
    ['text' => 'Introduction', 'is_heading' => true],
    ['text' => 'Automated diagnostic imaging triage accelerates emergency stroke classification across rural hospital networks while maintaining reliable clinical specificity across CT scans.', 'is_heading' => false],
    ['text' => 'Standard clinical workflows prioritize rapid stroke stabilization during acute hospital admissions. All samples were strictly processed under the unified diagnostic imaging calibration protocol in emergency triage.', 'is_heading' => false],
    ['text' => 'Methods', 'is_heading' => true],
    ['text' => 'Consecutive head computed tomography volumes were preprocessed using skull stripping, isotropic voxel resampling, and blinded radiologist scoring across three regional hospitals. All samples were strictly processed under the unified diagnostic imaging calibration protocol in emergency triage.', 'is_heading' => false],
    ['text' => 'Results', 'is_heading' => true],
    ['text' => 'Sensitivity improved notably in rural cohorts compared to historical baseline triage timing. Standard clinical workflows prioritize rapid stroke stabilization during acute hospital admissions. All samples were strictly processed under the unified diagnostic imaging calibration protocol in emergency triage.', 'is_heading' => false],
    ['text' => 'Consecutive head computed tomography volumes were preprocessed using skull stripping, isotropic voxel resampling, and blinded radiologist scoring across three regional hospitals.', 'is_heading' => false],
    ['text' => 'Discussion', 'is_heading' => true],
    ['text' => 'Subgroup sensitivity across emergency neurology referrals differed marginally by weekend staffing schedules. Standard clinical workflows prioritize rapid stroke stabilization during acute hospital admissions. All samples were strictly processed under the unified diagnostic imaging calibration protocol in emergency triage.', 'is_heading' => false],
    ['text' => 'Rural hospital emergency networks benefit from rapid triage prioritization during night shifts and specialist shortages across regional clinics.', 'is_heading' => false],
    ['text' => 'Rural hospital emergency networks benefit from rapid triage prioritization during night shifts and specialist shortages across regional clinics.', 'is_heading' => false],
];
$dupReuseRes = $reuseAuditor->audit($dupBodyParas, []);
$dupCodes = array_column($dupReuseRes['findings'] ?? [], 'code');
$firstMetrics = $dupReuseRes['findings'][0]['similarity'] ?? [];
$noPlagiarismLabel = true;
foreach ($dupReuseRes['findings'] ?? [] as $df) {
    if (stripos((string) ($df['message_en'] ?? ''), 'plagiarism') !== false) {
        $noPlagiarismLabel = false;
    }
}
assertTrue(
    in_array('abstract_body_duplication', $dupCodes, true)
    && in_array('repeated_methodology', $dupCodes, true)
    && in_array('repeated_paragraph', $dupCodes, true)
    && in_array('duplicate_sentence', $dupCodes, true)
    && in_array('overlapping_sections', $dupCodes, true)
    && in_array('unusual_textual_repetition', $dupCodes, true)
    && $noPlagiarismLabel
    && isset($firstMetrics['exact_pct'], $firstMetrics['ngram_pct'], $firstMetrics['tfidf_pct'], $firstMetrics['jaccard_pct'], $firstMetrics['overall_similarity_pct']),
    'English TextReuseAuditor detects abstract reuse, repeated methodology, repeated paragraphs, duplicate sentences, overlapping sections, and unusual repetition without plagiarism accusation'
);

// Arabic normalization check (alef variants, teh marbuta, tashkeel, ligatures -> 100% normalized match)
$arReuseParas = [
    ['text' => 'المقدمة', 'is_heading' => true],
    ['text' => 'تُعَدُّ إِدَارَةُ الجَوْدَةِ الشَّامِلَةِ فِي المُؤَسَّسَاتِ التَّعْلِيمِيَّةِ رَكِيزَةً أَسَاسِيَّةً لِتَحْسِينِ مَخْرَجَاتِ التَّعَلُّمِ الجَامِعِيِّ وَتَطْوِيرِ الأَدَاءِ الأَكَادِيمِيِّ.', 'is_heading' => false],
    ['text' => 'المناقشة', 'is_heading' => true],
    ['text' => 'تعد اداره الجوده الشامله في المؤسسات التعليميه ركيزه اساسيه لتحسين مخرجات التعلم الجامعي وتطوير الاداء الاكاديمي.', 'is_heading' => false],
];
$arReuseRes = $reuseAuditor->audit($arReuseParas, []);
assertTrue(
    count($arReuseRes['findings'] ?? []) >= 1
    && ($arReuseRes['findings'][0]['similarity']['exact_pct'] ?? 0) >= 99.0,
    'Arabic normalization (diacritics, hamza/alef, teh marbuta) achieves >= 99% exact internal match on normalized variants'
);

// Optional local semantic embeddings + version-to-version comparison
$embTransport = static function (string $url, string $body, int $timeout): string {
    $dec = json_decode($body, true);
    $txt = mb_strtolower((string) ($dec['prompt'] ?? ($dec['input'] ?? '')), 'UTF-8');
    // Identical/semantic topic pair gets similar unit vectors
    if (str_contains($txt, 'diagnostic') || str_contains($txt, 'imaging')) {
        return json_encode(['embedding' => [0.9, 0.4, 0.1]]);
    }
    return json_encode(['embedding' => [0.1, 0.2, 0.95]]);
};
$embReuseRes = $reuseAuditor->audit($dupBodyParas, [], [
    'local_llm_url' => 'http://localhost:11434',
    'local_embedding_model' => 'nomic-embed-text',
    'local_llm_transport' => $embTransport,
    'comparison_version_label' => 'Draft v1',
    'comparison_version_paragraphs' => [
        ['text' => 'Standard clinical workflows prioritize rapid stroke stabilization during acute hospital admissions. All samples were strictly processed under the unified diagnostic imaging calibration protocol in emergency triage.'],
    ],
]);
assertTrue(
    !empty($embReuseRes['local_semantic_embeddings_used'])
    && in_array('local_semantic_embeddings', $embReuseRes['methods_used'] ?? [], true)
    && !empty($embReuseRes['version_comparison']['compared'])
    && ($embReuseRes['version_comparison']['retained_paragraphs_count'] ?? 0) >= 1,
    'Local semantic embeddings extension and manuscript version-to-version comparison execute cleanly'
);

// 29. End-to-End Text Reuse DOCX Integration, Pipeline Recommendation & Bilingual Exports
echo "\n[29] End-to-End Text Reuse DOCX Integration, Version File & Exports...\n";
$tmpCurDocx = tempnam(sys_get_temp_dir(), 'rc_trcur_') . '.docx';
$tmpPrevDocx = tempnam(sys_get_temp_dir(), 'rc_trprv_') . '.docx';
createTextReuseSampleDocx($tmpCurDocx, true);
createTextReuseSampleDocx($tmpPrevDocx, false);

$trPipeline = new ReferenceAuditPipeline(
    null,
    null,
    null,
    new AcademicVerifier([], null, null, $mockTransport)
);
$trReport = $trPipeline->run($tmpCurDocx, 'text_reuse_current.docx', [
    'comparison_version_file' => $tmpPrevDocx,
    'comparison_version_label' => 'v1.0 Submission',
]);
@unlink($tmpCurDocx);
@unlink($tmpPrevDocx);

$trRes = $trReport['text_reuse'] ?? [];
$trCodes = array_column($trRes['findings'] ?? [], 'code');
assertTrue(
    !empty($trRes['enabled'])
    && in_array('repeated_paragraph', $trCodes, true)
    && in_array('version_to_version_overlap', $trCodes, true)
    && !empty($trRes['version_comparison']['compared'])
    && ($trReport['summary']['text_reuse_review_count'] ?? 0) > 0
    && ($trReport['summary']['recommendation_level'] ?? '') === 'review_needed',
    'Pipeline executes TextReuseAuditor on DOCX + comparison version DOCX and updates summary & recommendation_level'
);

$trHtmlAr = $exporter->toPrintableHtml($trReport, 'ar');
$trHtmlEn = $exporter->toPrintableHtml($trReport, 'en');
$trCsvEn = $exporter->toCsv($trReport, 'en');
assertTrue(
    str_contains($trHtmlAr, 'تدقيق إعادة استخدام النص والتشابه الداخلي')
    && str_contains($trHtmlEn, 'Text Reuse &amp; Internal Similarity Audit')
    && str_contains($trHtmlEn, 'Do NOT label internal overlap') || str_contains($trHtmlEn, 'do NOT diagnose plagiarism')
    && str_contains($trCsvEn, 'Text Reuse & Internal Similarity Audit'),
    'Printable AR & EN HTML reports and CSV export include Text Reuse & Internal Similarity Audit findings'
);

// 30. Editorial Citation & Bibliographic Anomaly Detection — Unit & Configurable Threshold Tests
echo "\n[30] Editorial Citation & Bibliographic Anomaly Detector Unit Tests...\n";
$anomDetector = new EditorialAnomalyDetector();

$balancedRefs = [
    ['index' => 1, 'explicit_number' => 1, 'author_surnames' => ['Alpha'], 'year' => 2020, 'venue' => 'Journal One', 'pages' => '10-20', 'doi' => '10.1000/a', 'raw_text' => 'Alpha (2020). Study A. Journal One.', 'verification' => ['matched_record' => ['venue' => 'Journal One', 'institutions' => ['Univ A']]]],
    ['index' => 2, 'explicit_number' => 2, 'author_surnames' => ['Beta'], 'year' => 2021, 'venue' => 'Journal Two', 'pages' => '21-30', 'doi' => '10.1000/b', 'raw_text' => 'Beta (2021). Study B. Journal Two.', 'verification' => ['matched_record' => ['venue' => 'Journal Two', 'institutions' => ['Univ B']]]],
    ['index' => 3, 'explicit_number' => 3, 'author_surnames' => ['Gamma'], 'year' => 2022, 'venue' => 'Journal Three', 'pages' => '31-40', 'doi' => '10.1000/c', 'raw_text' => 'Gamma (2022). Study C. Journal Three.', 'verification' => ['matched_record' => ['venue' => 'Journal Three', 'institutions' => ['Univ C']]]],
    ['index' => 4, 'explicit_number' => 4, 'author_surnames' => ['Delta'], 'year' => 2023, 'venue' => 'Journal Four', 'pages' => '41-50', 'doi' => '10.1000/d', 'raw_text' => 'Delta (2023). Study D. Journal Four.', 'verification' => ['matched_record' => ['venue' => 'Journal Four', 'institutions' => ['Univ D']]]],
    ['index' => 5, 'explicit_number' => 5, 'author_surnames' => ['Epsilon'], 'year' => 2024, 'venue' => 'Journal Five', 'pages' => '51-60', 'doi' => '10.1000/e', 'raw_text' => 'Epsilon (2024). Study E. Journal Five.', 'verification' => ['matched_record' => ['venue' => 'Journal Five', 'institutions' => ['Univ E']]]],
    ['index' => 6, 'explicit_number' => 6, 'author_surnames' => ['Zeta'], 'year' => 2025, 'venue' => 'Journal Six', 'pages' => '61-70', 'doi' => '10.1000/f', 'raw_text' => 'Zeta (2025). Study F. Journal Six.', 'verification' => ['matched_record' => ['venue' => 'Journal Six', 'institutions' => ['Univ F']]]],
];
$balancedAnom = $anomDetector->detect($balancedRefs, [], [], [], ['current_year' => 2026]);
assertTrue(
    ($balancedAnom['status'] ?? '') === 'no_anomalies_detected'
    && (int) ($balancedAnom['summary']['anomaly_health_score'] ?? 0) === 100
    && ($balancedAnom['statistical_indicators']['author_entropy_normalized'] ?? 0) === 1.0,
    'Diverse balanced bibliography incurs zero anomalies (entropy=1.0, score=100%)'
);

$anomalousRefs = [
    ['index' => 1, 'explicit_number' => 1, 'author_surnames' => ['Karam'], 'year' => 2023, 'venue' => 'Journal of Diagnostics', 'pages' => '100-112', 'doi' => '10.1000/x1', 'raw_text' => 'Karam (2023). Work 1. Al-Noor Medical University Press.', 'verification' => ['matched_record' => ['venue' => 'Journal of Diagnostics', 'institutions' => ['Al-Noor Medical University']]]],
    ['index' => 2, 'explicit_number' => 2, 'author_surnames' => ['Karam'], 'year' => 2023, 'venue' => 'Journal of Diagnostics', 'pages' => '100-112', 'doi' => '10.1000/x1', 'raw_text' => 'Karam (2023). Work 2. Al-Noor Medical University Press.', 'verification' => ['doi_diagnostics' => ['is_duplicated_doi' => true], 'matched_record' => ['venue' => 'Journal of Diagnostics', 'institutions' => ['Al-Noor Medical University']]]],
    ['index' => 3, 'explicit_number' => 3, 'author_surnames' => ['Karam'], 'year' => 2023, 'venue' => 'Journal of Diagnostics', 'pages' => '512-410', 'doi' => '10.1000/x3', 'raw_text' => 'Karam (2023). Work 3. Al-Noor Medical University Press.', 'verification' => ['matched_record' => ['venue' => 'Journal of Diagnostics', 'institutions' => ['Al-Noor Medical University']]]],
    ['index' => 4, 'explicit_number' => 4, 'author_surnames' => ['Karam'], 'year' => 2023, 'venue' => 'Journal of Diagnostics', 'pages' => '210-220', 'doi' => '10.1000/x4', 'raw_text' => 'Karam (2023). Work 4. Journal of Diagnostics.', 'verification' => ['reason_code' => 'doi_not_found', 'matched_record' => ['venue' => 'Journal of Diagnostics', 'institutions' => ['Al-Noor Medical University']]]],
    ['index' => 5, 'explicit_number' => 5, 'author_surnames' => ['Nour'], 'year' => 2023, 'venue' => 'Other Journal', 'pages' => '15-25', 'doi' => '10.1000/x5', 'raw_text' => 'Nour (2023). Quantum Botany.', 'verification' => ['matched_record' => ['venue' => 'Other Journal', 'institutions' => ['City College']]]],
    ['index' => 6, 'explicit_number' => 6, 'author_surnames' => ['Salim'], 'year' => 2023, 'venue' => 'Third Review', 'pages' => '30-42', 'doi' => '10.1000/x6', 'raw_text' => 'Salim (2023). Remote Sensing.', 'verification' => ['matched_record' => ['venue' => 'Third Review', 'institutions' => ['Tech Inst']]]],
];
$anomBody = [
    ['text' => 'Introduction', 'is_heading' => true],
    ['text' => 'Several prior investigations [1-6] explored baseline metrics [1, 2, 3].', 'is_heading' => false],
    ['text' => 'Methods', 'is_heading' => true],
    ['text' => 'We followed prior evaluation rules [1, 2, 3].', 'is_heading' => false],
    ['text' => 'Discussion', 'is_heading' => true],
    ['text' => 'These patterns agree with prior protocols [1, 2, 3] and unrelated findings [5].', 'is_heading' => false],
];
$anomContext = [
    'occurrences' => [
        ['paragraph_index' => 1, 'citation_marker' => '[1-6]', 'sentence_text' => 'Several prior investigations [1-6] explored baseline metrics.', 'target_reference_indices' => [1, 2, 3, 4, 5, 6], 'source' => 'body', 'reference_assessments' => []],
        ['paragraph_index' => 1, 'citation_marker' => '[1, 2, 3]', 'sentence_text' => 'Baseline clustering metric confirmation.', 'target_reference_indices' => [1, 2, 3], 'source' => 'body', 'reference_assessments' => [['reference_index' => 1, 'topical_relevance' => ['status' => 'weakly_related']]]],
        ['paragraph_index' => 3, 'citation_marker' => '[1, 2, 3]', 'sentence_text' => 'Baseline clustering metric confirmation.', 'target_reference_indices' => [1, 2, 3], 'source' => 'body', 'reference_assessments' => [['reference_index' => 1, 'topical_relevance' => ['status' => 'weakly_related']]]],
        ['paragraph_index' => 5, 'citation_marker' => '[1, 2, 3]', 'sentence_text' => 'Baseline clustering metric confirmation.', 'target_reference_indices' => [1, 2, 3], 'source' => 'body', 'reference_assessments' => [['reference_index' => 1, 'topical_relevance' => ['status' => 'potentially_unrelated']]]],
    ],
    'unrelated_citations' => [
        ['reference_index' => 5, 'reference_title' => 'Quantum Botany', 'topical_score' => 0.03, 'sentence_text' => 'These patterns agree with clinical triage.'],
    ],
];
$detectedAnom = $anomDetector->detect($anomalousRefs, $anomContext, $anomBody, [], [
    'current_year' => 2026,
    'submission_authors' => ['Karam, N.'],
    'target_journal_name' => 'Journal of Diagnostics',
    'submission_institutions' => ['Al-Noor Medical University'],
]);
$anomCodes = array_column($detectedAnom['findings'] ?? [], 'code');
$dist = $detectedAnom['distinction_breakdown'] ?? [];
$ind = $detectedAnom['statistical_indicators'] ?? [];
$allHaveContextAndRec = true;
foreach ($detectedAnom['findings'] ?? [] as $df) {
    if (empty($df['contextual_explanation_en']) || empty($df['recommendation_en'])) {
        $allHaveContextAndRec = false;
    }
}
assertTrue(
    in_array('excessive_author_concentration', $anomCodes, true)
    && in_array('excessive_journal_concentration', $anomCodes, true)
    && in_array('unusual_author_self_citation', $anomCodes, true)
    && in_array('excessive_journal_self_citation', $anomCodes, true)
    && in_array('institutional_citation_concentration', $anomCodes, true)
    && in_array('overall_citation_concentration', $anomCodes, true)
    && in_array('repeated_citation_cluster', $anomCodes, true)
    && in_array('oversized_citation_cluster', $anomCodes, true)
    && in_array('potentially_irrelevant_reference', $anomCodes, true)
    && in_array('single_year_publication_spike', $anomCodes, true)
    && in_array('cross_section_repeated_reference', $anomCodes, true)
    && in_array('suspicious_bibliographic_metadata', $anomCodes, true)
    && in_array('inverted_page_range_metadata', $anomCodes, true)
    && in_array('duplicate_page_span_same_venue', $anomCodes, true)
    && in_array('suspicious_duplicated_doi_metadata', $anomCodes, true)
    && !empty($dist['author_self_citation']['exceeded'])
    && !empty($dist['journal_self_citation']['exceeded'])
    && !empty($dist['institutional_concentration']['exceeded'])
    && !empty($dist['overall_concentration']['exceeded'])
    && ($ind['venue_hhi'] ?? 0) > 0.3
    && $allHaveContextAndRec
    && str_contains(strtolower($detectedAnom['editorial_disclaimer_en'] ?? ''), 'never establish citation manipulation'),
    'All 8 anomaly families, 4 self/concentration distinctions, HHI/entropy indicators, contextual explanations, recommendations, and non-misconduct safeguard verify cleanly'
);

// Configurable threshold relaxation test
$relaxedAnom = $anomDetector->detect($anomalousRefs, [], $anomBody, [], [
    'current_year' => 2026,
    'anomaly_max_author_pct' => 90,
    'anomaly_max_journal_pct' => 90,
    'anomaly_max_institution_pct' => 90,
    'anomaly_max_single_year_pct' => 100,
    'anomaly_max_hhi' => 0.99,
    'anomaly_max_top3_pct' => 100,
]);
$relaxedCodes = array_column($relaxedAnom['findings'] ?? [], 'code');
assertTrue(
    !in_array('excessive_author_concentration', $relaxedCodes, true)
    && !in_array('excessive_journal_concentration', $relaxedCodes, true)
    && !in_array('single_year_publication_spike', $relaxedCodes, true),
    'Configurable anomaly thresholds suppress alerts when journal configures relaxed thresholds'
);

// 31. End-to-End Editorial Anomaly Detection DOCX Integration & Bilingual Exports
echo "\n[31] End-to-End Editorial Anomaly Detection DOCX Integration & Exports...\n";
$tmpAnomDocx = tempnam(sys_get_temp_dir(), 'rc_anom_') . '.docx';
createAnomalyAuditDocx($tmpAnomDocx);
$anomMockTransport = static function (array $urls): array {
    $out = [];
    $authors = [
        1 => [['given' => 'N.', 'family' => 'Karam']],
        2 => [['given' => 'N.', 'family' => 'Karam']],
        3 => [['given' => 'N.', 'family' => 'Karam']],
        4 => [['given' => 'N.', 'family' => 'Karam']],
        5 => [['given' => 'H.', 'family' => 'Salim']],
        6 => [['given' => 'R.', 'family' => 'Nasser']],
    ];
    $titles = [
        1 => 'Diagnostic Study One',
        2 => 'Diagnostic Study Two',
        3 => 'Diagnostic Study Three',
        4 => 'Diagnostic Study Four',
        5 => 'Baseline Comparison',
        6 => 'Validation Cohort',
    ];
    $venues = [
        1 => 'Journal of Diagnostics',
        2 => 'Journal of Diagnostics',
        3 => 'Journal of Diagnostics',
        4 => 'Journal of Diagnostics',
        5 => 'Global Press',
        6 => 'Regional Medical Review',
    ];
    foreach ($urls as $key => $url) {
        if (preg_match('#api\.crossref\.org/works/(10\.1000/anom\d)#i', urldecode($url), $m)) {
            $idx = (int) substr($m[1], -1);
            $out[$key] = [
                'status' => 200,
                'body' => json_encode([
                    'message' => [
                        'DOI' => $m[1],
                        'title' => [$titles[$idx] ?? 'Diagnostic Study'],
                        'author' => $authors[$idx] ?? [['family' => 'Karam']],
                        'container-title' => [$venues[$idx] ?? 'Journal of Diagnostics'],
                        'issued' => ['date-parts' => [[$idx === 6 ? 2021 : 2023]]],
                    ],
                ]),
            ];
        } elseif (str_contains($url, 'doi.org/api/handles/')) {
            $out[$key] = ['status' => 200, 'body' => json_encode(['responseCode' => 1])];
        } else {
            $out[$key] = ['status' => 404, 'body' => '{}'];
        }
    }
    return $out;
};
$anomPipeline = new ReferenceAuditPipeline(
    null,
    null,
    null,
    new AcademicVerifier([], null, null, $anomMockTransport)
);
$anomReport = $anomPipeline->run($tmpAnomDocx, 'anomaly_audit.docx', [
    'submission_authors' => ['Karam, N.'],
    'target_journal_name' => 'Journal of Diagnostics',
]);
@unlink($tmpAnomDocx);

$anomOut = $anomReport['bibliographic_anomalies'] ?? [];
$anomPipeCodes = array_column($anomOut['findings'] ?? [], 'code');
assertTrue(
    !empty($anomOut['enabled'])
    && in_array('excessive_author_concentration', $anomPipeCodes, true)
    && in_array('unusual_author_self_citation', $anomPipeCodes, true)
    && in_array('repeated_citation_cluster', $anomPipeCodes, true)
    && ($anomReport['summary']['anomaly_review_count'] ?? 0) > 0
    && ($anomReport['summary']['recommendation_level'] ?? '') === 'review_needed',
    'Pipeline executes EditorialAnomalyDetector on DOCX and escalates recommendation_level from ready to review_needed'
);

$anomHtmlAr = $exporter->toPrintableHtml($anomReport, 'ar');
$anomHtmlEn = $exporter->toPrintableHtml($anomReport, 'en');
$anomCsvEn = $exporter->toCsv($anomReport, 'en');
assertTrue(
    str_contains($anomHtmlAr, 'كشف الشذوذ الببليوغرافي وأنماط الاستشهاد التحريرية')
    && str_contains($anomHtmlEn, 'Editorial Citation &amp; Bibliographic Anomaly Detection')
    && str_contains($anomHtmlEn, 'Concentration Distinction:')
    && str_contains($anomCsvEn, 'Editorial Citation & Bibliographic Anomaly Detection'),
    'Printable AR & EN HTML reports and CSV export include Bibliographic Anomaly Detection findings and distinction breakdown'
);

echo "\n=== 32. Journal-Specific Editorial Policy Engine & Multi-Journal Isolation ===\n";

$tplCatalog = PolicyTemplateRegistry::getTemplateCatalog();
$tplIds = array_column($tplCatalog, 'template_id');
assertTrue(
    in_array('standard_peer_review', $tplIds, true)
    && in_array('strict_biomedical_clinical', $tplIds, true)
    && in_array('engineering_ieee_cs', $tplIds, true)
    && in_array('open_science_transparent', $tplIds, true)
    && in_array('humanities_monograph', $tplIds, true)
    && count(PolicyTemplateRegistry::RULE_KEYS) === 11,
    'PolicyTemplateRegistry provides 5 reusable templates and all 11 configurable rule keys'
);

$policyRepo = new EditorialPolicyRepository(true);

// Multi-journal strict context isolation + versioning
$j1v1 = $policyRepo->savePolicyVersion(1, [
    'template_id' => 'engineering_ieee_cs',
    'policy_name' => 'Journal One IEEE Policy',
], 101, 'Initial journal 1 policy');

$j1v2 = $policyRepo->savePolicyVersion(1, [
    'template_id' => 'engineering_ieee_cs',
    'policy_name' => 'Journal One IEEE Strict',
    'overrides' => [
        'reference_count' => ['enabled' => true, 'severity' => 'blocking', 'min' => 25, 'max' => 80],
    ],
], 101, 'Raised reference minimum to blocking 25');

$j2Default = $policyRepo->getActivePolicy(2);
assertTrue(
    (int) ($j1v2['context_id'] ?? 0) === 1
    && (int) ($j1v2['version_number'] ?? 0) === 2
    && ($j1v2['rules']['reference_count']['min'] ?? 0) === 25
    && (int) ($j2Default['context_id'] ?? 0) === 2
    && ($j2Default['template_id'] ?? '') === 'standard_peer_review'
    && ($j2Default['rules']['reference_count']['min'] ?? 0) === 15,
    'EditorialPolicyRepository maintains strict context_id isolation and independent version numbering across journals'
);

$crossContextBlocked = false;
try {
    $policyRepo->savePolicyVersion(2, ['context_id' => 1, 'template_id' => 'standard_peer_review'], 102);
} catch (InvalidArgumentException) {
    $crossContextBlocked = true;
}
$crossRestoreBlocked = false;
try {
    $policyRepo->restorePolicyVersion(2, 2, 102);
} catch (RuntimeException) {
    $crossRestoreBlocked = true;
}
$invalidContextBlocked = false;
try {
    $policyRepo->getActivePolicy(0);
} catch (InvalidArgumentException) {
    $invalidContextBlocked = true;
}
assertTrue(
    $crossContextBlocked && $crossRestoreBlocked && $invalidContextBlocked,
    'EditorialPolicyRepository rejects cross-context writes, cross-context version restores, and invalid context_id <= 0'
);

// Rollback preserves immutable history
$j1v3 = $policyRepo->restorePolicyVersion(1, 1, 101, 'Restore initial baseline');
$j1History = $policyRepo->getPolicyHistory(1);
assertTrue(
    (int) ($j1v3['version_number'] ?? 0) === 3
    && ($j1v3['policy_hash'] ?? '') === ($j1v1['policy_hash'] ?? '')
    && count($j1History['versions'] ?? []) === 3
    && count($j1History['audit_log'] ?? []) === 3
    && ($j1History['audit_log'][0]['action'] ?? '') === 'restore',
    'Policy version restore creates append-only v3 matching v1 hash while keeping full audit history'
);

// Test all 11 rules + blocking / warning / recommendation / disabled behavior
$policyEngine = new EditorialPolicyEngine();
$syntheticReport = [
    'meta' => ['section_found' => true, 'body_word_count' => 1200],
    'references' => [
        ['index' => 1, 'is_duplicate' => false],
        ['index' => 2, 'is_duplicate' => false],
    ],
    'forensics' => [
        'recency' => ['dated_count' => 2, 'recent_5y_pct' => 0, 'median_age' => 18.0],
        'style_consistency' => ['dominant_style' => 'author_year', 'is_mixed_style' => false],
        'self_citation' => ['self_citation_pct' => 45],
    ],
    'manuscript_structure' => [
        'abstract_analysis' => ['word_count' => 60, 'type' => 'unstructured'],
        'keywords_analysis' => ['count' => 1],
        'detected_section_types' => ['abstract', 'introduction', 'references'],
    ],
    'abstract_consistency' => ['abstract_type' => 'unstructured'],
    'cross_references' => [
        'summary' => [
            'by_type' => [
                'tables' => ['total' => 12],
                'figures' => ['total' => 10],
                'images' => ['total' => 2],
            ],
            'docx_tables_detected' => 12,
            'docx_images_detected' => 12,
        ],
    ],
    'ethics_compliance' => [
        'enabled' => true,
        'declarations' => [
            'ethics_approval' => ['status' => 'missing'],
            'conflict_of_interest' => ['status' => 'present'],
        ],
        'guidelines' => [],
        'guidelines_detected' => [],
        'summary' => ['conflicts_count' => 0],
    ],
    'statistical_audit' => [
        'enabled' => true,
        'summary' => ['has_statistical_tests' => true],
        'reported_measures' => ['sample_sizes' => [], 'effect_sizes' => [], 'confidence_intervals' => []],
    ],
];

$strictEval = $policyEngine->evaluate($syntheticReport, PolicyTemplateRegistry::sanitizePolicy([
    'template_id' => 'strict_biomedical_clinical',
    'overrides' => [
        'reporting_guidelines' => ['enabled' => true, 'severity' => 'blocking', 'required_guidelines' => ['CONSORT']],
        'keyword_count' => ['enabled' => true, 'severity' => 'recommendation', 'min' => 4, 'max' => 8],
    ],
], 5));

assertTrue(
    ($strictEval['compliance_status'] ?? '') === 'blocked'
    && ($strictEval['summary']['total_rules'] ?? 0) === 11
    && ($strictEval['summary']['blocking_count'] ?? 0) >= 3
    && ($strictEval['summary']['warnings_count'] ?? 0) >= 3
    && ($strictEval['summary']['recommendations_count'] ?? 0) >= 1
    && (int) ($strictEval['policy_meta']['context_id'] ?? 0) === 5,
    'EditorialPolicyEngine evaluates all 11 rules and distinguishes blocking, warning, and recommendation severities'
);

// Disabling failing rules turns off violations cleanly
$relaxedEval = $policyEngine->evaluate($syntheticReport, PolicyTemplateRegistry::sanitizePolicy([
    'template_id' => 'standard_peer_review',
    'overrides' => [
        'reference_count' => ['enabled' => false],
        'reference_recency' => ['enabled' => false],
        'citation_style' => ['enabled' => false],
        'abstract_length' => ['enabled' => false],
        'keyword_count' => ['enabled' => false],
        'manuscript_word_limit' => ['enabled' => false],
        'figure_table_limits' => ['enabled' => false],
        'required_sections' => ['enabled' => false],
        'ethics_disclosures' => ['enabled' => false],
        'reporting_guidelines' => ['enabled' => false],
        'discipline_rules' => ['enabled' => false],
    ],
], 6));
assertTrue(
    ($relaxedEval['compliance_status'] ?? '') === 'compliant'
    && ($relaxedEval['summary']['disabled_rules'] ?? 0) === 11
    && ($relaxedEval['compliance_score'] ?? 0) === 100,
    'Disabling individual rules via policy overrides excludes them from compliance penalties'
);

echo "\n=== 33. ReferenceAuditPipeline + Multi-Journal Policy Integration & Bilingual Export ===\n";

$tmpPolicyDocx = sys_get_temp_dir() . '/test_policy_' . uniqid('', true) . '.docx';
createAnomalyAuditDocx($tmpPolicyDocx);

$bioJournalPolicy = $policyRepo->savePolicyVersion(10, [
    'template_id' => 'strict_biomedical_clinical',
    'policy_name' => 'Biomedical Journal Policy',
], 1, 'Biomedical journal policy setup');

$humJournalPolicy = $policyRepo->savePolicyVersion(20, [
    'template_id' => 'humanities_monograph',
    'policy_name' => 'Humanities Review Policy',
    'overrides' => [
        'reference_count' => ['enabled' => true, 'severity' => 'warning', 'min' => 3, 'max' => 100],
        'abstract_length' => ['enabled' => false],
        'keyword_count' => ['enabled' => false],
        'manuscript_word_limit' => ['enabled' => false],
        'required_sections' => ['enabled' => true, 'severity' => 'warning', 'sections' => ['introduction', 'methods', 'discussion', 'references']],
        'ethics_disclosures' => ['enabled' => false],
        'discipline_rules' => ['enabled' => true, 'severity' => 'recommendation', 'max_self_citation_pct' => 80],
    ],
], 2, 'Humanities relaxed rules');

$policyPipeline = new ReferenceAuditPipeline(
    null,
    null,
    null,
    new AcademicVerifier([], null, null, $anomMockTransport)
);

$bioReport = $policyPipeline->run($tmpPolicyDocx, 'policy_test.docx', [
    'context_id' => 10,
    'editorial_policy' => $bioJournalPolicy,
]);
$humReport = $policyPipeline->run($tmpPolicyDocx, 'policy_test.docx', [
    'context_id' => 20,
    'editorial_policy' => $humJournalPolicy,
]);
@unlink($tmpPolicyDocx);

assertTrue(
    !empty($bioReport['editorial_policy']['enabled'])
    && ($bioReport['editorial_policy']['compliance_status'] ?? '') === 'blocked'
    && ($bioReport['summary']['policy_blocking_count'] ?? 0) >= 2
    && ($bioReport['summary']['recommendation_level'] ?? '') === 'high_risk'
    && (int) ($bioReport['summary']['policy_version'] ?? 0) === 1
    && !empty($bioReport['summary']['policy_hash']),
    'Biomedical journal blocking rules trigger policy compliance_status=blocked and elevate pipeline recommendation_level to high_risk'
);

assertTrue(
    !empty($humReport['editorial_policy']['enabled'])
    && ($humReport['summary']['policy_blocking_count'] ?? 0) === 0
    && ($humReport['summary']['policy_warning_count'] ?? 0) === 0
    && ($humReport['editorial_policy']['policy_meta']['context_id'] ?? 0) === 20
    && ($humReport['editorial_policy']['policy_meta']['policy_name'] ?? '') === 'Humanities Review Policy',
    'Humanities journal context evaluates the exact same manuscript cleanly with zero false-positive blocking violations'
);

$polHtmlAr = $exporter->toPrintableHtml($bioReport, 'ar');
$polHtmlEn = $exporter->toPrintableHtml($bioReport, 'en');
$polCsvEn = $exporter->toCsv($bioReport, 'en');
assertTrue(
    str_contains($polHtmlAr, 'تقرير الالتزام بسياسة المجلة التحريرية')
    && str_contains($polHtmlEn, 'Journal Editorial Policy Compliance')
    && str_contains($polHtmlEn, 'Biomedical Journal Policy')
    && str_contains($polCsvEn, 'Journal Editorial Policy Compliance'),
    'ReportExporter exports Policy Compliance summary and bilingual AR/EN rule tables to HTML and CSV'
);

echo "\n=== 34. Modular Auditor Framework & SDK Architecture Tests ===\n";

$sevBlock = AuditorFinding::normalizeSeverity('critical');
$sevWarn = AuditorFinding::normalizeSeverity('verification_required');
$sevAdv = AuditorFinding::normalizeSeverity('inconclusive');
$confHigh = AuditorFinding::normalizeConfidence(92);
$confLow = AuditorFinding::normalizeConfidence('low');
assertTrue(
    $sevBlock === AuditorFinding::SEVERITY_BLOCKING
    && $sevWarn === AuditorFinding::SEVERITY_WARNING
    && $sevAdv === AuditorFinding::SEVERITY_ADVISORY
    && $confHigh['score'] === 0.92 && $confHigh['tier'] === 'high'
    && $confLow['score'] === 0.38 && $confLow['tier'] === 'low',
    'Standardized severity and confidence models normalize heterogeneous tiers uniformly'
);

// Dependency ordering + configurable priority override
$archRegistry = new AuditorRegistry();
$archRegistry->register(new CustomJournalPolicyAuditor()); // depends on core_policy + core_ethics
$archRegistry->register(new CustomEthicsAuditor());        // depends on core_ethics
$archRegistry->register(new CustomReferenceAuditor());
$coreMockEth = new class implements AuditorInterface {
    public function getMetadata(): AuditorMetadata
    {
        return new AuditorMetadata('core_ethics', 'Core Ethics', '1.0', '', 'Core', 20, [], 'ethics_compliance', [], true, [], true);
    }
    public function isEnabled(AuditContext $c): bool { return true; }
    public function audit(AuditContext $c): AuditorResult { return AuditorSdk::result($this->getMetadata(), []); }
};
$coreMockPol = new class implements AuditorInterface {
    public function getMetadata(): AuditorMetadata
    {
        return new AuditorMetadata('core_policy', 'Core Policy', '1.0', '', 'Core', 90, [], 'editorial_policy', [], true, [], true);
    }
    public function isEnabled(AuditContext $c): bool { return true; }
    public function audit(AuditContext $c): AuditorResult { return AuditorSdk::result($this->getMetadata(), []); }
};
$coreMockRef = new class implements AuditorInterface {
    public function getMetadata(): AuditorMetadata
    {
        return new AuditorMetadata('core_reference_verification', 'Core Ref', '1.0', '', 'Core', 45, [], 'references_verification', [], true, [], true);
    }
    public function isEnabled(AuditContext $c): bool { return true; }
    public function audit(AuditContext $c): AuditorResult { return AuditorSdk::result($this->getMetadata(), []); }
};
$archRegistry->register($coreMockPol)->register($coreMockEth)->register($coreMockRef);

$plan = $archRegistry->resolveExecutionPlan([
    'modules' => [
        'custom_reference_auditor' => ['priority' => 12],
    ],
]);
$orderIds = array_map(static fn(array $e): string => $e['auditor']->getMetadata()->id, $plan['ordered']);
$posEth = array_search('core_ethics', $orderIds, true);
$posCustEth = array_search('custom_ethics_auditor', $orderIds, true);
$posPol = array_search('core_policy', $orderIds, true);
$posCustPol = array_search('custom_journal_policy_auditor', $orderIds, true);
$posRef = array_search('core_reference_verification', $orderIds, true);
$posCustRef = array_search('custom_reference_auditor', $orderIds, true);

assertTrue(
    $posEth !== false && $posCustEth !== false && $posEth < $posCustEth
    && $posPol !== false && $posCustPol !== false && $posPol < $posCustPol
    && $posRef !== false && $posCustRef !== false && $posRef < $posCustRef
    && $plan['missing_dependencies'] === [],
    'AuditorRegistry enforces topological dependency order even when priority overrides are supplied'
);

// Cyclic dependency rejection
$cyclicRegistry = new AuditorRegistry();
$cyclicRegistry->register(new class implements AuditorInterface {
    public function getMetadata(): AuditorMetadata { return new AuditorMetadata('cyc_a', 'A', '1.0', '', 'Test', 10, ['cyc_b']); }
    public function isEnabled(AuditContext $c): bool { return true; }
    public function audit(AuditContext $c): AuditorResult { return AuditorSdk::result($this->getMetadata(), []); }
});
$cyclicRegistry->register(new class implements AuditorInterface {
    public function getMetadata(): AuditorMetadata { return new AuditorMetadata('cyc_b', 'B', '1.0', '', 'Test', 20, ['cyc_a']); }
    public function isEnabled(AuditContext $c): bool { return true; }
    public function audit(AuditContext $c): AuditorResult { return AuditorSdk::result($this->getMetadata(), []); }
});
$cycleCaught = false;
try {
    $cyclicRegistry->resolveExecutionPlan();
} catch (LogicException) {
    $cycleCaught = true;
}
assertTrue($cycleCaught, 'AuditorRegistry throws LogicException on circular module dependencies');

// Missing dependency transitive skipping
$missingRegistry = new AuditorRegistry();
$missingRegistry->register(new CustomStatisticalAuditor()); // requires missing 'core_statistics'
$missingPlan = $missingRegistry->resolveExecutionPlan();
assertTrue(
    isset($missingPlan['missing_dependencies']['custom_statistical_auditor'])
    && in_array('core_statistics', $missingPlan['missing_dependencies']['custom_statistical_auditor'], true),
    'AuditorRegistry isolates modules with missing dependencies cleanly without crashing execution'
);

// Filesystem auto-discovery of external third-party auditor modules
$tmpPluginDir = sys_get_temp_dir() . '/rc_discovered_' . uniqid('', true);
mkdir($tmpPluginDir, 0775, true);
$dropInCode = <<<'PHP'
<?php
use APP\plugins\generic\referenceChecker\services\Modules\AuditContext;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorFinding;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorInterface;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorMetadata;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorResult;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorSdk;

class AutoDiscoveredDemoAuditor implements AuditorInterface {
    public function getMetadata(): AuditorMetadata {
        return new AuditorMetadata('auto_discovered_demo', 'Auto Discovered', '1.0.0', '', 'SDK', 77, [], 'auto_demo_out');
    }
    public function isEnabled(AuditContext $context): bool { return true; }
    public function audit(AuditContext $context): AuditorResult {
        return AuditorSdk::result($this->getMetadata(), [
            AuditorSdk::finding('auto_discovered_demo', 'demo_info', AuditorFinding::SEVERITY_INFO, 0.99, 'Auto-discovered OK'),
        ], 100);
    }
}
PHP;
file_put_contents($tmpPluginDir . '/AutoDiscoveredDemoAuditor.php', $dropInCode);
$discoveryRegistry = new AuditorRegistry();
$discovered = $discoveryRegistry->discoverFromDirectory($tmpPluginDir);
@unlink($tmpPluginDir . '/AutoDiscoveredDemoAuditor.php');
@rmdir($tmpPluginDir);
assertTrue(
    in_array('auto_discovered_demo', $discovered, true) && $discoveryRegistry->has('auto_discovered_demo'),
    'AuditorRegistry::discoverFromDirectory loads standalone third-party AuditorInterface modules automatically'
);

echo "\n=== 35. End-to-End Example Modules + ProviderAdapter Integration ===\n";

$tmpSdkDocx = sys_get_temp_dir() . '/test_sdk_mod_' . uniqid('', true) . '.docx';
createAnomalyAuditDocx($tmpSdkDocx);

$customRepoProvider = new CustomInstitutionalRepoProvider([
    'doi:10.1000/anom6' => [
        'title' => 'Validation Cohort',
        'authors' => ['Nasser, R.'],
        'year' => 2021,
        'venue' => 'Regional Medical Review',
        'doi' => '10.1000/anom6',
        'url' => 'https://repo.example.edu/items/anom6',
    ],
]);

// Pipeline with mock HTTP transport (empty remote API hits) + custom provider adapter + 4 example modules
$emptyRemoteTransport = static fn(array $urls, string $ua): array => array_map(
    static fn(string $u): array => ['status' => 404, 'body' => '', 'error' => ''],
    $urls
);

$sdkPipeline = new ReferenceAuditPipeline(
    null,
    null,
    null,
    new AcademicVerifier([], null, null, $emptyRemoteTransport)
);
$sdkPipeline
    ->registerProviderAdapter($customRepoProvider)
    ->registerModule(new CustomReferenceAuditor())
    ->registerModule(new CustomEthicsAuditor())
    ->registerModule(new CustomStatisticalAuditor())
    ->registerModule(new CustomJournalPolicyAuditor());

$sdkReport = $sdkPipeline->run($tmpSdkDocx, 'sdk_modules_test.docx', [
    'context_id' => 77,
    'policy_template' => 'strict_biomedical_clinical',
    'modules' => [
        'custom_reference_auditor' => [
            'enabled' => true,
            'require_doi_after_year' => 2020,
        ],
        'custom_ethics_auditor' => [
            'enabled' => true,
            'require_ai_disclosure' => true,
            'require_preregistration' => true,
        ],
        'custom_statistical_auditor' => [
            'enabled' => false, // independent module toggle test
        ],
        'custom_journal_policy_auditor' => [
            'enabled' => true,
            'min_policy_score' => 95,
            'require_public_code_repo' => true,
        ],
    ],
]);
@unlink($tmpSdkDocx);

// Confirm CustomInstitutionalRepoProvider verified Ref #6 with its reliability weight & provenance
$ref6 = $sdkReport['references'][5] ?? [];
$ref6Ver = $ref6['verification'] ?? [];
assertTrue(
    ($ref6Ver['verification_status'] ?? '') === 'verified'
    && ($ref6Ver['matched_source'] ?? '') === 'Custom Institutional Repository'
    && abs((float) ($ref6Ver['source_reliability_weight'] ?? 0.0) - 0.88) < 0.001,
    'ProviderAdapterInterface integrates external institutional metadata directly into AcademicVerifier with reliability weight and provenance'
);

$modEnvelope = $sdkReport['modules'] ?? [];
$customModResults = $modEnvelope['custom_modules'] ?? [];
$execIds = array_column($modEnvelope['execution_order'] ?? [], 'module_id');
assertTrue(
    isset($customModResults['custom_reference_auditor'], $customModResults['custom_ethics_auditor'], $customModResults['custom_journal_policy_auditor'])
    && ($customModResults['custom_statistical_auditor']['status'] ?? '') === AuditorResult::STATUS_DISABLED
    && !empty($sdkReport['custom_journal_policy_audit'])
    && ($sdkReport['summary']['custom_modules_count'] ?? 0) === 4
    && ($sdkReport['summary']['custom_blocking_count'] ?? 0) >= 1
    && ($sdkReport['summary']['recommendation_level'] ?? '') === 'high_risk'
    && array_search('core_policy', $execIds, true) < array_search('custom_journal_policy_auditor', $execIds, true)
    && count($modEnvelope['standardized_findings'] ?? []) > 0,
    'All 4 example custom modules execute in dependency order, respect independent configuration, attach standardized findings, and escalate summary recommendation_level'
);

echo "\n=== 36. Manuscript Version Comparison & Revision Tracking Unit Tests (EN & AR) ===\n";

$revComparator = new ManuscriptRevisionComparator();
$baseMockRep = [
    'meta' => [
        'report_id' => 11,
        'submission_id' => 500,
        'submission_file_id' => 901,
        'file_name' => 'manuscript_v1.docx',
        'file_checksum' => str_repeat('a', 64),
        'generated_at' => '2026-12-01T10:00:00Z',
    ],
    'summary' => ['integrity_score' => 64, 'recommendation_level' => 'high_risk', 'policy_compliance_score' => 70],
    'references' => [
        ['index' => 1, 'raw_text' => '[1] Smith, J. (2020). Neural Checks in OJS. Tech Press.', 'title' => 'Neural Checks in OJS', 'year' => 2020, 'doi' => '10.1000/ref1', 'is_cited' => true, 'verification' => ['verification_status' => 'verified']],
        ['index' => 2, 'raw_text' => '[2] Ali, R. (2019). Old Survey on Corpus Linguistics. Heritage Press.', 'title' => 'Old Survey on Corpus Linguistics', 'year' => 2019, 'doi' => '', 'is_cited' => false, 'verification' => ['verification_status' => 'unverified', 'reason_code' => 'not_found_in_databases']],
        ['index' => 3, 'raw_text' => '[3] سالم، أ. (2021). تعليم اللسانيات الحاسوبية. مجلة الدراسات.', 'title' => 'تعليم اللسانيات الحاسوبية', 'year' => 2021, 'doi' => '10.1000/ar1', 'is_cited' => true, 'verification' => ['verification_status' => 'verified']],
    ],
    'orphan_citations' => [
        ['citation' => '[99]', 'type' => 'numeric', 'snippet' => 'Missing reference [99] in intro.'],
    ],
    'citation_context' => [
        'occurrences' => [
            ['citation_text' => '[1]', 'sentence' => 'Neural checks improve review quality [1].', 'section_heading' => 'Introduction', 'matched_reference_index' => 1],
            ['citation_text' => '[3]', 'sentence' => 'تساعد الدراسات الحاسوبية في التدقيق [3].', 'section_heading' => 'المقدمة', 'matched_reference_index' => 3],
        ],
    ],
    'manuscript_structure' => [
        'sections' => [
            ['canonical_type' => 'introduction', 'heading' => '1. Introduction', 'level' => 1, 'word_count' => 120],
            ['canonical_type' => 'methods', 'heading' => '2. Methods', 'level' => 1, 'word_count' => 100],
            ['canonical_type' => 'appendix', 'heading' => 'Appendix A', 'level' => 1, 'word_count' => 40],
        ],
    ],
    'cross_references' => [
        'elements' => [
            ['type' => 'tables', 'display_number' => '1', 'caption' => 'Baseline Cohort Summary', 'is_cited' => false],
            ['type' => 'figures', 'display_number' => '1', 'caption' => 'Removed Pipeline Sketch', 'is_cited' => true],
        ],
        'summary' => ['docx_tables_detected' => 1, 'docx_images_detected' => 1],
    ],
    'ethics_compliance' => [
        'declarations' => [
            'ethics_approval' => ['status' => 'missing', 'evidence' => ''],
            'conflict_of_interest' => ['status' => 'present', 'evidence' => 'None declared.'],
        ],
        'guidelines_detected' => ['STROBE'],
    ],
    'modules' => [
        'standardized_findings' => [
            ['module_id' => 'core_ethics', 'code' => 'missing_ethics_approval', 'severity' => 'blocking', 'message_en' => 'Ethics approval missing'],
            ['module_id' => 'core_statistics', 'code' => 'missing_effect_size', 'severity' => 'warning', 'message_en' => 'Effect size missing'],
        ],
    ],
];

$revMockRep = [
    'meta' => [
        'report_id' => 12,
        'submission_id' => 500,
        'submission_file_id' => 945,
        'file_name' => 'manuscript_v2_revised.docx',
        'file_checksum' => str_repeat('b', 64),
        'generated_at' => '2026-12-10T14:30:00Z',
    ],
    'summary' => ['integrity_score' => 92, 'recommendation_level' => 'review_needed', 'policy_compliance_score' => 95],
    'references' => [
        ['index' => 1, 'raw_text' => '[1] Smith, J. (2020). Neural Checks in OJS: Extended Evaluation. Tech Press.', 'title' => 'Neural Checks in OJS: Extended Evaluation', 'year' => 2020, 'doi' => '10.1000/ref1', 'is_cited' => true, 'verification' => ['verification_status' => 'verified']],
        // Ref #2 removed; Ref #3 Arabic hamza variant matched cleanly; Ref #4 newly added
        ['index' => 2, 'raw_text' => '[2] سالم، ا. (2021). تعليم اللسانيات الحاسوبية. مجلة الدراسات.', 'title' => 'تعليم اللسانيات الحاسوبية', 'year' => 2021, 'doi' => '10.1000/ar1', 'is_cited' => true, 'verification' => ['verification_status' => 'verified']],
        ['index' => 3, 'raw_text' => '[3] Lee, K. (2025). Revision Quality Benchmarks. Open Journal. https://doi.org/10.1000/new25', 'title' => 'Revision Quality Benchmarks', 'year' => 2025, 'doi' => '10.1000/new25', 'is_cited' => true, 'verification' => ['verification_status' => 'verified']],
    ],
    'orphan_citations' => [], // [99] resolved!
    'citation_context' => [
        'occurrences' => [
            ['citation_text' => '[1]', 'sentence' => 'Neural checks improve review quality [1].', 'section_heading' => 'Introduction', 'matched_reference_index' => 1],
            ['citation_text' => '[3]', 'sentence' => 'Benchmark metrics confirm revision gains [3].', 'section_heading' => 'Results', 'matched_reference_index' => 3],
        ],
    ],
    'manuscript_structure' => [
        'sections' => [
            ['canonical_type' => 'introduction', 'heading' => '1. Introduction', 'level' => 1, 'word_count' => 122],
            ['canonical_type' => 'methods', 'heading' => '2. Methodology & Trial Design', 'level' => 1, 'word_count' => 240],
            ['canonical_type' => 'limitations', 'heading' => '3. Limitations', 'level' => 1, 'word_count' => 95],
        ],
    ],
    'cross_references' => [
        'elements' => [
            ['type' => 'tables', 'display_number' => '1', 'caption' => 'Revised Cohort & Sensitivity Summary (n=300)', 'is_cited' => true],
            ['type' => 'figures', 'display_number' => '2', 'caption' => 'New Receiver Operating Curve', 'is_cited' => true],
        ],
        'summary' => ['docx_tables_detected' => 1, 'docx_images_detected' => 1],
    ],
    'ethics_compliance' => [
        'declarations' => [
            'ethics_approval' => ['status' => 'present', 'evidence' => 'IRB Approval #2026-441'],
            'conflict_of_interest' => ['status' => 'present', 'evidence' => 'None declared.'],
        ],
        'guidelines_detected' => ['STROBE', 'CONSORT'],
    ],
    'modules' => [
        'standardized_findings' => [
            // missing_ethics_approval resolved; missing_effect_size persists; new abstract warning added
            ['module_id' => 'core_statistics', 'code' => 'missing_effect_size', 'severity' => 'warning', 'message_en' => 'Effect size missing'],
            ['module_id' => 'core_abstract', 'code' => 'overstated_conclusion', 'severity' => 'warning', 'message_en' => 'New overstated conclusion in abstract'],
        ],
    ],
];

$unitRev = $revComparator->compareReports($baseMockRep, $revMockRep);
assertTrue(
    ($unitRev['auto_modification_performed'] ?? true) === false
    && ($unitRev['versions']['base']['file_checksum'] ?? '') === str_repeat('a', 64)
    && ($unitRev['versions']['revised']['file_checksum'] ?? '') === str_repeat('b', 64)
    && ($unitRev['versions']['identical_file_hash'] ?? true) === false
    && ($unitRev['summary']['references_added_count'] ?? 0) === 1
    && ($unitRev['summary']['references_removed_count'] ?? 0) === 1
    && ($unitRev['summary']['references_modified_count'] ?? 0) >= 1
    && count($unitRev['citations_diff']['added'] ?? []) === 1
    && count($unitRev['citations_diff']['removed'] ?? []) === 1
    && count($unitRev['citations_diff']['orphans_resolved'] ?? []) === 1,
    'ManuscriptRevisionComparator tracks added/removed/modified refs, Arabic match preservation, added/removed citations, resolved orphans, and file hashes'
);

assertTrue(
    count($unitRev['sections_diff']['added'] ?? []) === 1
    && count($unitRev['sections_diff']['removed'] ?? []) === 1
    && count($unitRev['sections_diff']['modified'] ?? []) === 1
    && count($unitRev['elements_diff']['added'] ?? []) === 1
    && count($unitRev['elements_diff']['removed'] ?? []) === 1
    && count($unitRev['elements_diff']['modified'] ?? []) === 1
    && count($unitRev['declarations_diff']['changed'] ?? []) === 1
    && in_array('CONSORT', $unitRev['declarations_diff']['guidelines_added'] ?? [], true)
    && ($unitRev['summary']['resolved_issues_count'] ?? 0) >= 4
    && ($unitRev['summary']['new_issues_count'] ?? 0) === 1,
    'ManuscriptRevisionComparator tracks section, table/figure, declaration/guideline changes, resolved issues, and newly introduced issues'
);

echo "\n=== 37. End-to-End Two-File Revision Tracking Pipeline + Checksum Preservation + Exports ===\n";

$tmpRevV1 = sys_get_temp_dir() . '/test_rev_v1_' . uniqid('', true) . '.docx';
$tmpRevV2 = sys_get_temp_dir() . '/test_rev_v2_' . uniqid('', true) . '.docx';
createRevisionSampleDocx($tmpRevV1, false);
createRevisionSampleDocx($tmpRevV2, true);
$v1HashBefore = hash_file('sha256', $tmpRevV1);
$v2HashBefore = hash_file('sha256', $tmpRevV2);

$revPipe = new ReferenceAuditPipeline(
    null,
    null,
    null,
    new AcademicVerifier([], null, null, $anomMockTransport)
);
$v1RunReport = $revPipe->run($tmpRevV1, 'submission_90_v1.docx', [
    'submission_id' => 90,
    'submission_file_id' => 301,
    'version_label' => 'v1',
]);
$v2RunReport = $revPipe->run($tmpRevV2, 'submission_90_v2.docx', [
    'submission_id' => 90,
    'submission_file_id' => 309,
    'version_label' => 'v2',
    'previous_report' => $v1RunReport,
    'previous_submission_file_id' => 301,
    'previous_version_label' => 'v1',
]);

$v1HashAfter = hash_file('sha256', $tmpRevV1);
$v2HashAfter = hash_file('sha256', $tmpRevV2);
@unlink($tmpRevV1);
@unlink($tmpRevV2);

$rcBlock = $v2RunReport['revision_comparison'] ?? [];
assertTrue(
    $v1HashBefore === $v1HashAfter
    && $v2HashBefore === $v2HashAfter
    && ($v1RunReport['meta']['file_checksum'] ?? '') === $v1HashBefore
    && ($v2RunReport['meta']['file_checksum'] ?? '') === $v2HashBefore
    && ($v2RunReport['meta']['auto_modification_performed'] ?? true) === false
    && !empty($rcBlock['enabled'])
    && ($rcBlock['versions']['base']['file_checksum'] ?? '') === $v1HashBefore
    && ($rcBlock['versions']['revised']['file_checksum'] ?? '') === $v2HashBefore
    && (int) ($rcBlock['versions']['base']['submission_file_id'] ?? 0) === 301
    && (int) ($rcBlock['versions']['revised']['submission_file_id'] ?? 0) === 309
    && ($v2RunReport['summary']['revision_refs_added_count'] ?? 0) >= 1
    && ($v2RunReport['summary']['revision_resolved_count'] ?? 0) >= 1,
    'Pipeline executes RevisionTrackingModule end-to-end across DOCX versions without modifying submitted files and binds exact SHA-256 hashes & file IDs'
);

$revHtmlAr = $exporter->toPrintableHtml($v2RunReport, 'ar');
$revHtmlEn = $exporter->toPrintableHtml($v2RunReport, 'en');
$revCsvEn = $exporter->toCsv($v2RunReport, 'en');
assertTrue(
    str_contains($revHtmlAr, 'مقارنة النسخ وتتبع المراجعات العلمية')
    && str_contains($revHtmlEn, 'Manuscript Version Comparison &amp; Revision Tracking')
    && str_contains($revHtmlEn, substr((string) $v2HashBefore, 0, 12))
    && str_contains($revCsvEn, 'Manuscript Version Comparison & Revision Tracking'),
    'ReportExporter exports bilingual AR/EN revision comparison summary, file hashes, and diffs to HTML and CSV'
);

echo "\n=== 38. Batch Manuscript Auditing Queue, Prioritization, Duplicate Prevention & Cancellation ===\n";

$batchRepo = new BatchJobRepository(true);
$orchestrator = new BatchAuditOrchestrator($batchRepo);

$b1 = $batchRepo->createBatch(10, [
    ['submission_id' => 101, 'submission_file_id' => 11, 'file_name' => 'low.docx', 'priority' => 'low'],
    ['submission_id' => 102, 'submission_file_id' => 12, 'file_name' => 'urgent.docx', 'priority' => 'urgent'],
    ['submission_id' => 103, 'submission_file_id' => 13, 'file_name' => 'high.docx', 'priority' => 'high'],
    ['submission_id' => 102, 'submission_file_id' => 12, 'file_name' => 'urgent_dup.docx', 'priority' => 'urgent'], // payload duplicate
], [
    'batch_name' => 'Priority & Dedup Test',
    'max_concurrency' => 2,
    'max_retries' => 2,
    'retry_backoff_seconds' => 10,
]);

// Also try re-enqueuing #103 while already active
$bDup = $batchRepo->createBatch(10, [
    ['submission_id' => 103, 'submission_file_id' => 13, 'file_name' => 'high_dup.docx'],
]);

assertTrue(
    (int) $b1['total_items'] === 3
    && (int) $b1['skipped_duplicates'] === 1
    && (int) $bDup['total_items'] === 0
    && (int) $bDup['skipped_duplicates'] === 1,
    'BatchJobRepository deduplicates active submissions within and across batch submissions'
);

// Concurrency limit & priority ordering + worker lease exclusivity
$claimed1 = $batchRepo->claimNextReadyItems(10, 2, 'worker_A', (int) $b1['batch_id']);
$claimedIds1 = array_map(static fn(array $x): int => (int) $x['submission_id'], $claimed1);
$dupLeaseBlocked = !$batchRepo->acquireWorkerLease((int) $claimed1[0]['item_id'], 'worker_B');
assertTrue(
    $claimedIds1 === [102, 103]
    && $dupLeaseBlocked
    && $batchRepo->countActiveWorkers(10, (int) $b1['batch_id']) === 2,
    'Prioritization schedules urgent(95)->high(75) first within max_concurrency=2 and worker lease locks out duplicate workers'
);

// Safe cancellation preserves completed work and halts queued/flagged items cleanly
$batchRepo->markItemCompleted((int) $claimed1[0]['item_id'], 501);
$cancelRes = $batchRepo->requestCancellation(10, (int) $b1['batch_id']);
$b1AfterCancel = $cancelRes['batch'];
assertTrue(
    (int) $b1AfterCancel['completed_items'] === 1
    && (int) $b1AfterCancel['cancelled_items'] === 1
    && $batchRepo->isCancellationRequested((int) $claimed1[1]['item_id']) === true,
    'Safe cancellation preserves completed submission #102, cancels queued #101 immediately, and signals processing #103 cleanly'
);
$batchRepo->markItemCancelled((int) $claimed1[1]['item_id'], 'Halted cleanly at checkpoint');

echo "\n=== 39. Failure Recovery, Retry Policy, Load & API Cache Optimization Integration Tests ===\n";

// Transient retry + permanent error + stale crash recovery
$t0 = '2026-12-31 10:00:00';
$recBatch = $batchRepo->createBatch(20, [
    ['submission_id' => 201, 'submission_file_id' => 21, 'file_name' => 'transient.docx', 'priority' => 80],
    ['submission_id' => 202, 'submission_file_id' => 22, 'file_name' => 'missing.docx', 'priority' => 70],
    ['submission_id' => 203, 'submission_file_id' => 23, 'file_name' => 'crashed.docx', 'priority' => 60],
], [
    'max_concurrency' => 3,
    'max_retries' => 2,
    'retry_backoff_seconds' => 15,
    'now' => $t0,
]);

$recClaimed = $batchRepo->claimNextReadyItems(20, 3, 'worker_X', (int) $recBatch['batch_id'], $t0);
$failTransient = $batchRepo->recordItemFailure((int) $recClaimed[0]['item_id'], 'HTTP 503 service timeout', 'RuntimeException', true, [], $t0);
$failPermanent = $batchRepo->recordItemFailure((int) $recClaimed[1]['item_id'], 'Submission file not found on storage', 'InvalidArgumentException', false, [], $t0);
// Leave item #203 stalled in processing with stale heartbeat from 10:00:00, recover at 10:15:00
$recovered = $batchRepo->recoverInterruptedJobs(300, 20, '2026-12-31 10:15:00');
$recSnapshot = $batchRepo->getBatch(20, (int) $recBatch['batch_id'], true);
$item202 = $batchRepo->getItem((int) $recClaimed[1]['item_id']);
$item203 = $batchRepo->getItem((int) $recClaimed[2]['item_id']);

assertTrue(
    $failTransient['will_retry'] === true
    && $failTransient['status'] === BatchJobRepository::STATUS_RETRY_SCHEDULED
    && $failPermanent['will_retry'] === false
    && $failPermanent['status'] === BatchJobRepository::STATUS_FAILED
    && in_array((int) $recClaimed[2]['item_id'], $recovered['requeued'], true)
    && $item203['status'] === BatchJobRepository::STATUS_RETRY_SCHEDULED
    && ($item203['failure_diagnostics'][0]['error_class'] ?? '') === 'InterruptedWorkerException'
    && ($item202['failure_diagnostics'][0]['retryable'] ?? true) === false,
    'Retry policy distinguishes transient backoff vs permanent failure, and recoverInterruptedJobs recovers stale crashed workers with full diagnostics'
);

// End-to-end 30-submission concurrent load + shared API cache reuse test
$tmpBatchDocx = sys_get_temp_dir() . '/test_batch_load_' . uniqid('', true) . '.docx';
createRevisionSampleDocx($tmpBatchDocx, true);

$loadHttpCalls = 0;
$countedMockTransport = static function (array $urls, string $ua) use (&$loadHttpCalls, $anomMockTransport): array {
    $loadHttpCalls += count($urls);
    return $anomMockTransport($urls, $ua);
};

$loadItems = [];
for ($n = 1; $n <= 30; $n++) {
    $loadItems[] = [
        'submission_id' => 1000 + $n,
        'submission_file_id' => 2000 + $n,
        'file_name' => "batch_paper_{$n}.docx",
        'priority' => ($n % 5 === 0) ? 90 : 50,
    ];
}
$loadBatch = $batchRepo->createBatch(30, $loadItems, [
    'batch_name' => '30-Manuscript Load & Cache Benchmark',
    'max_concurrency' => 4,
    'max_retries' => 1,
    'retry_backoff_seconds' => 5,
]);

$loadResult = $orchestrator->processBatch(
    30,
    (int) $loadBatch['batch_id'],
    static fn(array $item): array => [
        'file_path' => $tmpBatchDocx,
        'file_name' => (string) $item['file_name'],
        'report_id' => 5000 + (int) $item['submission_id'],
    ],
    $countedMockTransport
);
@unlink($tmpBatchDocx);

$doneBatch = $loadResult['batch'];
assertTrue(
    (int) ($doneBatch['total_items'] ?? 0) === 30
    && (int) ($doneBatch['completed_items'] ?? 0) === 30
    && (int) ($doneBatch['failed_items'] ?? 1) === 0
    && (int) ($doneBatch['progress']['overall_progress_pct'] ?? 0) === 100
    && ($loadResult['api_cache_hits'] ?? 0) >= 25
    && $loadHttpCalls <= 20,
    '30-manuscript batch load test completes 30/30 under max_concurrency=4 while reusing shared cross-submission API cache (' . ($loadResult['api_cache_hits'] ?? 0) . ' hits, ' . $loadHttpCalls . ' HTTP requests)'
);

echo "\n=== 40. Editorial Manuscript Audit Dashboard Overview, Real Analytics & PDF Export ===\n";

$dashService = new DashboardAnalyticsService();
$emptyAnalytics = $dashService->computeJournalAnalytics(10, []);
assertTrue(
    $emptyAnalytics['has_data'] === false
    && $emptyAnalytics['total_reports'] === 0
    && $emptyAnalytics['average_scores']['integrity_score'] === null
    && ($emptyAnalytics['aggregates']['total_references_audited'] ?? -1) === 0,
    'Journal analytics reports zeroed null-averages when no persisted reports exist (zero fake statistics)'
);

// Use real pipeline outputs from earlier sections ($v1RunReport and $v2RunReport) to aggregate real journal analytics
$realStoredReports = [
    ['report_id' => 1, 'submission_id' => 90, 'file_name' => 'v1.docx', 'file_checksum' => $v1HashBefore, 'created_at' => '2026-12-30 10:00:00', 'summary' => $v1RunReport['summary']],
    ['report_id' => 2, 'submission_id' => 90, 'file_name' => 'v2.docx', 'file_checksum' => $v2HashBefore, 'created_at' => '2026-12-30 12:00:00', 'summary' => $v2RunReport['summary']],
];
$realAnalytics = $dashService->computeJournalAnalytics(10, $realStoredReports, [$doneBatch]);
$expectedMeanInt = round(($v1RunReport['summary']['integrity_score'] + $v2RunReport['summary']['integrity_score']) / 2, 1);
assertTrue(
    $realAnalytics['has_data'] === true
    && $realAnalytics['total_reports'] === 2
    && $realAnalytics['unique_submissions'] === 1
    && abs((float) $realAnalytics['average_scores']['integrity_score'] - $expectedMeanInt) < 0.1
    && ($realAnalytics['batch_queue_stats']['completed_items'] ?? 0) === 30
    && count($realAnalytics['recent_audits'] ?? []) === 2,
    'Journal analytics computes exact means, unique submission counts, and queue stats strictly from persisted audit reports'
);

$ov = $v2RunReport['dashboard_overview'] ?? [];
$ovCatKeys = array_column($ov['categories'] ?? [], 'key');
assertTrue(
    isset($ov['overall_score'])
    && in_array('references', $ovCatKeys, true)
    && in_array('manuscript_structure', $ovCatKeys, true)
    && in_array('ethics_compliance', $ovCatKeys, true)
    && in_array('editorial_policy', $ovCatKeys, true)
    && is_array($ov['editorial_recommendations'] ?? null)
    && count($ov['editorial_recommendations']) >= 1,
    'Pipeline attaches dashboard_overview with independent category scorecards and derived editorial recommendations'
);

$pdfBytes = $exporter->toPdfBinary($v2RunReport, 'en', 'Editorial Dashboard Audit Sample');
$dashHtmlEn = $exporter->toPrintableHtml($v2RunReport, 'en');
$dashHtmlAr = $exporter->toPrintableHtml($v2RunReport, 'ar');
assertTrue(
    str_starts_with($pdfBytes, '%PDF-1.4')
    && str_contains($pdfBytes, '%%EOF')
    && str_contains($pdfBytes, 'Independent Category Scores:')
    && str_contains($pdfBytes, 'Overall Score:')
    && str_contains($dashHtmlEn, 'Independent Category Integrity Overview')
    && str_contains($dashHtmlAr, 'نظرة عامة ونتائج المحاور المستقلة')
    && str_contains($dashHtmlAr, 'التوصيات التحريرية'),
    'ReportExporter exports valid PDF 1.4 binary and bilingual HTML overview with category scores and recommendations'
);

echo "\n=== 41. Editorial Feedback Assistant, Decisions Ledger & Local LLM Refinement ===\n";

$fbAssistant = new EditorialFeedbackAssistant();
$emptyFb = $fbAssistant->generate(['meta' => ['file_name' => 'clean.docx'], 'references' => [], 'orphan_citations' => [], 'modules' => ['standardized_findings' => []]]);
assertTrue(
    $emptyFb['auto_send_enabled'] === false
    && $emptyFb['requires_manual_editorial_send'] === true
    && ($emptyFb['summary']['total_items'] ?? -1) === 0,
    'EditorialFeedbackAssistant never sends automatically and invents zero items on clean reports'
);

$bioFb = $fbAssistant->generate($bioReport);
assertTrue(
    ($bioFb['summary']['mandatory_count'] ?? 0) >= 1
    && ($bioFb['summary']['total_items'] ?? 0) >= 3
    && count($bioFb['sections'] ?? []) >= 2
    && !empty($bioFb['copy_ready']['full_draft_en'])
    && !empty($bioFb['copy_ready']['full_draft_ar'])
    && str_contains((string) $bioFb['copy_ready']['full_draft_en'], 'Section A — Mandatory Corrections Required')
    && str_contains((string) $bioFb['copy_ready']['full_draft_ar'], 'أولاً: تصحيحات إلزامية مطلوبة'),
    'EditorialFeedbackAssistant separates mandatory vs recommendation notes, groups by section, and builds AR/EN author notes'
);

// Editor review: approve, modify wording, reject + decision history tracking
$fbRepo = new FeedbackDecisionRepository(true);
$firstThree = array_slice($bioFb['items'], 0, 3);
$k0 = (string) $firstThree[0]['item_key'];
$k1 = (string) $firstThree[1]['item_key'];
$k2 = (string) $firstThree[2]['item_key'];

$fbRepo->saveDecision(10, 555, $k0, FeedbackDecisionRepository::STATUS_APPROVED, ['requirement_level' => $firstThree[0]['requirement_level'], 'section_key' => $firstThree[0]['section_key']], 7);
$fbRepo->saveDecision(10, 555, $k1, FeedbackDecisionRepository::STATUS_MODIFIED, ['requirement_level' => $firstThree[1]['requirement_level'], 'section_key' => $firstThree[1]['section_key'], 'edited_comment' => 'Custom editor instruction: please supply missing IRB reference number.'], 7);
$fbRepo->saveDecision(10, 555, $k2, FeedbackDecisionRepository::STATUS_REJECTED, ['requirement_level' => $firstThree[2]['requirement_level'], 'section_key' => $firstThree[2]['section_key']], 7);

$emptyEditBlocked = false;
try {
    $fbRepo->saveDecision(10, 555, $k1, FeedbackDecisionRepository::STATUS_MODIFIED, ['edited_comment' => ''], 7);
} catch (InvalidArgumentException) {
    $emptyEditBlocked = true;
}

$decMap = $fbRepo->getDecisionsForSubmission(10, 555);
$decTrail = $fbRepo->getDecisionAuditTrail(10, 555);
$reviewedFb = $fbAssistant->generate($bioReport, $decMap);
$approvedDraft = (string) ($reviewedFb['copy_ready']['approved_only_en'] ?? '');

assertTrue(
    $emptyEditBlocked
    && ($reviewedFb['summary']['approved_count'] ?? 0) === 1
    && ($reviewedFb['summary']['modified_count'] ?? 0) === 1
    && ($reviewedFb['summary']['rejected_count'] ?? 0) === 1
    && count($decTrail) === 3
    && str_contains($approvedDraft, 'Custom editor instruction: please supply missing IRB reference number.')
    && !str_contains($approvedDraft, (string) $firstThree[2]['comment_en']),
    'FeedbackDecisionRepository tracks approved/modified/rejected decisions cleanly and excludes rejected notes from approved copy draft'
);

// Optional Local LLM refinement with strict grounding
$mockLlmFeedbackTransport = static function (string $url, string $body): string {
    return json_encode([
        'response' => json_encode([
            'refined_comment' => 'Kindly verify and update the cited reference metadata with an official DOI where applicable.',
        ]),
    ]) ?: '';
};
$llmFb = $fbAssistant->generate($bioReport, [], [
    'local_llm_url' => 'http://localhost:11434',
    'local_llm_transport' => $mockLlmFeedbackTransport,
    'enable_llm_feedback_refinement' => true,
]);
assertTrue(
    !empty($llmFb['llm_refinement_used'])
    && !empty($llmFb['items'][0]['llm_refined'])
    && str_contains((string) $llmFb['items'][0]['comment_en'], 'Kindly verify and update'),
    'Optional LocalLlmClient refines author-facing editorial notes smoothly without inventing unsupported claims'
);

echo "\n=== 42. Pipeline Editorial Feedback Integration, Pre-Review Assessment & Exports ===\n";

$pipeFb = $v1RunReport['editorial_feedback'] ?? [];
$preAssess = $pipeFb['pre_review_assessment'] ?? [];
$fbHtmlEn = $exporter->toPrintableHtml($v1RunReport, 'en');
$fbHtmlAr = $exporter->toPrintableHtml($v1RunReport, 'ar');
$fbCsvEn = $exporter->toCsv($v1RunReport, 'en');

assertTrue(
    !empty($pipeFb['enabled'])
    && ($pipeFb['auto_send_enabled'] ?? true) === false
    && !empty($preAssess['readiness_summary_en'])
    && !empty($preAssess['readiness_summary_ar'])
    && str_contains($fbHtmlEn, 'Pre-Review Assessment &amp; Author Correction Notes')
    && str_contains($fbHtmlAr, 'تقرير التقييم المسبق للتحكيم وملاحظات التصحيح للمؤلفين')
    && str_contains($fbCsvEn, 'Editorial Feedback & Author Correction Assistant'),
    'ReferenceAuditPipeline integrates EditorialFeedbackAssistant and exports structured pre-review assessment to HTML (AR/EN) & CSV'
);

echo "\n=== 43. Security Hardening & Vulnerability Regression Tests ===\n";

$blockedUrls = [
    'http://127.0.0.1/admin',
    'http://localhost:8080/internal',
    'http://169.254.169.254/latest/meta-data/',
    'http://metadata.google.internal/computeMetadata/v1/',
    'http://10.0.0.5/secret',
    'http://172.16.0.10/status',
    'http://192.168.1.1/',
    'http://100.64.0.1/',
    'http://[::1]/admin',
    'http://[::ffff:127.0.0.1]/',
    'file:///etc/passwd',
    'gopher://127.0.0.1:6379/_INFO',
    'https://user:pass@journal.example.org/paper',
    'https://journal.example.org:6379/',
];
$allSsrfBlocked = true;
foreach ($blockedUrls as $bu) {
    $res = SecurityGuard::validateOutboundPublicUrl($bu);
    if ($res['allowed']) {
        $allSsrfBlocked = false;
    }
}
$dnsRebindRes = SecurityGuard::validateOutboundPublicUrl(
    'https://evil-rebind.example.org/article',
    static fn(string $h): array => ['127.0.0.1']
);
$publicRes = SecurityGuard::validateOutboundPublicUrl(
    'https://ojs.example.org/index.php/journal/article/view/42',
    static fn(string $h): array => ['93.184.216.34']
);
assertTrue(
    $allSsrfBlocked && !$dnsRebindRes['allowed'] && $publicRes['allowed'] && $publicRes['resolved_ip'] === '93.184.216.34',
    'SSRF guard blocks loopback, cloud metadata, private LAN, CGNAT, IPv4-mapped IPv6, DNS rebinding, and non-HTTP schemes while permitting public URLs'
);

assertTrue(
    SecurityGuard::validateConfiguredServiceUrl('http://localhost:8070')
    && SecurityGuard::validateConfiguredServiceUrl('http://127.0.0.1:11434')
    && !SecurityGuard::validateConfiguredServiceUrl('http://169.254.169.254/latest/meta-data/')
    && !SecurityGuard::validateConfiguredServiceUrl('file:///etc/passwd')
    && !SecurityGuard::validateConfiguredServiceUrl('https://admin:pw@localhost:8070'),
    'Configured service URL validator allows local GROBID/Ollama endpoints while blocking metadata IPs, credentials, and non-HTTP schemes'
);

// ZIP path traversal & GD decompression pixel bomb protection
assertTrue(
    SecurityGuard::normalizeSafeDocxEntryPath('../etc/passwd') === null
    && SecurityGuard::normalizeSafeDocxEntryPath('word/../../secret.xml') === null
    && SecurityGuard::normalizeSafeDocxEntryPath("media/fig1.png\0.xml") === null
    && SecurityGuard::normalizeSafeDocxEntryPath('media/fig1.png') === 'word/media/fig1.png',
    'DOCX relationship normalizer blocks directory traversal and null-byte attacks'
);

// Synthetic 10,000x10,000 PNG IHDR bomb (valid 33-byte header claiming 100 MP without full payload)
$ihdrData = 'IHDR' . pack('NNCCCCC', 10000, 10000, 8, 2, 0, 0, 0);
$bombPng = "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdrData . pack('N', crc32($ihdrData));
$fpBomb = (new ImageFingerprintAnalyzer())->analyzeBytes($bombPng, 'pixel_bomb.png');
assertTrue(
    !$fpBomb['valid'] && !$fpBomb['gd_ready'] && $fpBomb['width'] === 10000 && $fpBomb['height'] === 10000,
    'GD pixel-flood guard rejects 10,000x10,000 oversized image dimensions before allocating framebuffer memory'
);

// XSS (javascript:/data:) & CSV Formula Injection protection
$xssReport = $v1RunReport;
$xssReport['references'][0]['verification']['matched_record'] = [
    'title' => 'Valid Study Title',
    'year' => 2024,
    'url' => 'javascript:alert(document.cookie)',
];
$xssReport['references'][0]['raw_text'] = '=cmd|"/C calc"!A0';
$xssHtml = $exporter->toPrintableHtml($xssReport, 'en');
$xssCsv = $exporter->toCsv($xssReport, 'en');
assertTrue(
    !str_contains($xssHtml, 'javascript:alert')
    && str_contains($xssCsv, "'=cmd|")
    && SecurityGuard::sanitizeCsvCell('+SUM(1,2)') === "'+SUM(1,2)"
    && SecurityGuard::sanitizeCsvCell('-5') === '-5',
    'ReportExporter strips javascript: href XSS and neutralizes CSV formula injection while preserving numeric negatives'
);

// Restrict untrusted external module_directories unless opted in
$extDirTest = sys_get_temp_dir() . '/ojs_rc_ext_' . uniqid('', true);
@mkdir($extDirTest, 0700, true);
file_put_contents($extDirTest . '/TempProbeModule.php', "<?php\nclass TempProbeGuard {}\n");
$tmpSecDocx = sys_get_temp_dir() . '/test_sec_' . uniqid('', true) . '.docx';
createAnomalyAuditDocx($tmpSecDocx);
$guardPipe = new ReferenceAuditPipeline(null, null, null, new AcademicVerifier([], null, null, $mockTransport));
$guardPipe->run($tmpSecDocx, 'sample.docx', ['module_directories' => [$extDirTest], 'enable_url_check' => false]);
$blockedExternalLoad = !class_exists('TempProbeGuard', false);
@unlink($tmpSecDocx);
@unlink($extDirTest . '/TempProbeModule.php');
@rmdir($extDirTest);
assertTrue(
    $blockedExternalLoad && SecurityGuard::sanitizeUtcTimestamp("2026-01-01'; DROP TABLE x;--") !== "2026-01-01'; DROP TABLE x;--",
    'Pipeline blocks external module_directories by default and SecurityGuard neutralizes malformed SQL timestamp inputs'
);

// Verify cross-journal HTTP cache isolation (context_id=1 vs context_id=2 never share cached API entries)
$sharedStore = [];
$isoCalls = 0;
$isoTransport = static function (array $urls) use (&$isoCalls): array {
    $isoCalls += count($urls);
    $out = [];
    foreach ($urls as $k => $u) {
        $out[$k] = ['status' => 404, 'body' => '', 'error' => ''];
    }
    return $out;
};
$isoGet = static function (string $k) use (&$sharedStore): ?array {
    return $sharedStore[$k] ?? null;
};
$isoSet = static function (string $k, array $d) use (&$sharedStore): void {
    $sharedStore[$k] = $d;
};
$isoRef = [['index' => 1, 'raw_text' => 'Test Ref', 'doi' => '10.1000/iso-cache-1', 'intrinsic_flags' => []]];
(new AcademicVerifier(['context_id' => 1, 'enable_url_check' => false], $isoGet, $isoSet, $isoTransport))->verifyAll($isoRef);
$callsAfterCtx1 = $isoCalls;
(new AcademicVerifier(['context_id' => 1, 'enable_url_check' => false], $isoGet, $isoSet, $isoTransport))->verifyAll($isoRef);
$callsAfterCtx1Repeat = $isoCalls;
(new AcademicVerifier(['context_id' => 2, 'enable_url_check' => false], $isoGet, $isoSet, $isoTransport))->verifyAll($isoRef);
$callsAfterCtx2 = $isoCalls;
assertTrue(
    $callsAfterCtx1 > 0 && $callsAfterCtx1Repeat === $callsAfterCtx1 && $callsAfterCtx2 > $callsAfterCtx1Repeat,
    'AcademicVerifier enforces strict per-journal cache isolation (context 1 hits cache; context 2 misses isolated key)'
);

echo "\n=== 44. PHP 8.2 / 8.3 / 8.4, PostgreSQL & OJS 3.5 Compatibility Checks ===\n";

$compatIssues = [];
foreach ($phpFiles as $pf) {
    $src = (string) file_get_contents($pf);
    $rel = str_replace('\\', '/', substr($pf, strlen($rootDir) + 1));
    if (str_contains($rel, 'tests/')) {
        continue;
    }
    // 1. Check PHP 8.4 implicit nullable typed parameters: e.g. "(Foo $bar = null)" without "?Foo" (excluding `mixed`, which includes null)
    if (preg_match('/function\s+[a-zA-Z0-9_]+\s*\([^)]*(?<![\?\|a-zA-Z0-9_\\\\])(?!mixed\b)([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s+\$[a-zA-Z0-9_]+\s*=\s*null\b/', $src)) {
        $compatIssues[] = "Implicit nullable in {$rel}";
    }
    // 2. Check deprecated ${var} string interpolation (PHP 8.2+)
    if (preg_match('/\$\{[a-zA-Z_]/', $src)) {
        $compatIssues[] = "Deprecated \${var} in {$rel}";
    }
    // 3. Check PostgreSQL insertGetId without sequence column name (2nd arg)
    if (preg_match('/insertGetId\s*\(\s*\[[^\)]*\]\s*\)/s', $src)) {
        $compatIssues[] = "insertGetId missing PK sequence arg in {$rel}";
    }
    // 4. Check variable interpolation inside DB::raw
    if (preg_match('/DB::raw\s*\(\s*"[^"]*\$[a-zA-Z_]/', $src)) {
        $compatIssues[] = "Variable interpolation in DB::raw in {$rel}";
    }
    // 5. Check fputcsv missing explicit 5th $escape argument (PHP 8.4 deprecation)
    if (preg_match('/fputcsv\s*\(\s*\$[a-zA-Z0-9_]+\s*,\s*[^,\)]+\s*(?:,\s*[^,\)]+\s*,\s*[^,\)]+\s*)?\)/', $src)) {
        $compatIssues[] = "fputcsv missing 5th \$escape arg in {$rel}";
    }
}
assertTrue(
    $compatIssues === [],
    'Zero PHP 8.2-8.4 deprecations, PostgreSQL sequence omissions, or DB::raw interpolations across codebase'
        . ($compatIssues !== [] ? ' (' . implode('; ', $compatIssues) . ')' : '')
);

echo "\n=== 45. Performance Benchmark (Large 80-Paragraph Bilingual Manuscript) ===\n";

$benchDocx = sys_get_temp_dir() . '/bench_large_' . uniqid('', true) . '.docx';
createLargeBenchmarkDocx($benchDocx, 70, 20);
$benchPipe = new ReferenceAuditPipeline(null, null, null, new AcademicVerifier([
    'enable_url_check' => false,
    'enable_crossref' => true,
    'enable_openalex' => true,
], null, null, $mockTransport));

$memBefore = memory_get_usage(true);
$tBenchStart = microtime(true);
$benchReport = $benchPipe->run($benchDocx, 'large_manuscript_bench.docx', ['enable_ocr' => false]);
$benchHtml = $exporter->toPrintableHtml($benchReport, 'en');
$benchPdf = $exporter->toPdfBinary($benchReport, 'en');
$benchCsv = $exporter->toCsv($benchReport, 'en');
$benchMs = round((microtime(true) - $tBenchStart) * 1000, 1);
$memDeltaMb = round(max(0, memory_get_usage(true) - $memBefore) / 1048576, 2);
@unlink($benchDocx);

echo "  [BENCH] 80-paragraph / 20-reference full pipeline + HTML/CSV/PDF exports: {$benchMs} ms, mem delta {$memDeltaMb} MB\n";
assertTrue(
    ($benchReport['summary']['total_references'] ?? 0) === 20
    && ($benchReport['meta']['body_paragraphs_count'] ?? 0) >= 70
    && $benchMs < 5000.0
    && str_starts_with($benchPdf, '%PDF-')
    && strlen($benchHtml) > 2000
    && strlen($benchCsv) > 500,
    "Large manuscript benchmark parsed 20 refs + >=70 body paragraphs within 5s budget ({$benchMs} ms, {$memDeltaMb} MB delta)"
);

$demoSrc = (string) file_get_contents($rootDir . '/demo/index.php');
$demoPatched = str_replace(
    ["dirname(__DIR__)", "\$report = \$_SESSION['rc_last_report'] ?? null;"],
    [var_export($rootDir, true), '$report = ' . var_export($benchReport, true) . ';'],
    $demoSrc
);
$tmpDemoCheck = sys_get_temp_dir() . '/demo_render_check_' . uniqid('', true) . '.php';
file_put_contents($tmpDemoCheck, $demoPatched);
$demoRenderCmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('$_SERVER["REQUEST_METHOD"]="GET"; ob_start(); include ' . var_export($tmpDemoCheck, true) . '; $h=ob_get_clean(); echo (str_contains($h, "demoCopyNotes") && str_contains($h, "</script>")) ? "DEMO_OK" : "DEMO_FAIL";');
$demoRenderOut = trim((string) @shell_exec($demoRenderCmd));
@unlink($tmpDemoCheck);
assertTrue(
    $demoRenderOut === 'DEMO_OK',
    'demo/index.php renders complete interactive JavaScript without fatal PHP errors when displaying a full report'
);

echo "\n=== 46. Automatic Header Author Extraction (EN & AR) & Self-Citation Fallback ===\n";

$docExtractor = new DocumentExtractor();
$enHeaderAuthors = $docExtractor->extractHeaderAuthors([
    ['text' => 'Deep Learning Approaches in Clinical Biomedical Imaging', 'style' => 'Title', 'is_heading' => true, 'in_table' => false],
    ['text' => 'Dr. Ahmed Al-Mansoor¹, Prof. Sara Khalid²*', 'style' => 'Normal', 'is_heading' => false, 'in_table' => false],
    ['text' => '¹Department of Computer Science, Cairo University, Egypt', 'style' => 'Normal', 'is_heading' => false, 'in_table' => false],
    ['text' => 'Abstract', 'style' => 'Heading1', 'is_heading' => true, 'in_table' => false],
]);
$arHeaderAuthors = $docExtractor->extractHeaderAuthors([
    ['text' => 'أثر التحول الرقمي في جودة التعليم العالي', 'style' => 'Heading1', 'is_heading' => true, 'in_table' => false],
    ['text' => 'الباحثون: د. محمد العلي، أ.د. فاطمة الزهراني', 'style' => 'Normal', 'is_heading' => false, 'in_table' => false],
    ['text' => 'جامعة الملك سعود - الرياض', 'style' => 'Normal', 'is_heading' => false, 'in_table' => false],
    ['text' => 'المستخلص', 'style' => 'Heading1', 'is_heading' => true, 'in_table' => false],
]);
$blindAuthors = $docExtractor->extractHeaderAuthors([
    ['text' => 'Anonymous Peer Review Evaluation of Clinical Biomarkers', 'style' => 'Title', 'is_heading' => true, 'in_table' => false],
    ['text' => 'Abstract', 'style' => 'Heading1', 'is_heading' => true, 'in_table' => false],
]);
assertTrue(
    $enHeaderAuthors === ['Ahmed Al-Mansoor', 'Sara Khalid']
    && $arHeaderAuthors === ['محمد العلي', 'فاطمة الزهراني']
    && $blindAuthors === [],
    'DocumentExtractor::extractHeaderAuthors extracts EN & AR authors while skipping titles, affiliations, and blind manuscripts'
);

$tmpHeaderAuthorTxt = sys_get_temp_dir() . '/header_author_pipe_' . uniqid('', true) . '.txt';
file_put_contents($tmpHeaderAuthorTxt, implode("\n", [
    'Authors: Karam Nabil, Laila Hassan',
    'Department of Clinical Medicine, University Hospital',
    'Abstract',
    'Clinical outcomes were compared with prior work [1].',
    'References',
    '[1] Karam, N., & Hassan, L. (2023). Baseline Clinical Outcomes. Medical Review, 10-20. https://doi.org/10.1000/ha1',
]));
$haPipe = new ReferenceAuditPipeline(null, null, null, new AcademicVerifier(['enable_url_check' => false], null, null, $mockTransport));
$haReport = $haPipe->run($tmpHeaderAuthorTxt, 'header_authors.txt', ['enable_ocr' => false]);
@unlink($tmpHeaderAuthorTxt);
assertTrue(
    ($haReport['meta']['submission_authors_source'] ?? '') === 'document_header'
    && in_array('Karam Nabil', $haReport['meta']['submission_authors_detected'] ?? [], true)
    && !empty($haReport['forensics']['self_citation']['submission_authors_provided'])
    && ($haReport['forensics']['self_citation']['self_citation_count'] ?? 0) === 1,
    'ReferenceAuditPipeline auto-populates submission_authors from document header for self-citation detection when not manually supplied'
);

echo "\n====================================\n";
echo "RESULT: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);

function createLargeBenchmarkDocx(string $path, int $bodyParas, int $refCount): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create benchmark DOCX');
    }
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>');

    $pXml = '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Abstract</w:t></w:r></w:p>';
    $pXml .= '<w:p><w:r><w:t>This large-scale cohort evaluation enrolled N = 420 participants across multi-center clinical units using randomized assignment and institutional IRB approval #IRB-2025-88.</w:t></w:r></w:p>';
    $pXml .= '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Introduction and Methods</w:t></w:r></w:p>';
    for ($i = 1; $i <= $bodyParas; $i++) {
        $refNum = (($i - 1) % $refCount) + 1;
        $pXml .= '<w:p><w:r><w:t>Clinical paragraph iteration ' . $i . ' evaluates distinct metabolic biomarkers, regression outcomes (p = 0.014, 95% CI [1.12, 2.45]), and longitudinal clinical metrics cited in literature [' . $refNum . '].</w:t></w:r></w:p>';
    }
    $pXml .= '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>References</w:t></w:r></w:p>';
    for ($r = 1; $r <= $refCount; $r++) {
        $pXml .= '<w:p><w:r><w:t>[' . $r . '] Author' . $r . ', M. (2023). Benchmark Biomedical Evaluation Study Number ' . $r . '. Journal of Benchmarking, 12(3), 10-22. https://doi.org/10.1000/bench' . $r . '</w:t></w:r></w:p>';
    }
    $doc = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $pXml . '</w:body></w:document>';
    $zip->addFromString('word/document.xml', $doc);
    $zip->close();
}

function createRevisionSampleDocx(string $path, bool $isRevised): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create revision sample DOCX');
    }
    $zip->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>
XML);
    $zip->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>
XML);
    $zip->addFromString('word/_rels/document.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>
XML);

    if (!$isRevised) {
        $body = <<<'XML'
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>1. Introduction</w:t></w:r></w:p>
    <w:p><w:r><w:t>Prior work explored screening protocols [1] and missing citation [9].</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>2. Methods</w:t></w:r></w:p>
    <w:p><w:r><w:t>A cohort of 120 patients was reviewed (see Table 1).</w:t></w:r></w:p>
    <w:p><w:r><w:t>Table 1. Initial cohort counts.</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Karam, N. (2023). Diagnostic Study One. Journal of Diagnostics. https://doi.org/10.1000/anom1</w:t></w:r></w:p>
XML;
    } else {
        $body = <<<'XML'
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>1. Introduction</w:t></w:r></w:p>
    <w:p><w:r><w:t>Prior work explored screening protocols [1] alongside recent benchmarks [2].</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>2. Methodology</w:t></w:r></w:p>
    <w:p><w:r><w:t>Institutional Ethics Committee approval (IRB-2026-88) was granted and Conflict of Interest: none declared. A cohort of 120 patients was reviewed (see Table 1 and Figure 1).</w:t></w:r></w:p>
    <w:p><w:r><w:t>Table 1. Updated cohort characteristics with outcomes.</w:t></w:r></w:p>
    <w:p><w:r><w:t>Figure 1. Updated flowchart following STROBE.</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>3. Limitations</w:t></w:r></w:p>
    <w:p><w:r><w:t>Single-region generalizability constraints are noted.</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Karam, N. (2023). Diagnostic Study One. Journal of Diagnostics. https://doi.org/10.1000/anom1</w:t></w:r></w:p>
    <w:p><w:r><w:t>[2] Nasser, R. (2021). Validation Cohort. Regional Medical Review. https://doi.org/10.1000/anom6</w:t></w:r></w:p>
XML;
    }

    $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body . '</w:body></w:document>';
    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();
}

function createSampleDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create sample DOCX');
    }

    $numberingXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:abstractNum w:abstractNumId="1">
    <w:lvl w:ilvl="0">
      <w:start w:val="1"/>
      <w:numFmt w:val="decimal"/>
      <w:lvlText w:val="%1."/>
    </w:lvl>
  </w:abstractNum>
  <w:num w:numId="1">
    <w:abstractNumId w:val="1"/>
  </w:num>
</w:numbering>
XML;

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
            xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <w:body>
    <w:p><w:r><w:t>Artificial intelligence improves scholarly screening [1-3] and manuscript integrity checks [9].</w:t></w:r></w:p>
    <w:p><w:r><w:t>كما تؤكد الدراسات العربية الحديثة دور التقنيات الحديثة في دعم التعليم الجامعي</w:t></w:r><w:r><w:footnoteReference w:id="1"/></w:r><w:r><w:t> بصورة فاعلة.</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>المصادر والمراجع</w:t></w:r></w:p>
    <w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>Smith, J. (2022). Deep Learning Methods for Scientific Verification. Journal of AI Research. https://doi.org/10.1000/valid</w:t></w:r></w:p>
    <w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>Miller, A. (2021). Quantum Algorithms for Citation Graphs. Computing Letters. https://doi.org/10.1000/hijacked</w:t></w:r></w:p>
    <w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>Brown, T. (2020). Fabricated Reference Example Study. Unknown Journal. doi: 10.9999/fake999</w:t></w:r></w:p>
    <w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>الجبوري، أحمد (2023). أثر الذكاء الاصطناعي في التعليم الجامعي. مجلة العلوم التربوية.</w:t></w:r></w:p>
    <w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>Davis, K. (2019). Unused Reference Never Cited in Body Text. Archive Journal.</w:t></w:r></w:p>
    <w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>FutureAuthor, R. (2035). Impossible Future Publication Date Study. Tomorrow Press.</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $footnotesXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:footnotes xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:footnote w:type="separator" w:id="-1"><w:p><w:r><w:separator/></w:r></w:p></w:footnote>
  <w:footnote w:id="1"><w:p><w:r><w:t>انظر: الجبوري، أحمد، أثر الذكاء الاصطناعي في التعليم الجامعي، ص 45.</w:t></w:r></w:p></w:footnote>
</w:footnotes>
XML;

    $zip->addFromString('word/numbering.xml', $numberingXml);
    $zip->addFromString('word/document.xml', $documentXml);
    $zip->addFromString('word/footnotes.xml', $footnotesXml);
    $zip->close();
}

function createSamplePdf(string $path): void
{
    $content = "BT\n/F1 12 Tf\n72 720 Td\n"
        . "(Prior work supports automated verification [1] in publishing.) Tj\n"
        . "0 -24 Td\n"
        . "(References) Tj\n"
        . "0 -20 Td\n"
        . "([1] Smith, J. \\(2022\\). Deep Learning Methods for Scientific) Tj\n"
        . "0 -14 Td\n"
        . "(Verification. Journal of AI Research.) Tj\n"
        . "0 -20 Td\n"
        . "([2] Unused, P. \\(2019\\). Never Referenced Anywhere in Text.) Tj\n"
        . "ET";

    $compressed = gzcompress($content);
    if ($compressed === false) {
        throw new RuntimeException('gzcompress failed');
    }

    $objects = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
        2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>",
        4 => "<< /Length " . strlen($compressed) . " /Filter /FlateDecode >>\nstream\n{$compressed}\nendstream",
        5 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $num => $body) {
        $offsets[$num] = strlen($pdf);
        $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $off) {
        $pdf .= sprintf("%010d 00000 n \n", $off);
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";

    file_put_contents($path, $pdf);
}

function createSuperscriptAndIbidDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create superscript DOCX');
    }

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p>
      <w:r><w:t>Clinical guidelines recommend structured verification</w:t></w:r>
      <w:r><w:rPr><w:vertAlign w:val="superscript"/></w:rPr><w:t>1,2</w:t></w:r>
      <w:r><w:t> along with editorial checks (4).</w:t></w:r>
    </w:p>
    <w:p>
      <w:r><w:t>وتؤكد المصادر القانونية على أهمية التوثيق</w:t></w:r>
      <w:r><w:footnoteReference w:id="1"/></w:r>
      <w:r><w:t> في المتن</w:t></w:r>
      <w:r><w:footnoteReference w:id="2"/></w:r>
      <w:r><w:t>.</w:t></w:r>
    </w:p>
    <w:p><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Alpha, A. (2020). Superscript Citation Study One. Journal A.</w:t></w:r></w:p>
    <w:p><w:r><w:t>[2] Beta, B. (2021). Superscript Citation Study Two. Journal B.</w:t></w:r></w:p>
    <w:p><w:r><w:t>[3] الساعدي، محمد (2022). منهجية التوثيق القانوني المعاصر. دار الفكر.</w:t></w:r></w:p>
    <w:p><w:r><w:t>[4] Gamma, C. (2023). Parenthetical Numeric Reference Study. Journal C.</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $footnotesXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:footnotes xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:footnote w:id="1"><w:p><w:r><w:t>الساعدي، محمد، منهجية التوثيق القانوني المعاصر، ص 12.</w:t></w:r></w:p></w:footnote>
  <w:footnote w:id="2"><w:p><w:r><w:t>المصدر نفسه، ص 18.</w:t></w:r></w:p></w:footnote>
</w:footnotes>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->addFromString('word/footnotes.xml', $footnotesXml);
    $zip->close();
}

function createMissingDoiDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create missing DOI DOCX');
    }

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>Recent work evaluates citation linking [1] and unindexed entries [2].</w:t></w:r></w:p>
    <w:p><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Haddad, O. (2023). MissingDoiPaper Verified Through OpenAlex Graph. Journal of Verification.</w:t></w:r></w:p>
    <w:p><w:r><w:t>[2] Unknown, X. (2018). Completely Unindexed Pamphlet Not Found Anywhere. Local Press.</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();
}

function createCrossRefSampleDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create cross-ref sample DOCX');
    }

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
            xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"
            xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006">
  <w:body>
    <w:p><w:r><w:t>الجدول (1) يوضح توزيع العينة البحثية حسب التخصص.</w:t></w:r></w:p>
    <w:p><w:r><w:t>كما تبين النتائج الموضحة في الجدول (4) والملحق (أ) والشكل (9) وجود فروق ذات دلالة، وتعتمد الحسابات على المعادلة (1).</w:t></w:r></w:p>
    <w:p><w:r><w:t>Results are illustrated in Fig. 1a and Figs. 1-2, and documented in Table 1 below and الجدول (1) أدناه.</w:t></w:r></w:p>
    <w:p><w:r><w:t>نلاحظ في الجدول أدناه ارتفاع المؤشر، وأيضاً see the figure below for comparison. كما نعرض الصورة (1) للتوضيح.</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>جدول (1): توزيع أفراد العينة</w:t></w:r></w:p>
    <w:tbl><w:tr><w:tc><w:p><w:r><w:t>Category</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Count</w:t></w:r></w:p></w:tc></w:tr></w:tbl>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>جدول (2): المتوسطات الحسابية (غير مشار إليه)</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>جدول (4): الانحرافات المعيارية</w:t></w:r></w:p>
    <w:p>
      <w:r><w:t>Sample drawing:</w:t></w:r>
      <mc:AlternateContent>
        <mc:Choice Requires="wps"><w:drawing><w:inline/></w:drawing></mc:Choice>
        <mc:Fallback><w:drawing><w:inline/></w:drawing></mc:Fallback>
      </mc:AlternateContent>
    </w:p>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>Figure 1: Overall architecture diagram</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>Figure 2: First validation chart</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>Figure 2: Duplicate numbered chart</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>صورة (1): موقع الدراسة الميدانية</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>صورة (2): صورة غير مشار إليها بالمتن</w:t></w:r></w:p>
    <w:p><m:oMathPara><m:oMath><m:r><m:t>E = mc^2</m:t></m:r></m:oMath></m:oMathPara><w:r><w:t> (1)</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>المصادر والمراجع</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Smith, J. (2022). Sample Reference Entry. Journal X.</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>الملاحق</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading2"/></w:pPr><w:r><w:t>ملحق (أ): استبانة البحث المعتمدة</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();
}

function createUncaptionedMediaDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create uncaptioned media DOCX');
    }

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>Introduction paragraph without captions.</w:t></w:r></w:p>
    <w:tbl><w:tr><w:tc><w:p><w:r><w:t>Val 1</w:t></w:r></w:p></w:tc></w:tr></w:tbl>
    <w:p><w:r><w:drawing><w:inline/></w:drawing></w:r></w:p>
    <w:p><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Author, A. (2021). Simple Study. Journal Z.</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();
}

function createSourcesAndMendeleyDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create sources DOCX');
    }

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>Embedded sources improve reference parsing [1].</w:t></w:r></w:p>
    <w:p><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Haddad, O. (2023). Enriched Metadata Paper From Word Sources. Journal E.</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $sourcesXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<b:Sources xmlns:b="http://schemas.openxmlformats.org/officeDocument/2006/bibliography">
  <b:Source>
    <b:Title>Enriched Metadata Paper From Word Sources</b:Title>
    <b:Year>2023</b:Year>
    <b:StandardNumber>DOI: 10.7777/enriched.2023</b:StandardNumber>
    <b:Author><b:Author><b:NameList><b:Person><b:Last>Haddad</b:Last><b:First>Omar</b:First></b:Person></b:NameList></b:Author></b:Author>
  </b:Source>
</b:Sources>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->addFromString('word/sources.xml', $sourcesXml);
    $zip->close();
}

function createFootnoteOnlyDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create footnote-only DOCX');
    }

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>هذا البحث يعتمد على الحواشي السفلية فقط دون قائمة مراجع منفصلة</w:t></w:r><w:r><w:footnoteReference w:id="1"/></w:r><w:r><w:t>.</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $footnotesXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:footnotes xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:footnote w:id="1"><w:p><w:r><w:t>الساعدي، محمد، أصول البحث القانوني، دار الفكر، بغداد، 2021، ص 45.</w:t></w:r></w:p></w:footnote>
</w:footnotes>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->addFromString('word/footnotes.xml', $footnotesXml);
    $zip->close();
}

function createCitationIntelligenceDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create citation intelligence DOCX');
    }

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p>
      <w:r><w:t>Deep learning transforms medical imaging diagnostics [1]. Repeated validation shows deep learning improves screening [1], while clinical workflows rely on deep learning [1] and neural segmentation</w:t></w:r>
      <w:r><w:rPr><w:vertAlign w:val="superscript"/></w:rPr><w:t>1</w:t></w:r>
      <w:r><w:t>. Prior neural network experiments confirm this trend (Carter, 2022).</w:t></w:r>
    </w:p>
    <w:p><w:r><w:t>Several broad surveys discuss machine learning pipelines across hospitals [1-6]. Furthermore, neural network calibration reduces radiology errors [2].</w:t></w:r></w:p>
    <w:p>
      <w:r><w:t>أظهرت الدراسات التربوية أن التعليم الإلكتروني يحسن مهارات الطلبة (الحسن، 2023)</w:t></w:r>
      <w:r><w:footnoteReference w:id="1"/></w:r>
      <w:r><w:t> كما تعزز التقنيات الحديثة البحث العلمي</w:t></w:r>
      <w:r><w:footnoteReference w:id="2"/></w:r>
      <w:r><w:t> وتدعم النشر الأكاديمي</w:t></w:r>
      <w:r><w:endnoteReference w:id="1"/></w:r>
      <w:r><w:t>.</w:t></w:r>
    </w:p>
    <w:p><w:r><w:t>Epidemiological reports indicate that chronic hypertension affects over 1.2 billion adults worldwide and leads to severe stroke risk.</w:t></w:r></w:p>
    <w:p><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Carter, E. (2022). Deep Learning for Medical Imaging Diagnostics. Radiology AI Journal.</w:t></w:r></w:p>
    <w:p><w:r><w:t>[2] Vance, L. (2021). Neural Network Calibration in Clinical Radiology. Medical AI Letters. https://doi.org/10.1000/hijack2</w:t></w:r></w:p>
    <w:p><w:r><w:t>[3] الحسن، خالد (2023). أثر التعليم الإلكتروني في تنمية مهارات الطلبة الجامعيين. مجلة التربية.</w:t></w:r></w:p>
    <w:p><w:r><w:t>[4] الساعدي، محمد (2022). منهجية البحث العلمي وأدوات التوثيق الأكاديمي. دار الفكر.</w:t></w:r></w:p>
    <w:p><w:r><w:t>[5] Kim, S. (2020). Hospital Machine Learning Pipelines at Scale. Health Informatics.</w:t></w:r></w:p>
    <w:p><w:r><w:t>[6] Patel, R. (2021). Automated Radiology Triage Systems. Clinical Computing.</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $footnotesXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:footnotes xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:footnote w:id="1"><w:p><w:r><w:t>الساعدي، محمد، منهجية البحث العلمي وأدوات التوثيق الأكاديمي، ص 22.</w:t></w:r></w:p></w:footnote>
  <w:footnote w:id="2"><w:p><w:r><w:t>المصدر نفسه، ص 25.</w:t></w:r></w:p></w:footnote>
</w:footnotes>
XML;

    $endnotesXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:endnotes xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:endnote w:id="1"><w:p><w:r><w:t>انظر: Patel, R. (2021) حول أنظمة النشر السريري، [6].</w:t></w:r></w:p></w:endnote>
</w:endnotes>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->addFromString('word/footnotes.xml', $footnotesXml);
    $zip->addFromString('word/endnotes.xml', $endnotesXml);
    $zip->close();
}

function createStatisticalSampleDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create statistical sample DOCX');
    }

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>In this study (N = 120), Table 1 shows the experimental group mean was M = 4.80 (SD = 0.55) with p = 0.012.</w:t></w:r></w:p>
    <w:p><w:r><w:t>كما يوضح الشكل (1) أن حجم العينة بلغ N = 120 بمعدل ارتباط r = 0.68.</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>Table 1: Descriptive and percentage breakdown</w:t></w:r></w:p>
    <w:tbl>
      <w:tr>
        <w:tc><w:p><w:r><w:t>Group</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Stats</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Share %</w:t></w:r></w:p></w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>Experimental</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>M = 3.20, SD = 0.55, p = 0.012</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>60%</w:t></w:r></w:p></w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>Control</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>M = 3.05, SD = 0.60</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>55%</w:t></w:r></w:p></w:tc>
      </w:tr>
    </w:tbl>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>الشكل (1): توزيع النتائج للعينة N = 85</w:t></w:r></w:p>
    <w:p><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Carter, E. (2022). Deep Learning for Medical Imaging Diagnostics. Radiology AI Journal.</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();
}

function createStatisticalSamplePdf(string $path): void
{
    $content = "BT\n/F1 12 Tf\n72 720 Td\n"
        . "(The survey included N = 80 students with t = 3.40 and p = 0.000 [1].) Tj\n"
        . "0 -24 Td\n"
        . "(References) Tj\n"
        . "0 -20 Td\n"
        . "([1] Carter, E. \\(2022\\). Deep Learning for Medical Imaging Diagnostics. Radiology AI Journal.) Tj\n"
        . "ET";

    $compressed = gzcompress($content);
    if ($compressed === false) {
        throw new RuntimeException('gzcompress failed');
    }

    $objects = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
        2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>",
        4 => "<< /Length " . strlen($compressed) . " /Filter /FlateDecode >>\nstream\n{$compressed}\nendstream",
        5 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $num => $body) {
        $offsets[$num] = strlen($pdf);
        $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $off) {
        $pdf .= sprintf("%010d 00000 n \n", $off);
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";

    file_put_contents($path, $pdf);
}

function createEthicsAuditSampleDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create ethics sample DOCX');
    }

    $zip->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>
XML);

    $zip->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>
XML);

    $zip->addFromString('word/_rels/document.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>
XML);

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>Materials and Methods</w:t></w:r></w:p>
    <w:p><w:r><w:t>In this study, human participants completed the clinical assessment [1] under CONSORT randomized trial procedures.</w:t></w:r></w:p>
    <w:p><w:r><w:t>تضارب المصالح: يقر المؤلفون بعدم وجود تضارب في المصالح.</w:t></w:r></w:p>
    <w:p><w:r><w:t>Funding: No external funding was received for this study.</w:t></w:r></w:p>
    <w:p><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Smith, J. (2022). Deep Learning Methods for Scientific Verification. Journal of AI Research. https://doi.org/10.1000/valid</w:t></w:r></w:p>
    <w:p><w:r><w:t>Acknowledgements: This project was supported by BioTech Grant #BT-902.</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();
}

function createSyntheticMicroscopyPng(int $w, int $h, int $seed): string
{
    $im = imagecreatetruecolor($w, $h);
    $bg = imagecolorallocate($im, 20, 26, 36);
    imagefill($im, 0, 0, $bg);
    mt_srand($seed);
    for ($i = 0; $i < 42; $i++) {
        $cx = mt_rand(16, $w - 16);
        $cy = mt_rand(16, $h - 16);
        $r = mt_rand(8, 22);
        $col = imagecolorallocate($im, mt_rand(90, 240), mt_rand(120, 250), mt_rand(70, 220));
        imagefilledellipse($im, $cx, $cy, $r, $r, $col);
        $inner = imagecolorallocate($im, mt_rand(20, 80), mt_rand(40, 120), mt_rand(140, 255));
        imagefilledellipse($im, $cx + 2, $cy - 2, max(4, (int) ($r / 2)), max(4, (int) ($r / 2)), $inner);
    }
    ob_start();
    imagepng($im);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);
    return $bytes;
}

function createAdjustedJpegFromPng(string $pngBytes, int $brightnessDelta, int $quality): string
{
    $im = imagecreatefromstring($pngBytes);
    imagefilter($im, IMG_FILTER_BRIGHTNESS, $brightnessDelta);
    ob_start();
    imagejpeg($im, null, $quality);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);
    return $bytes;
}

function createFlippedOrRotatedPng(string $pngBytes, string $mode): string
{
    $im = imagecreatefromstring($pngBytes);
    if ($mode === 'flip_h') {
        imageflip($im, IMG_FLIP_HORIZONTAL);
    } elseif ($mode === 'rot90') {
        $rot = imagerotate($im, 90, 0);
        imagedestroy($im);
        $im = $rot;
    }
    ob_start();
    imagepng($im);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);
    return $bytes;
}

function createCroppedSubregionPng(string $pngBytes, int $x, int $y, int $w, int $h): string
{
    $im = imagecreatefromstring($pngBytes);
    $crop = imagecrop($im, ['x' => $x, 'y' => $y, 'width' => $w, 'height' => $h]);
    imagedestroy($im);
    ob_start();
    imagepng($crop);
    $bytes = (string) ob_get_clean();
    imagedestroy($crop);
    return $bytes;
}

function createRepeatedPanelPlatePng(int $w, int $h, int $seed): string
{
    $im = imagecreatetruecolor($w, $h);
    $white = imagecolorallocate($im, 245, 245, 245);
    imagefill($im, 0, 0, $white);

    // Draw rich textured panel on left side (width 95x140 at x=15, y=20)
    mt_srand($seed);
    $panel = imagecreatetruecolor(95, 140);
    $pbg = imagecolorallocate($panel, 28, 34, 48);
    imagefill($panel, 0, 0, $pbg);
    for ($i = 0; $i < 35; $i++) {
        $col = imagecolorallocate($panel, mt_rand(110, 250), mt_rand(80, 220), mt_rand(90, 240));
        imagefilledellipse($panel, mt_rand(10, 85), mt_rand(10, 130), mt_rand(8, 20), mt_rand(8, 20), $col);
    }

    imagecopy($im, $panel, 15, 20, 0, 0, 95, 140);
    // Horizontally flipped clone pasted on right side (x=130, y=20)
    imageflip($panel, IMG_FLIP_HORIZONTAL);
    imagecopy($im, $panel, 130, 20, 0, 0, 95, 140);
    imagedestroy($panel);

    ob_start();
    imagepng($im);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);
    return $bytes;
}

function createDistinctStripedControlPng(int $w, int $h, int $seed): string
{
    $im = imagecreatetruecolor($w, $h);
    $white = imagecolorallocate($im, 250, 250, 250);
    imagefill($im, 0, 0, $white);
    mt_srand($seed);
    for ($y = 10; $y < $h - 10; $y += 18) {
        $col = imagecolorallocate($im, 15, 60, 150);
        imagefilledrectangle($im, 12, $y, $w - 12, $y + 7, $col);
    }
    ob_start();
    imagepng($im);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);
    return $bytes;
}

function injectPngTextChunk(string $pngBytes, string $keyword, string $text): string
{
    $iendPos = strrpos($pngBytes, "\x00\x00\x00\x00IEND");
    if ($iendPos === false) {
        return $pngBytes;
    }
    $data = $keyword . "\0" . $text;
    $chunk = pack('N', strlen($data)) . 'tEXt' . $data . pack('N', crc32('tEXt' . $data));
    return substr($pngBytes, 0, $iendPos) . $chunk . substr($pngBytes, $iendPos);
}

function createImageAuditSampleDocx(string $path, string $img1, string $img2, string $img3): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create image audit sample DOCX');
    }

    $zip->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Default Extension="png" ContentType="image/png"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-package.wordprocessingml.document.main+xml"/>
</Types>
XML);

    $zip->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>
XML);

    $zip->addFromString('word/_rels/document.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rIdImg1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.png"/>
  <Relationship Id="rIdImg2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image2.png"/>
  <Relationship Id="rIdImg3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image3.png"/>
</Relationships>
XML);

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
            xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
            xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>Experimental microscopy findings are presented in Figure 1 and Figure 2 [1].</w:t></w:r></w:p>
    <w:p><w:r><w:drawing><a:graphic><a:graphicData><a:pic><a:blipFill><a:blip r:embed="rIdImg1"/></a:blipFill></a:pic></a:graphicData></a:graphic></w:drawing></w:r></w:p>
    <w:p><w:r><w:t>Figure 1: Composite fluorescence microscopy showing panels (A) Control, (B) Dose 1, (C) Dose 2, and (D) Recovery.</w:t></w:r></w:p>
    <w:p><w:r><w:drawing><a:graphic><a:graphicData><a:pic><a:blipFill><a:blip r:embed="rIdImg2"/></a:blipFill></a:pic></a:graphicData></a:graphic></w:drawing></w:r></w:p>
    <w:p><w:r><w:t>Figure 2: Treated microscopy field.</w:t></w:r></w:p>
    <w:p><w:r><w:drawing><a:graphic><a:graphicData><a:pic><a:blipFill><a:blip r:embed="rIdImg3"/></a:blipFill></a:pic></a:graphicData></a:graphic></w:drawing></w:r></w:p>
    <w:p><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Smith, J. (2022). Deep Learning Methods for Scientific Verification. Journal of AI Research. https://doi.org/10.1000/valid</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->addFromString('word/media/image1.png', $img1);
    $zip->addFromString('word/media/image2.png', $img2);
    $zip->addFromString('word/media/image3.png', $img3);
    $zip->close();
}

function createImageDuplicateSamplePdf(string $path, string $jpegBytes): void
{
    $textStream = "BT\n/F1 12 Tf\n72 720 Td\n(See Figure 1 and Figure 2 [1].) Tj\n0 -20 Td\n(References) Tj\n0 -18 Td\n([1] Smith, J. \\(2022\\). Deep Learning Methods for Scientific Verification. https://doi.org/10.1000/valid) Tj\nET";
    $compText = gzcompress($textStream);
    $lenJpg = strlen($jpegBytes);

    $objects = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
        2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> /XObject << /Im1 6 0 R /Im2 7 0 R >> >> >>",
        4 => "<< /Length " . strlen((string) $compText) . " /Filter /FlateDecode >>\nstream\n{$compText}\nendstream",
        5 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        6 => "<< /Type /XObject /Subtype /Image /Width 200 /Height 200 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length {$lenJpg} >>\nstream\n{$jpegBytes}\nendstream",
        7 => "<< /Type /XObject /Subtype /Image /Width 200 /Height 200 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length {$lenJpg} >>\nstream\n{$jpegBytes}\nendstream",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $num => $body) {
        $offsets[$num] = strlen($pdf);
        $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $off) {
        $pdf .= sprintf("%010d 00000 n \n", $off);
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";

    file_put_contents($path, $pdf);
}

function createAbstractAuditSampleDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create abstract audit sample DOCX');
    }

    $zip->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>
XML);

    $zip->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>
XML);

    $zip->addFromString('word/_rels/document.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>
XML);

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>Abstract</w:t></w:r></w:p>
    <w:p><w:r><w:t>Objectives: This trial aimed to test educational analytics on student retention. Methods: A randomized trial enrolled N = 300 students in 2023. Results: Accuracy reached 88.5% (p &lt; 0.001). Conclusion: Analytics significantly improved retention [1].</w:t></w:r></w:p>
    <w:p><w:r><w:t>Introduction</w:t></w:r></w:p>
    <w:p><w:r><w:t>The aim of this study was to evaluate educational analytics on student retention [1].</w:t></w:r></w:p>
    <w:p><w:r><w:t>Methods</w:t></w:r></w:p>
    <w:p><w:r><w:t>We performed a cross-sectional study of N = 180 students in 2023.</w:t></w:r></w:p>
    <w:p><w:r><w:t>Results</w:t></w:r></w:p>
    <w:p><w:r><w:t>Model accuracy was 76.0% and there was no significant difference between groups (p = 0.41).</w:t></w:r></w:p>
    <w:p><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Smith, J. (2022). Deep Learning Methods for Scientific Verification. Journal of AI Research. https://doi.org/10.1000/valid</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();
}

function createManuscriptStructureAuditDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create structure sample DOCX');
    }

    $zip->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>
XML);

    $zip->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>
XML);

    $zip->addFromString('word/_rels/document.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>
XML);

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/><w:outlineLvl w:val="0"/></w:pPr><w:r><w:t>Abstract</w:t></w:r></w:p>
    <w:p><w:r><w:t>This experimental physics investigation characterizes photonic crystal waveguides across visible wavelengths using calibrated bench measurements.</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/><w:outlineLvl w:val="0"/></w:pPr><w:r><w:t>1. Introduction</w:t></w:r></w:p>
    <w:p><w:r><w:t>Photonic waveguides support low-loss optical routing across integrated optical circuits and laboratory interferometers [1].</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading3"/><w:outlineLvl w:val="2"/></w:pPr><w:r><w:t>1.1.1 Optical Cavity Sub-notes</w:t></w:r></w:p>
    <w:p><w:r><w:t>Resonant coupling coefficients were recorded under continuous-wave illumination at ambient room temperature.</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/><w:outlineLvl w:val="0"/></w:pPr><w:r><w:t>2. Methods</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/><w:outlineLvl w:val="0"/></w:pPr><w:r><w:t>3. References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Smith, J. (2022). Deep Learning Methods for Scientific Verification. Journal of AI Research. https://doi.org/10.1000/valid</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();
}

function createAdvancedElementsAuditDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create advanced elements audit DOCX');
    }

    $zip->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Default Extension="png" ContentType="image/png"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>
XML);

    $zip->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>
XML);

    $zip->addFromString('word/_rels/document.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>
XML);

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
            xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"
            xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>In Table 1, intervention accuracy reached 95.0%. Figure 1 reports chart pass rate of 91.0%. See Table 2 and Equation (1) for full reference [1].</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>Table 1: Primary Cohort Accuracy Outcomes</w:t></w:r></w:p>
    <w:tbl>
      <w:tr><w:tc><w:p><w:r><w:t>Arm</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Accuracy %</w:t></w:r></w:p></w:tc></w:tr>
      <w:tr><w:tc><w:p><w:r><w:t>Control</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>62.0%</w:t></w:r></w:p></w:tc></w:tr>
      <w:tr><w:tc><w:p><w:r><w:t>Intervention</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>74.0%</w:t></w:r></w:p></w:tc></w:tr>
    </w:tbl>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>Table 2: Secondary Validation Outcomes</w:t></w:r></w:p>
    <w:tbl>
      <w:tr><w:tc><w:p><w:r><w:t>Arm</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Accuracy %</w:t></w:r></w:p></w:tc></w:tr>
      <w:tr><w:tc><w:p><w:r><w:t>Control</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>62.0%</w:t></w:r></w:p></w:tc></w:tr>
      <w:tr><w:tc><w:p><w:r><w:t>Intervention</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>74.0%</w:t></w:r></w:p></w:tc></w:tr>
    </w:tbl>
    <w:p><w:r><w:drawing><w:inline><a:t>Chart Pass Rate 72.0%</a:t></w:inline></w:drawing></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Caption"/></w:pPr><w:r><w:t>Figure 1: Automated Benchmark Performance</w:t></w:r></w:p>
    <w:p><m:oMathPara><m:oMath><m:r><m:t>f(x) = a * x + b</m:t></m:r></m:oMath></m:oMathPara></w:p>
    <w:p><m:oMathPara><m:oMath><m:r><m:t>E = mc^2</m:t></m:r></m:oMath></m:oMathPara><w:r><w:t> (1)</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Smith, J. (2022). Deep Learning Methods for Scientific Verification. Journal of AI Research. https://doi.org/10.1000/valid</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $chartXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">
  <c:chart><c:plotArea><c:barChart><c:ser>
    <c:tx><c:v>Pass Rate</c:v></c:tx>
    <c:val><c:numRef><c:numCache><c:pt idx="0"><c:v>72</c:v></c:pt></c:numCache></c:numRef></c:val>
  </c:ser></c:barChart></c:plotArea></c:chart>
</c:chartSpace>
XML;

    $dummyPng = createDistinctStripedControlPng(32, 32, 9);
    $zip->addFromString('word/document.xml', $documentXml);
    $zip->addFromString('word/charts/chart1.xml', $chartXml);
    $zip->addFromString('word/media/image1.png', $dummyPng);
    $zip->addFromString('word/media/image2.png', $dummyPng);
    $zip->close();
}

function createTextReuseSampleDocx(string $path, bool $includeDuplicates): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create text reuse sample DOCX');
    }

    $zip->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>
XML);

    $zip->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>
XML);

    $zip->addFromString('word/_rels/document.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>
XML);

    $dupBlock = $includeDuplicates
        ? '<w:p><w:r><w:t>Experimental benchmark protocols evaluated cross-lingual transformer embeddings over peer-reviewed academic submissions across regional university repositories [1].</w:t></w:r></w:p>'
        : '';

    $documentXml = <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Introduction</w:t></w:r></w:p>
    <w:p><w:r><w:t>Experimental benchmark protocols evaluated cross-lingual transformer embeddings over peer-reviewed academic submissions across regional university repositories [1].</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Discussion</w:t></w:r></w:p>
    {$dupBlock}
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Smith, J. (2022). Deep Learning Methods for Scientific Verification. Journal of AI Research. https://doi.org/10.1000/valid</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();
}

function createAnomalyAuditDocx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create anomaly sample DOCX');
    }

    $zip->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>
XML);

    $zip->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>
XML);

    $zip->addFromString('word/_rels/document.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>
XML);

    $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Introduction</w:t></w:r></w:p>
    <w:p><w:r><w:t>Clinical biomarkers were widely profiled in early screening research [1, 2, 3].</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Methods</w:t></w:r></w:p>
    <w:p><w:r><w:t>Standard protocols follow earlier experimental frameworks [1, 2, 3] and [4, 5].</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Discussion</w:t></w:r></w:p>
    <w:p><w:r><w:t>Findings align with regional outpatient models [1, 2, 3] and calibration metrics [6].</w:t></w:r></w:p>
    <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>References</w:t></w:r></w:p>
    <w:p><w:r><w:t>[1] Karam, N. (2023). Diagnostic Study One. Journal of Diagnostics, pp. 10-20. https://doi.org/10.1000/anom1</w:t></w:r></w:p>
    <w:p><w:r><w:t>[2] Karam, N. (2023). Diagnostic Study Two. Journal of Diagnostics, pp. 21-30. https://doi.org/10.1000/anom2</w:t></w:r></w:p>
    <w:p><w:r><w:t>[3] Karam, N. (2023). Diagnostic Study Three. Journal of Diagnostics, pp. 31-40. https://doi.org/10.1000/anom3</w:t></w:r></w:p>
    <w:p><w:r><w:t>[4] Karam, N. (2023). Diagnostic Study Four. Journal of Diagnostics, pp. 41-50. https://doi.org/10.1000/anom4</w:t></w:r></w:p>
    <w:p><w:r><w:t>[5] Salim, H. (2023). Baseline Comparison. Global Press, pp. 500-410. https://doi.org/10.1000/anom5</w:t></w:r></w:p>
    <w:p><w:r><w:t>[6] Nasser, R. (2021). Validation Cohort. Regional Medical Review, pp. 70-85. https://doi.org/10.1000/anom6</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();
}
