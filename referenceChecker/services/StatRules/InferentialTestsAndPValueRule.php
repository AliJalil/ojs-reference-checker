<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\StatRules;

/**
 * Evaluates statistical tests (t-test, ANOVA F, chi-square, regression, correlation, non-parametric),
 * degrees of freedom, p-value formatting & significance claims, confidence intervals, effect sizes,
 * and suspicious test-statistic vs. p-value inconsistencies.
 */
class InferentialTestsAndPValueRule implements StatisticalRuleInterface
{
    public function getId(): string
    {
        return 'inferential_tests_and_pvalues';
    }

    public function getName(): string
    {
        return 'Inferential Tests, Degrees of Freedom, P-Values, CIs & Effect Sizes';
    }

    public function evaluate(array $context, array $disciplineProfile): array
    {
        $findings = [];
        $tests = is_array($context['inferential_tests'] ?? null) ? $context['inferential_tests'] : [];
        $pValues = is_array($context['p_values'] ?? null) ? $context['p_values'] : [];
        $cis = is_array($context['confidence_intervals'] ?? null) ? $context['confidence_intervals'] : [];
        $effectSizes = is_array($context['effect_sizes'] ?? null) ? $context['effect_sizes'] : [];
        $sampleSizes = is_array($context['sample_sizes'] ?? null) ? $context['sample_sizes'] : [];
        $isStatistical = !empty($context['is_statistical_manuscript']);

        if (!$isStatistical) {
            return [];
        }

        $maxReportedN = 0;
        foreach ($sampleSizes as $ss) {
            $maxReportedN = max($maxReportedN, (int) ($ss['value'] ?? 0));
        }

        $pLevel = (string) ($disciplineProfile['p_format_level'] ?? 'deficiency');
        $dfLevel = (string) ($disciplineProfile['df_level'] ?? 'deficiency');
        $ciLevel = (string) ($disciplineProfile['ci_level'] ?? 'recommendation');
        $esLevel = (string) ($disciplineProfile['effect_size_level'] ?? 'recommendation');

        // 1. P-value formatting & significance-claim consistency checks
        foreach ($pValues as $pv) {
            $val = isset($pv['value']) ? (float) $pv['value'] : null;
            $op = (string) ($pv['operator'] ?? '=');
            $raw = (string) ($pv['raw'] ?? '');

            if (!empty($pv['is_ns_only'])) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'uninformative_p_ns',
                    'category' => 'p_value',
                    'severity' => 'recommendation',
                    'confidence' => 'high',
                    'message_en' => "Non-significant result reported as '{$raw}' without providing the exact numerical p-value.",
                    'message_ar' => "تمت الإشارة إلى عدم الدلالة عبر '{$raw}' دون ذكر قيمة p الرقمية الدقيقة.",
                    'location' => $pv['location'],
                    'evidence' => (string) ($pv['excerpt'] ?? ''),
                ];
                continue;
            }

