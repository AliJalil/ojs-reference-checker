<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\EthicsRules;

use APP\plugins\generic\referenceChecker\services\TextNormalizer;

/**
 * Resolves journal-specific publication compliance policies, research discipline
 * expectations, and PRISMA/CONSORT/STROBE/CARE/ARRIVE guideline triggers.
 */
class EthicsPolicyRegistry
{
    /** @var string[] */
    public const VALID_POLICIES = [
        'standard_icmje',
        'strict_biomedical',
        'open_science',
        'humanities_minimal',
    ];

    /** @var string[] */
    public const VALID_DISCIPLINES = [
        'auto',
        'general_empirical',
        'medicine_clinical',
        'animal_preclinical',
        'social_education',
        'engineering_cs',
        'humanities_qualitative',
    ];

    /** @var string[] */
    public const DECLARATION_KEYS = [
        'ethics_approval',
        'ethics_committee_and_id',
        'informed_consent',
        'animal_ethics',
        'conflict_of_interest',
        'funding',
        'data_availability',
        'author_contributions',
        'trial_registration',
        'acknowledgements',
    ];

    /** @var string[] */
    public const SUPPORTED_GUIDELINES = [
        'PRISMA',
        'CONSORT',
        'STROBE',
        'CARE',
        'ARRIVE',
    ];

