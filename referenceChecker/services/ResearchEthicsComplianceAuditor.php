<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\EthicsRules\CrossSectionAndGuidelineRule;
use APP\plugins\generic\referenceChecker\services\EthicsRules\DisclosuresAndTransparencyRule;
use APP\plugins\generic\referenceChecker\services\EthicsRules\EthicsPolicyRegistry;
use APP\plugins\generic\referenceChecker\services\EthicsRules\EthicsRuleInterface;
use APP\plugins\generic\referenceChecker\services\EthicsRules\HumanAndAnimalEthicsRule;

/**
 * Independent Research Ethics and Publication Compliance Auditor.
 *
 * Analyzes manuscripts (DOCX/PDF text, back-matter declarations, and footnotes)
 * in English and Arabic for the presence, completeness, and cross-section
 * consistency of ethics, disclosure, transparency, and reporting-guideline
 * items (PRISMA, CONSORT, STROBE, CARE, ARRIVE).
 *
 * Epistemic guardrail: NEVER concludes that a manuscript commits research
 * ethics misconduct; strictly reports missing evidence, cross-section
 * inconsistencies, and matters requiring editorial verification with suggested
 * author queries.
 */
class ResearchEthicsComplianceAuditor
{
    /** @var EthicsRuleInterface[] */
    private array $rules;

    private CitationContextAnalyzer $sentenceSplitter;

    /**
     * @param EthicsRuleInterface[]|null $rules
     */
    public function __construct(?array $rules = null, ?CitationContextAnalyzer $sentenceSplitter = null)
    {
        $this->rules = $rules ?? [
            new HumanAndAnimalEthicsRule(),
            new DisclosuresAndTransparencyRule(),
            new CrossSectionAndGuidelineRule(),
        ];
        $this->sentenceSplitter = $sentenceSplitter ?? new CitationContextAnalyzer();
    }

    /**
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @param array<int, string> $footnotes
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function audit(
        array $bodyParagraphItems,
        array $postReferenceItems = [],
        array $footnotes = [],
        array $options = []
    ): array {
        $enabled = !array_key_exists('enable_ethics_audit', $options) || !empty($options['enable_ethics_audit']);
        if (!$enabled) {
            return [
                'enabled' => false,
                'status' => 'disabled',
                'policy' => 'disabled',
                'discipline' => 'disabled',
                'declarations' => [],
                'guidelines' => [],
                'guidelines_detected' => [],
                'findings' => [],
                'verification_required' => [],
                'editorial_advisories' => [],
                'suggested_author_queries' => [],
                'summary' => [
                    'compliance_score' => 100,
                    'verification_required_count' => 0,
                    'advisory_count' => 0,
                    'conflicts_count' => 0,
                    'missing_mandatory_count' => 0,
                    'guidelines_detected_count' => 0,
                ],
                'editorial_disclaimer_en' => 'Ethics and compliance checks only flag missing evidence or inconsistencies for editorial verification and never constitute a misconduct determination.',
                'editorial_disclaimer_ar' => 'تهدف فحوصات الأخلاقيات والامتثال إلى رصد البيانات الناقصة أو التعارضات للتحقق التحريري فقط، ولا تُعد بأي حال حكماً بوجود مخالفة أخلاقية.',
            ];
        }

        // 1. Normalize all text units with active manuscript section context
        $units = $this->collectSectionedUnits($bodyParagraphItems, $postReferenceItems, $footnotes);
        $fullText = implode("\n", array_map(static fn(array $u): string => (string) $u['text'], $units));

        // 2. Detect study-type triggers & 10 declarations + cross-section signals
        $triggers = $this->detectStudyTriggers($units, $fullText);
        $extraction = $this->extractDeclarationsAndConflicts($units, $triggers);
        $declarations = $extraction['declarations'];
        $crossSignals = $extraction['cross_signals'];

        // 3. Resolve journal policy & discipline requirements
        $policyProfile = EthicsPolicyRegistry::resolveProfile($fullText, $triggers, $options);

        // 4. Evaluate reporting guidelines (PRISMA, CONSORT, STROBE, CARE, ARRIVE)
        $guidelines = $this->evaluateReportingGuidelines($units, $fullText, $triggers, $declarations, $policyProfile);

        // 5. Execute modular rule providers
        $context = [
            'declarations' => $declarations,
            'triggers' => $triggers,
            'cross_signals' => $crossSignals,
            'guidelines' => $guidelines,
            'policy_profile' => $policyProfile,
        ];

        $findings = [];
        $seenKeys = [];
        foreach ($this->rules as $rule) {
            foreach ($rule->evaluate($context, $policyProfile) as $finding) {
                $loc = $finding['location'] ?? [];
                $key = ($finding['code'] ?? '') . ':' . ($loc['section'] ?? '') . ':' . ($loc['paragraph_index'] ?? -1) . ':' . ($finding['severity'] ?? '');
                if (isset($seenKeys[$key])) {
                    continue;
                }
                $seenKeys[$key] = true;
                $findings[] = $finding;
            }
        }

        // Attach policy requirement level to each declaration row for clean reporting
        $declLabels = EthicsPolicyRegistry::getDeclarationLabels();
        foreach (EthicsPolicyRegistry::DECLARATION_KEYS as $dKey) {
            if (!isset($declarations[$dKey])) {
                $declarations[$dKey] = [
                    'key' => $dKey,
                    'status' => 'missing_evidence',
                    'excerpt' => '',
                    'location' => null,
                    'details' => [],
                ];
            }
            $declarations[$dKey]['label_en'] = $declLabels[$dKey]['en'] ?? $dKey;
            $declarations[$dKey]['label_ar'] = $declLabels[$dKey]['ar'] ?? $dKey;
            $declarations[$dKey]['policy_requirement'] = $policyProfile['requirements'][$dKey] ?? 'optional';
        }

        $verificationRequired = array_values(array_filter(
            $findings,
            static fn(array $f): bool => ($f['severity'] ?? '') === 'verification_required'
        ));
        $advisories = array_values(array_filter(
            $findings,
            static fn(array $f): bool => ($f['severity'] ?? '') !== 'verification_required'
        ));
        $conflictsCount = count(array_filter(
            $findings,
            static fn(array $f): bool => ($f['category'] ?? '') === 'cross_section_conflict'
        ));
        $guidelinesDetected = array_values(array_keys(array_filter(
            $guidelines,
            static fn(array $g): bool => !empty($g['applicable']) || !empty($g['explicitly_claimed'])
        )));

        $suggestedQueries = $this->buildSuggestedAuthorQueries($findings);

        $penalty = (count($verificationRequired) * 14) + (count($advisories) * 5);
        $score = max(0, min(100, 100 - $penalty));
        $overallStatus = $verificationRequired !== []
            ? 'verification_required'
            : ($advisories !== [] ? 'advisory_notes' : 'no_gaps_detected');

        return [
            'enabled' => true,
            'status' => $overallStatus,
            'policy' => $policyProfile['policy_id'],
            'policy_label_en' => $policyProfile['policy_label_en'],
            'policy_label_ar' => $policyProfile['policy_label_ar'],
            'discipline' => $policyProfile['discipline_id'],
            'discipline_label_en' => $policyProfile['discipline_label_en'],
            'discipline_label_ar' => $policyProfile['discipline_label_ar'],
            'detected_discipline' => $policyProfile['detected_discipline'],
            'declarations' => $declarations,
            'triggers' => [
                'has_human_subjects' => !empty($triggers['has_human_subjects']),
                'has_animal_subjects' => !empty($triggers['has_animal_subjects']),
                'has_clinical_trial' => !empty($triggers['has_clinical_trial']),
                'has_systematic_review' => !empty($triggers['has_systematic_review']),
                'has_case_report' => !empty($triggers['has_case_report']),
                'has_observational_study' => !empty($triggers['has_observational_study']),
                'has_empirical_data' => !empty($triggers['has_empirical_data']),
            ],
            'guidelines' => $guidelines,
            'guidelines_detected' => $guidelinesDetected,
            'findings' => $findings,
            'verification_required' => $verificationRequired,
            'editorial_advisories' => $advisories,
            'suggested_author_queries' => $suggestedQueries,
            'summary' => [
                'compliance_score' => $score,
                'verification_required_count' => count($verificationRequired),
                'advisory_count' => count($advisories),
                'conflicts_count' => $conflictsCount,
                'total_findings_count' => count($findings),
                'guidelines_detected_count' => count($guidelinesDetected),
            ],
            'editorial_disclaimer_en' => 'Automated screening identifies missing evidence, incomplete details, or cross-section inconsistencies requiring editorial verification. It never determines ethical misconduct.',
            'editorial_disclaimer_ar' => 'يرصد الفحص الآلي مواضع نقص الأدلة أو عدم اكتمال التفاصيل أو التعارضات بين الأقسام لأغراض التحقق التحريري فقط، ولا يُصدر حكماً بوقوع مخالفة أخلاقية.',
        ];
    }

    /**
     * Collects paragraph & sentence units annotated with inferred manuscript section.
     *
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @param array<int, string> $footnotes
     * @return array<int, array<string, mixed>>
     */
    private function collectSectionedUnits(array $bodyParagraphItems, array $postReferenceItems, array $footnotes): array
    {
        $units = [];

        $scanStreams = [
            ['stream' => 'body', 'items' => $bodyParagraphItems, 'default_section' => 'body'],
            ['stream' => 'post_references', 'items' => $postReferenceItems, 'default_section' => 'declarations'],
        ];

        foreach ($scanStreams as $st) {
            $activeSection = $st['default_section'];
            $activeHeading = '';
            foreach ($st['items'] as $pIdx => $item) {
                $raw = TextNormalizer::normalizeDigits(TextNormalizer::cleanWhitespace((string) ($item['text'] ?? '')));
                if ($raw === '') {
                    continue;
                }
                $detectedHeadingSection = $this->classifySectionHeading($raw);
                if ($detectedHeadingSection !== null) {
                    $activeSection = $detectedHeadingSection;
                    $activeHeading = mb_substr($raw, 0, 90, 'UTF-8');
                }

                $sentences = $this->sentenceSplitter->splitSentences($raw);
                if ($sentences === []) {
                    $sentences = [['index' => 0, 'text' => $raw]];
                }
                foreach ($sentences as $sent) {
                    $sText = trim((string) ($sent['text'] ?? ''));
                    if ($sText === '') {
                        continue;
                    }
                    $inlineSection = $this->inferInlineSection($sText) ?? $activeSection;
                    $units[] = [
                        'text' => $sText,
                        'paragraph_text' => $raw,
                        'section' => $inlineSection,
                        'section_heading' => $activeHeading,
                        'location' => [
                            'section' => $inlineSection,
                            'stream' => $st['stream'],
                            'paragraph_index' => (int) $pIdx,
                            'sentence_index' => (int) ($sent['index'] ?? 0),
                        ],
                    ];
                }
            }
        }

        foreach ($footnotes as $fIdx => $fnText) {
            $rawFn = is_array($fnText) ? (string) ($fnText['text'] ?? '') : (string) $fnText;
            $clean = TextNormalizer::normalizeDigits(TextNormalizer::cleanWhitespace($rawFn));
            if ($clean === '') {
                continue;
            }
            $sec = $this->inferInlineSection($clean) ?? 'footnotes';
            $units[] = [
                'text' => $clean,
                'paragraph_text' => $clean,
                'section' => $sec,
                'section_heading' => 'Footnotes',
                'location' => [
                    'section' => $sec,
                    'stream' => 'footnotes',
                    'paragraph_index' => (int) $fIdx,
                    'sentence_index' => 0,
                ],
            ];
        }

        return $units;
    }

