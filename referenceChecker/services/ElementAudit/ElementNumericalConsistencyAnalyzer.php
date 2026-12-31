<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\ElementAudit;

use APP\plugins\generic\referenceChecker\services\TextNormalizer;

/**
 * Analyzes table-to-text numerical consistency, figure-to-text consistency
 * (captions, DrawingML text, DOCX chart XML series, and panel labels),
 * duplicate table matrices, and missing table legend/note disclosures.
 */
class ElementNumericalConsistencyAnalyzer
{
    /**
     * @param array<int, array<string, mixed>> $allParagraphs
     * @param array<int, array<string, mixed>> $elements
     * @param array<int, array<string, mixed>> $extractedTables
     * @param array<int, array<string, mixed>> $extractedCharts
     * @param array<string, mixed> $options
     * @return array{
     *     findings: array<int, array<string, mixed>>,
     *     linked_tables_count: int,
     *     linked_charts_count: int
     * }
     */
    public function analyze(
        array $allParagraphs,
        array $elements,
        array $extractedTables = [],
        array $extractedCharts = [],
        array $options = []
    ): array {
        $findings = [];

        $tablesByCanonical = $this->linkStructuredTables($allParagraphs, $elements, $extractedTables);
        $figuresByCanonical = $this->linkFigureSignals($allParagraphs, $elements, $extractedCharts);

        // 1. Duplicate table content matrices (non-trivial tables >= 2 rows & >= 2 columns)
        $findings = array_merge($findings, $this->detectDuplicateTables($tablesByCanonical, $extractedTables));

        // 2. Internal table arithmetic & table-note / significance legend checks
        $findings = array_merge($findings, $this->checkInternalTablesAndNotes($tablesByCanonical, $allParagraphs));

        // 3. Table-to-text and Figure-to-text cross-consistency checks
        $findings = array_merge(
            $findings,
            $this->checkCrossConsistencyWithNarrative($allParagraphs, $tablesByCanonical, $figuresByCanonical)
        );

        // 4. Figure sub-panel completeness & out-of-range panel references
        $findings = array_merge(
            $findings,
            $this->checkFigurePanelConsistency($allParagraphs, $figuresByCanonical)
        );

        return [
            'findings' => $findings,
            'linked_tables_count' => count($tablesByCanonical),
            'linked_charts_count' => count($extractedCharts),
        ];
    }

