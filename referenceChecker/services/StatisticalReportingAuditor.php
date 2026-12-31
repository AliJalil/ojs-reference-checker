<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\StatRules\DisciplineProfileRegistry;
use APP\plugins\generic\referenceChecker\services\StatRules\InferentialTestsAndPValueRule;
use APP\plugins\generic\referenceChecker\services\StatRules\ProportionsAndCrossConsistencyRule;
use APP\plugins\generic\referenceChecker\services\StatRules\SampleSizeAndDescriptiveRule;
use APP\plugins\generic\referenceChecker\services\StatRules\StatisticalRuleInterface;

/**
 * Independent Statistical Reporting Auditor module.
 *
 * Extracts numerical & statistical expressions across DOCX and PDF manuscripts
 * (body paragraphs, tables, and figure captions) in Arabic and English, evaluates
 * modular context-sensitive statistical rule providers configured by research
 * discipline, and distinguishes mandatory deficiencies from optional recommendations.
 */
class StatisticalReportingAuditor
{
    /** @var StatisticalRuleInterface[] */
    private array $rules;

    private CitationContextAnalyzer $sentenceSplitter;

    /**
     * @param StatisticalRuleInterface[]|null $rules
     */
    public function __construct(?array $rules = null, ?CitationContextAnalyzer $sentenceSplitter = null)
    {
        $this->rules = $rules ?? [
            new SampleSizeAndDescriptiveRule(),
            new InferentialTestsAndPValueRule(),
            new ProportionsAndCrossConsistencyRule(),
        ];
        $this->sentenceSplitter = $sentenceSplitter ?? new CitationContextAnalyzer();
    }

