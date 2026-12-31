<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\StatRules;

/**
 * Validates percentage/proportion arithmetic, fraction-to-percentage consistency,
 * table percentage sums, and cross-consistency of numerical statistics between
 * manuscript narrative text, tables, and figure captions.
 */
class ProportionsAndCrossConsistencyRule implements StatisticalRuleInterface
{
    public function getId(): string
    {
        return 'proportions_and_cross_consistency';
    }

    public function getName(): string
    {
        return 'Percentage Consistency & Text-Table-Figure Cross-Checking';
    }

    public function evaluate(array $context, array $disciplineProfile): array
    {
        $findings = [];
        $percentages = is_array($context['percentages'] ?? null) ? $context['percentages'] : [];
        $fractions = is_array($context['fraction_percentages'] ?? null) ? $context['fraction_percentages'] : [];
        $tables = is_array($context['tables'] ?? null) ? $context['tables'] : [];
        $crossMentions = is_array($context['table_figure_mentions'] ?? null) ? $context['table_figure_mentions'] : [];
        $figureCaptions = is_array($context['figure_captions'] ?? null) ? $context['figure_captions'] : [];

        $propLevel = (string) ($disciplineProfile['proportion_level'] ?? 'deficiency');
        $crossLevel = (string) ($disciplineProfile['cross_consistency_level'] ?? 'deficiency');

        // 1. Out-of-range percentages (> 100% when not an explicit growth/change rate)
        foreach ($percentages as $pct) {
            $val = (float) ($pct['value'] ?? 0.0);
            if ($val < 0.0 || ($val > 100.0 && empty($pct['is_change_rate']))) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'percentage_out_of_bounds',
                    'category' => 'proportions',
                    'severity' => $propLevel,
                    'confidence' => 'high',
                    'message_en' => "Proportion percentage ({$pct['raw']}) exceeds 100% or is negative without indicating a relative growth/change rate.",
                    'message_ar' => "نسبة مئوية غير منطقية ({$pct['raw']}) تتجاوز 100% دون الإشارة إلى كونها معدل تغير أو نمو.",
                    'location' => $pct['location'],
                    'evidence' => (string) ($pct['excerpt'] ?? ''),
                ];
            }
        }

        // 2. Fraction-to-percentage verification: k/n (p%) or k (p%) when denominator N is clear
        foreach ($fractions as $fp) {
            $num = (int) $fp['numerator'];
            $den = (int) $fp['denominator'];
            $repPct = (float) $fp['reported_pct'];
            if ($den <= 0) {
                continue;
            }
            if ($num > $den) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'fraction_numerator_exceeds_denominator',
                    'category' => 'proportions',
                    'severity' => $propLevel,
                    'confidence' => 'high',
                    'message_en' => "Numerator ({$num}) exceeds denominator ({$den}) in reported proportion {$fp['raw']}.",
                    'message_ar' => "العدد الجزئي ({$num}) يتجاوز المقام الكلي ({$den}) في النسبة {$fp['raw']}.",
                    'location' => $fp['location'],
                    'evidence' => (string) ($fp['excerpt'] ?? ''),
                ];
                continue;
            }
            $expected = round(($num / $den) * 100.0, 2);
            if (abs($expected - $repPct) > 1.5) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'proportion_percentage_mismatch',
                    'category' => 'suspicious_consistency',
                    'severity' => $propLevel,
                    'confidence' => 'high',
                    'message_en' => "Proportion mismatch in {$fp['raw']}: {$num}/{$den} equals {$expected}%, not {$repPct}%.",
                    'message_ar' => "عدم تطابق النسبة المئوية في {$fp['raw']}: قسمة {$num}/{$den} تساوي {$expected}% وليس {$repPct}%.",
                    'location' => $fp['location'],
                    'evidence' => (string) ($fp['excerpt'] ?? ''),
                ];
            }
        }

        // 3. Check table percentage columns (when a table has a column labeled % / النسبة and multiple data rows)
        foreach ($tables as $tbl) {
            $rows = is_array($tbl['rows'] ?? null) ? $tbl['rows'] : [];
            if (count($rows) < 3) {
                continue;
            }
            $headers = $rows[0];
            $pctColIndices = [];
            foreach ($headers as $cIdx => $hText) {
                if (preg_match('/(%|٪|percent|نسبة|النسبة)/iu', (string) $hText)) {
                    $pctColIndices[] = $cIdx;
                }
            }
            foreach ($pctColIndices as $cIdx) {
                $colValues = [];
                $hasTotalRow = false;
                $declaredTotalPct = null;
                foreach (array_slice($rows, 1) as $row) {
                    $firstCell = mb_strtolower(trim((string) ($row[0] ?? '')), 'UTF-8');
                    $cell = (string) ($row[$cIdx] ?? '');
                    if (!preg_match('/(\d+(?:\.\d+)?)\s*[%٪]?/u', $cell, $m)) {
                        continue;
                    }
                    $val = (float) $m[1];
                    if (preg_match('/^(total|sum|overall|المجموع|الإجمالي|الاجمالي|الكلي)/iu', $firstCell)) {
                        $hasTotalRow = true;
                        $declaredTotalPct = $val;
                        continue;
                    }
                    $colValues[] = $val;
                }
                if (count($colValues) >= 2) {
                    $sum = round(array_sum($colValues), 2);
                    // Only flag if column looks like a 100% distribution (e.g. sum between 80 and 125 and off from 100 or declared total)
                    $expectedTarget = $hasTotalRow && $declaredTotalPct !== null ? $declaredTotalPct : 100.0;
                    if (($hasTotalRow && abs($sum - $expectedTarget) > 2.5) || (!$hasTotalRow && $sum > 102.5 && $sum < 140.0)) {
                        $tNum = (int) ($tbl['display_number'] ?? $tbl['table_index'] ?? 1);
                        $findings[] = [
                            'rule_id' => $this->getId(),
                            'code' => 'table_percentage_sum_mismatch',
                            'category' => 'proportions',
                            'severity' => $propLevel,
                            'confidence' => 'medium',
                            'message_en' => "Table {$tNum} percentage column sums to {$sum}% instead of {$expectedTarget}%.",
                            'message_ar' => "مجموع عمود النسب المئوية في الجدول ({$tNum}) يساوي {$sum}% بدلاً من {$expectedTarget}%.",
                            'location' => ['section' => 'table', 'table_index' => $tbl['table_index'] ?? $tNum, 'paragraph_index' => $tbl['paragraph_index'] ?? 0],
                            'evidence' => 'Table ' . $tNum . ' column "' . trim((string) ($headers[$cIdx] ?? '')) . '": ' . implode(' + ', $colValues) . " = {$sum}%",
                        ];
                    }
                }
            }
        }

        // 4. Cross-consistency between manuscript text, tables, and figure captions
        $tablesByNum = [];
        foreach ($tables as $tbl) {
            $numKey = (string) ($tbl['display_number'] ?? $tbl['table_index'] ?? '');
            if ($numKey !== '') {
                $tablesByNum[$numKey] = $tbl;
            }
        }
        $figsByNum = [];
        foreach ($figureCaptions as $fc) {
            $numKey = (string) ($fc['display_number'] ?? '');
            if ($numKey !== '') {
                $figsByNum[$numKey] = $fc;
            }
        }

        foreach ($crossMentions as $mention) {
            $targetKind = (string) ($mention['target_type'] ?? ''); // 'table' or 'figure'
            $targetNum = (string) ($mention['target_number'] ?? '');
            $claims = is_array($mention['metrics'] ?? null) ? $mention['metrics'] : [];
            if ($targetNum === '' || $claims === []) {
                continue;
            }

            $targetObj = $targetKind === 'table'
                ? ($tablesByNum[$targetNum] ?? null)
                : ($figsByNum[$targetNum] ?? null);

            if ($targetObj === null) {
                continue;
            }

            $targetMetrics = is_array($targetObj['metrics'] ?? null) ? $targetObj['metrics'] : [];
            $targetNumbers = is_array($targetObj['all_numbers'] ?? null) ? $targetObj['all_numbers'] : [];

            foreach ($claims as $metric) {
                $mKind = (string) ($metric['kind'] ?? ''); // mean, sd, p_value, percentage, sample_size, t_stat, f_stat, r_stat
                $mVal = (float) ($metric['value'] ?? 0.0);
                $mRaw = (string) ($metric['raw'] ?? '');

                // Compare against matching metric type in the target table/figure if available
                $sameKindTargets = array_values(array_filter(
                    $targetMetrics,
                    static fn(array $tm): bool => ($tm['kind'] ?? '') === $mKind
                ));

                if ($sameKindTargets !== []) {
                    $matched = false;
                    $closest = null;
                    $minDiff = INF;
                    foreach ($sameKindTargets as $tm) {
                        $tVal = (float) ($tm['value'] ?? 0.0);
                        $diff = abs($tVal - $mVal);
                        if ($diff < $minDiff) {
                            $minDiff = $diff;
                            $closest = $tm;
                        }
                        $tol = $mKind === 'p_value' ? 0.005 : ($mKind === 'sample_size' ? 0.0 : max(0.05, abs($mVal) * 0.015));
                        if ($diff <= $tol) {
                            $matched = true;
                            break;
                        }
                    }

                    if (!$matched && $closest !== null) {
                        $kindLabelEn = str_replace('_', ' ', $mKind);
                        $targetLabelEn = $targetKind === 'table' ? "Table {$targetNum}" : "Figure {$targetNum}";
                        $targetLabelAr = $targetKind === 'table' ? "الجدول ({$targetNum})" : "الشكل ({$targetNum})";
                        $findings[] = [
                            'rule_id' => $this->getId(),
                            'code' => 'text_table_figure_mismatch',
                            'category' => 'cross_consistency',
                            'severity' => $crossLevel,
                            'confidence' => 'high',
                            'message_en' => "Numerical inconsistency between body text and {$targetLabelEn}: text states {$mRaw} ({$kindLabelEn}), whereas {$targetLabelEn} reports {$closest['raw']}.",
                            'message_ar' => "تعارض رقمي بين المتن و{$targetLabelAr}: يذكر المتن {$mRaw} بينما يرد في {$targetLabelAr} القيمة {$closest['raw']}.",
                            'location' => $mention['location'],
                            'evidence' => "Text: \"{$mention['excerpt']}\" | {$targetLabelEn}: \"{$closest['excerpt']}\"",
                        ];
                    }
                } elseif ($targetKind === 'table' && $targetNumbers !== [] && in_array($mKind, ['mean', 'sd', 'percentage'], true)) {
                    // Fallback: check if the numeric value exists anywhere in the table's numeric cells
                    $foundInCells = false;
                    foreach ($targetNumbers as $tn) {
                        if (abs((float) $tn - $mVal) <= 0.15) {
                            $foundInCells = true;
                            break;
                        }
                    }
                    if (!$foundInCells && count($targetNumbers) >= 3) {
                        $findings[] = [
                            'rule_id' => $this->getId(),
                            'code' => 'text_value_absent_from_table',
                            'category' => 'cross_consistency',
                            'severity' => 'recommendation',
                            'confidence' => 'medium',
                            'message_en' => "Value {$mRaw} cited alongside Table {$targetNum} was not found among the extracted numeric values in Table {$targetNum}.",
                            'message_ar' => "القيمة {$mRaw} المذكورة مع الجدول ({$targetNum}) لم تُرصد ضمن القيم الرقمية المستخرجة من الجدول ({$targetNum}).",
                            'location' => $mention['location'],
                            'evidence' => (string) ($mention['excerpt'] ?? ''),
                        ];
                    }
                }
            }
        }

        return $findings;
    }
}
