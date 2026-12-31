<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Policy;

/**
 * Registry of reusable Journal Editorial Policy Templates and canonical
 * schemas for all configurable rule families. Keeps journal-specific policy
 * definitions completely decoupled from individual auditors.
 */
class PolicyTemplateRegistry
{
    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_RECOMMENDATION = 'recommendation';
    public const SEVERITY_BLOCKING = 'blocking';

    /** @var string[] */
    public const VALID_SEVERITIES = [
        self::SEVERITY_WARNING,
        self::SEVERITY_RECOMMENDATION,
        self::SEVERITY_BLOCKING,
    ];

    /** @var string[] */
    public const VALID_CITATION_STYLES = [
        'numbered',
        'author_year',
        'footnotes',
    ];

    /** @var string[] */
    public const RULE_KEYS = [
        'reference_count',
        'reference_recency',
        'citation_style',
        'abstract_length',
        'keyword_count',
        'manuscript_word_limit',
        'figure_table_limits',
        'required_sections',
        'ethics_disclosures',
        'reporting_guidelines',
        'discipline_rules',
    ];

    /**
     * Returns all built-in reusable editorial policy templates.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getTemplates(): array
    {
        return [
            'standard_peer_review' => [
                'template_id' => 'standard_peer_review',
                'name_en' => 'Standard Peer-Reviewed Journal Policy',
                'name_ar' => 'السياسة القياسية للمجلات المحكمة',
                'description_en' => 'Balanced peer-review baseline covering references, structure, disclosures, and editorial limits.',
                'description_ar' => 'سياسة متوازنة للمجلات المحكمة تغطي المراجع وبنية البحث والإفصاحات وحدود النشر.',
                'rules' => [
                    'reference_count' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min' => 15,
                        'max' => 120,
                    ],
                    'reference_recency' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'min_recent_5y_pct' => 25,
                        'max_median_age_years' => 12,
                    ],
                    'citation_style' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'allowed_styles' => ['numbered', 'author_year', 'footnotes'],
                        'disallow_mixed' => true,
                    ],
                    'abstract_length' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min_words' => 120,
                        'max_words' => 350,
                        'require_structured' => false,
                    ],
                    'keyword_count' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'min' => 3,
                        'max' => 8,
                    ],
                    'manuscript_word_limit' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min_words' => 2000,
                        'max_words' => 10000,
                    ],
                    'figure_table_limits' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'max_tables' => 8,
                        'max_figures' => 8,
                        'max_total' => 12,
                    ],
                    'required_sections' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'sections' => ['abstract', 'introduction', 'methods', 'results', 'discussion', 'conclusion', 'references'],
                    ],
                    'ethics_disclosures' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'ethics_policy' => 'standard_icmje',
                        'mandatory_declarations' => ['conflict_of_interest', 'funding'],
                    ],
                    'reporting_guidelines' => [
                        'enabled' => false,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'required_guidelines' => [],
                        'mode' => 'any',
                    ],
                    'discipline_rules' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'discipline' => 'auto',
                        'statistical_discipline' => 'auto',
                        'structure_discipline' => 'auto',
                        'structure_template' => 'auto_by_discipline',
                        'require_effect_size_and_ci' => false,
                        'require_sample_size' => false,
                        'max_self_citation_pct' => 25,
                    ],
                ],
            ],

            'strict_biomedical_clinical' => [
                'template_id' => 'strict_biomedical_clinical',
                'name_en' => 'Strict Biomedical & Clinical Trial Policy',
                'name_ar' => 'السياسة الصارمة للعلوم الطبية والتجارب السريرية',
                'description_en' => 'Blocking enforcement for IMRaD, structured abstracts, IRB/consent/COI disclosures, and CONSORT/PRISMA/STROBE/CARE/ARRIVE guidelines.',
                'description_ar' => 'سياسة ملزمة للعلوم الطبية تشترط البنية العلمية والمستخلص المهيكل والموافقات الأخلاقية والإرشادات المعيارية.',
                'rules' => [
                    'reference_count' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min' => 20,
                        'max' => 100,
                    ],
                    'reference_recency' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min_recent_5y_pct' => 35,
                        'max_median_age_years' => 8,
                    ],
                    'citation_style' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'allowed_styles' => ['numbered'],
                        'disallow_mixed' => true,
                    ],
                    'abstract_length' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_BLOCKING,
                        'min_words' => 150,
                        'max_words' => 300,
                        'require_structured' => true,
                    ],
                    'keyword_count' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min' => 4,
                        'max' => 8,
                    ],
                    'manuscript_word_limit' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min_words' => 2500,
                        'max_words' => 6000,
                    ],
                    'figure_table_limits' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'max_tables' => 6,
                        'max_figures' => 6,
                        'max_total' => 8,
                    ],
                    'required_sections' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_BLOCKING,
                        'sections' => ['abstract', 'keywords', 'introduction', 'methods', 'results', 'discussion', 'conclusion', 'references'],
                    ],
                    'ethics_disclosures' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_BLOCKING,
                        'ethics_policy' => 'strict_biomedical',
                        'mandatory_declarations' => ['ethics_approval', 'informed_consent', 'conflict_of_interest', 'funding', 'data_availability'],
                    ],
                    'reporting_guidelines' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'required_guidelines' => ['CONSORT', 'PRISMA', 'STROBE', 'CARE', 'ARRIVE'],
                        'mode' => 'any',
                    ],
                    'discipline_rules' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'discipline' => 'medicine_clinical',
                        'statistical_discipline' => 'medicine_clinical',
                        'structure_discipline' => 'medical_sciences',
                        'structure_template' => 'imrad_standard',
                        'require_effect_size_and_ci' => true,
                        'require_sample_size' => true,
                        'max_self_citation_pct' => 20,
                    ],
                ],
            ],

            'engineering_ieee_cs' => [
                'template_id' => 'engineering_ieee_cs',
                'name_en' => 'Engineering & Computer Science (IEEE Style)',
                'name_ar' => 'سياسة الهندسة وعلوم الحاسب (نمط IEEE)',
                'description_en' => 'Numbered citations, tight recent literature targets, generous figures/tables allowance, and engineering/CS structure.',
                'description_ar' => 'توثيق رقمي، حداثة عالية للمراجع، سماحية أوسع للأشكال والجداول، وبنية مخصصة للهندسة وعلوم الحاسب.',
                'rules' => [
                    'reference_count' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min' => 15,
                        'max' => 90,
                    ],
                    'reference_recency' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'min_recent_5y_pct' => 40,
                        'max_median_age_years' => 7,
                    ],
                    'citation_style' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_BLOCKING,
                        'allowed_styles' => ['numbered'],
                        'disallow_mixed' => true,
                    ],
                    'abstract_length' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min_words' => 100,
                        'max_words' => 250,
                        'require_structured' => false,
                    ],
                    'keyword_count' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'min' => 3,
                        'max' => 6,
                    ],
                    'manuscript_word_limit' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min_words' => 3000,
                        'max_words' => 11000,
                    ],
                    'figure_table_limits' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'max_tables' => 10,
                        'max_figures' => 14,
                        'max_total' => 20,
                    ],
                    'required_sections' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'sections' => ['abstract', 'keywords', 'introduction', 'methods', 'results', 'conclusion', 'references'],
                    ],
                    'ethics_disclosures' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'ethics_policy' => 'standard_icmje',
                        'mandatory_declarations' => ['conflict_of_interest', 'funding'],
                    ],
                    'reporting_guidelines' => [
                        'enabled' => false,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'required_guidelines' => [],
                        'mode' => 'any',
                    ],
                    'discipline_rules' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'discipline' => 'engineering_cs',
                        'statistical_discipline' => 'engineering_cs',
                        'structure_discipline' => 'computer_science',
                        'structure_template' => 'ieee_cs_engineering',
                        'require_effect_size_and_ci' => false,
                        'require_sample_size' => false,
                        'max_self_citation_pct' => 25,
                    ],
                ],
            ],

            'open_science_transparent' => [
                'template_id' => 'open_science_transparent',
                'name_en' => 'Open Science & Full Transparency Policy',
                'name_ar' => 'سياسة العلم المفتوح والشفافية البحثية',
                'description_en' => 'Emphasizes mandatory Data Availability, Author Contributions, COI, and Funding disclosures.',
                'description_ar' => 'تركّز على إلزامية إتاحة البيانات وإسهامات المؤلفين وتضارب المصالح والتمويل.',
                'rules' => [
                    'reference_count' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min' => 20,
                        'max' => 150,
                    ],
                    'reference_recency' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'min_recent_5y_pct' => 30,
                        'max_median_age_years' => 10,
                    ],
                    'citation_style' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'allowed_styles' => ['numbered', 'author_year', 'footnotes'],
                        'disallow_mixed' => true,
                    ],
                    'abstract_length' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min_words' => 150,
                        'max_words' => 350,
                        'require_structured' => false,
                    ],
                    'keyword_count' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'min' => 4,
                        'max' => 8,
                    ],
                    'manuscript_word_limit' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min_words' => 2500,
                        'max_words' => 12000,
                    ],
                    'figure_table_limits' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'max_tables' => 10,
                        'max_figures' => 10,
                        'max_total' => 16,
                    ],
                    'required_sections' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'sections' => ['abstract', 'introduction', 'methods', 'results', 'discussion', 'limitations', 'conclusion', 'references'],
                    ],
                    'ethics_disclosures' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_BLOCKING,
                        'ethics_policy' => 'open_science',
                        'mandatory_declarations' => ['data_availability', 'author_contributions', 'conflict_of_interest', 'funding'],
                    ],
                    'reporting_guidelines' => [
                        'enabled' => false,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'required_guidelines' => [],
                        'mode' => 'any',
                    ],
                    'discipline_rules' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'discipline' => 'general_empirical',
                        'statistical_discipline' => 'general_empirical',
                        'structure_discipline' => 'natural_sciences',
                        'structure_template' => 'auto_by_discipline',
                        'require_effect_size_and_ci' => true,
                        'require_sample_size' => true,
                        'max_self_citation_pct' => 25,
                    ],
                ],
            ],

            'humanities_monograph' => [
                'template_id' => 'humanities_monograph',
                'name_en' => 'Humanities, Law & Islamic Studies Policy',
                'name_ar' => 'سياسة العلوم الإنسانية والقانون والدراسات الشرعية',
                'description_en' => 'Supports footnote/author-year traditions, higher primary-source age tolerance, longer monograph manuscripts, and thematic sections.',
                'description_ar' => 'تراعي تقاليد التوثيق بالحواشي والمصادر التراثية والأبحاث المطوّلة دون فرض بنية IMRaD قسراً.',
                'rules' => [
                    'reference_count' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min' => 15,
                        'max' => 200,
                    ],
                    'reference_recency' => [
                        'enabled' => false,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'min_recent_5y_pct' => 10,
                        'max_median_age_years' => 30,
                    ],
                    'citation_style' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'allowed_styles' => ['footnotes', 'author_year', 'numbered'],
                        'disallow_mixed' => false,
                    ],
                    'abstract_length' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min_words' => 100,
                        'max_words' => 400,
                        'require_structured' => false,
                    ],
                    'keyword_count' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'min' => 3,
                        'max' => 8,
                    ],
                    'manuscript_word_limit' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'min_words' => 3000,
                        'max_words' => 18000,
                    ],
                    'figure_table_limits' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'max_tables' => 6,
                        'max_figures' => 8,
                        'max_total' => 12,
                    ],
                    'required_sections' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_WARNING,
                        'sections' => ['abstract', 'introduction', 'conclusion', 'references'],
                    ],
                    'ethics_disclosures' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'ethics_policy' => 'humanities_minimal',
                        'mandatory_declarations' => ['conflict_of_interest'],
                    ],
                    'reporting_guidelines' => [
                        'enabled' => false,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'required_guidelines' => [],
                        'mode' => 'any',
                    ],
                    'discipline_rules' => [
                        'enabled' => true,
                        'severity' => self::SEVERITY_RECOMMENDATION,
                        'discipline' => 'humanities_qualitative',
                        'statistical_discipline' => 'humanities_qualitative',
                        'structure_discipline' => 'humanities',
                        'structure_template' => 'humanities_monograph',
                        'require_effect_size_and_ci' => false,
                        'require_sample_size' => false,
                        'max_self_citation_pct' => 30,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function getTemplate(string $templateId): array
    {
        $templates = self::getTemplates();
        return $templates[$templateId] ?? $templates['standard_peer_review'];
    }

    /**
     * Returns lightweight metadata list for UI template selectors.
     *
     * @return array<int, array<string, string>>
     */
    public static function getTemplateCatalog(): array
    {
        $catalog = [];
        foreach (self::getTemplates() as $id => $tpl) {
            $catalog[] = [
                'template_id' => $id,
                'name_en' => (string) $tpl['name_en'],
                'name_ar' => (string) $tpl['name_ar'],
                'description_en' => (string) $tpl['description_en'],
                'description_ar' => (string) $tpl['description_ar'],
            ];
        }
        return $catalog;
    }