    /**
     * @return array<string, array{en: string, ar: string}>
     */
    public static function getDeclarationLabels(): array
    {
        return [
            'ethics_approval' => [
                'en' => 'Institutional Ethics Approval',
                'ar' => 'الموافقة الأخلاقية المؤسسية',
            ],
            'ethics_committee_and_id' => [
                'en' => 'Ethics Committee Name & Approval Number',
                'ar' => 'اسم لجنة الأخلاقيات ورقم الموافقة',
            ],
            'informed_consent' => [
                'en' => 'Informed Consent Declaration',
                'ar' => 'إقرار الموافقة المستنيرة',
            ],
            'animal_ethics' => [
                'en' => 'Animal Research Ethics Approval',
                'ar' => 'موافقة أخلاقيات أبحاث الحيوان',
            ],
            'conflict_of_interest' => [
                'en' => 'Conflict of Interest Declaration',
                'ar' => 'إفصاح تضارب المصالح',
            ],
            'funding' => [
                'en' => 'Funding Statement',
                'ar' => 'بيان التمويل والدعم المالي',
            ],
            'data_availability' => [
                'en' => 'Data Availability Statement',
                'ar' => 'بيان إتاحة البيانات',
            ],
            'author_contributions' => [
                'en' => 'Author Contributions Statement',
                'ar' => 'بيان إسهامات المؤلفين',
            ],
            'trial_registration' => [
                'en' => 'Clinical Trial / Protocol Registration ID',
                'ar' => 'معرف تسجيل التجربة السريرية / البروتوكول',
            ],
            'acknowledgements' => [
                'en' => 'Acknowledgements & Relevant Disclosures',
                'ar' => 'الشكر والتقدير والإفصاحات ذات الصلة',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function resolveProfile(string $fullText, array $signals, array $options = []): array
    {
        $requestedPolicy = trim((string) ($options['ethics_journal_policy'] ?? 'standard_icmje'));
        if (!in_array($requestedPolicy, self::VALID_POLICIES, true)) {
            $requestedPolicy = 'standard_icmje';
        }

        $requestedDiscipline = trim((string) ($options['ethics_discipline'] ?? ($options['statistical_discipline'] ?? 'auto')));
        if (!in_array($requestedDiscipline, self::VALID_DISCIPLINES, true)) {
            $requestedDiscipline = 'auto';
        }

        $detectedDiscipline = self::detectDiscipline($fullText, $signals);
        $effectiveDiscipline = $requestedDiscipline === 'auto' ? $detectedDiscipline : $requestedDiscipline;

        $policyMeta = self::getPolicyMetadata($requestedPolicy);
        $disciplineMeta = self::getDisciplineMetadata($effectiveDiscipline);

        // Baseline declaration policy levels:
        // 'mandatory' | 'conditional' | 'recommended' | 'optional'
        $requirements = [
            'ethics_approval' => 'conditional',
            'ethics_committee_and_id' => 'conditional',
            'informed_consent' => 'conditional',
            'animal_ethics' => 'conditional',
            'conflict_of_interest' => 'mandatory',
            'funding' => 'mandatory',
            'data_availability' => 'recommended',
            'author_contributions' => 'recommended',
            'trial_registration' => 'conditional',
            'acknowledgements' => 'optional',
        ];

        // Journal policy presets
        if ($requestedPolicy === 'strict_biomedical') {
            $requirements['data_availability'] = 'mandatory';
            $requirements['author_contributions'] = 'mandatory';
            $requirements['acknowledgements'] = 'recommended';
        } elseif ($requestedPolicy === 'open_science') {
            $requirements['data_availability'] = 'mandatory';
            $requirements['author_contributions'] = 'mandatory';
            $requirements['acknowledgements'] = 'recommended';
        } elseif ($requestedPolicy === 'humanities_minimal') {
            $requirements['funding'] = 'recommended';
            $requirements['data_availability'] = 'optional';
            $requirements['author_contributions'] = 'optional';
        }

        // Discipline adjustments (when policy isn't humanities_minimal)
        if ($requestedPolicy !== 'humanities_minimal') {
            if ($effectiveDiscipline === 'medicine_clinical') {
                $requirements['data_availability'] = $requirements['data_availability'] === 'optional' ? 'recommended' : $requirements['data_availability'];
                $requirements['author_contributions'] = 'mandatory';
            } elseif ($effectiveDiscipline === 'engineering_cs') {
                if ($requirements['data_availability'] === 'optional') {
                    $requirements['data_availability'] = 'recommended';
                }
            } elseif ($effectiveDiscipline === 'humanities_qualitative' && $requestedPolicy === 'standard_icmje') {
                $requirements['data_availability'] = 'optional';
                $requirements['author_contributions'] = 'recommended';
            }
        }

        // Journal-specific custom mandatory declarations (array or comma-separated string)
        $customMandatory = $options['ethics_custom_mandatory'] ?? [];
        if (is_string($customMandatory)) {
            $customMandatory = array_filter(array_map('trim', explode(',', $customMandatory)));
        }
        if (is_array($customMandatory)) {
            foreach ($customMandatory as $key) {
                $k = trim((string) $key);
                if (in_array($k, self::DECLARATION_KEYS, true)) {
                    $requirements[$k] = 'mandatory';
                }
            }
        }

        // Fine-grained overrides map: ['data_availability' => 'mandatory', ...]
        $overrides = $options['ethics_policy_overrides'] ?? [];
        if (is_array($overrides)) {
            $validLevels = ['mandatory', 'conditional', 'recommended', 'optional', 'not_required'];
            foreach ($overrides as $key => $lvl) {
                $k = trim((string) $key);
                $l = trim((string) $lvl);
                if (in_array($k, self::DECLARATION_KEYS, true) && in_array($l, $validLevels, true)) {
                    $requirements[$k] = $l;
                }
            }
        }

        // Required guidelines override if journal configures specific checklists
        $customGuidelines = $options['ethics_enforced_guidelines'] ?? [];
        if (is_string($customGuidelines)) {
            $customGuidelines = array_filter(array_map(static fn(string $s): string => strtoupper(trim($s)), explode(',', $customGuidelines)));
        }
        $enforcedGuidelines = [];
        if (is_array($customGuidelines)) {
            foreach ($customGuidelines as $g) {
                $gUp = strtoupper(trim((string) $g));
                if (in_array($gUp, self::SUPPORTED_GUIDELINES, true)) {
                    $enforcedGuidelines[] = $gUp;
                }
            }
        }

        return [
            'policy_id' => $requestedPolicy,
            'policy_label_en' => $policyMeta['en'],
            'policy_label_ar' => $policyMeta['ar'],
            'requested_discipline' => $requestedDiscipline,
            'detected_discipline' => $detectedDiscipline,
            'discipline_id' => $effectiveDiscipline,
            'discipline_label_en' => $disciplineMeta['en'],
            'discipline_label_ar' => $disciplineMeta['ar'],
            'requirements' => $requirements,
            'enforced_guidelines' => array_values(array_unique($enforcedGuidelines)),
            'strict_guidelines' => $requestedPolicy === 'strict_biomedical',
        ];
    }

    /**
     * @param array<string, mixed> $signals
     */
    private static function detectDiscipline(string $fullText, array $signals): string
    {
        $norm = mb_strtolower(TextNormalizer::normalizeArabicLetters(TextNormalizer::stripDiacritics($fullText)), 'UTF-8');

        $clinicalHits = preg_match_all('/\b(?:patients?|clinical\s+trial|randomized|randomised|cohort|placebo|hospital|diagnosis|therapy|biomarker|surgery|dose|consort|strobe|prisma|care\s+guideline)\b|(?:مرضى|سريري|تشخيص|علاج|مستشفى|دواء|جرعة)/iu', $norm);
        $animalHits = preg_match_all('/\b(?:mice|mouse|rats?|sprague[\-\s]?dawley|wistar|c57bl|balb\/c|zebrafish|animal\s+model|iacuc|euthanasia|xenograft|arrive)\b|(?:فئران|جرذان|حيوانات\s+التجارب|نموذج\s+حيواني)/iu', $norm);
        $socialHits = preg_match_all('/\b(?:students?|teachers?|participants?|questionnaire|survey|likert|curriculum|pedagog|classroom|apa|psycholog)\b|(?:الطلبة|الطلاب|المعلم|استبيان|تربوي|نفسي|مقياس\s+ليكرت)/iu', $norm);
        $engHits = preg_match_all('/\b(?:algorithm|dataset|benchmark|neural\s+network|transformer|deep\s+learning|throughput|latency|software|github|open[\-\s]?source|hyperparameter)\b|(?:خوارزمية|تعلم\s+عميق|ذكاء\s+اصطناعي|مجموعة\s+بيانات|برمجيات)/iu', $norm);
        $humHits = preg_match_all('/\b(?:hermeneutic|historiograph|literary|philosoph|theolog|archival|manuscript\s+tradition|jurisprudence|fiqh|discourse\s+analysis)\b|(?:تاريخي|فلسفي|أدبي|تراثي|فقه|منهج\s+تاريخي|تحليل\s+خطاب)/iu', $norm);

        $hasHumanOrAnimal = !empty($signals['has_human_subjects']) || !empty($signals['has_animal_subjects']);

        if ($animalHits >= 2 && $animalHits > $clinicalHits) {
            return 'animal_preclinical';
        }
        if ($clinicalHits >= 2) {
            return 'medicine_clinical';
        }
        if ($animalHits >= 1) {
            return 'animal_preclinical';
        }
        if ($socialHits >= 2) {
            return 'social_education';
        }
        if ($engHits >= 2 && !$hasHumanOrAnimal) {
            return 'engineering_cs';
        }
        if ($humHits >= 2 && !$hasHumanOrAnimal) {
            return 'humanities_qualitative';
        }

        return 'general_empirical';
    }

    /**
     * @return array{en: string, ar: string}
     */
    private static function getPolicyMetadata(string $policy): array
    {
        return match ($policy) {
            'strict_biomedical' => [
                'en' => 'Strict Biomedical & Clinical Policy (ICMJE + Reporting Guidelines)',
                'ar' => 'السياسة الطبية الصارمة (ICMJE وإرشادات التبليغ المعيارية)',
            ],
            'open_science' => [
                'en' => 'Open Science & Data Transparency Policy',
                'ar' => 'سياسة العلم المفتوح وشفافية البيانات',
            ],
            'humanities_minimal' => [
                'en' => 'Humanities & Conceptual Scholarship Policy',
                'ar' => 'سياسة العلوم الإنسانية والدراسات النظرية',
            ],
            default => [
                'en' => 'Standard ICMJE / COPE Editorial Compliance Policy',
                'ar' => 'السياسة التحريرية القياسية (ICMJE / COPE)',
            ],
        };
    }

    /**
     * @return array{en: string, ar: string}
     */
    private static function getDisciplineMetadata(string $discipline): array
    {
        return match ($discipline) {
            'medicine_clinical' => [
                'en' => 'Medicine, Clinical & Health Sciences',
                'ar' => 'العلوم الطبية والصحية والسريرية',
            ],
            'animal_preclinical' => [
                'en' => 'Preclinical & Animal Research',
                'ar' => 'الأبحاث قبل السريرية والتجارب الحيوانية',
            ],
            'social_education' => [
                'en' => 'Social Sciences, Psychology & Education',
                'ar' => 'العلوم الاجتماعية والتربوية والنفسية',
            ],
            'engineering_cs' => [
                'en' => 'Engineering & Computer Science',
                'ar' => 'الهندسة وعلوم الحاسوب',
            ],
            'humanities_qualitative' => [
                'en' => 'Humanities & Qualitative Studies',
                'ar' => 'العلوم الإنسانية والدراسات النوعية',
            ],
            default => [
                'en' => 'General Empirical Research',
                'ar' => 'البحث العلمي والتجريبي العام',
            ],
        };
    }
}
