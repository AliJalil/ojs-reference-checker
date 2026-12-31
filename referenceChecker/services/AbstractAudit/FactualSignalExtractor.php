<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\AbstractAudit;

use APP\plugins\generic\referenceChecker\services\TextNormalizer;

/**
 * Extracts deterministic factual entities from abstract and manuscript sentences:
 * sample sizes, research date ranges/years, follow-up durations, study designs,
 * analytical/statistical methods, named metrics/outcomes, p-values, polarity,
 * and causal strength markers.
 */
class FactualSignalExtractor
{
    /**
     * @param array<int, array<string, mixed>> $units
     * @return array<string, mixed>
     */
    public function extractFromUnits(array $units): array
    {
        $sampleSizes = [];
        $dates = [];
        $durations = [];
        $studyDesigns = [];
        $analyticalMethods = [];
        $metricValues = [];
        $pValues = [];
        $polaritySignals = [];

        foreach ($units as $u) {
            $raw = (string) ($u['text'] ?? '');
            if ($raw === '') {
                continue;
            }
            $text = TextNormalizer::normalizeDigits(TextNormalizer::cleanWhitespace($raw));
            $loc = [
                'section' => (string) ($u['section'] ?? ($u['subsection'] ?? 'unknown')),
                'paragraph_index' => (int) ($u['paragraph_index'] ?? 0),
                'sentence_index' => (int) ($u['sentence_index'] ?? 0),
                'excerpt' => mb_substr($text, 0, 200, 'UTF-8'),
            ];

            // 1. Sample sizes (explicit total N or count + participant noun)
            if (preg_match_all('/(?<![A-Za-z])(N)\s*[=:]\s*(\d{1,6})\b/u', $text, $sm, PREG_SET_ORDER)) {
                foreach ($sm as $m) {
                    $sampleSizes[] = [
                        'kind' => 'total_N',
                        'value' => (int) $m[2],
                        'raw' => trim($m[0]),
                        'location' => $loc,
                    ];
                }
            }
            if (preg_match_all('/\b(\d{1,6})\s+(?:human\s+)?(?:patients?|participants?|subjects?|students?|teachers?|respondents?|employees?|mice|rats?|animals?|articles?|studies|cases)\b|(?:(?:عينة(?:\s+(?:بلغت|قوامها|مكونة\s+من|مؤلفة\s+من))?|بمشاركة|شملت\s+الدراسة)\s+(\d{1,6})\s+(?:مشارك(?:اً|ين)?|مريض(?:اً)?|مرضى|طالب(?:اً)?|طلاب|معلم(?:اً)?|فرد(?:اً)?|دراسة|فأراً|حالة)|(\d{1,6})\s+(?:مشارك(?:اً|ين)?|مريض(?:اً)?|طالب(?:اً)?|فأراً|دراسة))/iu', $text, $pm, PREG_SET_ORDER)) {
                foreach ($pm as $m) {
                    $valStr = '';
                    for ($k = 1; $k <= 3; $k++) {
                        if (!empty($m[$k])) {
                            $valStr = $m[$k];
                            break;
                        }
                    }
                    $val = (int) $valStr;
                    if ($val >= 3 && !($val >= 1900 && $val <= 2035 && preg_match('/\b(?:articles?|studies)\b/i', $m[0]) === 0 && str_contains($m[0], '20'))) {
                        $sampleSizes[] = [
                            'kind' => 'count_noun',
                            'value' => $val,
                            'raw' => trim($m[0]),
                            'location' => $loc,
                        ];
                    }
                }
            }

            // 2. Research dates & study period spans
            if (preg_match_all('/\b(?:between|from|during|period(?:\s+of)?)\s+(?:[A-Za-z]+\s+)?(19\d{2}|20[0-2]\d)\s*(?:and|to|\-|–|—)\s*(?:[A-Za-z]+\s+)?(19\d{2}|20[0-2]\d)\b|(?:بين\s+(?:عامي?|سنتي?)\s+|من\s+(?:عام\s+)?|خلال\s+الفترة\s*(?:من\s+)?)(19\d{2}|20[0-2]\d)\s*(?:و|إلى|حتى|\-|–)\s*(19\d{2}|20[0-2]\d)/iu', $text, $dm, PREG_SET_ORDER)) {
                foreach ($dm as $m) {
                    $y1 = (int) (!empty($m[1]) ? $m[1] : ($m[3] ?? 0));
                    $y2 = (int) (!empty($m[2]) ? $m[2] : ($m[4] ?? 0));
                    if ($y1 > 0 && $y2 >= $y1) {
                        $dates[] = [
                            'kind' => 'year_range',
                            'start_year' => $y1,
                            'end_year' => $y2,
                            'raw' => trim($m[0]),
                            'location' => $loc,
                        ];
                    }
                }
            } elseif (preg_match_all('/\b(?:in|during)\s+(?:the\s+year\s+)?(20[0-2]\d)\b|(?:خلال\s+(?:عام|سنة)|في\s+عام)\s+(20[0-2]\d)/iu', $text, $ym, PREG_SET_ORDER)) {
                foreach ($ym as $m) {
                    $y = (int) (!empty($m[1]) ? $m[1] : ($m[2] ?? 0));
                    if ($y > 0) {
                        $dates[] = [
                            'kind' => 'single_year',
                            'start_year' => $y,
                            'end_year' => $y,
                            'raw' => trim($m[0]),
                            'location' => $loc,
                        ];
                    }
                }
            }

            // Follow-up / intervention duration
            if (preg_match_all('/\b(\d{1,3})\s*[\-\s]?(days?|weeks?|months?|years?)\s+(?:follow[\-\s]?up|intervention|trial|training|treatment|period)\b|(?:لمدة|متابعة\s+لمدة|فترة\s+تدخل)\s+(\d{1,3})\s*(يوم(?:اً)?|أيام|أسبوع(?:اً)?|أسابيع|شهر(?:اً)?|أشهر|سن(?:ة|وات))/iu', $text, $durM, PREG_SET_ORDER)) {
                foreach ($durM as $m) {
                    $val = (int) (!empty($m[1]) ? $m[1] : ($m[3] ?? 0));
                    $unitRaw = mb_strtolower(!empty($m[2]) ? $m[2] : ($m[4] ?? ''), 'UTF-8');
                    $days = $this->durationToDays($val, $unitRaw);
                    if ($days > 0) {
                        $durations[] = [
                            'days' => $days,
                            'raw' => trim($m[0]),
                            'location' => $loc,
                        ];
                    }
                }
            }

            // 3. Study designs
            $designPatterns = [
                'rct' => '/\b(?:randomi[sz]ed\s+controlled\s+trial|\bRCT\b|double[\-\s]?blind\s+trial)\b|(?:تجربة\s+(?:سريرية\s+)?معشاة|تجربة\s+محكمة\s+عشوائية)/iu',
                'quasi_experimental' => '/\b(?:quasi[\-\s]?experimental|pre[\-\s]?post\s+(?:test|design))\b|(?:شبه\s+تجريب(?:ي|ية)|قبلي\s+وبعدي)/iu',
                'cross_sectional' => '/\b(?:cross[\-\s]?sectional)\b|(?:دراسة\s+مقطعية|مسحي\s+مقطعي|وصفي\s+تحليلي)/iu',
                'cohort_prospective' => '/\b(?:prospective\s+cohort|longitudinal\s+cohort)\b|(?:دراسة\s+حشدية\s+استشرافية|طولية)/iu',
                'retrospective' => '/\b(?:retrospective\s+(?:cohort|study|review|analysis))\b|(?:دراسة\s+استرجاعية)/iu',
                'case_control' => '/\b(?:case[\-\s]?control)\b|(?:الحالات\s+والشواهد)/iu',
                'systematic_review' => '/\b(?:systematic\s+review|meta[\-\s]?analysis|PRISMA)\b|(?:مراجعة\s+منهجية|تحليل\s+بعدي)/iu',
                'qualitative' => '/\b(?:qualitative\s+(?:study|research|interviews|thematic\s+analysis)|grounded\s+theory)\b|(?:دراسة\s+نوعية|منهج\s+كيفي|مقابلات\s+معمقة)/iu',
            ];
            foreach ($designPatterns as $dKey => $rx) {
                if (preg_match($rx, $text, $dm)) {
                    $studyDesigns[$dKey] = [
                        'design' => $dKey,
                        'raw' => trim($dm[0]),
                        'location' => $loc,
                    ];
                }
            }

            // 4. Specific analytical / statistical / ML methods
            $methodPatterns = [
                'anova' => '/\b(?:one[\-\s]?way\s+ANOVA|two[\-\s]?way\s+ANOVA|repeated[\-\s]?measures\s+ANOVA|\bANOVA\b)\b|تحليل\s+التباين/iu',
                't_test' => '/\b(?:t[\-\s]?test|paired\s+t[\-\s]?test|independent\s+t[\-\s]?test)\b|اختبار\s*(?:ت|t)/iu',
                'chi_square' => '/\b(?:chi[\-\s]?square|χ²)\b|مربع\s+كاي|كاي\s+تربيع/iu',
                'regression' => '/\b(?:logistic\s+regression|linear\s+regression|multivariate\s+regression|Cox\s+regression|multiple\s+regression)\b|الانحدار(?:\s+(?:الخطي|اللوجستي|المتعدد))?/iu',
                'sem' => '/\b(?:structural\s+equation\s+model(?:ing|ling)?|\bSEM\b|path\s+analysis)\b|نمذجة\s+المعادلات\s+البنائية/iu',
                'non_parametric' => '/\b(?:Mann[\-\s]?Whitney|Wilcoxon|Kruskal[\-\s]?Wallis)\b|مان[\-\s]?ويتني|ويلكوكسن|كروسكال/iu',
                'ml_model' => '/\b(?:random\s+forest|support\s+vector\s+machine|\bSVM\b|convolutional\s+neural\s+network|\bCNN\b|\bLSTM\b|\bXGBoost\b|\bBERT\b|transformer)\b|(?:الغابات\s+العشوائية|آلة\s+المتجهات\s+الداعمة|الشبكات\s+العصبية)/iu',
            ];
            foreach ($methodPatterns as $mKey => $rx) {
                if (preg_match($rx, $text, $mm)) {
                    $analyticalMethods[$mKey] = [
                        'method' => $mKey,
                        'raw' => trim($mm[0]),
                        'location' => $loc,
                    ];
                }
            }

            // 5. Named numerical metrics (accuracy, AUC, sensitivity, specificity, OR, HR, r, R², %, mean, reduction)
            $namedMetricPatterns = [
                'accuracy' => '/(?:accuracy|الدقة(?:\s+التصنيفية)?)\s*(?:of|was|=|:|بلغت)?\s*(-?\d+(?:\.\d+)?)\s*%?/iu',
                'auc' => '/(?:\bAUC\b|\bAUROC\b|مساحة\s+تحت\s+المنحنى)\s*(?:of|was|=|:|بلغت)?\s*(-?\d+(?:\.\d+)?)/iu',
                'sensitivity' => '/(?:sensitivity|الحساسية)\s*(?:of|was|=|:|بلغت)?\s*(-?\d+(?:\.\d+)?)\s*%?/iu',
                'specificity' => '/(?:specificity|النوعية)\s*(?:of|was|=|:|بلغت)?\s*(-?\d+(?:\.\d+)?)\s*%?/iu',
                'odds_ratio' => '/(?:\bOR\b|\baOR\b|odds\s+ratio|نسبة\s+الأرجحية)\s*(?:of|was|=|:)?\s*(-?\d+(?:\.\d+)?)/iu',
                'hazard_ratio' => '/(?:\bHR\b|\baHR\b|hazard\s+ratio|نسبة\s+الخطر)\s*(?:of|was|=|:)?\s*(-?\d+(?:\.\d+)?)/iu',
                'correlation_r' => '/(?<![A-Za-z])r\s*(?:\(\s*\d+\s*\))?\s*[=:]\s*(-?\d+(?:\.\d+)?)/u',
                'r_squared' => '/\bR[²2]\s*[=:]\s*(-?\d+(?:\.\d+)?)/u',
                'mean' => '/(?:\b(?:Mean|M)\b|المتوسط(?:\s+الحسابي)?)\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu',
                'sd' => '/(?:\bSD\b|الانحراف\s+المعياري)\s*[=:]\s*(-?\d+(?:\.\d+)?)/iu',
                'change_pct' => '/\b(?:increased|decreased|reduced|improved|reduction|increase|decrease|improvement)\s+(?:by|of)?\s*(-?\d+(?:\.\d+)?)\s*[%٪]|(?:تحسن|انخفض|زاد|ارتفع|بنسبة)\s*(?:قدره|بمقدار)?\s*(-?\d+(?:\.\d+)?)\s*[%٪]/iu',
            ];

            foreach ($namedMetricPatterns as $mName => $rx) {
                if (preg_match_all($rx, $text, $nm, PREG_SET_ORDER)) {
                    foreach ($nm as $m) {
                        $valStr = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
                        if ($valStr === '') {
                            continue;
                        }
                        $metricValues[] = [
                            'metric' => $mName,
                            'value' => (float) $valStr,
                            'raw' => trim($m[0]),
                            'location' => $loc,
                        ];
                    }
                }
            }

            // General percentages with surrounding topic context keywords
            if (preg_match_all('/(-?\d+(?:\.\d+)?)\s*[%٪]/u', $text, $pctM, PREG_SET_ORDER)) {
                foreach ($pctM as $m) {
                    $metricValues[] = [
                        'metric' => 'percentage',
                        'value' => (float) $m[1],
                        'raw' => trim($m[0]),
                        'context_tokens' => $this->contentTokens($text),
                        'location' => $loc,
                    ];
                }
            }

            // 6. P-values & Significance polarity
            if (preg_match_all('/(?<![A-Za-z])p\s*([<>=])\s*(-?\d+(?:\.\d+)?)/iu', $text, $pM, PREG_SET_ORDER)) {
                foreach ($pM as $m) {
                    $op = $m[1];
                    $val = (float) $m[2];
                    $isSig = ($op === '<' && $val <= 0.05) || ($op === '=' && $val < 0.05);
                    $pValues[] = [
                        'operator' => $op,
                        'value' => $val,
                        'is_significant' => $isSig,
                        'raw' => trim($m[0]),
                        'context_tokens' => $this->contentTokens($text),
                        'location' => $loc,
                    ];
                }
            }

            // Outcome / Conclusion polarity & causal claims
            $isNonSigText = (bool) preg_match('/\b(?:no\s+significant(?:\s+difference|\s+effect|\s+association)?|not\s+statistically\s+significant|non[\-\s]?significant|did\s+not\s+(?:significantly\s+)?(?:differ|improve|reduce)|no\s+difference\s+was\s+observed)\b|(?:لم\s+تكن\s+(?:هناك\s+)?فروق\s+دالة|لا\s+توجد\s+فروق\s+ذات\s+دلالة|غير\s+دال(?:ة)?\s+إحصائياً|لم\s+يحقق\s+تحسناً\s+جوهرياً)/iu', $text);
            $isSigPosText = !$isNonSigText && (bool) preg_match('/\b(?:statistically\s+significant|significantly\s+(?:improved|increased|reduced|lower|higher|outperformed|correlated)|markedly\s+improved|highly\s+effective|confirmed\s+superiority)\b|(?:دال(?:ة)?\s+إحصائياً|تحسن(?:ت)?\s+بشكل\s+ملحوظ|فروق\s+ذات\s+دلالة\s+إحصائية|فعّال\s+جداً|تفوق\s+بشكل\s+واضح)/iu', $text);
            $isCausalClaim = (bool) preg_match('/\b(?:proves?\s+that|causes?|directly\s+causes?|causally\s+leads?\s+to|definitively\s+establishes?)\b|(?:يثبت\s+(?:بشكل\s+قاطع\s+)?أن|يسبب\s+مباشرة|علاقة\s+سببية\s+مباشرة)/iu', $text);

            if ($isNonSigText || $isSigPosText || $isCausalClaim) {
                $polaritySignals[] = [
                    'polarity' => $isNonSigText ? 'null_or_non_significant' : ($isSigPosText ? 'positive_significant' : 'neutral'),
                    'causal_claim' => $isCausalClaim,
                    'tokens' => $this->contentTokens($text),
                    'text' => $text,
                    'location' => $loc,
                ];
            }
        }

        return [
            'sample_sizes' => $sampleSizes,
            'dates' => $dates,
            'durations' => $durations,
            'study_designs' => $studyDesigns,
            'analytical_methods' => $analyticalMethods,
            'metric_values' => $metricValues,
            'p_values' => $pValues,
            'polarity_signals' => $polaritySignals,
        ];
    }

