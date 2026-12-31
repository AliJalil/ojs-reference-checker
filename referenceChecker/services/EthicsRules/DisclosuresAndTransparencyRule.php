<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\EthicsRules;

/**
 * Evaluates Conflict of Interest, Funding, Data Availability, Author Contributions,
 * and Acknowledgements/Relevant Disclosures against journal policies & disciplines.
 */
class DisclosuresAndTransparencyRule implements EthicsRuleInterface
{
    public function getId(): string
    {
        return 'disclosures_and_transparency';
    }

    public function getName(): string
    {
        return 'COI, Funding, Data Availability, Author Contributions & Acknowledgements';
    }

    public function evaluate(array $context, array $policyProfile): array
    {
        $findings = [];
        $declarations = is_array($context['declarations'] ?? null) ? $context['declarations'] : [];
        $triggers = is_array($context['triggers'] ?? null) ? $context['triggers'] : [];
        $reqs = is_array($policyProfile['requirements'] ?? null) ? $policyProfile['requirements'] : [];

        // 5. Conflict of Interest
        $coi = $declarations['conflict_of_interest'] ?? [];
        $coiStatus = (string) ($coi['status'] ?? 'missing_evidence');
        $coiPolicy = (string) ($reqs['conflict_of_interest'] ?? 'mandatory');
        if ($coiPolicy !== 'not_required' && $coiStatus === 'missing_evidence') {
            $isMand = $coiPolicy === 'mandatory';
            $findings[] = $this->makeFinding(
                'missing_conflict_of_interest',
                'conflict_of_interest',
                $isMand ? 'verification_required' : 'editorial_advisory',
                'high',
                'No Conflict of Interest / Competing Interests declaration was detected in the manuscript.',
                'لم يُرصد بيان إفصاح عن تضارب المصالح (أو عدم وجود تضارب مصالح) في المخطوطة.',
                'Please add an explicit Conflict of Interest / Competing Interests declaration confirming any financial or non-financial interests (or stating that none exist).',
                'يرجى إضافة تصريح واضح حول تضارب المصالح (بإثبات عدم وجوده أو الإفصاح عن أي علاقات مالية أو مؤسسية ذات صلة).',
                ['section' => 'declarations', 'paragraph_index' => 0, 'sentence_index' => 0],
                ''
            );
        }

        // 6. Funding Statement & Completeness
        $funding = $declarations['funding'] ?? [];
        $fundingStatus = (string) ($funding['status'] ?? 'missing_evidence');
        $fundingPolicy = (string) ($reqs['funding'] ?? 'mandatory');
        $fundingDetails = is_array($funding['details'] ?? null) ? $funding['details'] : [];

        if ($fundingPolicy !== 'not_required') {
            if ($fundingStatus === 'missing_evidence') {
                $isMand = $fundingPolicy === 'mandatory';
                if ($isMand || $fundingPolicy === 'recommended') {
                    $findings[] = $this->makeFinding(
                        'missing_funding_statement',
                        'funding',
                        $isMand ? 'verification_required' : 'editorial_advisory',
                        'high',
                        'No Funding statement (declaring grants/support or confirming no external funding was received) was detected.',
                        'لم يُرصد بيان للتمويل (يوضح الجهات الداعمة أو يؤكد عدم تلقي تمويل خارجي).',
                        'Please include a dedicated Funding statement naming all funding agencies and grant/award numbers, or explicitly confirming that no specific grant was received.',
                        'يرجى إدراج بيان للتمويل يذكر الجهة الممولة ورقم المنحة، أو ينص صراحة على عدم تلقي تمويل خارجي.',
                        ['section' => 'declarations', 'paragraph_index' => 0, 'sentence_index' => 0],
                        ''
                    );
                }
            } elseif (!empty($fundingDetails['has_placeholder_grant'])) {
                $findings[] = $this->makeFinding(
                    'placeholder_grant_number',
                    'funding',
                    'verification_required',
                    'high',
                    'The Funding statement contains an incomplete or placeholder grant/award identifier.',
                    'يحتوي بيان التمويل على رقم منحة مؤقت أو غير مكتمل.',
                    'Please verify and replace the placeholder grant identifier with the official award number issued by the funding body.',
                    'يرجى التحقق من رقم المنحة البحثية واستكمال الرقم الرسمي الصحيح.',
                    $funding['location'] ?? ['section' => 'funding', 'paragraph_index' => 0, 'sentence_index' => 0],
                    (string) ($funding['excerpt'] ?? '')
                );
            } elseif ($fundingStatus === 'present_incomplete' && !empty($fundingDetails['claims_funded_without_grant_id'])) {
                $findings[] = $this->makeFinding(
                    'funding_missing_grant_number',
                    'funding',
                    'editorial_advisory',
                    'medium',
                    'Funding support is mentioned without an accompanying grant or award number.',
                    'وردت إشارة إلى تلقي دعم مالي/تمويل دون ذكر رقم المنحة أو المشروع.',
                    'Please verify whether a specific grant or project award number applies to the declared funding source and add it if available.',
                    'يرجى التحقق من وجود رقم منحة أو مشروع مالي للجهة الداعمة وإضافته إن وُجد.',
                    $funding['location'] ?? ['section' => 'funding', 'paragraph_index' => 0, 'sentence_index' => 0],
                    (string) ($funding['excerpt'] ?? '')
                );
            }
        }

        // 7. Data Availability Statement & Repository Completeness
        $dataAvail = $declarations['data_availability'] ?? [];
        $dataStatus = (string) ($dataAvail['status'] ?? 'missing_evidence');
        $dataPolicy = (string) ($reqs['data_availability'] ?? 'recommended');
        $dataDetails = is_array($dataAvail['details'] ?? null) ? $dataAvail['details'] : [];
        $hasEmpiricalData = !empty($triggers['has_empirical_data']);

        if ($dataPolicy !== 'not_required') {
            $isRequiredNow = ($dataPolicy === 'mandatory') || ($dataPolicy === 'conditional' && $hasEmpiricalData);
            if ($dataStatus === 'missing_evidence' && ($isRequiredNow || ($dataPolicy === 'recommended' && $hasEmpiricalData))) {
                $findings[] = $this->makeFinding(
                    'missing_data_availability',
                    'data_availability',
                    $isRequiredNow ? 'verification_required' : 'editorial_advisory',
                    'high',
                    'No Data Availability statement was detected explaining where supporting datasets, code, or materials can be accessed (or noting applicable restrictions).',
                    'لم يُرصد بيان لإتاحة البيانات يوضح مكان إتاحة بيانات البحث أو قيود الوصول إليها.',
                    'Please add a Data Availability statement specifying the public repository URL/DOI, accession number, or justifiable access conditions.',
                    'يرجى إضافة بيان إتاحة البيانات يتضمن رابط المستودع أو المعرف الرقمي (DOI) أو توضيح ضوابط إتاحة البيانات عند الطلب.',
                    ['section' => 'declarations', 'paragraph_index' => 0, 'sentence_index' => 0],
                    ''
                );
            } elseif (!empty($dataDetails['mentions_repository_without_locator'])) {
                $findings[] = $this->makeFinding(
                    'data_repository_missing_accession_or_url',
                    'data_availability',
                    $isRequiredNow ? 'verification_required' : 'editorial_advisory',
                    'medium',
                    'The Data Availability statement refers to a repository deposit without providing an explicit URL, DOI, or accession identifier.',
                    'يشير بيان إتاحة البيانات إلى إيداع في مستودع بيانات دون إدراج رابط مباشر أو معرف رقمي (DOI) أو رقم إيداع.',
                    'Please verify and include the direct repository link, DOI, or dataset accession number in the Data Availability statement.',
                    'يرجى إضافة الرابط المباشر أو رقم الإيداع أو المعرف الرقمي (DOI) للمستودع المذكور في بيان إتاحة البيانات.',
                    $dataAvail['location'] ?? ['section' => 'data_availability', 'paragraph_index' => 0, 'sentence_index' => 0],
                    (string) ($dataAvail['excerpt'] ?? '')
                );
            }
        }

        // 8. Author Contributions Statement
        $contrib = $declarations['author_contributions'] ?? [];
        $contribStatus = (string) ($contrib['status'] ?? 'missing_evidence');
        $contribPolicy = (string) ($reqs['author_contributions'] ?? 'recommended');
        $contribDetails = is_array($contrib['details'] ?? null) ? $contrib['details'] : [];

        if ($contribPolicy !== 'not_required') {
            if ($contribStatus === 'missing_evidence' && in_array($contribPolicy, ['mandatory', 'recommended'], true)) {
                $findings[] = $this->makeFinding(
                    'missing_author_contributions',
                    'author_contributions',
                    $contribPolicy === 'mandatory' ? 'verification_required' : 'editorial_advisory',
                    'medium',
                    'No Author Contributions statement (e.g., CRediT roles or task breakdown) was detected.',
                    'لم يُرصد بيان لإسهامات المؤلفين (أدوار CRediT أو تفاصيل مساهمة كل باحث).',
                    'Please include an Author Contributions statement specifying each author\'s role (e.g., conceptualization, methodology, data curation, formal analysis, writing).',
                    'يرجى إدراج بيان يوضح أدوار وإسهامات كل مؤلف في تصميم الدراسة وتحليل البيانات وكتابة المسودة.',
                    ['section' => 'declarations', 'paragraph_index' => 0, 'sentence_index' => 0],
                    ''
                );
            } elseif ($contribStatus === 'present_incomplete' && !empty($contribDetails['vague_equal_only'])) {
                $findings[] = $this->makeFinding(
                    'vague_author_contributions',
                    'author_contributions',
                    'editorial_advisory',
                    'low',
                    'Author contribution statement mentions equal contribution without detailing specific roles (e.g., CRediT taxonomy).',
                    'يذكر بيان إسهامات المؤلفين التساوي في المساهمة دون تفصيل الأدوار البحثية المحددة.',
                    'Consider expanding the Author Contributions statement using CRediT taxonomy roles for each named author.',
                    'يُوصى بتفصيل أدوار كل مؤلف وفق تصنيف الأدوار المعياري (CRediT).',
                    $contrib['location'] ?? ['section' => 'author_contributions', 'paragraph_index' => 0, 'sentence_index' => 0],
                    (string) ($contrib['excerpt'] ?? '')
                );
            }
        }

        // 10. Acknowledgements & Relevant Disclosures (AI writing / thesis / preprint / medical writing)
        $ack = $declarations['acknowledgements'] ?? [];
        $ackStatus = (string) ($ack['status'] ?? 'missing_evidence');
        $ackPolicy = (string) ($reqs['acknowledgements'] ?? 'optional');

        if ($ackPolicy !== 'not_required' && $ackStatus === 'missing_evidence' && in_array($ackPolicy, ['mandatory', 'recommended'], true)) {
            $findings[] = $this->makeFinding(
                'missing_acknowledgements_section',
                'acknowledgements',
                $ackPolicy === 'mandatory' ? 'verification_required' : 'editorial_advisory',
                'low',
                'No Acknowledgements or relevant non-author support disclosure section was detected.',
                'لم يُرصد قسم للشكر والتقدير أو الإفصاح عن المساهمات الفنية غير المؤلفة.',
                'Please verify whether any technical, editorial, statistical, or AI-assisted editing support should be acknowledged.',
                'يرجى التحقق مما إذا كانت هناك مساهمات فنية أو إحصائية أو تحريرية تستدعي الإشارة إليها في قسم الشكر والتقدير.',
                ['section' => 'acknowledgements', 'paragraph_index' => 0, 'sentence_index' => 0],
                ''
            );
        }

        return $findings;
    }

    /**
     * @param array<string, mixed> $location
     * @return array<string, mixed>
     */
    private function makeFinding(
        string $code,
        string $category,
        string $severity,
        string $confidence,
        string $msgEn,
        string $msgAr,
        string $queryEn,
        string $queryAr,
        array $location,
        string $evidence
    ): array {
        return [
            'rule_id' => $this->getId(),
            'code' => $code,
            'category' => $category,
            'severity' => $severity,
            'confidence' => $confidence,
            'message_en' => $msgEn,
            'message_ar' => $msgAr,
            'suggested_query_en' => $queryEn,
            'suggested_query_ar' => $queryAr,
            'location' => $location,
            'evidence' => $evidence,
        ];
    }
}