            if ($val !== null && ($val > 1.0 || $val < 0.0)) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'invalid_p_value_range',
                    'category' => 'p_value',
                    'severity' => 'deficiency',
                    'confidence' => 'high',
                    'message_en' => "Impossible p-value outside [0, 1] range: {$raw}.",
                    'message_ar' => "قيمة احتمال (p-value) مستحيلة خارج النطاق [0, 1]: {$raw}.",
                    'location' => $pv['location'],
                    'evidence' => (string) ($pv['excerpt'] ?? ''),
                ];
                continue;
            }

            if ($val !== null && $val === 0.0 && $op === '=') {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'zero_p_value_formatting',
                    'category' => 'p_value',
                    'severity' => $pLevel,
                    'confidence' => 'high',
                    'message_en' => "Exact p = 0 ({$raw}) is improperly rounded; report as p < 0.001 (or exact threshold) instead.",
                    'message_ar' => "كتابة {$raw} غير دقيقة إحصائياً؛ يُنصح بكتابتها بصيغة p < 0.001.",
                    'location' => $pv['location'],
                    'evidence' => (string) ($pv['excerpt'] ?? ''),
                ];
            }

            // Significance wording vs numeric p-value check (default alpha = 0.05)
            $claimDir = (string) ($pv['significance_claim'] ?? 'none');
            if ($val !== null && $claimDir === 'significant' && (($op === '=' && $val > 0.055) || ($op === '>' && $val >= 0.05))) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'significance_claim_contradicts_p',
                    'category' => 'suspicious_consistency',
                    'severity' => 'deficiency',
                    'confidence' => 'high',
                    'message_en' => "Text claims statistical significance, but reported {$raw} exceeds α = 0.05.",
                    'message_ar' => "النص يصف النتيجة بأنها ذات دلالة إحصائية رغم أن القيمة {$raw} تتجاوز مستوى الدلالة 0.05.",
                    'location' => $pv['location'],
                    'evidence' => (string) ($pv['excerpt'] ?? ''),
                ];
            } elseif ($val !== null && $claimDir === 'not_significant' && (($op === '=' && $val < 0.01) || ($op === '<' && $val <= 0.01))) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'nonsignificant_claim_contradicts_p',
                    'category' => 'suspicious_consistency',
                    'severity' => 'deficiency',
                    'confidence' => 'high',
                    'message_en' => "Text states the result is NOT significant, yet reported {$raw} is below 0.01.",
                    'message_ar' => "النص يذكر عدم وجود دلالة إحصائية رغم أن القيمة {$raw} أقل من 0.01.",
                    'location' => $pv['location'],
                    'evidence' => (string) ($pv['excerpt'] ?? ''),
                ];
            }
        }

        // 2. Degrees of freedom & test-statistic vs p-value checks per inferential test
        $hasMissingDf = false;
        foreach ($tests as $test) {
            $tType = (string) ($test['test_type'] ?? '');
            $df = $test['df'] ?? null;
            $statVal = isset($test['statistic']) ? (float) $test['statistic'] : null;
            $localP = isset($test['local_p_value']) ? (float) $test['local_p_value'] : null;
            $localPOp = (string) ($test['local_p_operator'] ?? '=');

            if (in_array($tType, ['t_test', 'anova', 'chi_square'], true) && $df === null && $dfLevel !== 'none') {
                $hasMissingDf = true;
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'missing_degrees_of_freedom',
                    'category' => 'degrees_of_freedom',
                    'severity' => $dfLevel,
                    'confidence' => 'high',
                    'message_en' => "Statistical test ({$test['raw']}) is missing degrees of freedom (df).",
                    'message_ar' => "الاختبار الإحصائي ({$test['raw']}) يفتقر إلى ذكر درجات الحرية (df).",
                    'location' => $test['location'],
                    'evidence' => (string) ($test['excerpt'] ?? ''),
                ];
            }

            // Validate df bounds against local/global sample size N
            if (is_array($df)) {
                foreach ($df as $dfNum) {
                    if ((int) $dfNum <= 0) {
                        $findings[] = [
                            'rule_id' => $this->getId(),
                            'code' => 'invalid_degrees_of_freedom',
                            'category' => 'degrees_of_freedom',
                            'severity' => 'deficiency',
                            'confidence' => 'high',
                            'message_en' => "Non-positive degrees of freedom reported in {$test['raw']}.",
                            'message_ar' => "درجات حرية غير منطقية (صفرية أو سالبة) في {$test['raw']}.",
                            'location' => $test['location'],
                            'evidence' => (string) ($test['excerpt'] ?? ''),
                        ];
                    }
                }
                $refN = (isset($test['local_n']) && (int) $test['local_n'] > 0) ? (int) $test['local_n'] : $maxReportedN;
                if ($refN >= 5) {
                    $checkDf = $tType === 'anova' && count($df) >= 2 ? (int) $df[1] : (int) $df[0];
                    if (($tType === 't_test' || $tType === 'anova') && $checkDf >= $refN) {
                        $findings[] = [
                            'rule_id' => $this->getId(),
                            'code' => 'df_inconsistent_with_sample_size',
                            'category' => 'suspicious_consistency',
                            'severity' => 'deficiency',
                            'confidence' => 'medium',
                            'message_en' => "Degrees of freedom (df = {$checkDf}) in {$test['raw']} equals or exceeds reported sample size (N = {$refN}).",
                            'message_ar' => "درجات الحرية (df = {$checkDf}) في {$test['raw']} تساوي أو تتجاوز حجم العينة المذكور (N = {$refN}).",
                            'location' => $test['location'],
                            'evidence' => (string) ($test['excerpt'] ?? ''),
                        ];
                    }
                }
            }

            // Correlation r bounds check (|r| <= 1)
            if ($tType === 'correlation' && $statVal !== null && abs($statVal) > 1.0) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'correlation_out_of_bounds',
                    'category' => 'suspicious_consistency',
                    'severity' => 'deficiency',
                    'confidence' => 'high',
                    'message_en' => "Correlation coefficient outside [-1, 1] bounds: {$test['raw']}.",
                    'message_ar' => "معامل ارتباط مستحيل خارج النطاق [-1, 1]: {$test['raw']}.",
                    'location' => $test['location'],
                    'evidence' => (string) ($test['excerpt'] ?? ''),
                ];
            }

            // Suspicious mismatch between test statistic magnitude and accompanying p-value
            if ($statVal !== null && $localP !== null) {
                $absStat = abs($statVal);
                $dfMain = is_array($df) && $df !== [] ? (int) end($df) : 20;

                if ($tType === 't_test' && $dfMain >= 10 && $absStat >= 5.0 && (($localPOp === '=' && $localP >= 0.05) || ($localPOp === '>' && $localP >= 0.05))) {
                    $findings[] = [
                        'rule_id' => $this->getId(),
                        'code' => 'test_statistic_p_mismatch',
                        'category' => 'suspicious_consistency',
                        'severity' => 'deficiency',
                        'confidence' => 'high',
                        'message_en' => "Suspicious mismatch: large t-statistic ({$test['raw']}) with df >= 10 is incompatible with p = {$localP}.",
                        'message_ar' => "تعارض عددي مثير للشك: قيمة اختبار t الكبيرة ({$test['raw']}) لا تتوافق إحصائياً مع قيمة p = {$localP}.",
                        'location' => $test['location'],
                        'evidence' => (string) ($test['excerpt'] ?? ''),
                    ];
                } elseif ($tType === 't_test' && $absStat <= 0.30 && (($localPOp === '=' && $localP <= 0.01) || ($localPOp === '<' && $localP <= 0.01))) {
                    $findings[] = [
                        'rule_id' => $this->getId(),
                        'code' => 'test_statistic_p_mismatch',
                        'category' => 'suspicious_consistency',
                        'severity' => 'deficiency',
                        'confidence' => 'high',
                        'message_en' => "Suspicious mismatch: near-zero t-statistic ({$test['raw']}) cannot yield p <= 0.01.",
                        'message_ar' => "تعارض عددي مثير للشك: قيمة اختبار t القريبة من الصفر ({$test['raw']}) لا يمكن أن تعطي دلالة p <= 0.01.",
                        'location' => $test['location'],
                        'evidence' => (string) ($test['excerpt'] ?? ''),
                    ];
                } elseif ($tType === 'anova' && $absStat >= 18.0 && (($localPOp === '=' && $localP >= 0.05) || ($localPOp === '>' && $localP >= 0.05))) {
                    $findings[] = [
                        'rule_id' => $this->getId(),
                        'code' => 'test_statistic_p_mismatch',
                        'category' => 'suspicious_consistency',
                        'severity' => 'deficiency',
                        'confidence' => 'high',
                        'message_en' => "Suspicious mismatch: large F-statistic ({$test['raw']}) is inconsistent with p >= 0.05.",
                        'message_ar' => "تعارض عددي مثير للشك: قيمة F الكبيرة ({$test['raw']}) تتعارض مع قيمة p >= 0.05.",
                        'location' => $test['location'],
                        'evidence' => (string) ($test['excerpt'] ?? ''),
                    ];
                } elseif ($tType === 'correlation' && $absStat <= 1.0 && $absStat >= 0.75 && (((isset($test['local_n']) && (int) $test['local_n'] > 0) ? (int) $test['local_n'] : $maxReportedN) >= 20) && (($localPOp === '=' && $localP >= 0.05) || ($localPOp === '>' && $localP >= 0.05))) {
                    $findings[] = [
                        'rule_id' => $this->getId(),
                        'code' => 'test_statistic_p_mismatch',
                        'category' => 'suspicious_consistency',
                        'severity' => 'deficiency',
                        'confidence' => 'high',
                        'message_en' => "Suspicious mismatch: strong correlation ({$test['raw']}) with N >= 20 cannot yield p >= 0.05.",
                        'message_ar' => "تعارض عددي مثير للشك: معامل الارتباط القوي ({$test['raw']}) مع عينة >= 20 لا يمكن أن يكون غير دال (p >= 0.05).",
                        'location' => $test['location'],
                        'evidence' => (string) ($test['excerpt'] ?? ''),
                    ];
                }
            }
        }

        // 3. Confidence Interval checks (ordering & missing CIs)
        foreach ($cis as $ci) {
            if ((float) $ci['low'] > (float) $ci['high']) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'invalid_ci_bounds',
                    'category' => 'confidence_interval',
                    'severity' => 'deficiency',
                    'confidence' => 'high',
                    'message_en' => "Confidence interval lower bound exceeds upper bound: {$ci['raw']}.",
                    'message_ar' => "الحد الأدنى لفترة الثقة أكبر من الحد الأعلى: {$ci['raw']}.",
                    'location' => $ci['location'],
                    'evidence' => (string) ($ci['excerpt'] ?? ''),
                ];
            }
            if (isset($ci['point_estimate']) && ((float) $ci['point_estimate'] < (float) $ci['low'] || (float) $ci['point_estimate'] > (float) $ci['high'])) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'point_estimate_outside_ci',
                    'category' => 'suspicious_consistency',
                    'severity' => 'deficiency',
                    'confidence' => 'high',
                    'message_en' => "Point estimate ({$ci['point_estimate']}) falls outside its reported confidence interval {$ci['raw']}.",
                    'message_ar' => "التقدير النقطي ({$ci['point_estimate']}) يقع خارج فترة الثقة المذكورة {$ci['raw']}.",
                    'location' => $ci['location'],
                    'evidence' => (string) ($ci['excerpt'] ?? ''),
                ];
            }
        }

        if ($tests !== [] && $cis === [] && !empty($disciplineProfile['check_ci_for_tests']) && $ciLevel !== 'none') {
            $findings[] = [
                'rule_id' => $this->getId(),
                'code' => 'missing_confidence_intervals',
                'category' => 'confidence_interval',
                'severity' => $ciLevel,
                'confidence' => 'high',
                'message_en' => 'Inferential tests are reported without confidence intervals (e.g., 95% CI).',
                'message_ar' => 'ترد اختبارات استدلالية دون إرفاق فترات الثقة (مثل 95% CI).',
                'location' => $tests[0]['location'],
                'evidence' => (string) ($tests[0]['excerpt'] ?? ''),
            ];
        }

        // 4. Effect size range checks & missing effect size reporting
        foreach ($effectSizes as $es) {
            $esType = (string) ($es['effect_type'] ?? '');
            $esVal = (float) ($es['value'] ?? 0.0);
            if (in_array($esType, ['eta_squared', 'partial_eta_squared', 'r_squared', 'cramers_v'], true) && ($esVal < 0.0 || $esVal > 1.0)) {
                $findings[] = [
                    'rule_id' => $this->getId(),
                    'code' => 'effect_size_out_of_bounds',
                    'category' => 'effect_size',
                    'severity' => 'deficiency',
                    'confidence' => 'high',
                    'message_en' => "Effect size ({$es['raw']}) is outside the valid [0, 1] range.",
                    'message_ar' => "قيمة حجم الأثر ({$es['raw']}) خارج النطاق الرياضي الصحيح [0, 1].",
                    'location' => $es['location'],
                    'evidence' => (string) ($es['excerpt'] ?? ''),
                ];
            }
        }

        $hasComparativeOrAssocTests = false;
        foreach ($tests as $t) {
            if (in_array($t['test_type'] ?? '', ['t_test', 'anova', 'chi_square', 'non_parametric', 'regression'], true)) {
                $hasComparativeOrAssocTests = true;
                break;
            }
        }
        if ($hasComparativeOrAssocTests && $effectSizes === [] && !empty($disciplineProfile['check_effect_sizes_for_tests']) && $esLevel !== 'none') {
            $findings[] = [
                'rule_id' => $this->getId(),
                'code' => 'missing_effect_size',
                'category' => 'effect_size',
                'severity' => $esLevel,
                'confidence' => 'high',
                'message_en' => 'Inferential hypothesis tests are reported without effect size measures (e.g., Cohen\'s d, η², Cramer\'s V, OR, or R²).',
                'message_ar' => 'ترد اختبارات دلالة إحصائية دون ذكر مقاييس حجم الأثر (مثل Cohen\'s d أو مربع إيتا η² أو R² أو نسبة الأرجحية).',
                'location' => $tests[0]['location'],
                'evidence' => (string) ($tests[0]['excerpt'] ?? ''),
            ];
        }

        return $findings;
    }
}