    /**
     * Associates DOCX/LaTeX extracted tables with declared Table elements and
     * reconstructs PDF/plain-text tabular blocks appearing under Table captions.
     *
     * @param array<int, array<string, mixed>> $allParagraphs
     * @param array<int, array<string, mixed>> $elements
     * @param array<int, array<string, mixed>> $extractedTables
     * @return array<string, array<string, mixed>>
     */
    private function linkStructuredTables(array $allParagraphs, array $elements, array $extractedTables): array
    {
        $tableElements = array_values(array_filter(
            $elements,
            static fn(array $el): bool => ($el['type'] ?? '') === 'tables'
        ));

        $linked = [];

        // Reconstruct caption-linked PDF/plain-text tables when tabular lines follow a caption
        $reconstructed = [];
        $totalParas = count($allParagraphs);
        foreach ($tableElements as $tEl) {
            $pIdx = (int) ($tEl['paragraph_index'] ?? -1);
            if ($pIdx < 0) {
                continue;
            }
            $rows = [];
            $tableIdxInDocx = null;
            for ($j = $pIdx + 1; $j < min($totalParas, $pIdx + 28); $j++) {
                $cand = $allParagraphs[$j];
                if (!empty($cand['in_table'])) {
                    $tableIdxInDocx = $cand['table_index'] ?? $tableIdxInDocx;
                    break;
                }
                if (!empty($cand['is_caption']) || !empty($cand['is_heading'])) {
                    break;
                }
                $subLines = preg_split('/\r\n|\r|\n/', trim((string) ($cand['digits'] ?? ''))) ?: [];
                foreach ($subLines as $line) {
                    $line = trim($line);
                    if ($line === '') {
                        continue;
                    }
                    $cells = $this->parsePlainTextTableRow($line);
                    if ($cells !== null) {
                        $rows[] = $cells;
                    } elseif (count($rows) >= 2) {
                        break 2;
                    } elseif (mb_strlen($line, 'UTF-8') > 95) {
                        break 2;
                    }
                }
            }

            if ($tableIdxInDocx !== null) {
                continue; // Handled via native DOCX extractedTables mapping below
            }
            if (count($rows) >= 2) {
                $reconstructed[(string) $tEl['canonical_id']] = $this->buildTableRecord(
                    (string) $tEl['canonical_id'],
                    (string) ($tEl['display_number'] ?? $tEl['canonical_id']),
                    (int) $tEl['paragraph_index'],
                    (string) ($tEl['location'] ?? 'body'),
                    (string) ($tEl['caption'] ?? ''),
                    $rows,
                    count($reconstructed) + 1
                );
            }
        }

        // Map native extractedTables (DOCX / LaTeX) sequentially to declared Table elements or paragraph table_index
        $nativeMappedIds = [];
        $tableParaToIndex = [];
        foreach ($allParagraphs as $p) {
            if (!empty($p['in_table']) && isset($p['table_index'])) {
                $ti = (int) $p['table_index'];
                if (!isset($tableParaToIndex[$ti])) {
                    $tableParaToIndex[$ti] = (int) $p['idx'];
                }
            }
        }

        // Filter out single-row equation layout tables before sequential alignment
        $dataExtracted = [];
        foreach ($extractedTables as $et) {
            $rows = is_array($et['rows'] ?? null) ? $et['rows'] : [];
            if ($this->looksLikeEquationLayoutTable($rows)) {
                continue;
            }
            if (count($rows) >= 2) {
                $dataExtracted[] = $et;
            }
        }

        // First match by nearest following caption paragraph
        $usedTables = [];
        foreach ($tableElements as $tEl) {
            $cid = (string) ($tEl['canonical_id'] ?? '');
            $cPara = (int) ($tEl['paragraph_index'] ?? -1);
            $bestIdx = null;
            $bestDist = 999999;
            foreach ($dataExtracted as $etKey => $et) {
                if (isset($usedTables[$etKey])) {
                    continue;
                }
                $ti = (int) ($et['table_index'] ?? 0);
                $tStartPara = $tableParaToIndex[$ti] ?? null;
                if ($tStartPara === null) {
                    continue;
                }
                $dist = $tStartPara - $cPara;
                if ($dist >= 0 && $dist <= 4 && $dist < $bestDist) {
                    $bestDist = $dist;
                    $bestIdx = $etKey;
                }
            }
            if ($bestIdx !== null) {
                $usedTables[$bestIdx] = true;
                $et = $dataExtracted[$bestIdx];
                $linked[$cid] = $this->buildTableRecord(
                    $cid,
                    (string) ($tEl['display_number'] ?? $cid),
                    $cPara,
                    (string) ($tEl['location'] ?? 'body'),
                    (string) ($tEl['caption'] ?? ''),
                    is_array($et['rows'] ?? null) ? $et['rows'] : [],
                    (int) ($et['table_index'] ?? 1),
                    (string) ($et['row_signature'] ?? '')
                );
                $nativeMappedIds[$cid] = true;
            }
        }

        // Sequential fallback (supports LaTeX or DOCX tables whose caption sits inside or below the table)
        $remainingTables = [];
        foreach ($dataExtracted as $etKey => $et) {
            if (!isset($usedTables[$etKey])) {
                $remainingTables[] = $et;
            }
        }
        $rPtr = 0;
        foreach ($tableElements as $tEl) {
            $cid = (string) ($tEl['canonical_id'] ?? '');
            if (isset($nativeMappedIds[$cid]) || isset($reconstructed[$cid])) {
                continue;
            }
            if (isset($remainingTables[$rPtr])) {
                $et = $remainingTables[$rPtr++];
                $linked[$cid] = $this->buildTableRecord(
                    $cid,
                    (string) ($tEl['display_number'] ?? $cid),
                    (int) ($tEl['paragraph_index'] ?? 0),
                    (string) ($tEl['location'] ?? 'body'),
                    (string) ($tEl['caption'] ?? ''),
                    is_array($et['rows'] ?? null) ? $et['rows'] : [],
                    (int) ($et['table_index'] ?? ($rPtr)),
                    (string) ($et['row_signature'] ?? '')
                );
            }
        }

        foreach ($reconstructed as $cid => $rec) {
            if (!isset($linked[$cid])) {
                $linked[$cid] = $rec;
            }
        }

        return $linked;
    }

