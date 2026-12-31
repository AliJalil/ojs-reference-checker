<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\StatRules;

/**
 * Checks sample size (N / n) reporting, group sum consistency, and descriptive statistics
 * (mean, median, SD, SE, IQR) pairing and notation clarity.
 */
class SampleSizeAndDescriptiveRule implements StatisticalRuleInterface
{
    public function getId(): string
    {
        return 'sample_size_and_descriptives';
    }

    public function getName(): string
    {
        return 'Sample Size & Descriptive Statistics Reporting';
    }

    public function evaluate(array $context, array $disciplineProfile): array
    {
        $findings = [];
        $sampleSizes = is_array($context['sample_sizes'] ?? null) ? $context['sample_sizes'] : [];
        $descriptives = is_array($context['descriptives'] ?? null) ? $context['descriptives'] : [];
        $tests = is_array($context['inferential_tests'] ?? null) ? $context['inferential_tests'] : [];
        $pValues = is_array($context['p_values'] ?? null) ? $context['p_values'] : [];
        $isStatistical = !empty($context['is_statistical_manuscript']);

        if (!$isStatistical) {
            return [];
        }

        // 1. Sample size reporting (context-sensitive: only required when empirical tests/descriptives exist)
        $hasQuantitativeComparison = ($tests !== [] || $pValues !== [] || count($descriptives) >= 2);
        if ($sampleSizes === [] && $hasQuantitativeComparison) {
            $level = (string) ($disciplineProfile['sample_size_level'] ?? 'deficiency');
            if ($level !== 'none') {
                $firstEv = $tests[0] ?? ($pValues[0] ?? ($descriptives[0] ?? []));
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'missing_sample_size',
                    'category' => 'sample_size',
                    'severity' => $level,
                    'confidence' => 'high',
                    'message_en' => 'Inferential or comparative statistics are reported, but no explicit sample size (N / n) was detected.',
                    'message_ar' => 'ترد إحصاءات استدلالية أو مقارنات كمية دون ذكر واضح لحجم العينة (N أو n).',
                    'location' => $firstEv['location'] ?? ['section' => 'body', 'paragraph_index' => 0, 'sentence_index' => 0],
                    'evidence' => (string) ($firstEv['excerpt'] ?? ''),
                ];
            }
        }