    /**
     * Normalizes a user-supplied policy payload (template base + partial rule overrides)
     * into a validated, canonical policy structure ready for storage or evaluation.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function sanitizePolicy(array $input, ?int $contextId = null): array
    {
        $templateId = trim((string) ($input['template_id'] ?? 'standard_peer_review'));
        $templates = self::getTemplates();
        if (!isset($templates[$templateId])) {
            $templateId = 'standard_peer_review';
        }
        $base = $templates[$templateId];
        $baseRules = $base['rules'];

        $rawRules = is_array($input['rules'] ?? null) ? $input['rules'] : [];
        // Support flat overrides map under 'overrides' as convenience
        $flatOverrides = is_array($input['overrides'] ?? null) ? $input['overrides'] : [];
        if ($flatOverrides !== []) {
            foreach ($flatOverrides as $k => $v) {
                if (is_array($v) && isset($baseRules[$k])) {
                    $rawRules[$k] = array_merge($rawRules[$k] ?? [], $v);
                }
            }
        }

        $rules = [];
        foreach (self::RULE_KEYS as $key) {
            $defaultRule = $baseRules[$key];
            $incoming = is_array($rawRules[$key] ?? null) ? $rawRules[$key] : [];
            $merged = array_merge($defaultRule, $incoming);

            $merged['enabled'] = array_key_exists('enabled', $incoming)
                ? self::toBool($incoming['enabled'])
                : (bool) $defaultRule['enabled'];

            $sev = strtolower(trim((string) ($merged['severity'] ?? $defaultRule['severity'])));
            $merged['severity'] = in_array($sev, self::VALID_SEVERITIES, true)
                ? $sev
                : (string) $defaultRule['severity'];

            $rules[$key] = self::sanitizeSingleRule($key, $merged);
        }

        $resolvedContextId = $contextId ?? (int) ($input['context_id'] ?? 0);
        $policyName = trim((string) ($input['policy_name'] ?? ''));
        if ($policyName === '') {
            $policyName = (string) $base['name_en'];
        }

        $policy = [
            'context_id' => $resolvedContextId,
            'policy_id' => isset($input['policy_id']) ? (int) $input['policy_id'] : null,
            'version_number' => max(1, (int) ($input['version_number'] ?? 1)),
            'template_id' => $templateId,
            'policy_name' => $policyName,
            'rules' => $rules,
        ];

        $policy['policy_hash'] = self::computeHash($policy['rules'], $policy['template_id']);
        return $policy;
    }

    /**
     * Converts an effective policy into runtime auditor options so individual
     * auditors respect journal rules without hardcoding journal policies.
     *
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $baseOptions
     * @return array<string, mixed>
     */
    public static function applyPolicyToAuditorOptions(array $policy, array $baseOptions = []): array
    {
        $rules = is_array($policy['rules'] ?? null) ? $policy['rules'] : [];
        $out = $baseOptions;

        if (!empty($rules['reference_recency']['enabled'])) {
            $out['min_recent_references_pct'] = (int) ($rules['reference_recency']['min_recent_5y_pct'] ?? 25);
        }

        if (!empty($rules['abstract_length']['enabled'])) {
            $out['abstract_min_words'] = (int) ($rules['abstract_length']['min_words'] ?? 120);
            $out['abstract_max_words'] = (int) ($rules['abstract_length']['max_words'] ?? 350);
        }

        if (!empty($rules['keyword_count']['enabled'])) {
            $out['min_keywords'] = (int) ($rules['keyword_count']['min'] ?? 3);
            $out['max_keywords'] = (int) ($rules['keyword_count']['max'] ?? 8);
        }

        if (!empty($rules['required_sections']['enabled'])) {
            $sections = is_array($rules['required_sections']['sections'] ?? null)
                ? $rules['required_sections']['sections']
                : [];
            if ($sections !== []) {
                $out['structure_custom_sections'] = implode(',', $sections);
            }
        }

        if (!empty($rules['ethics_disclosures']['enabled'])) {
            $ePolicy = trim((string) ($rules['ethics_disclosures']['ethics_policy'] ?? ''));
            if ($ePolicy !== '') {
                $out['ethics_policy'] = $ePolicy;
            }
            $mandatory = is_array($rules['ethics_disclosures']['mandatory_declarations'] ?? null)
                ? $rules['ethics_disclosures']['mandatory_declarations']
                : [];
            if ($mandatory !== []) {
                $out['ethics_custom_mandatory'] = implode(',', $mandatory);
            }
        }

        if (!empty($rules['discipline_rules']['enabled'])) {
            $disc = trim((string) ($rules['discipline_rules']['discipline'] ?? ''));
            if ($disc !== '' && $disc !== 'auto') {
                $out['ethics_discipline'] = $disc;
            }
            $statDisc = trim((string) ($rules['discipline_rules']['statistical_discipline'] ?? ''));
            if ($statDisc !== '' && $statDisc !== 'auto') {
                $out['statistical_discipline'] = $statDisc;
            }
            $strDisc = trim((string) ($rules['discipline_rules']['structure_discipline'] ?? ''));
            if ($strDisc !== '' && $strDisc !== 'auto') {
                $out['structure_discipline'] = $strDisc;
            }
            $strTpl = trim((string) ($rules['discipline_rules']['structure_template'] ?? ''));
            if ($strTpl !== '' && $strTpl !== 'auto_by_discipline') {
                $out['structure_template'] = $strTpl;
            }
            if (isset($rules['discipline_rules']['max_self_citation_pct'])) {
                $out['max_self_citation_pct'] = (int) $rules['discipline_rules']['max_self_citation_pct'];
            }
        }

        $out['editorial_policy'] = $policy;
        return $out;
    }