    private function classifySectionHeading(string $text): ?string
    {
        $trimmed = trim($text);
        if (mb_strlen($trimmed, 'UTF-8') > 110) {
            // Headings can occasionally include inline colon content like "Funding: This work..."
            if (!preg_match('/^(?:funding|conflicts?\s+of\s+interest|competing\s+interests|ethics|ethical\s+approval|informed\s+consent|data\s+availability|author\s+contributions?|acknowledg?ements?|trial\s+registration|animal\s+(?:welfare|ethics)|declarations?|الموافقة\s+الأخلاقية|تضارب\s+المصالح|التمويل|إتاحة\s+البيانات|إسهامات\s+المؤلفين|الشكر\s+والتقدير|تسجيل\s+التجربة)\s*[:：\-]/iu', $trimmed)) {
                return null;
            }
        }

        $patterns = [
            'ethics' => '/^(?:\d+[\.\)]\s*)?(?:ethics(?:\s+(?:approval|statement|declaration))?|ethical\s+(?:approval|considerations|clearance)|institutional\s+review\s+board|animal\s+(?:welfare|ethics)|لجنة\s+الأخلاقيات|الموافقة\s+الأخلاقية|الأخلاقيات\s+والموافقة|أخلاقيات\s+البحث)\b/iu',
            'coi' => '/^(?:\d+[\.\)]\s*)?(?:conflicts?\s+of\s+interest|competing\s+interests?|disclosure(?:s)?\s+statement|declaration\s+of\s+(?:competing\s+)?interests?|تضارب\s+المصالح|إفصاح\s+المصالح)\b/iu',
            'funding' => '/^(?:\d+[\.\)]\s*)?(?:funding(?:\s+(?:statement|information|sources?))?|financial\s+support|sources?\s+of\s+support|التمويل|مصادر\s+التمويل|الدعم\s+المالي)\b/iu',
            'data_availability' => '/^(?:\d+[\.\)]\s*)?(?:data\s+(?:availability|accessibility|sharing)(?:\s+statement)?|availability\s+of\s+data|code\s+availability|إتاحة\s+البيانات|توافر\s+البيانات)\b/iu',
            'author_contributions' => '/^(?:\d+[\.\)]\s*)?(?:authors?\'?\s+contributions?|credit\s+author(?:ship)?\s+statement|إسهامات\s+المؤلفين|مساهمات\s+الباحثين|أدوار\s+المؤلفين)\b/iu',
            'trial_registration' => '/^(?:\d+[\.\)]\s*)?(?:clinical\s+trial\s+registration|trial\s+registration|protocol\s+registration|تسجيل\s+التجربة)\b/iu',
            'acknowledgements' => '/^(?:\d+[\.\)]\s*)?(?:acknowledg?ements?|الشكر\s+والتقدير|كلمة\s+شكر)\b/iu',
            'declarations' => '/^(?:\d+[\.\)]\s*)?(?:declarations?|statements?\s+and\s+declarations?|الإفصاحات|التصريحات\s+والإفصاحات)\b/iu',
            'methods' => '/^(?:\d+[\.\)]\s*)?(?:materials?\s+and\s+methods?|methods?|methodology|participants?|study\s+design|patients?\s+and\s+methods?|منهجية\s+البحث|المنهجية|المواد\s+والطرق|المرضى\s+والطرق|عينة\s+الدراسة|إجراءات\s+الدراسة)\b/iu',
            'results' => '/^(?:\d+[\.\)]\s*)?(?:results?|findings?|النتائج)\b/iu',
            'discussion' => '/^(?:\d+[\.\)]\s*)?(?:discussion|conclusions?|المناقشة|الخاتمة)\b/iu',
            'title_abstract' => '/^(?:\d+[\.\)]\s*)?(?:abstract|background|introduction|ملخص|المقدمة)\b/iu',
        ];

        foreach ($patterns as $sec => $rx) {
            if (preg_match($rx, $trimmed)) {
                return $sec;
            }
        }

        return null;
    }

