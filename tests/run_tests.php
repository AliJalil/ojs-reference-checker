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

use APP\plugins\generic\referenceChecker\services\AcademicVerifier;
use APP\plugins\generic\referenceChecker\services\CitationMatcher;
use APP\plugins\generic\referenceChecker\services\DocumentExtractor;
use APP\plugins\generic\referenceChecker\services\EditorialForensicsAuditor;
use APP\plugins\generic\referenceChecker\services\GrobidReferenceClient;
use APP\plugins\generic\referenceChecker\services\ManuscriptElementAuditor;
use APP\plugins\generic\referenceChecker\services\ReferenceAuditPipeline;
use APP\plugins\generic\referenceChecker\services\ReferenceParser;
use APP\plugins\generic\referenceChecker\services\ReportExporter;
use APP\plugins\generic\referenceChecker\services\TextNormalizer;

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

echo "\n====================================\n";
echo "RESULT: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);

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