    /**
     * Extracts normalized bilingual content tokens for domain/concept grounding.
     *
     * @return string[]
     */
    public function contentTokens(string $text): array
    {
        $clean = TextNormalizer::normalizeArabicLetters(TextNormalizer::stripDiacritics(TextNormalizer::normalizeDigits($text)));
        $clean = mb_strtolower($clean, 'UTF-8');
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $clean) ?: [];
        $stop = [
            'the', 'and', 'for', 'with', 'that', 'this', 'from', 'were', 'was', 'are', 'our', 'has', 'have', 'been',
            'study', 'research', 'paper', 'results', 'methods', 'conclusion', 'findings', 'abstract', 'using', 'based',
            'في', 'من', 'على', 'إلى', 'عن', 'مع', 'هذه', 'هذا', 'التي', 'الذي', 'تم', 'تمت', 'بين', 'أن', 'إن',
            'الدراسة', 'البحث', 'نتائج', 'النتائج', 'المستخلص', 'الخلاصة', 'تهدف', 'أظهرت',
        ];
        $tokens = [];
        foreach ($parts as $w) {
            if (mb_strlen($w, 'UTF-8') < 3 || in_array($w, $stop, true)) {
                continue;
            }
            $tokens[$w] = true;
        }
        return array_keys($tokens);
    }

    /**
     * Computes Jaccard + overlap similarity between token sets.
     *
     * @param string[] $a
     * @param string[] $b
     */
    public function tokenOverlapRatio(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $inter = count(array_intersect($a, $b));
        if ($inter === 0) {
            return 0.0;
        }
        $minSize = min(count($a), count($b));
        return round($inter / max(1, $minSize), 4);
    }

    private function durationToDays(int $val, string $unit): int
    {
        if ($val <= 0) {
            return 0;
        }
        if (str_starts_with($unit, 'day') || str_contains($unit, 'يوم') || str_contains($unit, 'أيام')) {
            return $val;
        }
        if (str_starts_with($unit, 'week') || str_contains($unit, 'أسبوع') || str_contains($unit, 'أسابيع')) {
            return $val * 7;
        }
        if (str_starts_with($unit, 'month') || str_contains($unit, 'شهر') || str_contains($unit, 'أشهر')) {
            return $val * 30;
        }
        if (str_starts_with($unit, 'year') || str_contains($unit, 'سن')) {
            return $val * 365;
        }
        return 0;
    }
}