    /**
     * @param array<string, mixed> $rules
     */
    public static function computeHash(array $rules, string $templateId): string
    {
        $payload = json_encode(['template_id' => $templateId, 'rules' => $rules], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return hash('sha256', (string) $payload);
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private static function sanitizeSingleRule(string $key, array $rule): array
    {
        return match ($key) {
            'reference_count' => [
                'enabled' => (bool) $rule['enabled'],
                'severity' => (string) $rule['severity'],
                'min' => max(0, min(500, (int) ($rule['min'] ?? 15))),
                'max' => max(max(1, (int) ($rule['min'] ?? 15)), min(1000, (int) ($rule['max'] ?? 120))),
            ],
            'reference_recency' => [
                'enabled' => (bool) $rule['enabled'],
                'severity' => (string) $rule['severity'],
                'min_recent_5y_pct' => max(0, min(100, (int) ($rule['min_recent_5y_pct'] ?? 25))),
                'max_median_age_years' => max(1, min(100, (int) ($rule['max_median_age_years'] ?? 12))),
            ],
            'citation_style' => [
                'enabled' => (bool) $rule['enabled'],
                'severity' => (string) $rule['severity'],
                'allowed_styles' => self::sanitizeList(
                    $rule['allowed_styles'] ?? ['numbered', 'author_year', 'footnotes'],
                    self::VALID_CITATION_STYLES,
                    ['numbered', 'author_year', 'footnotes']
                ),
                'disallow_mixed' => self::toBool($rule['disallow_mixed'] ?? true),
            ],
            'abstract_length' => [
                'enabled' => (bool) $rule['enabled'],
                'severity' => (string) $rule['severity'],
                'min_words' => max(20, min(1000, (int) ($rule['min_words'] ?? 120))),
                'max_words' => max(max(30, (int) ($rule['min_words'] ?? 120)), min(2000, (int) ($rule['max_words'] ?? 350))),
                'require_structured' => self::toBool($rule['require_structured'] ?? false),
            ],
            'keyword_count' => [
                'enabled' => (bool) $rule['enabled'],
                'severity' => (string) $rule['severity'],
                'min' => max(0, min(20, (int) ($rule['min'] ?? 3))),
                'max' => max(max(1, (int) ($rule['min'] ?? 3)), min(30, (int) ($rule['max'] ?? 8))),
            ],
            'manuscript_word_limit' => [
                'enabled' => (bool) $rule['enabled'],
                'severity' => (string) $rule['severity'],
                'min_words' => max(100, min(50000, (int) ($rule['min_words'] ?? 2000))),
                'max_words' => max(max(500, (int) ($rule['min_words'] ?? 2000)), min(100000, (int) ($rule['max_words'] ?? 10000))),
            ],
            'figure_table_limits' => [
                'enabled' => (bool) $rule['enabled'],
                'severity' => (string) $rule['severity'],
                'max_tables' => max(0, min(100, (int) ($rule['max_tables'] ?? 8))),
                'max_figures' => max(0, min(100, (int) ($rule['max_figures'] ?? 8))),
                'max_total' => max(0, min(200, (int) ($rule['max_total'] ?? 12))),
            ],
            'required_sections' => [
                'enabled' => (bool) $rule['enabled'],
                'severity' => (string) $rule['severity'],
                'sections' => self::sanitizeFreeList($rule['sections'] ?? ['abstract', 'introduction', 'methods', 'results', 'conclusion', 'references']),
            ],
            'ethics_disclosures' => [
                'enabled' => (bool) $rule['enabled'],
                'severity' => (string) $rule['severity'],
                'ethics_policy' => in_array((string) ($rule['ethics_policy'] ?? ''), ['standard_icmje', 'strict_biomedical', 'open_science', 'humanities_minimal'], true)
                    ? (string) $rule['ethics_policy']
                    : 'standard_icmje',
                'mandatory_declarations' => self::sanitizeFreeList($rule['mandatory_declarations'] ?? []),
            ],
            'reporting_guidelines' => [
                'enabled' => (bool) $rule['enabled'],
                'severity' => (string) $rule['severity'],
                'required_guidelines' => self::sanitizeFreeList(
                    array_map('strtoupper', is_array($rule['required_guidelines'] ?? null) ? $rule['required_guidelines'] : explode(',', (string) ($rule['required_guidelines'] ?? '')))
                ),
                'mode' => in_array((string) ($rule['mode'] ?? 'any'), ['any', 'all'], true)
                    ? (string) $rule['mode']
                    : 'any',
            ],
            'discipline_rules' => [
                'enabled' => (bool) $rule['enabled'],
                'severity' => (string) $rule['severity'],
                'discipline' => trim((string) ($rule['discipline'] ?? 'auto')) ?: 'auto',
                'statistical_discipline' => trim((string) ($rule['statistical_discipline'] ?? 'auto')) ?: 'auto',
                'structure_discipline' => trim((string) ($rule['structure_discipline'] ?? 'auto')) ?: 'auto',
                'structure_template' => trim((string) ($rule['structure_template'] ?? 'auto_by_discipline')) ?: 'auto_by_discipline',
                'require_effect_size_and_ci' => self::toBool($rule['require_effect_size_and_ci'] ?? false),
                'require_sample_size' => self::toBool($rule['require_sample_size'] ?? false),
                'max_self_citation_pct' => max(0, min(100, (int) ($rule['max_self_citation_pct'] ?? 25))),
            ],
            default => $rule,
        };
    }

    /**
     * @param mixed $val
     * @param string[] $allowed
     * @param string[] $fallback
     * @return string[]
     */
    private static function sanitizeList(mixed $val, array $allowed, array $fallback): array
    {
        $items = is_array($val) ? $val : explode(',', (string) $val);
        $clean = [];
        foreach ($items as $item) {
            $k = strtolower(trim((string) $item));
            if ($k !== '' && in_array($k, $allowed, true) && !in_array($k, $clean, true)) {
                $clean[] = $k;
            }
        }
        return $clean !== [] ? $clean : $fallback;
    }

    /**
     * @param mixed $val
     * @return string[]
     */
    private static function sanitizeFreeList(mixed $val): array
    {
        $items = is_array($val) ? $val : explode(',', (string) $val);
        $clean = [];
        foreach ($items as $item) {
            $k = trim((string) $item);
            if ($k !== '' && !in_array($k, $clean, true)) {
                $clean[] = $k;
            }
        }
        return $clean;
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }
        return (bool) $value;
    }
}