    /**
     * Builds figure/image records combining captions, nearby DrawingML text,
     * DOCX chart XML data, and declared sub-panel labels.
     *
     * @param array<int, array<string, mixed>> $allParagraphs
     * @param array<int, array<string, mixed>> $elements
     * @param array<int, array<string, mixed>> $extractedCharts
     * @return array<string, array<string, mixed>>
     */
    private function linkFigureSignals(array $allParagraphs, array $elements, array $extractedCharts): array
    {
        $figElements = array_values(array_filter(
            $elements,
            static fn(array $el): bool => in_array(($el['type'] ?? ''), ['figures', 'images'], true)
        ));

        $linked = [];
        $chartIdx = 0;
        foreach ($figElements as $el) {
            $cid = (string) ($el['canonical_id'] ?? '');
            $pIdx = (int) ($el['paragraph_index'] ?? -1);
            $caption = (string) ($el['caption'] ?? '');
            $rawJoined = $caption;

            // Gather DrawingML text from the paragraph itself or +-2 adjacent paragraphs
            $drawingLabels = [];
            for ($j = max(0, $pIdx - 2); $j <= min(count($allParagraphs) - 1, $pIdx + 2); $j++) {
                $p = $allParagraphs[$j];
                if (!empty($p['drawing_texts']) && is_array($p['drawing_texts'])) {
                    foreach ($p['drawing_texts'] as $dt) {
                        $drawingLabels[] = (string) $dt;
                    }
                }
            }
            if ($drawingLabels !== []) {
                $rawJoined .= ' ' . implode(' ', $drawingLabels);
            }

            // Attach chart XML if drawing cue matches or charts align sequentially
            $chartNumbers = [];
            $hasNearbyDrawing = false;
            for ($j = max(0, $pIdx - 2); $j <= min(count($allParagraphs) - 1, $pIdx + 2); $j++) {
                if (!empty($allParagraphs[$j]['has_drawing'])) {
                    $hasNearbyDrawing = true;
                    break;
                }
            }
            if ($hasNearbyDrawing && isset($extractedCharts[$chartIdx])) {
                $ch = $extractedCharts[$chartIdx++];
                $rawJoined .= ' ' . implode(' ', $ch['labels'] ?? []);
                foreach ($ch['values'] ?? [] as $v) {
                    $chartNumbers[] = (float) $v;
                }
            }

            $metrics = $this->extractStatisticalSignals($rawJoined);
            $allNums = array_values(array_unique(array_merge($this->extractAllNumbers($rawJoined), $chartNumbers)));
            $declaredPanels = $this->extractDeclaredPanels($caption . ' ' . implode(' ', $drawingLabels));

            $linked[$cid] = [
                'canonical_id' => $cid,
                'display_number' => (string) ($el['display_number'] ?? $cid),
                'type' => (string) ($el['type'] ?? 'figures'),
                'paragraph_index' => $pIdx,
                'location' => (string) ($el['location'] ?? 'body'),
                'caption' => $caption,
                'metrics' => $metrics,
                'all_numbers' => $allNums,
                'declared_panels' => $declaredPanels,
                'has_chart_or_drawing_text' => ($drawingLabels !== [] || $chartNumbers !== []),
            ];
        }

        return $linked;
    }

    /**
     * @param array<string, array<string, mixed>> $tablesByCanonical
     * @param array<int, array<string, mixed>> $extractedTables
     * @return array<int, array<string, mixed>>
     */
    private function detectDuplicateTables(array $tablesByCanonical, array $extractedTables): array
    {
        $findings = [];
        $seen = [];

        // Check linked tables first so each duplicate carries canonical table number + caption
        foreach ($tablesByCanonical as $cid => $tbl) {
            $sig = (string) ($tbl['row_signature'] ?? '');
            if ($sig === '') {
                continue;
            }
            if (isset($seen[$sig])) {
                $first = $seen[$sig];
                $findings[] = $this->makeFinding(
                    'duplicate_table_data',
                    'duplicate_elements',
                    'deficiency',
                    'high',
                    'tables',
                    "Table {$tbl['display_number']} contains identical cell data to Table {$first['display_number']}. Verify whether a table was accidentally duplicated.",
                    "يحتوي الجدول ({$tbl['display_number']}) على بيانات مطابقة تماماً لبيانات الجدول ({$first['display_number']}). يُرجى التحقق من عدم تكرار الجدول عن طريق الخطأ.",
                    ['section' => $tbl['location'], 'paragraph_index' => $tbl['paragraph_index'], 'table_index' => $tbl['table_index']],
                    "Table {$tbl['display_number']} matches Table {$first['display_number']} cell matrix",
                    ['first_table' => $first['display_number'], 'duplicate_table' => $tbl['display_number']]
                );
            } else {
                $seen[$sig] = $tbl;
            }
        }

        // Fallback for extracted DOCX/LaTeX tables without linked Table N captions
        if ($tablesByCanonical === [] && count($extractedTables) >= 2) {
            $rawSeen = [];
            foreach ($extractedTables as $et) {
                $rows = is_array($et['rows'] ?? null) ? $et['rows'] : [];
                if ($this->looksLikeEquationLayoutTable($rows) || count($rows) < 2) {
                    continue;
                }
                $sig = (string) ($et['row_signature'] ?? '');
                if ($sig === '') {
                    continue;
                }
                $tIdx = (int) ($et['table_index'] ?? 1);
                if (isset($rawSeen[$sig])) {
                    $firstIdx = $rawSeen[$sig];
                    $findings[] = $this->makeFinding(
                        'duplicate_table_data',
                        'duplicate_elements',
                        'deficiency',
                        'high',
                        'tables',
                        "Extracted physical table #{$tIdx} contains identical cell data to table #{$firstIdx}.",
                        "الجدول المستخرج رقم ({$tIdx}) يحتوي على بيانات مطابقة تماماً للجدول رقم ({$firstIdx}).",
                        ['section' => 'table', 'paragraph_index' => 0, 'table_index' => $tIdx],
                        "DOCX/extracted table #{$tIdx} matches table #{$firstIdx}",
                        ['first_table_index' => $firstIdx, 'duplicate_table_index' => $tIdx]
                    );
                } else {
                    $rawSeen[$sig] = $tIdx;
                }
            }
        }

        return $findings;
    }

