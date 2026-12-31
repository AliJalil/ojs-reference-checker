<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\StructureProfiles;

use APP\plugins\generic\referenceChecker\services\TextNormalizer;

/**
 * Configurable research-discipline structural profiles and journal-specific
 * manuscript templates. Avoids imposing IMRaD universally across humanities or
 * non-IMRaD fields while validating completeness, ordering, abstracts & keywords.
 */
class StructureProfileRegistry
{
    /** @var string[] */
    public const VALID_DISCIPLINES = [
        'auto',
        'medical_sciences',
        'engineering',
        'computer_science',
        'natural_sciences',
        'humanities',
        'social_sciences',
    ];

    /** @var string[] */
    public const VALID_TEMPLATES = [
        'auto_by_discipline',
        'imrad_standard',
        'ieee_cs_engineering',
        'apa_social_science',
        'humanities_monograph',
    ];

    /** @var string[] */
    public const VALID_SECTIONS = [
        'abstract',
        'keywords',
        'introduction',
        'literature_review',
        'methods',
        'results',
        'discussion',
        'limitations',
        'conclusion',
        'future_work',
        'declarations',
        'references',
        'appendix',
    ];

    /**
     * @return array<string, array{en: string, ar: string}>
     */
    public static function getSectionLabels(): array
    {
        return [
            'abstract' => ['en' => 'Abstract', 'ar' => 'المستخلص'],
            'keywords' => ['en' => 'Keywords', 'ar' => 'الكلمات المفتاحية'],
            'introduction' => ['en' => 'Introduction', 'ar' => 'المقدمة'],
            'literature_review' => ['en' => 'Literature Review / Related Work', 'ar' => 'الدراسات السابقة / الإطار النظري'],
            'methods' => ['en' => 'Methodology / Methods', 'ar' => 'المنهجية والطرق'],
            'results' => ['en' => 'Results / Evaluation', 'ar' => 'النتائج'],
            'discussion' => ['en' => 'Discussion', 'ar' => 'المناقشة'],
            'limitations' => ['en' => 'Limitations / Threats to Validity', 'ar' => 'محددات الدراسة'],
            'conclusion' => ['en' => 'Conclusion(s)', 'ar' => 'الخاتمة والاستنتاجات'],
            'future_work' => ['en' => 'Future Work / Recommendations', 'ar' => 'الأعمال المستقبلية / التوصيات'],
            'declarations' => ['en' => 'Declarations / Acknowledgements', 'ar' => 'الإفصاحات / الشكر والتقدير'],
            'references' => ['en' => 'References / Bibliography', 'ar' => 'المصادر والمراجع'],
            'appendix' => ['en' => 'Appendix', 'ar' => 'الملاحق'],
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function resolveProfile(string $fullText, array $detectedTypes = [], array $options = []): array
    {
        $requestedDiscipline = trim((string) ($options['structure_discipline'] ?? 'auto'));
        if (!in_array($requestedDiscipline, self::VALID_DISCIPLINES, true)) {
            $requestedDiscipline = 'auto';
        }

        $detectedDiscipline = self::detectDiscipline($fullText, $detectedTypes);
        $effectiveDiscipline = $requestedDiscipline === 'auto' ? $detectedDiscipline : $requestedDiscipline;

        $requestedTemplate = trim((string) ($options['structure_template'] ?? 'auto_by_discipline'));
        if (!in_array($requestedTemplate, self::VALID_TEMPLATES, true)) {
            $requestedTemplate = 'auto_by_discipline';
        }

        $profiles = self::baseProfiles();
        $profile = $profiles[$effectiveDiscipline] ?? $profiles['natural_sciences'];

        // Apply journal template overrides when explicitly chosen
        if ($requestedTemplate === 'imrad_standard') {
            $profile['template_id'] = 'imrad_standard';
            $profile['structure_style'] = 'IMRaD';
            $profile['mandatory_sections'] = ['abstract', 'keywords', 'introduction', 'methods', 'results', 'discussion', 'references'];
            $profile['recommended_sections'] = ['limitations', 'conclusion'];
            $profile['expected_order'] = ['abstract', 'keywords', 'introduction', 'methods', 'results', 'discussion', 'conclusion', 'references'];
        } elseif ($requestedTemplate === 'ieee_cs_engineering') {
            $profile['template_id'] = 'ieee_cs_engineering';
            $profile['structure_style'] = 'Engineering / IEEE / CS';
            $profile['mandatory_sections'] = ['abstract', 'keywords', 'introduction', 'methods', 'results', 'conclusion', 'references'];
            $profile['recommended_sections'] = ['literature_review', 'limitations', 'future_work'];
            $profile['expected_order'] = ['abstract', 'keywords', 'introduction', 'literature_review', 'methods', 'results', 'discussion', 'conclusion', 'references'];
        } elseif ($requestedTemplate === 'apa_social_science') {
            $profile['template_id'] = 'apa_social_science';
            $profile['structure_style'] = 'Social Sciences / APA';
            $profile['mandatory_sections'] = ['abstract', 'keywords', 'introduction', 'methods', 'results', 'discussion', 'references'];
            $profile['recommended_sections'] = ['literature_review', 'limitations', 'conclusion'];
            $profile['expected_order'] = ['abstract', 'keywords', 'introduction', 'literature_review', 'methods', 'results', 'discussion', 'conclusion', 'references'];
        } elseif ($requestedTemplate === 'humanities_monograph') {
            $profile['template_id'] = 'humanities_monograph';
            $profile['structure_style'] = 'Thematic / Humanities';
            $profile['mandatory_sections'] = ['abstract', 'introduction', 'conclusion', 'references'];
            $profile['recommended_sections'] = ['keywords'];
            $profile['expected_order'] = ['abstract', 'keywords', 'introduction', 'conclusion', 'references'];
            $profile['allow_thematic_body'] = true;
            $profile['min_thematic_body_sections'] = 2;
        } else {
            $profile['template_id'] = 'auto_by_discipline';
        }

        // Support configurable journal-specific custom required sections & order
        $customMandatory = $options['structure_custom_sections'] ?? [];
        if (is_string($customMandatory)) {
            $customMandatory = array_filter(array_map('trim', explode(',', $customMandatory)));
        }
        if (is_array($customMandatory) && $customMandatory !== []) {
            $validCustom = [];
            foreach ($customMandatory as $sec) {
                $s = trim((string) $sec);
                if (in_array($s, self::VALID_SECTIONS, true)) {
                    $validCustom[] = $s;
                }
            }
            if ($validCustom !== []) {
                $profile['mandatory_sections'] = array_values(array_unique($validCustom));
                $profile['template_id'] = 'custom_journal_template';
            }
        }

        $customOrder = $options['structure_custom_order'] ?? null;
        if (is_array($customOrder) && $customOrder !== []) {
            $validOrder = array_values(array_filter(array_map('strval', $customOrder), static fn(string $s): bool => in_array($s, self::VALID_SECTIONS, true)));
            if ($validOrder !== []) {
                $profile['expected_order'] = $validOrder;
            }
        }

        if (array_key_exists('require_structured_abstract', $options)) {
            $profile['require_structured_abstract'] = (bool) $options['require_structured_abstract'];
        }
        if (isset($options['min_keywords'])) {
            $profile['min_keywords'] = max(0, (int) $options['min_keywords']);
        }
        if (isset($options['max_keywords'])) {
            $profile['max_keywords'] = max(1, (int) $options['max_keywords']);
        }
        if (isset($options['min_section_words'])) {
            $profile['min_section_words'] = max(3, (int) $options['min_section_words']);
        }

        $profile['requested_discipline'] = $requestedDiscipline;
        $profile['detected_discipline'] = $detectedDiscipline;
        $profile['discipline_id'] = $effectiveDiscipline;

        return $profile;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function baseProfiles(): array
    {
        return [
            'medical_sciences' => [
                'label_en' => 'Medical & Clinical Sciences (IMRaD)',
                'label_ar' => 'العلوم الطبية والسريرية (IMRaD)',
                'structure_style' => 'IMRaD (Medical)',
                'mandatory_sections' => ['abstract', 'keywords', 'introduction', 'methods', 'results', 'discussion', 'references'],
                'recommended_sections' => ['limitations', 'conclusion'],
                'expected_order' => ['abstract', 'keywords', 'introduction', 'methods', 'results', 'discussion', 'conclusion', 'references'],
                'conclusion_can_merge_into_discussion' => true,
                'require_structured_abstract' => true,
                'min_keywords' => 3,
                'max_keywords' => 10,
                'min_abstract_words' => 80,
                'max_abstract_words' => 400,
                'min_section_words' => 15,
                'allow_thematic_body' => false,
            ],
            'engineering' => [
                'label_en' => 'Engineering Sciences',
                'label_ar' => 'العلوم الهندسية',
                'structure_style' => 'Engineering Design & Evaluation',
                'mandatory_sections' => ['abstract', 'keywords', 'introduction', 'methods', 'results', 'conclusion', 'references'],
                'recommended_sections' => ['literature_review', 'limitations', 'future_work'],
                'expected_order' => ['abstract', 'keywords', 'introduction', 'literature_review', 'methods', 'results', 'discussion', 'conclusion', 'references'],
                'conclusion_can_merge_into_discussion' => false,
                'require_structured_abstract' => false,
                'min_keywords' => 3,
                'max_keywords' => 8,
                'min_abstract_words' => 60,
                'max_abstract_words' => 350,
                'min_section_words' => 15,
                'allow_thematic_body' => false,
            ],
            'computer_science' => [
                'label_en' => 'Computer Science & Software Engineering',
                'label_ar' => 'علوم الحاسوب وهندسة البرمجيات',
                'structure_style' => 'CS / Empirical Evaluation',
                'mandatory_sections' => ['abstract', 'keywords', 'introduction', 'methods', 'results', 'conclusion', 'references'],
                'recommended_sections' => ['literature_review', 'limitations', 'future_work'],
                'expected_order' => ['abstract', 'keywords', 'introduction', 'literature_review', 'methods', 'results', 'discussion', 'conclusion', 'references'],
                'conclusion_can_merge_into_discussion' => false,
                'require_structured_abstract' => false,
                'min_keywords' => 3,
                'max_keywords' => 8,
                'min_abstract_words' => 60,
                'max_abstract_words' => 350,
                'min_section_words' => 15,
                'allow_thematic_body' => false,
            ],
            'natural_sciences' => [
                'label_en' => 'Natural Sciences (IMRaD)',
                'label_ar' => 'العلوم الطبيعية (IMRaD)',
                'structure_style' => 'IMRaD (Natural Sciences)',
                'mandatory_sections' => ['abstract', 'keywords', 'introduction', 'methods', 'results', 'discussion', 'references'],
                'recommended_sections' => ['conclusion', 'limitations'],
                'expected_order' => ['abstract', 'keywords', 'introduction', 'methods', 'results', 'discussion', 'conclusion', 'references'],
                'conclusion_can_merge_into_discussion' => true,
                'require_structured_abstract' => false,
                'min_keywords' => 3,
                'max_keywords' => 8,
                'min_abstract_words' => 60,
                'max_abstract_words' => 380,
                'min_section_words' => 15,
                'allow_thematic_body' => false,
            ],
            'humanities' => [
                'label_en' => 'Humanities & Conceptual Scholarship',
                'label_ar' => 'العلوم الإنسانية والدراسات النقدية والتاريخية',
                'structure_style' => 'Thematic / Argumentative Essay',
                'mandatory_sections' => ['abstract', 'introduction', 'conclusion', 'references'],
                'recommended_sections' => ['keywords'],
                'expected_order' => ['abstract', 'keywords', 'introduction', 'conclusion', 'references'],
                'conclusion_can_merge_into_discussion' => true,
                'require_structured_abstract' => false,
                'min_keywords' => 3,
                'max_keywords' => 8,
                'min_abstract_words' => 50,
                'max_abstract_words' => 380,
                'min_section_words' => 15,
                'allow_thematic_body' => true,
                'min_thematic_body_sections' => 2,
            ],
            'social_sciences' => [
                'label_en' => 'Social, Behavioral & Educational Sciences',
                'label_ar' => 'العلوم الاجتماعية والتربوية والسلوكية',
                'structure_style' => 'Social Sciences / APA Empirical',
                'mandatory_sections' => ['abstract', 'keywords', 'introduction', 'methods', 'results', 'discussion', 'references'],
                'recommended_sections' => ['literature_review', 'limitations', 'conclusion', 'future_work'],
                'expected_order' => ['abstract', 'keywords', 'introduction', 'literature_review', 'methods', 'results', 'discussion', 'conclusion', 'references'],
                'conclusion_can_merge_into_discussion' => true,
                'require_structured_abstract' => false,
                'min_keywords' => 3,
                'max_keywords' => 8,
                'min_abstract_words' => 60,
                'max_abstract_words' => 380,
                'min_section_words' => 15,
                'allow_thematic_body' => false,
            ],
        ];
    }

    /**
     * @param string[] $detectedTypes
     */
    private static function detectDiscipline(string $fullText, array $detectedTypes): string
    {
        $norm = mb_strtolower(TextNormalizer::normalizeArabicLetters(TextNormalizer::stripDiacritics($fullText)), 'UTF-8');

        $scores = [
            'medical_sciences' => preg_match_all('/\b(?:patients?|clinical|randomized|hospital|diagnosis|therapy|pathology|surgery|placebo|cohort|medical)\b|(?:مرضى|سريري|تشخيص|علاج|مستشفى|دواء|طب)/iu', $norm),
            'computer_science' => preg_match_all('/\b(?:algorithm|neural\s+network|deep\s+learning|transformer|benchmark|dataset|ablation|threats?\s+to\s+validity|github|software\s+engineering|latency)\b|(?:خوارزمية|تعلم\s+عميق|ذكاء\s+اصطناعي|هندسة\s+البرمجيات|بيانات)/iu', $norm),
            'engineering' => preg_match_all('/\b(?:prototype|fabrication|finite\s+element|thermodynamic|voltage|circuit|structural\s+load|mechanical|hardware|sensor|control\s+system)\b|(?:نموذج\s+أولي|دائرة\s+كهربائية|ميكانيك|هندسة|تحكم|استشعار)/iu', $norm),
            'natural_sciences' => preg_match_all('/\b(?:spectroscop|molecul|photosynthes|genome|cataly|isotope|crystallograph|ecological|sediment|quantum)\b|(?:جزيء|طيف|تفاعل\s+كيميائي|جينوم|بيئي|فيزياء|كيمياء|أحياء)/iu', $norm),
            'social_sciences' => preg_match_all('/\b(?:students?|teachers?|questionnaire|survey|likert|curriculum|pedagog|psycholog|sociolog|anova|cronbach)\b|(?:الطلبة|الطلاب|المعلم|استبيان|تربوي|نفسي|اجتماعي|مقياس\s+ليكرت)/iu', $norm),
            'humanities' => preg_match_all('/\b(?:hermeneutic|historiograph|literary|philosoph|theolog|archival|manuscript\s+tradition|jurisprudence|fiqh|poetics|histori)\b|(?:تاريخي|فلسفي|أدبي|تراثي|فقه|بلاغة|شعر|منهج\s+تاريخي|تحليل\s+خطاب)/iu', $norm),
        ];

        arsort($scores);
        $topKey = (string) array_key_first($scores);
        $topVal = (int) ($scores[$topKey] ?? 0);
        if ($topVal >= 2) {
            return $topKey;
        }

        // Fallback clue: if explicit related work + no clinical terms
        if (in_array('literature_review', $detectedTypes, true) && in_array('future_work', $detectedTypes, true)) {
            return 'computer_science';
        }
        if (in_array('methods', $detectedTypes, true) && in_array('results', $detectedTypes, true)) {
            return 'natural_sciences';
        }

        return 'humanities';
    }
}