        // 2. Check invalid or inconsistent sample sizes (N <= 0, subgroup n > total N, subgroup sum mismatch)
        $totalCandidates = [];
        $subgroupItems = [];
        foreach ($sampleSizes as $ss) {
            $val = (int) ($ss['value'] ?? 0);
            if ($val <= 0) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'invalid_sample_size',
                    'category' => 'sample_size',
                    'severity' => 'deficiency',
                    'confidence' => 'high',
                    'message_en' => "Non-positive sample size reported ({$ss['raw']}).",
                    'message_ar' => "حجم عينة غير منطقي أو صفري ({$ss['raw']}).",
                    'location' => $ss['location'],
                    'evidence' => (string) ($ss['excerpt'] ?? ''),
                ];
                continue;
            }
            if (($ss['kind'] ?? '') === 'total') {
                $totalCandidates[] = $ss;
            } elseif (($ss['kind'] ?? '') === 'subgroup') {
                $subgroupItems[] = $ss;
            }
        }

        // Check subgroup counts in the same paragraph/table against a stated total N in the same unit
        $byLocTotal = [];
        foreach ($totalCandidates as $tc) {
            $locKey = ($tc['location']['section'] ?? 'body') . ':' . ($tc['location']['paragraph_index'] ?? -1) . ':' . ($tc['location']['table_index'] ?? -1);
            $byLocTotal[$locKey] = max($byLocTotal[$locKey] ?? 0, (int) $tc['value']);
        }
        $subgroupsByLoc = [];
        foreach ($subgroupItems as $sg) {
            $locKey = ($sg['location']['section'] ?? 'body') . ':' . ($sg['location']['paragraph_index'] ?? -1) . ':' . ($sg['location']['table_index'] ?? -1);
            $subgroupsByLoc[$locKey][] = $sg;
        }
        foreach ($subgroupsByLoc as $locKey => $sgs) {
            $refTotal = $byLocTotal[$locKey] ?? (!empty($totalCandidates) ? (int) $totalCandidates[0]['value'] : 0);
            if ($refTotal <= 0) {
                continue;
            }
            foreach ($sgs as $sg) {
                if ((int) $sg['value'] > $refTotal) {
                    $findings[] = [
                        'rule_id' => $this->getId(),
                        'code' => 'subgroup_exceeds_total_n',
                        'category' => 'sample_size',
                        'severity' => 'deficiency',
                        'confidence' => 'high',
                        'message_en' => "Subgroup size ({$sg['raw']}) exceeds total reported sample size (N = {$refTotal}).",
                        'message_ar' => "حجم المجموعة الفرعية ({$sg['raw']}) يتجاوز حجم العينة الكلي المعلن (N = {$refTotal}).",
                        'location' => $sg['location'],
                        'evidence' => (string) ($sg['excerpt'] ?? ''),
                    ];
                }
            }
            // If >=2 subgroups (e.g. n1, n2) appear in the same sentence/paragraph as total N, check their sum
            if (count($sgs) >= 2 && isset($byLocTotal[$locKey])) {
                $sum = array_sum(array_map(static fn(array $x): int => (int) $x['value'], $sgs));
                if ($sum > $refTotal || ($sum < $refTotal && count($sgs) === 2 && !str_contains(strtolower((string) ($sgs[0]['excerpt'] ?? '')), 'subset'))) {
                    $findings[] = [
                        'rule_id' => $this->getId(),
                        'code' => 'subgroup_sum_mismatch',
                        'category' => 'sample_size',
                        'severity' => 'deficiency',
                        'confidence' => 'medium',
                        'message_en' => "Subgroup sizes sum to {$sum}, which does not equal the reported total N = {$refTotal} in the same context.",
                        'message_ar' => "مجموع أحجام المجموعات الفرعية ({$sum}) لا يطابق حجم العينة الكلي (N = {$refTotal}) في الموضع نفسه.",
                        'location' => $sgs[0]['location'],
                        'evidence' => (string) ($sgs[0]['excerpt'] ?? ''),
                    ];
                }
            }
        }

        // 3. Descriptive statistics dispersion checks (Mean without SD/SE, ambiguous ± notation, negative SD/SE)
        $dispersionLevel = (string) ($disciplineProfile['dispersion_level'] ?? 'deficiency');
        $bareMeanCount = 0;
        $ambiguousPlusMinusCount = 0;

        foreach ($descriptives as $desc) {
            $kind = (string) ($desc['kind'] ?? '');

            if (($kind === 'sd' || $kind === 'se') && isset($desc['value']) && (float) $desc['value'] < 0.0) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'negative_dispersion',
                    'category' => 'descriptives',
                    'severity' => 'deficiency',
                    'confidence' => 'high',
                    'message_en' => "Impossible negative dispersion value reported ({$desc['raw']}).",
                    'message_ar' => "قيمة تشتت سالبة مستحيلة إحصائياً ({$desc['raw']}).",
                    'location' => $desc['location'],
                    'evidence' => (string) ($desc['excerpt'] ?? ''),
                ];
            }

            if ($kind === 'mean_only' && $dispersionLevel !== 'none') {
                $bareMeanCount++;
                if ($bareMeanCount <= 3) {
                    $severity = ($tests !== [] && $dispersionLevel === 'deficiency') ? 'deficiency' : 'recommendation';
                    $findings[] = [
                        'rule_id' => $this->getId(),
                        'code' => 'mean_without_dispersion',
                        'category' => 'descriptives',
                        'severity' => $severity,
                        'confidence' => 'medium',
                        'message_en' => "Mean reported ({$desc['raw']}) without an accompanying standard deviation (SD), standard error (SE), or confidence interval.",
                        'message_ar' => "تم ذكر المتوسط الحسابي ({$desc['raw']}) دون إرفاق الانحراف المعياري (SD) أو الخطأ المعياري (SE) أو فترة الثقة.",
                        'location' => $desc['location'],
                        'evidence' => (string) ($desc['excerpt'] ?? ''),
                    ];
                }
            }

            if ($kind === 'ambiguous_plus_minus' && $dispersionLevel !== 'none') {
                $ambiguousPlusMinusCount++;
                if ($ambiguousPlusMinusCount <= 2) {
                    $findings[] = [
                        'rule_id' => $this->getId(),
                        'code' => 'ambiguous_plus_minus_notation',
                        'category' => 'descriptives',
                        'severity' => 'recommendation',
                        'confidence' => 'medium',
                        'message_en' => "Value uses '±' notation ({$desc['raw']}) without clarifying in the sentence/table whether it represents SD, SE, or CI.",
                        'message_ar' => "استخدام الرمز (±) في ({$desc['raw']}) دون توضيح ما إذا كانت القيمة تمثل الانحراف المعياري (SD) أم الخطأ المعياري (SE).",
                        'location' => $desc['location'],
                        'evidence' => (string) ($desc['excerpt'] ?? ''),
                    ];
                }
            }

            if ($kind === 'median_only' && $dispersionLevel !== 'none') {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'median_without_iqr_or_range',
                    'category' => 'descriptives',
                    'severity' => 'recommendation',
                    'confidence' => 'medium',
                    'message_en' => "Median reported ({$desc['raw']}) without interquartile range (IQR) or min–max range.",
                    'message_ar' => "تم ذكر الوسيط ({$desc['raw']}) دون إرفاق المدى الربيعي (IQR) أو المدى.",
                    'location' => $desc['location'],
                    'evidence' => (string) ($desc['excerpt'] ?? ''),
                ];
            }
        }

        // 4. GRIM-style check & SD vs SE sanity when paired descriptives appear with small integer N
        foreach ($descriptives as $desc) {
            if (($desc['kind'] ?? '') === 'mean_sd_pair' && isset($desc['sd'], $desc['se']) && $desc['se'] > $desc['sd'] && $desc['sd'] > 0) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'se_exceeds_sd',
                    'category' => 'suspicious_consistency',
                    'severity' => 'deficiency',
                    'confidence' => 'high',
                    'message_en' => "Standard error (SE = {$desc['se']}) exceeds standard deviation (SD = {$desc['sd']}), which is mathematically impossible for N > 1.",
                    'message_ar' => "الخطأ المعياري (SE = {$desc['se']}) أكبر من الانحراف المعياري (SD = {$desc['sd']})، وهو أمر مستحيل رياضياً لعينة أكبر من 1.",
                    'location' => $desc['location'],
                    'evidence' => (string) ($desc['excerpt'] ?? ''),
                ];
            }

            if (($desc['kind'] ?? '') === 'mean_only' || ($desc['kind'] ?? '') === 'mean_sd_pair') {
                $meanVal = isset($desc['mean']) ? (float) $desc['mean'] : (isset($desc['value']) ? (float) $desc['value'] : null);
                $decimals = (int) ($desc['decimals'] ?? 0);
                $localN = (int) ($desc['local_n'] ?? 0);
                if ($meanVal !== null && $decimals === 2 && $localN >= 5 && $localN <= 40 && !empty($desc['integer_scale_hint'])) {
                    // GRIM test: round($mean * $N) / $N must match $mean within rounding tolerance (0.005)
                    $product = $meanVal * $localN;
                    $nearestInt = round($product);
                    if (abs($product - $nearestInt) > (0.0051 * $localN) + 0.02) {
                        $findings[] = [
                            'rule_id' => $this->getId(),
                            'code' => 'grim_mean_inconsistency',
                            'category' => 'suspicious_consistency',
                            'severity' => 'deficiency',
                            'confidence' => 'medium',
                            'message_en' => "Potential GRIM inconsistency: mean {$meanVal} with integer-scale sample N = {$localN} cannot be produced by integer counts.",
                            'message_ar' => "تعارض عددي محتمل (اختبار GRIM): المتوسط {$meanVal} مع حجم العينة الصحيح N = {$localN} لا يمكن أن ينتج عن قيم صحيحة.",
                            'location' => $desc['location'],
                            'evidence' => (string) ($desc['excerpt'] ?? ''),
                        ];
                    }
                }
            }
        }

        return $findings;
    }
}
