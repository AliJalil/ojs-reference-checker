<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\StatRules;

use APP\plugins\generic\referenceChecker\services\TextNormalizer;

/**
 * Configurable research-discipline profiles governing mandatory deficiencies vs.
 * optional recommendations in statistical reporting audits.
 */
class DisciplineProfileRegistry
{
    /** @var string[] */
    public const VALID_DISCIPLINES = [
        'auto',
        'general_empirical',
        'medicine_clinical',
        'social_education',
        'engineering_cs',
        'humanities_qualitative',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function resolveProfile(string $requestedDiscipline, string $fullText, array $extractedSummary): array
    {
        $discipline = in_array($requestedDiscipline, self::VALID_DISCIPLINES, true)
            ? $requestedDiscipline
            : 'auto';

        $detected = self::detectDiscipline($fullText, $extractedSummary);
        $effective = $discipline === 'auto' ? $detected : $discipline;

        $profiles = [
            'medicine_clinical' => [
                'id' => 'medicine_clinical',
                'label_en' => 'Medicine, Clinical & Health Sciences',
                'label_ar' => 'العلوم الطبية والصحية والسريرية',
                'sample_size_level' => 'deficiency',
                'dispersion_level' => 'deficiency',
                'df_level' => 'deficiency',
                'ci_level' => 'deficiency',
                'effect_size_level' => 'recommendation',
                'p_format_level' => 'deficiency',
                'proportion_level' => 'deficiency',
                'cross_consistency_level' => 'deficiency',
                'suspicious_math_level' => 'deficiency',
                'check_effect_sizes_for_tests' => true,
                'check_ci_for_tests' => true,
            ],
            'social_education' => [
                'id' => 'social_education',
                'label_en' => 'Social Sciences, Psychology & Education (APA)',
                'label_ar' => 'العلوم الاجتماعية والتربوية والنفسية (APA)',
                'sample_size_level' => 'deficiency',
                'dispersion_level' => 'deficiency',
                'df_level' => 'deficiency',
                'ci_level' => 'recommendation',
                'effect_size_level' => 'deficiency',
                'p_format_level' => 'deficiency',
                'proportion_level' => 'deficiency',
                'cross_consistency_level' => 'deficiency',
                'suspicious_math_level' => 'deficiency',
                'check_effect_sizes_for_tests' => true,
                'check_ci_for_tests' => true,
            ],
            'engineering_cs' => [
                'id' => 'engineering_cs',
                'label_en' => 'Engineering, Computer Science & AI',
                'label_ar' => 'الهندسة وعلوم الحاسوب والذكاء الاصطناعي',
                'sample_size_level' => 'recommendation',
                'dispersion_level' => 'recommendation',
                'df_level' => 'deficiency',
                'ci_level' => 'recommendation',
                'effect_size_level' => 'recommendation',
                'p_format_level' => 'deficiency',
                'proportion_level' => 'deficiency',
                'cross_consistency_level' => 'deficiency',
                'suspicious_math_level' => 'deficiency',
                'check_effect_sizes_for_tests' => false,
                'check_ci_for_tests' => false,
            ],
            'humanities_qualitative' => [
                'id' => 'humanities_qualitative',
                'label_en' => 'Humanities, Law & Qualitative Studies',
                'label_ar' => 'العلوم الإنسانية والقانونية والدراسات النوعية',
                'sample_size_level' => 'recommendation',
                'dispersion_level' => 'recommendation',
                'df_level' => 'recommendation',
                'ci_level' => 'none',
                'effect_size_level' => 'none',
                'p_format_level' => 'deficiency',
                'proportion_level' => 'deficiency',
                'cross_consistency_level' => 'deficiency',
                'suspicious_math_level' => 'deficiency',
                'check_effect_sizes_for_tests' => false,
                'check_ci_for_tests' => false,
            ],
            'general_empirical' => [
                'id' => 'general_empirical',
                'label_en' => 'General Empirical Research',
                'label_ar' => 'البحث التجريبي والكمي العام',
                'sample_size_level' => 'deficiency',
                'dispersion_level' => 'deficiency',
                'df_level' => 'deficiency',
                'ci_level' => 'recommendation',
                'effect_size_level' => 'recommendation',
                'p_format_level' => 'deficiency',
                'proportion_level' => 'deficiency',
                'cross_consistency_level' => 'deficiency',
                'suspicious_math_level' => 'deficiency',
                'check_effect_sizes_for_tests' => true,
                'check_ci_for_tests' => true,
            ],
        ];

        $profile = $profiles[$effective] ?? $profiles['general_empirical'];
        $profile['requested_discipline'] = $discipline;
        $profile['detected_discipline'] = $detected;
        return $profile;
    }

    public static function detectDiscipline(string $fullText, array $extractedSummary): string
    {
        $norm = TextNormalizer::normalizeForComparison($fullText);
        if ($norm === '') {
            return 'general_empirical';
        }

        $scores = [
            'medicine_clinical' => 0,
            'social_education' => 0,
            'engineering_cs' => 0,
            'humanities_qualitative' => 0,
        ];

        $keywords = [
            'medicine_clinical' => ['patient', 'patients', 'clinical', 'randomized', 'placebo', 'mortality', 'diagnosis', 'hospital', 'cohort', 'odds ratio', 'hazard ratio', 'مرضى', 'مريض', 'سريري', 'علاج', 'تشخيص', 'مستشفى', 'تجربة سريرية'],
            'social_education' => ['student', 'students', 'questionnaire', 'likert', 'curriculum', 'pedagogy', 'survey', 'cronbach', 'achievement', 'psychological', 'طلبة', 'طلاب', 'استبانة', 'مقياس', 'تحصيل', 'تربوي', 'اجتماعي', 'نفسي', 'معلم'],
            'engineering_cs' => ['algorithm', 'neural', 'precision', 'recall', 'f1', 'accuracy', 'dataset', 'benchmark', 'ablation', 'latency', 'throughput', 'خوارزمية', 'تعلم عميق', 'دقة التصنيف', 'شبكة عصبية', 'قاعدة بيانات'],
            'humanities_qualitative' => ['jurisprudence', 'statute', 'legislation', 'constitutional', 'hermeneutic', 'theology', 'literary', 'manuscript', 'historiography', 'فقه', 'تشريع', 'قانون', 'دستور', 'بلاغة', 'تفسير', 'تاريخي', 'أدبي'],
        ];

        foreach ($keywords as $disc => $words) {
            foreach ($words as $w) {
                $wNorm = TextNormalizer::normalizeForComparison($w);
                if ($wNorm !== '' && str_contains($norm, $wNorm)) {
                    $scores[$disc]++;
                }
            }
        }

        $hasTests = ((int) ($extractedSummary['inferential_tests_count'] ?? 0)) > 0
            || ((int) ($extractedSummary['p_values_count'] ?? 0)) > 0;

        arsort($scores);
        $topDisc = (string) array_key_first($scores);
        $topScore = (int) ($scores[$topDisc] ?? 0);

        if ($topDisc === 'humanities_qualitative' && $hasTests && $topScore < 4) {
            return 'general_empirical';
        }
        if ($topScore >= 2) {
            return $topDisc;
        }
        if (!$hasTests && ((int) ($extractedSummary['descriptives_count'] ?? 0)) === 0) {
            return 'humanities_qualitative';
        }

        return 'general_empirical';
    }
}