    private function inferInlineSection(string $sentence): ?string
    {
        if (preg_match('/^(?:funding|financial\s+support|التمويل)\s*[:：]/iu', $sentence)) {
            return 'funding';
        }
        if (preg_match('/^(?:conflicts?\s+of\s+interest|competing\s+interests?|تضارب\s+المصالح)\s*[:：]/iu', $sentence)) {
            return 'coi';
        }
        if (preg_match('/^(?:data\s+availability|availability\s+of\s+data|إتاحة\s+البيانات)\s*[:：]/iu', $sentence)) {
            return 'data_availability';
        }
        if (preg_match('/^(?:authors?\'?\s+contributions?|إسهامات\s+المؤلفين|أدوار\s+المؤلفين)\s*[:：]/iu', $sentence)) {
            return 'author_contributions';
        }
        if (preg_match('/^(?:acknowledg?ements?|الشكر\s+والتقدير)\s*[:：]/iu', $sentence)) {
            return 'acknowledgements';
        }
        if (preg_match('/^(?:ethics|ethical\s+approval|informed\s+consent|الموافقة\s+الأخلاقية)\s*[:：]/iu', $sentence)) {
            return 'ethics';
        }
        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $units
     * @return array<string, mixed>
     */
    private function detectStudyTriggers(array $units, string $fullText): array
    {
        $triggers = [
            'has_human_subjects' => false,
            'has_consent_eligible_subjects' => false,
            'has_animal_subjects' => false,
            'has_clinical_trial' => false,
            'has_systematic_review' => false,
            'has_observational_study' => false,
            'has_case_report' => false,
            'has_empirical_data' => false,
            'human_location' => null,
            'human_evidence' => '',
            'animal_location' => null,
            'animal_evidence' => '',
            'trial_location' => null,
            'trial_evidence' => '',
            'systematic_location' => null,
            'systematic_evidence' => '',
        ];

        foreach ($units as $u) {
            $t = (string) $u['text'];
            $sec = (string) $u['section'];

            // Ignore pure negative disclaimers like "This study does not involve human participants or animals"
            $isPureNegHuman = (bool) preg_match('/\b(?:no\s+human\s+(?:participants?|subjects?)|did\s+not\s+involve\s+human|not\s+involving\s+human)\b|(?:لا\s+تتضمن\s+مشاركين\s+بشريين)/iu', $t);
            $isPureNegAnimal = (bool) preg_match('/\b(?:no\s+animals?\s+were\s+used|did\s+not\s+involve\s+animals?|not\s+applicable\s+to\s+animal)\b|(?:لم\s+تُستخدم\s+حيوانات)/iu', $t);

            if (!$isPureNegHuman && !in_array($sec, ['coi', 'funding', 'acknowledgements'], true)) {
                if (preg_match('/\b(?:human\s+(?:participants?|subjects?)|patients?\s+(?:(?:were|are|being|who\s+were)\s+)?(?:enrolled|recruited|diagnosed|treated|admitted|included|assessed|screened)|clinical\s+(?:patients?|cohort|participants?)|healthy\s+volunteers?|survey\s+respondents?|interviewed\s+\d+|students?\s+(?:completed|participated)|medical\s+records|blood\s+samples?|biops(?:y|ies)|human\s+tissue)\b|(?:المشاركون\s+في\s+الدراسة|أفراد\s+العينة|المرضى|المتطوعون|المبحوثون|استبانة|مقابلات\s+شخصية|عينات\s+دم)/iu', $t)) {
                    $triggers['has_human_subjects'] = true;
                    if ($triggers['human_location'] === null) {
                        $triggers['human_location'] = $u['location'];
                        $triggers['human_evidence'] = mb_substr($t, 0, 180, 'UTF-8');
                    }
                    if (preg_match('/\b(?:patients?|participants?|volunteers?|students?|children|parents|mothers|employees|interviewed|survey\s+respondents?)\b|(?:المرضى|المشاركون|المتطوعون|الطلاب|الأطفال|أولياء\s+الأمور|المقابلات)/iu', $t)) {
                        $triggers['has_consent_eligible_subjects'] = true;
                    }
                }
            }

            if (!$isPureNegAnimal && preg_match('/\b(?:mice|mouse|rats?|sprague[\-\s]?dawley|wistar|c57bl\/?6|balb\/c|rabbits?|zebrafish|guinea\s+pigs?|hamsters?|porcine|canine|murine|animal\s+model|xenograft|euthaniz(?:ed|e)|sacrificed\s+under\s+anesthesia|living\s+animals?)\b|(?:الفئران|الجرذان|أرانب|حيوانات\s+التجارب|نموذج\s+حيواني|القتل\s+الرحيم)/iu', $t)) {
                $triggers['has_animal_subjects'] = true;
                if ($triggers['animal_location'] === null) {
                    $triggers['animal_location'] = $u['location'];
                    $triggers['animal_evidence'] = mb_substr($t, 0, 180, 'UTF-8');
                }
            }

            if (preg_match('/\b(?:randomi[sz]ed\s+controlled\s+trial|\bRCT\b|randomi[sz]ed\s+trial|placebo[\-\s]?controlled|double[\-\s]?blind|allocation\s+concealment|intervention\s+arm|clinical\s+trial)\b|(?:تجربة\s+سريرية|تجربة\s+معشاة|توزيع\s+عشوائي|مجموعة\s+ضابطة\s+وتجريبية)/iu', $t)) {
                // Distinguish observational mentions in systematic reviews when phrased as "included RCTs" vs conducting one
                if (!preg_match('/\b(?:included\s+RCTs|search\s+for\s+RCTs|eligible\s+randomized\s+trials)\b/iu', $t)) {
                    $triggers['has_clinical_trial'] = true;
                    if ($triggers['trial_location'] === null) {
                        $triggers['trial_location'] = $u['location'];
                        $triggers['trial_evidence'] = mb_substr($t, 0, 180, 'UTF-8');
                    }
                }
            }

            if (preg_match('/\b(?:systematic\s+review|meta[\-\s]?analysis|scoping\s+review|PRISMA)\b|(?:مراجعة\s+منهجية|تحليل\s+بعدي|إرشادات\s+بريزما)/iu', $t)) {
                $triggers['has_systematic_review'] = true;
                if ($triggers['systematic_location'] === null) {
                    $triggers['systematic_location'] = $u['location'];
                    $triggers['systematic_evidence'] = mb_substr($t, 0, 180, 'UTF-8');
                }
            }

            if (preg_match('/\b(?:observational\s+study|cohort\s+study|prospective\s+cohort|retrospective\s+cohort|case[\-\s]?control\s+study|cross[\-\s]?sectional\s+study|STROBE)\b|(?:دراسة\s+رصدية|دراسة\s+حشدية|دراسة\s+مقطعية|دراسة\s+الحالات\s+والشواهد)/iu', $t)) {
                $triggers['has_observational_study'] = true;
            }

            if (preg_match('/\b(?:case\s+report|case\s+series|rare\s+case\s+of|we\s+present\s+a\s+\d+[\-\s]?year[\-\s]?old|CARE\s+guidelines?)\b|(?:تقرير\s+حالة|حالة\s+سريرية\s+نادرة)/iu', $t)) {
                $triggers['has_case_report'] = true;
            }

            if (preg_match('/(?<![A-Za-z])N\s*=\s*\d+|\bp\s*[<>=]\s*0\.\d+|\bdataset\b|\bcollected\s+data\b|\bsamples?\b|(?:تحليل\s+البيانات|نتائج\s+التحليل\s+الإحصائي|مجموعة\s+البيانات)/iu', $t)) {
                $triggers['has_empirical_data'] = true;
            }
        }

        // If systematic review is the primary design, don't flag missing trial NCT registration solely for reviewing RCTs
        if ($triggers['has_systematic_review'] && !preg_match('/\b(?:we\s+randomi[sz]ed|patients\s+were\s+randomly\s+assigned|double[\-\s]?blind\s+placebo[\-\s]?controlled\s+trial\s+conducted)\b/iu', $fullText)) {
            $triggers['has_clinical_trial'] = false;
        }

        return $triggers;
    }

    /**
     * Scans all units to extract the 10 compliance items, completeness details,
     * and cross-section signals.
     *
     * @param array<int, array<string, mixed>> $units
     * @param array<string, mixed> $triggers
     * @return array{declarations: array<string, array<string, mixed>>, cross_signals: array<string, mixed>}
     */
    private function extractDeclarationsAndConflicts(array $units, array $triggers): array
    {
        $decl = [];
        foreach (EthicsPolicyRegistry::DECLARATION_KEYS as $k) {
            $decl[$k] = [
                'key' => $k,
                'status' => 'missing_evidence',
                'excerpt' => '',
                'location' => null,
                'matches' => [],
                'details' => [],
            ];
        }

        $crossSignals = [
            'grant_or_sponsor_in_other_sections' => null,
            'commercial_tie_or_disclosure_elsewhere' => null,
        ];

        $coiNegFound = false;
        $coiAffFound = false;
        $coiConflictLoc = null;
        $coiConflictExcerpt = '';

        $dataOpenFound = false;
        $dataRestrictedOrNoneFound = false;
        $dataNoDataGeneratedFound = false;

        $committeeNames = [];
        $approvalNumbers = [];
        $hasPlaceholderApprovalId = false;

        $trialIds = [];
        $hasPlaceholderTrialId = false;

        $hasFundingNeg = false;
        $hasFundingAff = false;
        $hasGrantNumber = false;
        $hasPlaceholderGrant = false;

        $hasContribExplicitRoles = false;
        $hasContribVagueEqual = false;

        $ackDisclosures = [];

        foreach ($units as $u) {
            $t = (string) $u['text'];
            $sec = (string) $u['section'];
            $loc = $u['location'];
            $excerpt = mb_substr($t, 0, 220, 'UTF-8');

            // 1. Institutional Ethics Approval
            $isEthicsExempt = (bool) preg_match('/\b(?:ethical\s+approval\s+(?:was\s+)?not\s+required|exempt\s+from\s+(?:IRB|ethics|ethical)\s+review|IRB\s+waiv(?:ed|er)|ethics\s+committee\s+waiv(?:ed|er)|ethics\s+approval\s*[:\-]?\s*not\s+applicable)\b|(?:لا\s+تتطلب\s+موافقة\s+أخلاقية|إعفاء\s+من\s+(?:لجنة\s+الأخلاقيات|المراجعة\s+الأخلاقية)|الموافقة\s+الأخلاقية\s*[:\-]?\s*غير\s+منطبق)/iu', $t);
            $isEthicsPositive = !$isEthicsExempt && (bool) preg_match('/\b(?:IRB|institutional\s+review\s+board|research\s+ethics\s+committee|ethics\s+committee|ethical\s+approval|ethical\s+clearance|approved\s+by\s+the\s+ethics|declaration\s+of\s+helsinki)\b|(?:لجنة\s+أخلاقيات\s+البحث|المجلس\s+المؤسسي\s+للمراجعة|الموافقة\s+الأخلاقية|إعلان\s+هلسنكي|حصلت\s+الدراسة\s+على\s+موافقة\s+(?:اللجنة|أخلاقية))/iu', $t);

            if ($isEthicsExempt) {
                $isNaClaim = (bool) preg_match('/\bnot\s+applicable\b|(?:غير\s+منطبق)/iu', $t);
                $this->recordMatch($decl['ethics_approval'], 'exempt_or_negative', $excerpt, $loc);
                $decl['ethics_approval']['details']['is_not_applicable_claim'] = !empty($decl['ethics_approval']['details']['is_not_applicable_claim']) || $isNaClaim;
            } elseif ($isEthicsPositive) {
                $this->recordMatch($decl['ethics_approval'], 'present_complete', $excerpt, $loc);
            }

            // 2. Ethics Committee Names & Approval Numbers
            if (preg_match_all('/((?:Institutional\s+Review\s+Board|Research\s+Ethics\s+Committee|Human\s+Research\s+Ethics\s+Committee|Animal\s+(?:Care\s+and\s+Use|Ethics)\s+Committee|Ethics\s+Committee|\bIRB\b|\bREC\b|\bIACUC\b)(?:\s+(?:of|at|from)\s+[A-Z][A-Za-z0-9\s,\-&]{2,65})?|(?:لجنة\s+أخلاقيات\s+البحث(?:\s+العلمي)?|المجلس\s+المؤسسي\s+للمراجعة|لجنة\s+الأخلاقيات(?:\s+المؤسسية)?)(?:\s+(?:في|بـ|بجامعة|بمستشفى)\s+[\p{Arabic}A-Za-z0-9\s\-]{3,60})?)/u', $t, $cm)) {
                foreach ($cm[1] as $cName) {
                    $cNameTrim = trim($cName, " \t\n\r.,;:");
                    if ($cNameTrim !== '' && !in_array($cNameTrim, $committeeNames, true)) {
                        $committeeNames[] = $cNameTrim;
                    }
                }
            }

            // Placeholder ethics ID
            if (preg_match('/(?:approval|protocol|irb|ethics|reference|رقم\s+الموافقة|رقم\s+المرجع)\s*(?:no\.?|number|id|code|#|:)?\s*[\[\(]?\s*(?:XXXX+|pending|TBD|to\s+be\s+added|قيد\s+الانتظار|سيتم\s+إضافته)\b/iu', $t)) {
                $hasPlaceholderApprovalId = true;
                $this->recordMatch($decl['ethics_committee_and_id'], 'present_incomplete', $excerpt, $loc);
            }

            // Real approval / protocol numbers (avoid plain years or percentages; scan paragraph_text so "Ref. No." is not split on "No.")
            $apSearchText = (string) ($u['paragraph_text'] ?? $t);
            if (preg_match_all('/(?:(?:ethics|ethical|irb|rec|iacuc|approval|protocol|reference|ref\.?)\s*(?:no\.?|number|id|code|#)?\s*[:=]?\s*#?\s*|رقم\s*(?:الموافقة|المرجع|القرار|البروتوكول)\s*[:=]?\s*)([A-Z0-9]{1,12}[\/\-_][A-Z0-9\/\-_]{2,20}|[A-Z]{2,8}\d{2,10}|\d{2,6}[\/\-]\d{2,6})/iu', $apSearchText, $am)) {
                foreach ($am[1] as $apNum) {
                    $numClean = strtoupper(trim($apNum));
                    if ($numClean !== '' && !preg_match('/^(?:XXXX+|0000+)$/', $numClean) && !in_array($numClean, $approvalNumbers, true)) {
                        $approvalNumbers[] = $numClean;
                    }
                }
                if ($decl['ethics_committee_and_id']['location'] === null) {
                    $decl['ethics_committee_and_id']['location'] = $loc;
                    $decl['ethics_committee_and_id']['excerpt'] = $excerpt;
                }
            }

            // 3. Informed Consent Declarations
            $isConsentExempt = (bool) preg_match('/\b(?:informed\s+consent\s+(?:was\s+)?waived|waiver\s+of\s+(?:informed\s+)?consent|informed\s+consent\s*[:\-]?\s*not\s+applicable)\b|(?:إعفاء\s+من\s+الموافقة\s+المستنيرة|الموافقة\s+المستنيرة\s*[:\-]?\s*غير\s+منطبق)/iu', $t);
            $isConsentPos = !$isConsentExempt && (bool) preg_match('/\b(?:informed\s+consent|written\s+consent|verbal\s+consent|consent\s+to\s+participate|consent\s+(?:for|to)\s+publication|parental\s+consent|assent\s+was\s+obtained)\b|(?:موافقة\s+مستنيرة|الموافقة\s+المستنيرة|موافقة\s+خطية|موافقة\s+شفهية|موافقة\s+أولياء\s+الأمور|موافقة\s+النشر)/iu', $t);
            if ($isConsentExempt) {
                $isNaConsent = (bool) preg_match('/\bnot\s+applicable\b|(?:غير\s+منطبق)/iu', $t) && !preg_match('/\bwaiv(?:ed|er)\b|(?:إعفاء)/iu', $t);
                $this->recordMatch($decl['informed_consent'], 'exempt_or_negative', $excerpt, $loc);
                $decl['informed_consent']['details']['is_not_applicable_claim'] = !empty($decl['informed_consent']['details']['is_not_applicable_claim']) || $isNaConsent;
            } elseif ($isConsentPos) {
                $this->recordMatch($decl['informed_consent'], 'present_complete', $excerpt, $loc);
            }

            // 4. Animal Research Approval
            $isAnimalExempt = (bool) preg_match('/\b(?:no\s+animals?\s+were\s+used|animal\s+ethics\s*[:\-]?\s*not\s+applicable|does\s+not\s+involve\s+animals?)\b|(?:لم\s+تُستخدم\s+حيوانات|أخلاقيات\s+الحيوان\s*[:\-]?\s*غير\s+منطبق)/iu', $t);
            $isAnimalPos = !$isAnimalExempt && (bool) preg_match('/\b(?:IACUC|institutional\s+animal\s+care\s+and\s+use|animal\s+(?:ethics|welfare)\s+committee|animal\s+experimentation\s+ethics|EU\s+Directive\s+2010\/63|NIH\s+guide\s+for\s+the\s+care\s+and\s+use\s+of\s+laboratory\s+animals)\b|(?:لجنة\s+أخلاقيات\s+التجارب\s+الحيوانية|رعاية\s+واستخدام\s+حيوانات\s+التجارب|الرفق\s+بحيوانات\s+التجارب)/iu', $t);
            if ($isAnimalExempt) {
                $this->recordMatch($decl['animal_ethics'], 'exempt_or_negative', $excerpt, $loc);
            } elseif ($isAnimalPos) {
                $hasApprovalCue = (bool) preg_match('/\b(?:approved|protocol|approval|no\.?|id|#)\b|(?:موافقة|رقم|بروتوكول)/iu', $t);
                $this->recordMatch($decl['animal_ethics'], $hasApprovalCue ? 'present_complete' : 'present_incomplete', $excerpt, $loc);
            }

            // 5. Conflict of Interest
            $isCoiNeg = (bool) preg_match('/\b(?:no\s+(?:potential\s+)?conflicts?\s+of\s+interest|no\s+competing\s+(?:financial\s+)?interests?|nothing\s+to\s+disclose|declare(?:s)?\s+no\s+(?:conflicts?|competing\s+interests)|conflicts?\s+of\s+interest\s*[:\-]?\s*none)\b|(?:لا\s+يوجد\s+(?:أي\s+)?تضارب\s+(?:في\s+)?المصالح|عدم\s+وجود\s+تضارب\s+مصالح|يقر\s+المؤلفون\s+بعدم\s+تضارب\s+المصالح)/iu', $t);
            $isCoiAff = !$isCoiNeg && (bool) preg_match('/\b(?:consulting\s+fees?|consultant\s+(?:to|for)|advisor\s+(?:to|for)|honorari(?:a|um)|advisory\s+board|speaker\s+bureau|stock\s+ownership|equity\s+interest|patent\s+(?:holder|pending|licensed|filed)|royalties|employee\s+of\s+[A-Z]|received\s+personal\s+fees|medical\s+writing\s+support\s+(?:was\s+)?(?:paid|funded)\s+by|financial\s+interest\s+in)\b|(?:أتعاب\s+استشارية|براءة\s+اختراع|عضو\s+مجلس\s+استشاري|أسهم\s+في\s+شركة|يعمل\s+لدى\s+شركة|مصلحة\s+مالية)/iu', $t);

            if ($isCoiNeg) {
                $coiNegFound = true;
                $this->recordMatch($decl['conflict_of_interest'], 'exempt_or_negative', $excerpt, $loc);
            }
            if ($isCoiAff) {
                $coiConflictLoc = $loc;
                $coiConflictExcerpt = $excerpt;
                if ($sec === 'coi' || preg_match('/conflicts?\s+of\s+interest|competing\s+interests?|تضارب\s+المصالح/iu', $t)) {
                    $coiAffFound = true;
                    $this->recordMatch($decl['conflict_of_interest'], 'present_complete', $excerpt, $loc);
                } else {
                    // Commercial tie disclosed in Acknowledgements / Funding / Methods rather than COI section
                    if ($crossSignals['commercial_tie_or_disclosure_elsewhere'] === null) {
                        $crossSignals['commercial_tie_or_disclosure_elsewhere'] = [
                            'location' => $loc,
                            'excerpt' => $excerpt,
                        ];
                    }
                }
            }
            if (!$isCoiNeg && !$isCoiAff && $sec === 'coi' && preg_match('/\b(?:conflicts?\s+of\s+interest|competing\s+interests?)\b|تضارب\s+المصالح/iu', $t) && mb_strlen($t, 'UTF-8') > 35) {
                $coiAffFound = true;
                $this->recordMatch($decl['conflict_of_interest'], 'present_complete', $excerpt, $loc);
            }

            // 6. Funding Statements
            $isFundingNeg = (bool) preg_match('/\b(?:no\s+(?:external\s+|specific\s+)?funding\s+(?:was\s+)?received|received\s+no\s+(?:external\s+|specific\s+)?(?:funding|grant|financial\s+support)|self[\-\s]?funded|unfunded|funding\s*[:\-]?\s*(?:none|not\s+applicable))\b|(?:لم\s+يتلق\s+(?:هذا\s+)?البحث\s+(?:أي\s+)?تمويل|لا\s+يوجد\s+تمويل|تمويل\s+ذاتي|دون\s+دعم\s+مالي\s+خارجي)/iu', $t);
            $isFundingAff = !$isFundingNeg && (bool) preg_match('/\b(?:funded\s+by|supported\s+by|(?:funding|financial\s+support)\s+(?:was\s+)?(?:from|by|provided\s+by|supplied\s+by)|grant\s+(?:no\.?|number|#|from)|award\s+(?:no\.?|number|#)|scholarship\s+from|sponsored\s+by)\b|(?:ممول\s+من|بدعم\s+(?:مالي\s+)?من|منحة\s+رقم|رقم\s+المنحة|دعم\s+عمادة\s+البحث\s+العلمي)/iu', $t);

            if ($isFundingNeg) {
                $hasFundingNeg = true;
                $this->recordMatch($decl['funding'], 'exempt_or_negative', $excerpt, $loc);
            }
            if ($isFundingAff) {
                $hasFundingAff = true;
                $this->recordMatch($decl['funding'], 'present_complete', $excerpt, $loc);

                if (preg_match('/(?:grant|award|project|رقم\s+المنحة)\s*(?:no\.?|number|#|id)?\s*[:=]?\s*(?:XXXX+|TBD|pending|قيد\s+الانتظار)/iu', $t)) {
                    $hasPlaceholderGrant = true;
                } elseif (preg_match('/(?:grant|award|project|منحة|مشروع)\s*(?:no\.?|number|#|id|رقم)?\s*[:=]?\s*[A-Z0-9\/\-_]{3,24}\d[A-Z0-9\/\-_]{0,12}/iu', $t)) {
                    $hasGrantNumber = true;
                }

                // Cross-section grant/sponsor mentioned outside dedicated Funding declaration
                if (!in_array($sec, ['funding', 'coi'], true) && $crossSignals['grant_or_sponsor_in_other_sections'] === null) {
                    $crossSignals['grant_or_sponsor_in_other_sections'] = [
                        'location' => $loc,
                        'excerpt' => $excerpt,
                    ];
                }
            }

            // 7. Data Availability Statements
            $isDataDeclCue = ($sec === 'data_availability') || (bool) preg_match('/\b(?:data\s+availability|datasets?\s+(?:generated|analyzed|are\s+available)|available\s+(?:in|at|from)\s+(?:the\s+)?(?:Zenodo|Figshare|Dryad|OSF|GitHub|GenBank|GEO|Dataverse|repository|corresponding\s+author)|upon\s+reasonable\s+request|no\s+new\s+data\s+were\s+(?:created|generated|analyzed))\b|(?:إتاحة\s+البيانات|البيانات\s+متاحة|عند\s+الطلب\s+المعقول|لا\s+توجد\s+بيانات\s+جديدة)/iu', $t);
            if ($isDataDeclCue) {
                $hasRepoName = (bool) preg_match('/\b(?:zenodo|figshare|dryad|osf|github|gitlab|genbank|ncbi\s+geo|dataverse|mendeley\s+data|public\s+repository)\b|(?:مستودع\s+بيانات)/iu', $t);
                $hasLocator = (bool) preg_match('/(?:https?:\/\/|10\.\d{4,9}\/|\bGSE\d+\b|\bPRJNA\d+\b|\bSRX?\d+\b)/i', $t);
                $isOpenAll = (bool) preg_match('/\b(?:fully\s+available\s+without\s+restriction|all\s+data\s+(?:are\s+)?(?:publicly\s+)?available|publicly\s+accessible|open\s+access\s+in)\b|(?:متاحة\s+للجميع\s+دون\s+قيود|متاحة\s+بشكل\s+مفتوح)/iu', $t);
                $isRestricted = (bool) preg_match('/\b(?:upon\s+reasonable\s+request|restricted|cannot\s+be\s+shared|not\s+publicly\s+available|confidentiality|privacy\s+restrictions)\b|(?:عند\s+الطلب\s+المعقول|مقيدة|قيود\s+الخصوصية|لا\s+يمكن\s+مشاركتها)/iu', $t);
                $isNoNewData = (bool) preg_match('/\b(?:no\s+new\s+data\s+were\s+(?:created|generated|analyzed)|data\s+sharing\s+(?:is\s+)?not\s+applicable)\b|(?:لا\s+توجد\s+بيانات\s+جديدة|مشاركة\s+البيانات\s+غير\s+منطبقة)/iu', $t);

                if ($isOpenAll) {
                    $dataOpenFound = true;
                }
                if ($isRestricted) {
                    $dataRestrictedOrNoneFound = true;
                }
                if ($isNoNewData) {
                    $dataNoDataGeneratedFound = true;
                }

                if ($isNoNewData) {
                    $this->recordMatch($decl['data_availability'], 'exempt_or_negative', $excerpt, $loc);
                } elseif ($hasRepoName && !$hasLocator) {
                    $this->recordMatch($decl['data_availability'], 'present_incomplete', $excerpt, $loc);
                    $decl['data_availability']['details']['mentions_repository_without_locator'] = true;
                } else {
                    $this->recordMatch($decl['data_availability'], 'present_complete', $excerpt, $loc);
                }
            }

            // 8. Author Contributions
            $isContribCue = ($sec === 'author_contributions') || (bool) preg_match('/\b(?:author\s+contributions?|CRediT|conceived\s+and\s+designed|performed\s+the\s+experiments|wrote\s+the\s+(?:manuscript|paper)|read\s+and\s+approved\s+the\s+final\s+manuscript|all\s+authors\s+contributed)\b|(?:إسهامات\s+المؤلفين|أدوار\s+المؤلفين|صمم\s+الدراسة|حلل\s+البيانات|كتب\s+المسودة|وافق\s+جميع\s+المؤلفين)/iu', $t);
            if ($isContribCue) {
                if (preg_match('/\b(?:conceptualization|methodology|formal\s+analysis|investigation|data\s+curation|writing|supervision|validation|funding\s+acquisition|conceived|analyzed|designed|drafted)\b|(?:تصميم|جمع\s+البيانات|تحليل|كتابة|إشراف|مراجعة)/iu', $t)) {
                    $hasContribExplicitRoles = true;
                    $this->recordMatch($decl['author_contributions'], 'present_complete', $excerpt, $loc);
                } else {
                    $hasContribVagueEqual = true;
                    $this->recordMatch($decl['author_contributions'], 'present_incomplete', $excerpt, $loc);
                }
            }

            // 9. Clinical Trial / Protocol Registration Identifiers
            if (preg_match_all('/\b(NCT\d{8}|ISRCTN\d{8}|ACTRN\d{14}|ChiCTR\d{6,12}|IRCT\d{8,}[A-Za-z0-9]*|DRKS\d{8}|UMIN\d{9}|PACTR\d{14}|CRD\d{11}|EudraCT\s*\d{4}-\d{6}-\d{2}|CTRI\/\d{4}\/\d{2}\/\d+)\b/i', $t, $tm)) {
                foreach ($tm[1] as $tid) {
                    $tidUp = strtoupper(preg_replace('/\s+/', '', $tid));
                    if (preg_match('/^(?:NCT00000000|ISRCTN00000000|NCT12345678)$/', $tidUp)) {
                        $hasPlaceholderTrialId = true;
                        $this->recordMatch($decl['trial_registration'], 'present_incomplete', $excerpt, $loc);
                    } else {
                        if (!in_array($tidUp, $trialIds, true)) {
                            $trialIds[] = $tidUp;
                        }
                        $this->recordMatch($decl['trial_registration'], 'present_complete', $excerpt, $loc);
                    }
                }
            } elseif (preg_match('/\b(?:trial\s+registration\s*[:\-]?\s*(?:not\s+registered|none|pending|XXXX)|PROSPERO\s*[:#]?\s*(?:pending|TBD|XXXX)|NCTXXXX+)\b/iu', $t)) {
                $hasPlaceholderTrialId = true;
                $this->recordMatch($decl['trial_registration'], 'present_incomplete', $excerpt, $loc);
            }

            // 10. Acknowledgements & Relevant Disclosures (AI writing, thesis, preprint, statistical/writing assistance)
            $isAckCue = ($sec === 'acknowledgements') || (bool) preg_match('/\b(?:acknowledg?ements?|the\s+authors?\s+(?:thank|acknowledge|gratefully)|we\s+thank|based\s+on\s+(?:the\s+)?(?:PhD|master\'?s|doctoral)\s+thesis|posted\s+as\s+a\s+preprint|ChatGPT|generative\s+AI|large\s+language\s+model|AI[\-\s]?assisted\s+(?:writing|editing)|medical\s+writing\s+assistance)\b|(?:الشكر\s+والتقدير|يتقدم\s+(?:الباحثون|المؤلفون)\s+بالشكر|مشتق\s+من\s+رسالة|الذكاء\s+الاصطناعي\s+التوليدي|نموذج\s+لغوي)/iu', $t);
            if ($isAckCue) {
                $this->recordMatch($decl['acknowledgements'], 'present_complete', $excerpt, $loc);
                if (preg_match('/\b(?:ChatGPT|generative\s+AI|AI[\-\s]?assisted|large\s+language\s+model)\b|(?:الذكاء\s+الاصطناعي)/iu', $t)) {
                    $ackDisclosures[] = 'ai_assistance_disclosed';
                }
                if (preg_match('/\b(?:thesis|dissertation|preprint|bioRxiv|medRxiv|arXiv|SSRN)\b|(?:رسالة\s+(?:ماجستير|دكتوراه)|مسودة\s+أولية)/iu', $t)) {
                    $ackDisclosures[] = 'prior_thesis_or_preprint_disclosed';
                }
            }
        }

        // Finalize aggregate details & conflict flags
        $decl['ethics_committee_and_id']['details'] = [
            'committee_names' => $committeeNames,
            'approval_numbers' => $approvalNumbers,
            'has_placeholder_id' => $hasPlaceholderApprovalId,
        ];
        if ($hasPlaceholderApprovalId) {
            $decl['ethics_committee_and_id']['status'] = 'present_incomplete';
        } elseif ($committeeNames !== [] && $approvalNumbers !== []) {
            $decl['ethics_committee_and_id']['status'] = 'present_complete';
        } elseif ($committeeNames !== [] || $approvalNumbers !== []) {
            $decl['ethics_committee_and_id']['status'] = 'present_incomplete';
        }

        if ($coiNegFound && $coiAffFound) {
            $decl['conflict_of_interest']['status'] = 'conflicting';
            $decl['conflict_of_interest']['details']['has_internal_conflict'] = true;
            if ($coiConflictLoc !== null) {
                $decl['conflict_of_interest']['location'] = $coiConflictLoc;
                $decl['conflict_of_interest']['excerpt'] = $coiConflictExcerpt;
            }
        }
        if ($coiNegFound && $crossSignals['commercial_tie_or_disclosure_elsewhere'] !== null) {
            $decl['conflict_of_interest']['status'] = 'conflicting';
            $decl['conflict_of_interest']['details']['has_no_coi_claim'] = true;
        }

        if ($hasFundingNeg && $hasFundingAff) {
            $decl['funding']['status'] = 'conflicting';
            $decl['funding']['details']['has_internal_conflict'] = true;
        } elseif ($hasFundingAff) {
            if ($hasPlaceholderGrant || !$hasGrantNumber) {
                $decl['funding']['status'] = 'present_incomplete';
                $decl['funding']['details']['has_placeholder_grant'] = $hasPlaceholderGrant;
                $decl['funding']['details']['claims_funded_without_grant_id'] = !$hasGrantNumber;
            }
        }

        if (($dataOpenFound && ($dataRestrictedOrNoneFound || $dataNoDataGeneratedFound))
            || ($dataNoDataGeneratedFound && !empty($triggers['has_empirical_data']))) {
            $decl['data_availability']['status'] = 'conflicting';
            $decl['data_availability']['details']['has_internal_conflict'] = true;
        }

        if ($hasContribExplicitRoles) {
            $decl['author_contributions']['status'] = 'present_complete';
        } elseif ($hasContribVagueEqual) {
            $decl['author_contributions']['status'] = 'present_incomplete';
            $decl['author_contributions']['details']['vague_equal_only'] = true;
        }

        $decl['trial_registration']['details'] = [
            'registry_ids' => $trialIds,
            'has_placeholder_id' => $hasPlaceholderTrialId,
        ];
        if (count($trialIds) >= 2 && empty($triggers['has_systematic_review'])) {
            $decl['trial_registration']['status'] = 'conflicting';
        }

        $decl['acknowledgements']['details'] = [
            'disclosures_detected' => array_values(array_unique($ackDisclosures)),
        ];

        return [
            'declarations' => $decl,
            'cross_signals' => $crossSignals,
        ];
    }

    /**
     * Evaluates PRISMA, CONSORT, STROBE, CARE, and ARRIVE reporting guidelines.
     *
     * @param array<int, array<string, mixed>> $units
     * @param array<string, mixed> $triggers
     * @param array<string, array<string, mixed>> $declarations
     * @param array<string, mixed> $policyProfile
     * @return array<string, array<string, mixed>>
     */
    private function evaluateReportingGuidelines(
        array $units,
        string $fullText,
        array $triggers,
        array $declarations,
        array $policyProfile
    ): array {
        $enforced = is_array($policyProfile['enforced_guidelines'] ?? null) ? $policyProfile['enforced_guidelines'] : [];
        $norm = TextNormalizer::normalizeArabicLetters(TextNormalizer::stripDiacritics($fullText));

        $specs = [
            'PRISMA' => [
                'name' => 'PRISMA (Systematic Reviews & Meta-Analyses)',
                'explicit_rx' => '/\bPRISMA(?:\-P|\s*2020)?\b|إرشادات\s+بريزما/iu',
                'design_matched' => !empty($triggers['has_systematic_review']),
                'checks' => [
                    ['en' => 'database search strategy & eligibility criteria', 'ar' => 'استراتيجية البحث في القواعد ومعايير التضمين', 'rx' => '/\b(?:pubmed|medline|scopus|web\s+of\s+science|embase|cochrane|search\s+strategy|inclusion\s+criteria|eligibility\s+criteria)\b|(?:معايير\s+التضمين|استراتيجية\s+البحث)/iu'],
                    ['en' => 'study selection flow diagram (PRISMA flow)', 'ar' => 'مخطط تدفق اختيار الدراسات (PRISMA Flow)', 'rx' => '/\b(?:flow\s+diagram|flowchart|screened|duplicates?\s+removed|records?\s+identified)\b|(?:مخطط\s+التدفق|فرز\s+الدراسات)/iu'],
                    ['en' => 'risk of bias / quality assessment', 'ar' => 'تقييم خطر التحيز وجودة الدراسات', 'rx' => '/\b(?:risk\s+of\s+bias|rob\s*2|newcastle[\-\s]?ottawa|jadad|cochrane\s+tool|quality\s+assessment|grade\s+approach)\b|(?:خطر\s+التحيز|تقييم\s+الجودة)/iu'],
                ],
            ],
            'CONSORT' => [
                'name' => 'CONSORT (Randomized Controlled Trials)',
                'explicit_rx' => '/\bCONSORT\b|إرشادات\s+كونسورت/iu',
                'design_matched' => !empty($triggers['has_clinical_trial']),
                'checks' => [
                    ['en' => 'randomization & allocation concealment method', 'ar' => 'آلية التوزيع العشوائي وإخفاء التخصيص', 'rx' => '/\b(?:random(?:ly)?\s+(?:assigned|allocated)|randomization\s+(?:sequence|schedule)|allocation\s+concealment|block\s+randomization|permuted\s+block)\b|(?:التوزيع\s+العشوائي|إخفاء\s+التخصيص)/iu'],
                    ['en' => 'blinding / masking details', 'ar' => 'تفاصيل التعمية (Blinding)', 'rx' => '/\b(?:double[\-\s]?blind|single[\-\s]?blind|open[\-\s]?label|assessor[\-\s]?blind|masked|unblinded)\b|(?:مزدوج\s+التعمية|تعمية)/iu'],
                    ['en' => 'participant flow & sample size power calculation', 'ar' => 'مخطط تدفق المشاركين وحساب حجم العينة', 'rx' => '/\b(?:consort\s+flow|sample\s+size\s+calculation|statistical\s+power|80%\s+power|90%\s+power|dropout|lost\s+to\s+follow[\-\s]?up)\b|(?:حساب\s+حجم\s+العينة|القوة\s+الإحصائية|مخطط\s+التدفق)/iu'],
                    ['en' => 'clinical trial registration identifier', 'ar' => 'معرف تسجيل التجربة السريرية', 'custom' => !empty($declarations['trial_registration']['details']['registry_ids'])],
                ],
            ],
            'STROBE' => [
                'name' => 'STROBE (Observational Studies)',
                'explicit_rx' => '/\bSTROBE\b|إرشادات\s+ستروب/iu',
                'design_matched' => !empty($triggers['has_observational_study']),
                'checks' => [
                    ['en' => 'study setting, recruitment period & eligibility criteria', 'ar' => 'مكان وفترة الدراسة ومعايير الاختيار', 'rx' => '/\b(?:eligibility\s+criteria|inclusion\s+and\s+exclusion|setting|recruitment\s+period|follow[\-\s]?up\s+period)\b|(?:معايير\s+الاختيار|الاستبعاد|فترة\s+الدراسة)/iu'],
                    ['en' => 'confounders & bias control explanation', 'ar' => 'معالجة المتغيرات المربكة والتحيز', 'rx' => '/\b(?:confound(?:ing|ers?)|multivariable|covariate|bias|propensity|adjusted\s+(?:OR|HR|model))\b|(?:المتغيرات\s+المربكة|التحيز)/iu'],
                ],
            ],
            'CARE' => [
                'name' => 'CARE (Clinical Case Reports)',
                'explicit_rx' => '/\bCARE\s+guidelines?\b|\bCARE\s+checklist\b|إرشادات\s+CARE/iu',
                'design_matched' => !empty($triggers['has_case_report']),
                'checks' => [
                    ['en' => 'chronological timeline of clinical events', 'ar' => 'التسلسل الزمني للأحداث السريرية', 'rx' => '/\b(?:timeline|follow[\-\s]?up|day\s+\d+|week\s+\d+|month\s+\d+|later|postoperatively)\b|(?:التسلسل\s+الزمني|المتابعة|بعد\s+أسبوع|بعد\s+شهر)/iu'],
                    ['en' => 'patient informed consent for publication', 'ar' => 'الموافقة المستنيرة للمريض على النشر', 'custom' => in_array((string) ($declarations['informed_consent']['status'] ?? ''), ['present_complete', 'exempt_or_negative'], true)],
                ],
            ],
            'ARRIVE' => [
                'name' => 'ARRIVE (Animal Preclinical Research)',
                'explicit_rx' => '/\bARRIVE\b|إرشادات\s+أرايف/iu',
                'design_matched' => !empty($triggers['has_animal_subjects']),
                'checks' => [
                    ['en' => 'species, strain, sex/age & group allocation details', 'ar' => 'تفاصيل النوع والسلالة والجنس/العمر وتوزيع المجموعات', 'rx' => '/\b(?:sprague[\-\s]?dawley|wistar|c57bl|balb\/c|male|female|weeks?\s+old|strain|housing|12[\-\s]?h\s+light)\b|(?:سلالة|ذكور|إناث|أسبوع|الظروف\s+البيئية)/iu'],
                    ['en' => 'sample size justification & euthanasia/anesthesia protocol', 'ar' => 'تبرير حجم العينة وبروتوكول التخدير أو القتل الرحيم', 'rx' => '/\b(?:anesthesi|isoflurane|ketamine|pentobarbital|euthan|cervical\s+dislocation|humane\s+endpoint|sample\s+size)\b|(?:التخدير|القتل\s+الرحيم|حجم\s+العينة)/iu'],
                    ['en' => 'animal ethics committee approval (IACUC/AWERB)', 'ar' => 'موافقة لجنة أخلاقيات أبحاث الحيوان', 'custom' => in_array((string) ($declarations['animal_ethics']['status'] ?? ''), ['present_complete', 'present_incomplete'], true)],
                ],
            ],
        ];

        $out = [];
        foreach ($specs as $gKey => $spec) {
            $explicitMatch = null;
            $explicitLoc = null;
            $explicitEv = '';
            foreach ($units as $u) {
                if (preg_match($spec['explicit_rx'], (string) $u['text'], $m)) {
                    $explicitMatch = $m[0];
                    $explicitLoc = $u['location'];
                    $explicitEv = mb_substr((string) $u['text'], 0, 180, 'UTF-8');
                    break;
                }
            }

            $enforcedByPolicy = in_array($gKey, $enforced, true);
            $applicable = $spec['design_matched'] || $explicitMatch !== null || $enforcedByPolicy;
            $satisfied = [];
            $missing = [];

            if ($applicable) {
                foreach ($spec['checks'] as $chk) {
                    $ok = array_key_exists('custom', $chk)
                        ? (bool) $chk['custom']
                        : (bool) preg_match($chk['rx'], $norm);
                    if ($ok) {
                        $satisfied[] = ['en' => $chk['en'], 'ar' => $chk['ar']];
                    } else {
                        $missing[] = ['en' => $chk['en'], 'ar' => $chk['ar']];
                    }
                }
            }

            $out[$gKey] = [
                'guideline' => $gKey,
                'name' => $spec['name'],
                'applicable' => $applicable,
                'explicitly_claimed' => $explicitMatch !== null,
                'design_cues_matched' => $spec['design_matched'],
                'enforced_by_policy' => $enforcedByPolicy,
                'satisfied_items' => $satisfied,
                'missing_items' => $missing,
                'location' => $explicitLoc ?? ['section' => 'methods', 'paragraph_index' => 0, 'sentence_index' => 0],
                'evidence' => $explicitEv,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $location
     */
    private function recordMatch(array &$target, string $newStatus, string $excerpt, array $location): void
    {
        $priority = [
            'missing_evidence' => 0,
            'exempt_or_negative' => 1,
            'present_incomplete' => 2,
            'present_complete' => 3,
            'conflicting' => 4,
        ];
        $cur = (string) ($target['status'] ?? 'missing_evidence');
        if (($priority[$newStatus] ?? 0) >= ($priority[$cur] ?? 0)) {
            $target['status'] = $newStatus;
            if ($target['excerpt'] === '') {
                $target['excerpt'] = $excerpt;
                $target['location'] = $location;
            }
        }
        $target['matches'][] = [
            'status' => $newStatus,
            'excerpt' => $excerpt,
            'location' => $location,
        ];
    }

    /**
     * Builds deduplicated, structured editorial author queries from findings.
     *
     * @param array<int, array<string, mixed>> $findings
     * @return array<int, array<string, mixed>>
     */
    private function buildSuggestedAuthorQueries(array $findings): array
    {
        $queries = [];
        $seen = [];
        foreach ($findings as $f) {
            $code = (string) ($f['code'] ?? '');
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;
            $queries[] = [
                'code' => $code,
                'category' => (string) ($f['category'] ?? ''),
                'priority' => ($f['severity'] ?? '') === 'verification_required' ? 'required' : 'advisory',
                'query_en' => (string) ($f['suggested_query_en'] ?? ''),
                'query_ar' => (string) ($f['suggested_query_ar'] ?? ''),
            ];
        }
        return $queries;
    }
}