    /**
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @param array<int, array<string, mixed>> $docxTables
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function audit(
        array $bodyParagraphItems,
        array $postReferenceItems = [],
        array $docxTables = [],
        array $options = []
    ): array {
        $enabled = !array_key_exists('enable_statistical_audit', $options) || !empty($options['enable_statistical_audit']);
        if (!$enabled) {
            return [
                'enabled' => false,
                'is_statistical_manuscript' => false,
                'discipline' => 'disabled',
                'detected_discipline' => 'disabled',
                'tests_identified' => [],
                'extracted_summary' => [],
                'findings' => [],
                'deficiencies' => [],
                'recommendations' => [],
                'summary' => [
                    'deficiencies_count' => 0,
                    'recommendations_count' => 0,
                    'statistical_integrity_score' => 100,
                ],
            ];
        }

        // 1. Build structured tables (DOCX native tables + caption-linked PDF/plain-text tables)
        $tables = $this->buildStructuredTables($bodyParagraphItems, $postReferenceItems, $docxTables);
        $figureCaptions = $this->extractFigureCaptions($bodyParagraphItems, $postReferenceItems);

        // 2. Collect text units (body paragraphs not inside tables, plus post-reference non-table items)
        $allParagraphTexts = [];
        $sampleSizes = [];
        $descriptives = [];
        $inferentialTests = [];
        $pValues = [];
        $confidenceIntervals = [];
        $effectSizes = [];
        $percentages = [];
        $fractionPercentages = [];
        $tableFigureMentions = [];

        $scanSequence = [
            ['section' => 'body', 'items' => $bodyParagraphItems],
            ['section' => 'post_references', 'items' => $postReferenceItems],
        ];

        foreach ($scanSequence as $seq) {
            $section = $seq['section'];
            foreach ($seq['items'] as $pIdx => $item) {
                $rawText = (string) ($item['text'] ?? '');
                if ($rawText === '') {
                    continue;
                }
                $allParagraphTexts[] = $rawText;
                if (!empty($item['in_table'])) {
                    // Table cell values are audited via structured table extraction below
                    continue;
                }

                $sentences = $this->sentenceSplitter->splitSentences($rawText);
                foreach ($sentences as $sent) {
                    $sIdx = (int) $sent['index'];
                    $sText = (string) $sent['text'];
                    $loc = [
                        'section' => $section,
                        'paragraph_index' => (int) $pIdx,
                        'sentence_index' => $sIdx,
                        'table_index' => null,
                    ];
                    $this->extractFromUnit(
                        $sText,
                        $loc,
                        $sampleSizes,
                        $descriptives,
                        $inferentialTests,
                        $pValues,
                        $confidenceIntervals,
                        $effectSizes,
                        $percentages,
                        $fractionPercentages,
                        $tableFigureMentions,
                        false
                    );
                }
            }
        }

        // 3. Extract statistical signals from structured tables too
        foreach ($tables as &$tbl) {
            $tIdx = (int) ($tbl['table_index'] ?? 1);
            $tLoc = [
                'section' => 'table',
                'paragraph_index' => (int) ($tbl['paragraph_index'] ?? 0),
                'sentence_index' => 0,
                'table_index' => $tIdx,
            ];
            $tSample = [];
            $tDesc = [];
            $tTests = [];
            $tPvals = [];
            $tCis = [];
            $tEs = [];
            $tPcts = [];
            $tFracs = [];
            $tMentions = [];

            $tableStrings = [];
            if (!empty($tbl['caption'])) {
                $tableStrings[] = (string) $tbl['caption'];
            }
            foreach (($tbl['rows'] ?? []) as $row) {
                $rowStr = implode(' | ', array_map('strval', $row));
                $tableStrings[] = $rowStr;
                foreach ($row as $cell) {
                    $cellStr = trim((string) $cell);
                    if ($cellStr !== '' && preg_match_all('/-?\d+(?:\.\d+)?/', TextNormalizer::normalizeDigits($cellStr), $nm)) {
                        foreach ($nm[0] as $numStr) {
                            $tbl['all_numbers'][] = (float) $numStr;
                        }
                    }
                }
            }

            foreach ($tableStrings as $tLine) {
                $this->extractFromUnit(
                    $tLine,
                    $tLoc,
                    $tSample,
                    $tDesc,
                    $tTests,
                    $tPvals,
                    $tCis,
                    $tEs,
                    $tPcts,
                    $tFracs,
                    $tMentions,
                    true
                );
            }

            // Build table-level metric index for text-vs-table consistency comparison
            $tbl['metrics'] = $this->collectUnitMetricsIndex($tSample, $tDesc, $tTests, $tPvals, $tPcts);
            $sampleSizes = array_merge($sampleSizes, $tSample);
            $descriptives = array_merge($descriptives, $tDesc);
            $inferentialTests = array_merge($inferentialTests, $tTests);
            $pValues = array_merge($pValues, $tPvals);
            $confidenceIntervals = array_merge($confidenceIntervals, $tCis);
            $effectSizes = array_merge($effectSizes, $tEs);
            $percentages = array_merge($percentages, $tPcts);
            $fractionPercentages = array_merge($fractionPercentages, $tFracs);
        }
        unset($tbl);

        // 4. Determine whether this is a statistical/empirical manuscript (context-sensitivity)
        $fullText = implode("\n", $allParagraphTexts);
        $testsIdentified = array_values(array_unique(array_map(
            static fn(array $t): string => (string) ($t['test_type'] ?? ''),
            $inferentialTests
        )));

        $extractedSummary = [
            'sample_sizes_count' => count($sampleSizes),
            'descriptives_count' => count($descriptives),
            'inferential_tests_count' => count($inferentialTests),
            'p_values_count' => count($pValues),
            'confidence_intervals_count' => count($confidenceIntervals),
            'effect_sizes_count' => count($effectSizes),
            'percentages_count' => count($percentages),
            'tables_analyzed_count' => count($tables),
            'tests_identified' => $testsIdentified,
        ];

        $isStatisticalManuscript = ($inferentialTests !== [] || $pValues !== [] || count($descriptives) >= 2 || ($sampleSizes !== [] && ($descriptives !== [] || count($percentages) >= 3)));

        $requestedDiscipline = (string) ($options['statistical_discipline'] ?? 'auto');
        $disciplineProfile = DisciplineProfileRegistry::resolveProfile($requestedDiscipline, $fullText, $extractedSummary);

        // 5. Evaluate modular rule providers
        $ruleContext = [
            'is_statistical_manuscript' => $isStatisticalManuscript,
            'sample_sizes' => $sampleSizes,
            'descriptives' => $descriptives,
            'inferential_tests' => $inferentialTests,
            'p_values' => $pValues,
            'confidence_intervals' => $confidenceIntervals,
            'effect_sizes' => $effectSizes,
            'percentages' => $percentages,
            'fraction_percentages' => $fractionPercentages,
            'tables' => $tables,
            'figure_captions' => $figureCaptions,
            'table_figure_mentions' => $tableFigureMentions,
        ];

        $findings = [];
        $seenFindingKeys = [];
        foreach ($this->rules as $rule) {
            foreach ($rule->evaluate($ruleContext, $disciplineProfile) as $finding) {
                $fLoc = $finding['location'] ?? [];
                $dedupKey = ($finding['code'] ?? '') . ':' . ($fLoc['section'] ?? '') . ':' . ($fLoc['paragraph_index'] ?? -1) . ':' . ($fLoc['sentence_index'] ?? -1) . ':' . ($finding['evidence'] ?? '');
                if (isset($seenFindingKeys[$dedupKey])) {
                    continue;
                }
                $seenFindingKeys[$dedupKey] = true;
                $findings[] = $finding;
            }
        }

        $deficiencies = array_values(array_filter($findings, static fn(array $f): bool => ($f['severity'] ?? '') === 'deficiency'));
        $recommendations = array_values(array_filter($findings, static fn(array $f): bool => ($f['severity'] ?? '') === 'recommendation'));

        $score = 100;
        if ($isStatisticalManuscript) {
            $rawPenalty = (count($deficiencies) * 12) + (count($recommendations) * 4);
            $score = max(0, min(100, 100 - $rawPenalty));
        }

        return [
            'enabled' => true,
            'is_statistical_manuscript' => $isStatisticalManuscript,
            'discipline' => $disciplineProfile['id'],
            'discipline_label_en' => $disciplineProfile['label_en'],
            'discipline_label_ar' => $disciplineProfile['label_ar'],
            'requested_discipline' => $disciplineProfile['requested_discipline'],
            'detected_discipline' => $disciplineProfile['detected_discipline'],
            'tests_identified' => $testsIdentified,
            'extracted_summary' => $extractedSummary,
            'findings' => $findings,
            'deficiencies' => $deficiencies,
            'recommendations' => $recommendations,
            'summary' => [
                'deficiencies_count' => count($deficiencies),
                'recommendations_count' => count($recommendations),
                'total_findings_count' => count($findings),
                'statistical_integrity_score' => $score,
            ],
        ];
    }

    /**
     * Extracts sample sizes, descriptives, inferential tests, p-values, CIs, effect sizes,
     * percentages, fraction-to-percentage pairs, and table/figure cross-mentions from a text unit.
     *
     * @param array<string, mixed> $loc
     */
    private function extractFromUnit(
        string $rawText,
        array $loc,
        array &$sampleSizes,
        array &$descriptives,
        array &$inferentialTests,
        array &$pValues,
        array &$confidenceIntervals,
        array &$effectSizes,
        array &$percentages,
        array &$fractionPercentages,
        array &$tableFigureMentions,
        bool $isTableUnit
    ): void {
        $text = TextNormalizer::normalizeDigits(TextNormalizer::cleanWhitespace($rawText));
        if ($text === '') {
            return;
        }
        $excerpt = mb_substr($text, 0, 180, 'UTF-8');
        $hasIntegerScaleHint = (bool) preg_match('/\b(likert|scale|score|rating|items?|points?|questions?)\b|(?:ليكرت|مقياس|درجة|فقرة|بند|أسئلة)/iu', $text);

        // 1. Sample sizes: N = 120, n = 45, n1 = 30, حجم العينة 120, العينة (120)
        $localSampleSizes = [];
        if (preg_match_all('/(?<![A-Za-z])(N|n|n\s*[_1-9])\s*[=:]\s*(\d{1,6})\b/u', $text, $sm, PREG_SET_ORDER)) {
            foreach ($sm as $m) {
                $var = trim($m[1]);
                $val = (int) $m[2];
                $kind = ($var === 'N' && !preg_match('/[1-9]/', $var)) ? 'total' : 'subgroup';
                $entry = [
                    'raw' => trim($m[0]),
                    'kind' => $kind,
                    'value' => $val,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
                $sampleSizes[] = $entry;
                $localSampleSizes[] = $entry;
            }
        }
        if (preg_match_all('/(?:حجم\s+العينة|عدد\s+(?:أفراد\s+)?العينة|عينة\s+(?:الدراسة|البحث)|sample\s+size\s+(?:of|was)?)\s*(?:=|:|\(|من)?\s*(\d{1,6})\b/iu', $text, $am, PREG_SET_ORDER)) {
            foreach ($am as $m) {
                $entry = [
                    'raw' => trim($m[0]),
                    'kind' => 'total',
                    'value' => (int) $m[1],
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
                $sampleSizes[] = $entry;
                $localSampleSizes[] = $entry;
            }
        }

        $localTotalN = 0;
        foreach ($localSampleSizes as $ls) {
            if ($ls['kind'] === 'total') {
                $localTotalN = max($localTotalN, (int) $ls['value']);
            }
        }
        if ($localTotalN === 0 && count($localSampleSizes) === 1) {
            $localTotalN = (int) $localSampleSizes[0]['value'];
        }

        // 2. P-values (numeric & NS-only)
        $sigClaim = $this->detectSignificanceClaim($text);
        $localPValues = [];
        if (preg_match_all('/(?<![A-Za-z])(?:p|P|p[\-\s]?value|مستوى\s+الدلالة|قيمة\s+الاحتمال)\s*([=<>≤≥])\s*(-?\d+(?:\.\d+)?)/u', $text, $pm, PREG_SET_ORDER)) {
            foreach ($pm as $m) {
                $op = str_replace(['≤', '≥'], ['<', '>'], $m[1]);
                $val = (float) $m[2];
                $entry = [
                    'raw' => trim($m[0]),
                    'operator' => $op,
                    'value' => $val,
                    'is_ns_only' => false,
                    'significance_claim' => $sigClaim,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
                $pValues[] = $entry;
                $localPValues[] = $entry;
            }
        } elseif (preg_match('/(?<![A-Za-z])p\s*[=:]?\s*(?:ns|n\.s\.|not\s+significant)\b/iu', $text, $nsm)) {
            $pValues[] = [
                'raw' => trim($nsm[0]),
                'operator' => '=',
                'value' => null,
                'is_ns_only' => true,
                'significance_claim' => 'not_significant',
                'location' => $loc,
                'excerpt' => $excerpt,
            ];
        }
        $firstLocalP = $localPValues[0]['value'] ?? null;
        $firstLocalPOp = $localPValues[0]['operator'] ?? '=';

        // 3. Descriptive statistics (Mean, SD, SE, Median, IQR, and ± notation)
        $hasSdOrSeOrCiLabel = (bool) preg_match('/\b(?:SD|S\.D\.|SE|S\.E\.|SEM|CI)\b|(?:انحراف\s+معياري|الانحراف\s+المعياري|خطأ\s+معياري|الخطأ\s+المعياري|فترة\s+ثقة)/iu', $text);
        $localMeans = [];
        $localSds = [];
        $localSes = [];

        // Paired M ± SD / SE with explicit label
        if (preg_match_all('/(-?\d+(?:\.\d+)?)\s*±\s*(-?\d+(?:\.\d+)?)/u', $text, $pmm, PREG_SET_ORDER)) {
            foreach ($pmm as $m) {
                $mVal = (float) $m[1];
                $dispVal = (float) $m[2];
                $decimals = str_contains($m[1], '.') ? strlen(explode('.', $m[1])[1]) : 0;
                if ($hasSdOrSeOrCiLabel) {
                    $isSe = (bool) preg_match('/\b(?:SE|SEM)\b|الخطأ\s+المعياري/iu', $text) && !preg_match('/\bSD\b|الانحراف/iu', $text);
                    $entry = [
                        'kind' => 'mean_sd_pair',
                        'raw' => trim($m[0]),
                        'mean' => $mVal,
                        'sd' => $isSe ? null : $dispVal,
                        'se' => $isSe ? $dispVal : null,
                        'decimals' => $decimals,
                        'local_n' => $localTotalN,
                        'integer_scale_hint' => $hasIntegerScaleHint,
                        'location' => $loc,
                        'excerpt' => $excerpt,
                    ];
                    $descriptives[] = $entry;
                    $localMeans[] = ['raw' => $m[1], 'value' => $mVal];
                    if ($isSe) {
                        $localSes[] = $dispVal;
                    } else {
                        $localSds[] = $dispVal;
                    }
                } else {
                    $descriptives[] = [
                        'kind' => 'ambiguous_plus_minus',
                        'raw' => trim($m[0]),
                        'mean' => $mVal,
                        'value' => $mVal,
                        'location' => $loc,
                        'excerpt' => $excerpt,
                    ];
                    $localMeans[] = ['raw' => $m[1], 'value' => $mVal];
                }
            }
        }

        // Explicit Mean / M = X and SD = Y / SE = Z
        if (preg_match_all('/(?:\b(?:M|Mean)\b|(?:المتوسط(?:\s+الحسابي)?))\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $text, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $val = (float) $m[1];
                $decimals = str_contains($m[1], '.') ? strlen(explode('.', $m[1])[1]) : 0;
                $localMeans[] = ['raw' => trim($m[0]), 'value' => $val];
                $descriptives[] = [
                    'kind' => $hasSdOrSeOrCiLabel ? 'mean_with_dispersion' : 'mean_only',
                    'raw' => trim($m[0]),
                    'mean' => $val,
                    'value' => $val,
                    'decimals' => $decimals,
                    'local_n' => $localTotalN,
                    'integer_scale_hint' => $hasIntegerScaleHint,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }

        if (preg_match_all('/(?:\b(?:SD|S\.D\.)\b|(?:الانحراف\s+المعياري|انحراف\s+معياري))\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $text, $sdm, PREG_SET_ORDER)) {
            foreach ($sdm as $m) {
                $val = (float) $m[1];
                $localSds[] = $val;
                $descriptives[] = [
                    'kind' => 'sd',
                    'raw' => trim($m[0]),
                    'value' => $val,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }

        if (preg_match_all('/(?:\b(?:SE|S\.E\.|SEM)\b|(?:الخطأ\s+المعياري|خطأ\s+معياري))\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $text, $sem, PREG_SET_ORDER)) {
            foreach ($sem as $m) {
                $val = (float) $m[1];
                $localSes[] = $val;
                $descriptives[] = [
                    'kind' => 'se',
                    'raw' => trim($m[0]),
                    'value' => $val,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }

        if ($localSds !== [] && $localSes !== []) {
            $descriptives[] = [
                'kind' => 'mean_sd_pair',
                'raw' => "SD={$localSds[0]}, SE={$localSes[0]}",
                'sd' => $localSds[0],
                'se' => $localSes[0],
                'location' => $loc,
                'excerpt' => $excerpt,
            ];
        }

        if (preg_match_all('/(?:\bMedian\b|(?:الوسيط(?:\s+الإحصائي)?))\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $text, $medm, PREG_SET_ORDER)) {
            $hasIqr = (bool) preg_match('/\b(?:IQR|range|min|max)\b|(?:المدى(?:\s+الربيعي)?)/iu', $text);
            foreach ($medm as $m) {
                $descriptives[] = [
                    'kind' => $hasIqr ? 'median_with_spread' : 'median_only',
                    'raw' => trim($m[0]),
                    'value' => (float) $m[1],
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }

        // 4. Inferential Statistical Tests (t-test, ANOVA, Chi-square, Regression, Correlation, Non-parametric)
        // 4a. t-test: t(df) = X or t = X (with optional separate df = Y)
        if (preg_match_all('/(?<![A-Za-z])t\s*\(\s*(-?\d+)\s*\)\s*[=:]\s*(-?\d+(?:\.\d+)?)/u', $text, $tm, PREG_SET_ORDER)) {
            foreach ($tm as $m) {
                $inferentialTests[] = [
                    'test_type' => 't_test',
                    'raw' => trim($m[0]),
                    'statistic' => (float) $m[2],
                    'df' => [(int) $m[1]],
                    'local_n' => $localTotalN,
                    'local_p_value' => $firstLocalP,
                    'local_p_operator' => $firstLocalPOp,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        } elseif (preg_match_all('/(?:(?<![A-Za-z])t|اختبار\s*(?:ت|t))\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $text, $tm2, PREG_SET_ORDER)) {
            $sepDf = $this->extractSeparateDf($text, 1);
            foreach ($tm2 as $m) {
                $inferentialTests[] = [
                    'test_type' => 't_test',
                    'raw' => trim($m[0]),
                    'statistic' => (float) $m[1],
                    'df' => $sepDf,
                    'local_n' => $localTotalN,
                    'local_p_value' => $firstLocalP,
                    'local_p_operator' => $firstLocalPOp,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }

        // 4b. ANOVA: F(df1, df2) = X or F = X
        if (preg_match_all('/(?<![A-Za-z])F\s*\(\s*(-?\d+)\s*[,،]\s*(-?\d+)\s*\)\s*[=:]\s*(-?\d+(?:\.\d+)?)/u', $text, $fm, PREG_SET_ORDER)) {
            foreach ($fm as $m) {
                $inferentialTests[] = [
                    'test_type' => 'anova',
                    'raw' => trim($m[0]),
                    'statistic' => (float) $m[3],
                    'df' => [(int) $m[1], (int) $m[2]],
                    'local_n' => $localTotalN,
                    'local_p_value' => $firstLocalP,
                    'local_p_operator' => $firstLocalPOp,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        } elseif (preg_match_all('/(?:(?<![A-Za-z])F(?=\s*[=:])|تحليل\s+التباين(?:\s+الأحادي)?\s*F?)\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $text, $fm2, PREG_SET_ORDER)) {
            $sepDf = $this->extractSeparateDf($text, 2);
            foreach ($fm2 as $m) {
                $inferentialTests[] = [
                    'test_type' => 'anova',
                    'raw' => trim($m[0]),
                    'statistic' => (float) $m[1],
                    'df' => $sepDf,
                    'local_n' => $localTotalN,
                    'local_p_value' => $firstLocalP,
                    'local_p_operator' => $firstLocalPOp,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }

        // 4c. Chi-square: χ²(df) = X, chi-square(df) = X, كاي تربيع = X
        if (preg_match_all('/(?:χ²|χ2|chi[\-\s]?square|chi2|كاي\s*(?:تربيع|مربع)|مربع\s+كاي)\s*(?:\(\s*(-?\d+)(?:\s*[,،]\s*[Nn]\s*=\s*\d+)?\s*\))?\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $text, $cm, PREG_SET_ORDER)) {
            foreach ($cm as $m) {
                $df = $m[1] !== '' ? [(int) $m[1]] : $this->extractSeparateDf($text, 1);
                $inferentialTests[] = [
                    'test_type' => 'chi_square',
                    'raw' => trim($m[0]),
                    'statistic' => (float) $m[2],
                    'df' => $df,
                    'local_n' => $localTotalN,
                    'local_p_value' => $firstLocalP,
                    'local_p_operator' => $firstLocalPOp,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }

        // 4d. Correlation: r(df) = X, Pearson r = X, Spearman rho = X, معامل الارتباط
        if (preg_match_all('/(?:(?:pearson|spearman|kendall)?\s*(?<![A-Za-z])r(?:ho)?|ρ|معامل\s+الارتباط)\s*(?:\(\s*(-?\d+)\s*\))?\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $text, $rm, PREG_SET_ORDER)) {
            foreach ($rm as $m) {
                if (preg_match('/R\s*[²2\^]/i', $m[0])) {
                    continue;
                }
                $df = isset($m[1]) && $m[1] !== '' ? [(int) $m[1]] : null;
                $inferentialTests[] = [
                    'test_type' => 'correlation',
                    'raw' => trim($m[0]),
                    'statistic' => (float) $m[2],
                    'df' => $df,
                    'local_n' => $localTotalN,
                    'local_p_value' => $firstLocalP,
                    'local_p_operator' => $firstLocalPOp,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }

        // 4e. Regression: R² = X, Adjusted R², β = Y, الانحدار
        if (preg_match_all('/(?:(?:adjusted\s+)?(?<![A-Za-z])R\s*(?:[²\^]2?|2)|معامل\s+التحديد\s*R?2?)\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $text, $regm, PREG_SET_ORDER)) {
            foreach ($regm as $m) {
                $val = (float) $m[1];
                $inferentialTests[] = [
                    'test_type' => 'regression',
                    'raw' => trim($m[0]),
                    'statistic' => $val,
                    'df' => null,
                    'local_n' => $localTotalN,
                    'local_p_value' => $firstLocalP,
                    'local_p_operator' => $firstLocalPOp,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
                $effectSizes[] = [
                    'effect_type' => 'r_squared',
                    'raw' => trim($m[0]),
                    'value' => $val,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        } elseif (preg_match('/(?:β|beta\s*[=:]|regression\s+model|تحليل\s+الانحدار)/iu', $text, $regm2)) {
            $inferentialTests[] = [
                'test_type' => 'regression',
                'raw' => trim($regm2[0]),
                'statistic' => null,
                'df' => null,
                'local_n' => $localTotalN,
                'local_p_value' => $firstLocalP,
                'local_p_operator' => $firstLocalPOp,
                'location' => $loc,
                'excerpt' => $excerpt,
            ];
        }

        // 4f. Non-parametric tests: Mann-Whitney U, Wilcoxon W/Z, Kruskal-Wallis H
        if (preg_match_all('/(?:mann[\-\s]?whitney(?:\s+U)?|wilcoxon(?:\s+[WZ])?|kruskal[\-\s]?wallis(?:\s+[Hχ²])?|مان[\-\s]?ويتني|ويلكوكسن|كروسكال[\-\s]?واليس)\s*(?:[=:]\s*(-?\d+(?:\.\d+)?))?/iu', $text, $npm, PREG_SET_ORDER)) {
            foreach ($npm as $m) {
                $inferentialTests[] = [
                    'test_type' => 'non_parametric',
                    'raw' => trim($m[0]),
                    'statistic' => isset($m[1]) && $m[1] !== '' ? (float) $m[1] : null,
                    'df' => null,
                    'local_n' => $localTotalN,
                    'local_p_value' => $firstLocalP,
                    'local_p_operator' => $firstLocalPOp,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }

        // 5. Confidence intervals: 95% CI [low, high] or (low to high)
        if (preg_match_all('/(?:9[059]%\s*CI|CI\s*9[059]%|فترة\s+الثقة\s*9[059]%?)\s*[:=]?\s*[\[\(]\s*(-?\d+(?:\.\d+)?)\s*(?:,|،|\s+to\s+|\s+إلى\s+|\-\s|–)\s*(-?\d+(?:\.\d+)?)\s*[\]\)]/iu', $text, $cim, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            $pointMatches = [];
            if (preg_match_all('/\b(?:OR|aOR|RR|HR|mean\s+difference|MD|diff|B|β)\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $text, $pem, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                $pointMatches = $pem;
            }
            foreach ($cim as $m) {
                $ciOffset = (int) $m[0][1];
                $pointEst = null;
                foreach ($pointMatches as $pm) {
                    if ((int) $pm[0][1] < $ciOffset) {
                        $pointEst = (float) $pm[1][0];
                    }
                }
                $confidenceIntervals[] = [
                    'raw' => trim($m[0][0]),
                    'low' => (float) $m[1][0],
                    'high' => (float) $m[2][0],
                    'point_estimate' => $pointEst,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }

        // 6. Effect sizes: Cohen's d, Hedges' g, η², partial η², Cramer's V, OR/RR/HR
        $esPatterns = [
            'cohens_d' => '/(?:cohen\'?s\s+d|(?<![A-Za-z])d\s*(?==\s*-?\d+(?:\.\d+)?))\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu',
            'hedges_g' => '/hedges\'?\s+g\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu',
            'partial_eta_squared' => '/(?:partial\s*η[²2]|ηp[²2]|مربع\s+إيتا\s+الجزئي)\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu',
            'eta_squared' => '/(?:η[²2]|eta[\-\s]?squared|مربع\s+إيتا)\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu',
            'cramers_v' => '/cramer\'?s\s*V\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu',
            'odds_risk_ratio' => '/\b(?:OR|aOR|RR|HR|حجم\s+الأثر)\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu',
        ];
        foreach ($esPatterns as $esType => $regex) {
            if (preg_match_all($regex, $text, $esm, PREG_SET_ORDER)) {
                foreach ($esm as $m) {
                    $effectSizes[] = [
                        'effect_type' => $esType,
                        'raw' => trim($m[0]),
                        'value' => (float) $m[1],
                        'location' => $loc,
                        'excerpt' => $excerpt,
                    ];
                }
            }
        }

        // 7. Percentages & Fraction-to-Percentage consistency
        if (preg_match_all('/(-?\d+(?:\.\d+)?)\s*[%٪]/u', $text, $pctm, PREG_OFFSET_CAPTURE)) {
            foreach ($pctm[0] as $i => $fullM) {
                $offset = (int) $fullM[1];
                $prefix = mb_substr(substr($text, 0, $offset), -45, null, 'UTF-8');
                // Ignore confidence interval labels like "95% CI" and relative growth rates ("increased by 140%")
                if (preg_match('/(?:CI|confidence\s+interval|فترة\s+الثقة)\s*$/iu', $prefix) || preg_match('/^\s*(?:CI|فترة\s+الثقة)/iu', substr($text, $offset + strlen($fullM[0]), 25))) {
                    continue;
                }
                $isChange = (bool) preg_match('/\b(?:increase|increased|decrease|growth|rose|gain|change|surged|higher\s+by|more\s+than)\b|(?:زيادة|نمو|ارتفاع|تضاعف|بنسبة\s+زيادة)/iu', $prefix);
                $percentages[] = [
                    'raw' => trim($fullM[0]),
                    'value' => (float) $pctm[1][$i][0],
                    'is_change_rate' => $isChange,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }

        // k/n (X%) or k out of n (X%)
        if (preg_match_all('/\b(\d{1,5})\s*(?:\/|out\s+of|of|من\s+أصل|من)\s*(\d{1,5})\s*\(\s*(\d+(?:\.\d+)?)\s*[%٪]\s*\)/iu', $text, $fpm, PREG_SET_ORDER)) {
            foreach ($fpm as $m) {
                $fractionPercentages[] = [
                    'raw' => trim($m[0]),
                    'numerator' => (int) $m[1],
                    'denominator' => (int) $m[2],
                    'reported_pct' => (float) $m[3],
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        } elseif ($localTotalN > 0 && preg_match_all('/\b(\d{1,5})\s*\(\s*(\d+(?:\.\d+)?)\s*[%٪]\s*\)/u', $text, $fpm2, PREG_SET_ORDER)) {
            foreach ($fpm2 as $m) {
                $numVal = (int) $m[1];
                // Only treat as k (X%) of localTotalN when sentence explicitly links counts to sample/patients/students
                if ($numVal > 0 && $localTotalN >= 5 && preg_match('/\b(?:of\s+the\s+sample|participants|patients|students|cases|out\s+of)\b|(?:من\s+العينة|مشارك|مريض|طالب|حالة)/iu', $text)) {
                    $fractionPercentages[] = [
                        'raw' => trim($m[0]) . " [N={$localTotalN}]",
                        'numerator' => $numVal,
                        'denominator' => $localTotalN,
                        'reported_pct' => (float) $m[2],
                        'location' => $loc,
                        'excerpt' => $excerpt,
                    ];
                }
            }
        }

        // 8. Table/Figure cross-mentions in non-table sentences
        if (!$isTableUnit && preg_match('/\b(?:Table|Tab\.|Figure|Fig\.|الجدول|جدول|الشكل|شكل)\s*[\(\[]?\s*(\d{1,3})\s*[\)\]]?/iu', $text, $refM)) {
            $isTbl = (bool) preg_match('/(?:Table|Tab\.|الجدول|جدول)/iu', $refM[0]);
            $targetNum = $refM[1];
            $metrics = $this->collectUnitMetricsIndex($localSampleSizes, $descriptivesForSentence = [], $inferentialTestsForSentence = [], $localPValues, $percentagesForSentence = []);

            // Collect sentence-local metrics directly from $text for accurate cross-checking
            $sentMetrics = [];
            foreach ($localMeans as $lm) {
                $sentMetrics[] = ['kind' => 'mean', 'raw' => $lm['raw'], 'value' => $lm['value']];
            }
            foreach ($localSds as $lsd) {
                $sentMetrics[] = ['kind' => 'sd', 'raw' => 'SD=' . $lsd, 'value' => $lsd];
            }
            foreach ($localPValues as $lpv) {
                if ($lpv['value'] !== null) {
                    $sentMetrics[] = ['kind' => 'p_value', 'raw' => $lpv['raw'], 'value' => $lpv['value']];
                }
            }
            foreach ($localSampleSizes as $lss) {
                $sentMetrics[] = ['kind' => 'sample_size', 'raw' => $lss['raw'], 'value' => (float) $lss['value']];
            }
            if (preg_match_all('/(-?\d+(?:\.\d+)?)\s*[%٪]/u', $text, $spm)) {
                foreach ($spm[1] as $idxP => $pvStr) {
                    $sentMetrics[] = ['kind' => 'percentage', 'raw' => $spm[0][$idxP], 'value' => (float) $pvStr];
                }
            }
            if ($sentMetrics !== []) {
                $tableFigureMentions[] = [
                    'target_type' => $isTbl ? 'table' : 'figure',
                    'target_number' => $targetNum,
                    'metrics' => $sentMetrics,
                    'location' => $loc,
                    'excerpt' => $excerpt,
                ];
            }
        }
    }

    /**
     * Links DOCX tables to nearby captions AND reconstructs PDF/plain-text tables
     * from Table N captions + subsequent tabular/numeric lines.
     *
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @param array<int, array<string, mixed>> $docxTables
     * @return array<int, array<string, mixed>>
     */
    private function buildStructuredTables(array $bodyParagraphItems, array $postReferenceItems, array $docxTables): array
    {
        $allItems = array_merge($bodyParagraphItems, $postReferenceItems);
        $tablesByIdx = [];
        foreach ($docxTables as $tbl) {
            $tIdx = (int) ($tbl['table_index'] ?? 0);
            if ($tIdx > 0) {
                $tablesByIdx[$tIdx] = array_merge($tbl, [
                    'display_number' => (string) $tIdx,
                    'paragraph_index' => 0,
                    'metrics' => [],
                    'all_numbers' => [],
                ]);
            }
        }

        // Associate declared Table N captions with DOCX tables by nearest table_index
        $totalItems = count($allItems);
        for ($i = 0; $i < $totalItems; $i++) {
            $item = $allItems[$i];
            $t = TextNormalizer::normalizeDigits(trim((string) ($item['text'] ?? '')));
            if ($t === '' || !empty($item['in_table'])) {
                continue;
            }
            if (preg_match('/^(?:Table|Tab\.|الجدول|جدول)\s*[\(\[]?\s*(\d{1,3})\s*[\)\]]?(?:\s*[:\.\-–—]|$)/iu', $t, $cm)) {
                $dispNum = $cm[1];
                // Check next few items for a DOCX table_index
                $linkedDocxIdx = null;
                for ($j = $i + 1; $j < min($totalItems, $i + 4); $j++) {
                    if (!empty($allItems[$j]['table_index'])) {
                        $linkedDocxIdx = (int) $allItems[$j]['table_index'];
                        break;
                    }
                }
                if ($linkedDocxIdx !== null && isset($tablesByIdx[$linkedDocxIdx])) {
                    $tablesByIdx[$linkedDocxIdx]['display_number'] = $dispNum;
                    $tablesByIdx[$linkedDocxIdx]['caption'] = $t;
                    $tablesByIdx[$linkedDocxIdx]['paragraph_index'] = $i;
                } elseif ($tablesByIdx === []) {
                    // PDF / plain text table reconstruction: collect contiguous short/numeric lines after Table caption
                    $rows = [];
                    for ($j = $i + 1; $j < min($totalItems, $i + 25); $j++) {
                        $line = TextNormalizer::normalizeDigits(trim((string) ($allItems[$j]['text'] ?? '')));
                        if ($line === '' || !empty($allItems[$j]['is_heading'])) {
                            break;
                        }
                        if (preg_match('/^(?:Table|Figure|Fig\.|الجدول|الشكل)\s*[\(\[]?\s*\d+/iu', $line)) {
                            break;
                        }
                        $cells = preg_split('/\s{2,}|\t|\|/u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [$line];
                        if (count($cells) >= 2 || preg_match('/\d+(?:\.\d+)?/', $line)) {
                            $rows[] = $cells;
                        } else {
                            break;
                        }
                    }
                    if ($rows !== []) {
                        $tablesByIdx[] = [
                            'table_index' => (int) $dispNum,
                            'display_number' => $dispNum,
                            'caption' => $t,
                            'paragraph_index' => $i,
                            'rows' => $rows,
                            'metrics' => [],
                            'all_numbers' => [],
                        ];
                    }
                }
            }
        }

        return array_values($tablesByIdx);
    }

    /**
     * Extracts Figure captions and any numerical metrics inside them for text-vs-figure verification.
     *
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @return array<int, array<string, mixed>>
     */
    private function extractFigureCaptions(array $bodyParagraphItems, array $postReferenceItems): array
    {
        $captions = [];
        $allItems = array_merge($bodyParagraphItems, $postReferenceItems);
        foreach ($allItems as $idx => $item) {
            $t = TextNormalizer::normalizeDigits(trim((string) ($item['text'] ?? '')));
            if ($t === '') {
                continue;
            }
            if (preg_match('/^(?:Figure|Fig\.|Chart|Graph|الشكل|شكل|الرسم\s+البياني)\s*[\(\[]?\s*(\d{1,3})\s*[\)\]]?(?:\s*[:\.\-–—]|$)/iu', $t, $fm)) {
                $fSample = [];
                $fDesc = [];
                $fTests = [];
                $fPvals = [];
                $fCis = [];
                $fEs = [];
                $fPcts = [];
                $fFracs = [];
                $fMentions = [];
                $loc = ['section' => 'figure_caption', 'paragraph_index' => (int) $idx, 'sentence_index' => 0, 'table_index' => null];
                $this->extractFromUnit($t, $loc, $fSample, $fDesc, $fTests, $fPvals, $fCis, $fEs, $fPcts, $fFracs, $fMentions, true);

                $captions[] = [
                    'display_number' => $fm[1],
                    'caption' => $t,
                    'metrics' => $this->collectUnitMetricsIndex($fSample, $fDesc, $fTests, $fPvals, $fPcts),
                    'all_numbers' => [],
                ];
            }
        }
        return $captions;
    }

    /**
     * @return array<int, array{kind: string, raw: string, value: float, excerpt: string}>
     */
    private function collectUnitMetricsIndex(array $samples, array $descs, array $tests, array $pVals, array $pcts): array
    {
        $metrics = [];
        foreach ($samples as $s) {
            $metrics[] = ['kind' => 'sample_size', 'raw' => (string) $s['raw'], 'value' => (float) $s['value'], 'excerpt' => (string) $s['excerpt']];
        }
        foreach ($descs as $d) {
            if (isset($d['mean'])) {
                $metrics[] = ['kind' => 'mean', 'raw' => (string) $d['raw'], 'value' => (float) $d['mean'], 'excerpt' => (string) $d['excerpt']];
            }
            if (isset($d['sd'])) {
                $metrics[] = ['kind' => 'sd', 'raw' => 'SD=' . $d['sd'], 'value' => (float) $d['sd'], 'excerpt' => (string) $d['excerpt']];
            }
        }
        foreach ($pVals as $p) {
            if ($p['value'] !== null) {
                $metrics[] = ['kind' => 'p_value', 'raw' => (string) $p['raw'], 'value' => (float) $p['value'], 'excerpt' => (string) $p['excerpt']];
            }
        }
        foreach ($pcts as $pc) {
            $metrics[] = ['kind' => 'percentage', 'raw' => (string) $pc['raw'], 'value' => (float) $pc['value'], 'excerpt' => (string) $pc['excerpt']];
        }
        foreach ($tests as $t) {
            if ($t['statistic'] !== null) {
                $metrics[] = ['kind' => $t['test_type'], 'raw' => (string) $t['raw'], 'value' => (float) $t['statistic'], 'excerpt' => (string) $t['excerpt']];
            }
        }
        return $metrics;
    }

    /**
     * @return int[]|null
     */
    private function extractSeparateDf(string $text, int $expectedCount): ?array
    {
        if ($expectedCount === 2 && preg_match('/\bdf\s*[=:]\s*(\d+)\s*[,،]\s*(\d+)\b/iu', $text, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }
        if (preg_match('/(?:\bdf\b|درجات\s+الحرية|درجة\s+الحرية)\s*[=:]\s*(\d+)\b/iu', $text, $m)) {
            return [(int) $m[1]];
        }
        return null;
    }

    private function detectSignificanceClaim(string $text): string
    {
        if (preg_match('/\b(?:not\s+(?:statistically\s+)?significant|no\s+significant\s+difference|insignificant|non[\-\s]?significant)\b|(?:غير\s+دال(?:ة)?\s*(?:إحصائياً)?|لا\s+توجد\s+فروق\s+(?:ذات\s+)?دلالة|عدم\s+وجود\s+دلالة)/iu', $text)) {
            return 'not_significant';
        }
        if (preg_match('/\b(?:statistically\s+significant|significant\s+(?:difference|effect|increase|decrease|correlation|association)|significantly\s+(?:higher|lower|greater|different))\b|(?:دال(?:ة)?\s+إحصائياً|ذات\s+دلالة\s+إحصائية|فروق\s+دالة|فرق\s+دال)/iu', $text)) {
            return 'significant';
        }
        return 'none';
    }
}