    /**
     * Checks internal table % column arithmetic and missing table legend/note when significance markers appear.
     *
     * @param array<string, array<string, mixed>> $tablesByCanonical
     * @param array<int, array<string, mixed>> $allParagraphs
     * @return array<int, array<string, mixed>>
     */
    private function checkInternalTablesAndNotes(array $tablesByCanonical, array $allParagraphs): array
    {
        $findings = [];
        foreach ($tablesByCanonical as $tbl) {
            $rows = is_array($tbl['rows'] ?? null) ? $tbl['rows'] : [];
            $tNum = (string) ($tbl['display_number'] ?? $tbl['table_index'] ?? '1');
            $pIdx = (int) ($tbl['paragraph_index'] ?? 0);

            if (count($rows) >= 3) {
                $headers = $rows[0];
                foreach ($headers as $cIdx => $hText) {
                    if (!preg_match('/(%|٪|percent|نسبة|النسبة)/iu', (string) $hText)) {
                        continue;
                    }
                    $colVals = [];
                    $hasTotalRow = false;
                    $declaredTotal = null;
                    foreach (array_slice($rows, 1) as $row) {
                        $firstCell = mb_strtolower(trim((string) ($row[0] ?? '')), 'UTF-8');
                        $cell = TextNormalizer::normalizeDigits((string) ($row[$cIdx] ?? ''));
                        if (!preg_match('/(\d+(?:\.\d+)?)\s*[%٪]?/u', $cell, $m)) {
                            continue;
                        }
                        $val = (float) $m[1];
                        if (preg_match('/^(total|sum|overall|المجموع|الإجمالي|الاجمالي|الكلي)/iu', $firstCell)) {
                            $hasTotalRow = true;
                            $declaredTotal = $val;
                            continue;
                        }
                        $colVals[] = $val;
                    }
                    if (count($colVals) >= 2) {
                        $sum = round(array_sum($colVals), 2);
                        $target = ($hasTotalRow && $declaredTotal !== null) ? $declaredTotal : 100.0;
                        if (($hasTotalRow && abs($sum - $target) > 2.5) || (!$hasTotalRow && $sum > 102.5 && $sum < 140.0)) {
                            $findings[] = $this->makeFinding(
                                'table_internal_sum_mismatch',
                                'table_consistency',
                                'deficiency',
                                'medium',
                                'tables',
                                "Table {$tNum} percentage column \"" . trim((string) $hText) . "\" sums to {$sum}% instead of {$target}%.",
                                "مجموع عمود النسب في الجدول ({$tNum}) يساوي {$sum}% بدلاً من {$target}%.",
                                ['section' => $tbl['location'], 'paragraph_index' => $pIdx, 'table_index' => $tbl['table_index']],
                                implode(' + ', $colVals) . " = {$sum}%",
                                ['table' => $tNum, 'sum' => $sum, 'expected' => $target]
                            );
                        }
                    }
                }
            }

            // Detect significance/footnote markers (*, **, †, ‡) inside table cells without an explanatory legend below
            $hasMarkers = false;
            $hasNoteInsideTable = false;
            foreach ($rows as $rIdx => $row) {
                $rowLine = implode(' ', $row);
                if (preg_match('/(?:\*{1,3}|†|‡)(?:\s|$|\d)/u', $rowLine) && !preg_match('/^(?:Note|Notes|ملاحظة|ملاحظات)\s*:/iu', trim((string) ($row[0] ?? '')))) {
                    if ($rIdx > 0) {
                        $hasMarkers = true;
                    }
                }
                if (preg_match('/(?:^\*+\s*p\s*[<≤]|^(?:Note|Notes|ملاحظة|ملاحظات)\s*:|p\s*[<≤]\s*0\.\d+\s*;)/iu', $rowLine)) {
                    $hasNoteInsideTable = true;
                }
            }

            if ($hasMarkers && !$hasNoteInsideTable) {
                $hasNoteBelow = false;
                for ($j = $pIdx + 1; $j < min(count($allParagraphs), $pIdx + 24); $j++) {
                    $txt = (string) ($allParagraphs[$j]['digits'] ?? '');
                    if (preg_match('/^(?:Note|Notes|\*{1,3}\s*p|†|ملاحظة|ملاحظات|دلالة)\b/iu', $txt)
                        || preg_match('/\*{1,3}\s*(?:significant|p\s*[<≤]|دال)/iu', $txt)
                    ) {
                        $hasNoteBelow = true;
                        break;
                    }
                }
                if (!$hasNoteBelow) {
                    $findings[] = $this->makeFinding(
                        'missing_table_note',
                        'attribution_and_notes',
                        'advisory',
                        'medium',
                        'tables',
                        "Table {$tNum} uses significance/footnote symbols (*, †) without an explanatory note or legend underneath.",
                        "يستخدم الجدول ({$tNum}) رموزاً إحصائية (*، †) دون وجود ملاحظة أو مفتاح تفسيري أسفل الجدول.",
                        ['section' => $tbl['location'], 'paragraph_index' => $pIdx, 'table_index' => $tbl['table_index']],
                        (string) ($tbl['caption'] ?? ''),
                        ['table' => $tNum]
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * Compares statistical/numerical claims co-occurring with Table X or Figure X in narrative text
     * against values inside Table X cells/metrics and Figure X captions/chart series.
     *
     * @param array<int, array<string, mixed>> $allParagraphs
     * @param array<string, array<string, mixed>> $tablesByCanonical
     * @param array<string, array<string, mixed>> $figuresByCanonical
     * @return array<int, array<string, mixed>>
     */
    private function checkCrossConsistencyWithNarrative(
        array $allParagraphs,
        array $tablesByCanonical,
        array $figuresByCanonical
    ): array {
        $findings = [];
        $seen = [];

        foreach ($allParagraphs as $p) {
            if (!empty($p['in_table'])) {
                continue;
            }
            $digits = (string) ($p['digits'] ?? '');
            $pIdx = (int) ($p['idx'] ?? 0);
            $locType = (string) ($p['location'] ?? 'body');

            $sentences = preg_split('/(?<=[\.\!\?؟])\s+/u', $digits, -1, PREG_SPLIT_NO_EMPTY) ?: [$digits];
            foreach ($sentences as $sent) {
                $targets = [];
                if (preg_match_all('/\b(?:Table|Tab\.?|الجدول|جدول)\s*(?:رقم\s*|no\.?\s*)?[\(\[]?(\d{1,3}(?:\.\d{1,2})?)[\)\]]?/iu', $sent, $tm, PREG_SET_ORDER)) {
                    foreach ($tm as $m) {
                        $targets[] = ['kind' => 'tables', 'id' => trim($m[1])];
                    }
                }
                if (preg_match_all('/\b(?:Figure|Fig\.?|Chart|Graph|الشكل|شكل|الرسم\s+البياني)\s*(?:رقم\s*|no\.?\s*)?[\(\[]?(\d{1,3}(?:\.\d{1,2})?)[\)\]]?/iu', $sent, $fm, PREG_SET_ORDER)) {
                    foreach ($fm as $m) {
                        $targets[] = ['kind' => 'figures', 'id' => trim($m[1])];
                    }
                }
                if ($targets === []) {
                    continue;
                }

                // Skip caption line comparing to itself
                $sentMetrics = $this->extractStatisticalSignals($sent);
                if ($sentMetrics === []) {
                    continue;
                }

                foreach ($targets as $tgt) {
                    $kind = $tgt['kind'];
                    $tid = $tgt['id'];
                    $targetObj = $kind === 'tables' ? ($tablesByCanonical[$tid] ?? null) : ($figuresByCanonical[$tid] ?? null);
                    if ($targetObj === null || (int) ($targetObj['paragraph_index'] ?? -1) === $pIdx) {
                        continue;
                    }

                    $tMetrics = is_array($targetObj['metrics'] ?? null) ? $targetObj['metrics'] : [];
                    $tAllNums = is_array($targetObj['all_numbers'] ?? null) ? $targetObj['all_numbers'] : [];

                    foreach ($sentMetrics as $sm) {
                        $mKind = (string) $sm['kind'];
                        $mVal = (float) $sm['value'];
                        $mRaw = (string) $sm['raw'];

                        $sameKind = array_values(array_filter(
                            $tMetrics,
                            static fn(array $tmItem): bool => ($tmItem['kind'] ?? '') === $mKind
                        ));

                        if ($sameKind !== []) {
                            $matched = false;
                            $closest = null;
                            $minDiff = INF;
                            foreach ($sameKind as $tmItem) {
                                $diff = abs(((float) $tmItem['value']) - $mVal);
                                if ($diff < $minDiff) {
                                    $minDiff = $diff;
                                    $closest = $tmItem;
                                }
                                $tol = $mKind === 'p_value' ? 0.005 : ($mKind === 'sample_size' ? 0.0 : max(0.05, abs($mVal) * 0.015));
                                if ($diff <= $tol) {
                                    $matched = true;
                                    break;
                                }
                            }
                            if (!$matched && $closest !== null) {
                                $dedupKey = "{$kind}:{$tid}:{$mKind}:{$mRaw}@{$pIdx}";
                                if (isset($seen[$dedupKey])) {
                                    continue;
                                }
                                $seen[$dedupKey] = true;
                                $isTbl = $kind === 'tables';
                                $lblEn = ($isTbl ? 'Table ' : 'Figure ') . $tid;
                                $lblAr = ($isTbl ? 'الجدول (' : 'الشكل (') . $tid . ')';
                                $code = $isTbl ? 'table_text_numerical_mismatch' : 'figure_text_numerical_mismatch';
                                $findings[] = $this->makeFinding(
                                    $code,
                                    $isTbl ? 'table_consistency' : 'figure_consistency',
                                    'deficiency',
                                    'high',
                                    $kind,
                                    "Numerical discrepancy between text and {$lblEn}: narrative states {$mRaw}, whereas {$lblEn} shows {$closest['raw']}.",
                                    "تعارض رقمي بين النص و{$lblAr}: يذكر النص {$mRaw} بينما يرد في {$lblAr} القيمة {$closest['raw']}.",
                                    ['section' => $locType, 'paragraph_index' => $pIdx, 'target_paragraph_index' => $targetObj['paragraph_index']],
                                    mb_substr($sent, 0, 140, 'UTF-8') . " | {$lblEn}: {$closest['raw']}",
                                    ['target' => $lblEn, 'text_value' => $mRaw, 'element_value' => $closest['raw']]
                                );
                            }
                        } elseif ($tAllNums !== [] && in_array($mKind, ['mean', 'sd', 'percentage', 'sample_size'], true)) {
                            $found = false;
                            foreach ($tAllNums as $tn) {
                                $tol = $mKind === 'sample_size' ? 0.01 : 0.2;
                                if (abs((float) $tn - $mVal) <= $tol) {
                                    $found = true;
                                    break;
                                }
                            }
                            if (!$found && (($kind === 'tables' && count($tAllNums) >= 2) || !empty($targetObj['has_chart_or_drawing_text']))) {
                                $dedupKey = "{$kind}:{$tid}:absent:{$mRaw}@{$pIdx}";
                                if (isset($seen[$dedupKey])) {
                                    continue;
                                }
                                $seen[$dedupKey] = true;
                                $isTbl = $kind === 'tables';
                                $lblEn = ($isTbl ? 'Table ' : 'Figure ') . $tid;
                                $lblAr = ($isTbl ? 'الجدول (' : 'الشكل (') . $tid . ')';
                                $findings[] = $this->makeFinding(
                                    $isTbl ? 'table_text_value_absent' : 'figure_text_numerical_mismatch',
                                    $isTbl ? 'table_consistency' : 'figure_consistency',
                                    $isTbl ? 'advisory' : 'deficiency',
                                    'medium',
                                    $kind,
                                    "Value {$mRaw} reported with {$lblEn} was not found in the extracted numeric data of {$lblEn}.",
                                    "القيمة {$mRaw} المذكورة مع {$lblAr} لم تُرصد ضمن القيم الرقمية المستخرجة من {$lblAr}.",
                                    ['section' => $locType, 'paragraph_index' => $pIdx, 'target_paragraph_index' => $targetObj['paragraph_index']],
                                    mb_substr($sent, 0, 150, 'UTF-8'),
                                    ['target' => $lblEn, 'text_value' => $mRaw]
                                );
                            }
                        }
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * Checks whether sub-panel references (e.g., Figure 1e) exceed panels declared in caption ((a)-(c)).
     *
     * @param array<int, array<string, mixed>> $allParagraphs
     * @param array<string, array<string, mixed>> $figuresByCanonical
     * @return array<int, array<string, mixed>>
     */
    private function checkFigurePanelConsistency(array $allParagraphs, array $figuresByCanonical): array
    {
        $findings = [];
        $seen = [];
        foreach ($allParagraphs as $p) {
            $digits = (string) ($p['digits'] ?? '');
            $pIdx = (int) ($p['idx'] ?? 0);
            if (preg_match_all('/\b(?:Figure|Fig\.?|الشكل|شكل)\s*(\d{1,3})\s*\(?([a-z]|[أبجدهوز])\)?(?![\p{L}\p{N}])/iu', $digits, $pm, PREG_SET_ORDER)) {
                foreach ($pm as $m) {
                    $figId = $m[1];
                    $sub = mb_strtolower($m[2], 'UTF-8');
                    $fig = $figuresByCanonical[$figId] ?? null;
                    if ($fig === null || (int) ($fig['paragraph_index'] ?? -1) === $pIdx) {
                        continue;
                    }
                    $declared = is_array($fig['declared_panels'] ?? null) ? $fig['declared_panels'] : [];
                    if ($declared === [] || in_array($sub, $declared, true)) {
                        continue;
                    }
                    $k = "{$figId}:{$sub}@{$pIdx}";
                    if (isset($seen[$k])) {
                        continue;
                    }
                    $seen[$k] = true;
                    $findings[] = $this->makeFinding(
                        'figure_panel_mismatch',
                        'figure_consistency',
                        'deficiency',
                        'high',
                        'figures',
                        "Text cites sub-panel Figure {$figId}({$sub}), which is not among declared caption panels (" . implode(', ', $declared) . ").",
                        "يشير المتن إلى اللوحة الفرعية في الشكل {$figId}({$sub})، غير أن اللوحات المعلنة في عنوان الشكل هي (" . implode('، ', $declared) . ").",
                        ['section' => $p['location'], 'paragraph_index' => $pIdx, 'target_paragraph_index' => $fig['paragraph_index']],
                        trim($m[0]) . ' vs. declared (' . implode(', ', $declared) . ')',
                        ['figure' => $figId, 'cited_panel' => $sub, 'declared_panels' => $declared]
                    );
                }
            }
        }
        return $findings;
    }

    /**
     * @param string[] $cellsOrRows
     * @return array<int, string>|null
     */
    private function parsePlainTextTableRow(string $line): ?array
    {
        if (str_contains($line, '|')) {
            $parts = array_values(array_filter(array_map('trim', explode('|', $line)), static fn(string $s): bool => $s !== ''));
            return count($parts) >= 2 ? $parts : null;
        }
        if (preg_match('/\t|\s{2,}/u', $line)) {
            $parts = preg_split('/\t|\s{2,}/u', trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $parts = array_values(array_map('trim', $parts));
            return count($parts) >= 2 ? $parts : null;
        }
        return null;
    }

    /**
     * @param array<int, string[]> $rows
     */
    private function looksLikeEquationLayoutTable(array $rows): bool
    {
        if (count($rows) !== 1) {
            return false;
        }
        $joined = implode(' ', $rows[0]);
        return (bool) preg_match('/\(\s*\d{1,3}(?:\.\d{1,2})?\s*\)\s*$/u', trim($joined));
    }

    /**
     * @param array<int, string[]> $rows
     * @return array<string, mixed>
     */
    private function buildTableRecord(
        string $canonicalId,
        string $displayNumber,
        int $paragraphIndex,
        string $location,
        string $caption,
        array $rows,
        int $tableIndex,
        string $existingSig = ''
    ): array {
        $allText = $caption . "\n" . implode("\n", array_map(static fn(array $r): string => implode(' ', $r), $rows));
        $metrics = $this->extractStatisticalSignals($allText);
        $allNumbers = $this->extractAllNumbers($allText);

        // Also capture cell values paired with row labels and mean ± SD columns
        $headers = $rows[0] ?? [];
        foreach (array_slice($rows, 1) as $row) {
            foreach ($row as $cIdx => $cell) {
                $h = (string) ($headers[$cIdx] ?? '');
                $normCell = TextNormalizer::normalizeDigits((string) $cell);
                if (preg_match('/^(\d+(?:\.\d+)?)\s*±\s*(\d+(?:\.\d+)?)$/', trim($normCell), $pm)) {
                    $metrics[] = ['kind' => 'mean', 'value' => (float) $pm[1], 'raw' => trim($normCell)];
                    $metrics[] = ['kind' => 'sd', 'value' => (float) $pm[2], 'raw' => trim($normCell)];
                } elseif (preg_match('/(%|٪|percent|نسبة)/iu', $h) && preg_match('/(\d+(?:\.\d+)?)/', $normCell, $nm)) {
                    $metrics[] = ['kind' => 'percentage', 'value' => (float) $nm[1], 'raw' => $nm[1] . '%'];
                }
            }
        }

        if ($existingSig === '' && count($rows) >= 2) {
            $sigRows = array_map(static fn(array $r): string => strtolower(trim(preg_replace('/\s+/u', ' ', implode('|', $r)) ?? '')), $rows);
            $existingSig = hash('sha256', implode("\n", $sigRows));
        }

        return [
            'canonical_id' => $canonicalId,
            'display_number' => $displayNumber,
            'paragraph_index' => $paragraphIndex,
            'location' => $location,
            'caption' => $caption,
            'table_index' => $tableIndex,
            'rows' => $rows,
            'row_signature' => $existingSig,
            'metrics' => $metrics,
            'all_numbers' => array_values(array_unique($allNumbers)),
        ];
    }

    /**
     * @return array<int, array{kind: string, value: float, raw: string}>
     */
    private function extractStatisticalSignals(string $text): array
    {
        $norm = TextNormalizer::normalizeDigits($text);
        $signals = [];

        if (preg_match_all('/(?:\b(?:N|n)\s*=\s*|حجم\s+العينة\s*[=:]?\s*)(\d{1,7})\b/u', $norm, $nm, PREG_SET_ORDER)) {
            foreach ($nm as $m) {
                $signals[] = ['kind' => 'sample_size', 'value' => (float) $m[1], 'raw' => trim($m[0])];
            }
        }
        if (preg_match_all('/(-?\d+(?:\.\d+)?)\s*[%٪]/u', $norm, $pm, PREG_SET_ORDER)) {
            foreach ($pm as $m) {
                $signals[] = ['kind' => 'percentage', 'value' => (float) $m[1], 'raw' => trim($m[0])];
            }
        }
        if (preg_match_all('/(?<![A-Za-z])(?:p|مستوى\s+الدلالة)\s*[=<>≤≥]\s*(\d+(?:\.\d+)?)/iu', $norm, $pvm, PREG_SET_ORDER)) {
            foreach ($pvm as $m) {
                $signals[] = ['kind' => 'p_value', 'value' => (float) $m[1], 'raw' => trim($m[0])];
            }
        }
        if (preg_match_all('/(?:\b(?:Mean|M|المتوسط)\b)\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $norm, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $signals[] = ['kind' => 'mean', 'value' => (float) $m[1], 'raw' => trim($m[0])];
            }
        }
        if (preg_match_all('/(?:\b(?:SD|الانحراف\s+المعياري)\b)\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu', $norm, $sdm, PREG_SET_ORDER)) {
            foreach ($sdm as $m) {
                $signals[] = ['kind' => 'sd', 'value' => (float) $m[1], 'raw' => trim($m[0])];
            }
        }
        if (preg_match_all('/(-?\d+(?:\.\d+)?)\s*±\s*(-?\d+(?:\.\d+)?)/u', $norm, $pmm, PREG_SET_ORDER)) {
            foreach ($pmm as $m) {
                $signals[] = ['kind' => 'mean', 'value' => (float) $m[1], 'raw' => trim($m[0])];
                $signals[] = ['kind' => 'sd', 'value' => (float) $m[2], 'raw' => trim($m[0])];
            }
        }
        if (preg_match_all('/\b(?:AUC|OR|HR|RR|r)\s*[=:]\s*(-?\d+(?:\.\d+)?)/u', $norm, $rm, PREG_SET_ORDER)) {
            foreach ($rm as $m) {
                $signals[] = ['kind' => 'effect_or_corr', 'value' => (float) $m[1], 'raw' => trim($m[0])];
            }
        }

        return $signals;
    }

    /**
     * @return float[]
     */
    private function extractAllNumbers(string $text): array
    {
        $norm = TextNormalizer::normalizeDigits($text);
        if (!preg_match_all('/-?\d+(?:\.\d+)?/u', $norm, $m)) {
            return [];
        }
        return array_map(static fn(string $s): float => (float) $s, $m[0]);
    }

    /**
     * Extracts sub-panel ranges like (a)–(c), (A)-(D), or explicit (a), (b), (c) from figure text/captions.
     *
     * @return string[]
     */
    private function extractDeclaredPanels(string $text): array
    {
        $panels = [];
        // Latin range: (a)-(d) or (A) to (D)
        if (preg_match_all('/\(?([a-z])\)?\s*(?:[\-\x{2013}\x{2014}]|to)\s*\(?([a-z])\)?/iu', $text, $rm, PREG_SET_ORDER)) {
            foreach ($rm as $m) {
                $s = ord(strtolower($m[1]));
                $e = ord(strtolower($m[2]));
                if ($e > $s && ($e - $s) <= 12) {
                    for ($c = $s; $c <= $e; $c++) {
                        $panels[chr($c)] = true;
                    }
                }
            }
        }
        // Individual markers: (a) ... (b) ... (c)
        if (preg_match_all('/\(\s*([a-h])\s*\)/iu', $text, $im)) {
            foreach ($im[1] as $ch) {
                $panels[strtolower($ch)] = true;
            }
        }
        // Arabic markers: (أ) ... (ب) ... (ج)
        if (preg_match_all('/\(\s*([أبجدهوز])\s*\)/u', $text, $am)) {
            foreach ($am[1] as $ch) {
                $panels[$ch] = true;
            }
        }

        return count($panels) >= 2 ? array_keys($panels) : [];
    }

    /**
     * @param array<string, mixed> $location
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    private function makeFinding(
        string $code,
        string $category,
        string $severity,
        string $confidence,
        string $elementType,
        string $messageEn,
        string $messageAr,
        array $location,
        string $evidence,
        array $details = []
    ): array {
        return [
            'code' => $code,
            'category' => $category,
            'severity' => $severity,
            'confidence' => $confidence,
            'element_type' => $elementType,
            'message_en' => $messageEn,
            'message_ar' => $messageAr,
            'location' => $location,
            'evidence' => $evidence,
            'details' => $details,
        ];
    }
}
