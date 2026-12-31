<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\EthicsRules;

/**
 * Evaluates human institutional ethics approval, committee name & approval ID,
 * informed consent, animal research approval, and clinical trial / protocol registration.
 */
class HumanAndAnimalEthicsRule implements EthicsRuleInterface
{
    public function getId(): string
    {
        return 'human_and_animal_ethics';
    }

    public function getName(): string
    {
        return 'Human Ethics, Committee/Approval IDs, Consent, Animal Ethics & Trial Registration';
    }

    public function evaluate(array $context, array $policyProfile): array
    {
        $findings = [];
        $declarations = is_array($context['declarations'] ?? null) ? $context['declarations'] : [];
        $triggers = is_array($context['triggers'] ?? null) ? $context['triggers'] : [];
        $reqs = is_array($policyProfile['requirements'] ?? null) ? $policyProfile['requirements'] : [];

        $hasHuman = !empty($triggers['has_human_subjects']);
        $hasHumanDirectConsentNeed = !empty($triggers['has_consent_eligible_subjects']);
        $hasAnimal = !empty($triggers['has_animal_subjects']);
        $hasClinicalTrial = !empty($triggers['has_clinical_trial']);
        $hasSystematicReview = !empty($triggers['has_systematic_review']);
        $hasCaseReport = !empty($triggers['has_case_report']);

        // 1. Institutional Ethics Approval
        $ethicsDecl = $declarations['ethics_approval'] ?? [];
        $ethicsStatus = (string) ($ethicsDecl['status'] ?? 'missing_evidence');
        $ethicsPolicy = (string) ($reqs['ethics_approval'] ?? 'conditional');

        if ($ethicsPolicy !== 'not_required') {
            $isRequiredNow = ($ethicsPolicy === 'mandatory') || ($ethicsPolicy === 'conditional' && $hasHuman);
            if ($ethicsStatus === 'missing_evidence' && ($isRequiredNow || $ethicsPolicy === 'recommended')) {
                $sev = $isRequiredNow ? 'verification_required' : 'editorial_advisory';
                $findings[] = $this->makeFinding(
                    'missing_ethics_approval',
                    'ethics_approval',
                    $sev,
                    $hasHuman ? 'high' : 'medium',
                    'No institutional ethics approval (or formal IRB exemption/waiver) statement was detected despite human-participant context.',
                    'لم يُرصد نص يثبت الحصول على موافقة لجنة أخلاقيات البحث المؤسسية (أو قرار إعفاء رسمي) رغم مؤشرات وجود مشاركين بشريين.',
                    'Please confirm whether institutional ethics committee (IRB/REC) approval or formal exemption was obtained, and provide the approval statement in the Methods/Declarations section.',
                    'يرجى توضيح ما إذا كانت الدراسة قد حصلت على موافقة لجنة أخلاقيات البحث المؤسسية أو إعفاء رسمي، وإدراج بيان الموافقة في قسم المنهجية والإفصاحات.',
                    $triggers['human_location'] ?? ['section' => 'manuscript', 'paragraph_index' => 0, 'sentence_index' => 0],
                    (string) ($triggers['human_evidence'] ?? '')
                );
            }
        }

        // 2. Ethics Committee Name & Approval Number
        $commDecl = $declarations['ethics_committee_and_id'] ?? [];
        $commStatus = (string) ($commDecl['status'] ?? 'missing_evidence');
        $commPolicy = (string) ($reqs['ethics_committee_and_id'] ?? 'conditional');
        $ethicsPresent = in_array($ethicsStatus, ['present_complete', 'present_incomplete'], true);
        $animalPresent = in_array((string) ($declarations['animal_ethics']['status'] ?? ''), ['present_complete', 'present_incomplete'], true);

        if ($commPolicy !== 'not_required' && ($ethicsPresent || $animalPresent || $commPolicy === 'mandatory')) {
            $details = is_array($commDecl['details'] ?? null) ? $commDecl['details'] : [];
            if (!empty($details['has_placeholder_id'])) {
                $findings[] = $this->makeFinding(
                    'placeholder_ethics_approval_number',
                    'ethics_committee_and_id',
                    'verification_required',
                    'high',
                    'An ethics approval identifier appears to contain a placeholder or pending token and requires verification.',
                    'يبدو أن رقم الموافقة الأخلاقية يحتوي على صيغة مؤقتة أو قيد الانتظار ويحتاج إلى تحقق تحريري.',
                    'Please replace the placeholder or pending ethics protocol identifier with the final issued approval number and issuing committee name.',
                    'يرجى استبدال الرقم المؤقت لموافقة لجنة الأخلاقيات برقم الموافقة النهائي الصادر واسم اللجنة المانحة.',
                    $commDecl['location'] ?? ['section' => 'manuscript', 'paragraph_index' => 0, 'sentence_index' => 0],
                    (string) ($commDecl['excerpt'] ?? '')
                );
            } elseif ($commStatus === 'missing_evidence' || $commStatus === 'present_incomplete') {
                $missingComm = empty($details['committee_names']);
                $missingNum = empty($details['approval_numbers']);
                if ($missingComm || $missingNum) {
                    $missingEn = ($missingComm && $missingNum)
                        ? 'both the issuing ethics committee name and the approval/protocol reference number'
                        : ($missingComm ? 'the full name of the issuing ethics committee/IRB' : 'the ethics approval/protocol reference number');
                    $missingAr = ($missingComm && $missingNum)
                        ? 'اسم لجنة الأخلاقيات المانحة ورقم المرجع/الموافقة'
                        : ($missingComm ? 'الاسم الكامل للجنة الأخلاقيات المانحة' : 'رقم الموافقة أو البروتوكول المرجعي');

                    $sev = ($commPolicy === 'mandatory' || $hasHuman || $hasAnimal || $ethicsPresent || $animalPresent)
                        ? 'verification_required'
                        : 'editorial_advisory';

                    $findings[] = $this->makeFinding(
                        'incomplete_ethics_committee_or_id',
                        'ethics_committee_and_id',
                        $sev,
                        'high',
                        "Ethics approval information appears incomplete: missing {$missingEn}.",
                        "بيانات الموافقة الأخلاقية غير مكتملة: ينقصها {$missingAr}.",
                        "Please verify and provide {$missingEn} in the manuscript's Ethics Approval declaration.",
                        "يرجى التحقق وإضافة {$missingAr} ضمن بيان الموافقة الأخلاقية في المخطوطة.",
                        $commDecl['location'] ?? ($ethicsDecl['location'] ?? ['section' => 'manuscript', 'paragraph_index' => 0, 'sentence_index' => 0]),
                        (string) ($commDecl['excerpt'] ?? ($ethicsDecl['excerpt'] ?? ''))
                    );
                }
            }
        }

        // 3. Informed Consent Declarations
        $consentDecl = $declarations['informed_consent'] ?? [];
        $consentStatus = (string) ($consentDecl['status'] ?? 'missing_evidence');
        $consentPolicy = (string) ($reqs['informed_consent'] ?? 'conditional');

        if ($consentPolicy !== 'not_required') {
            $consentTriggered = ($consentPolicy === 'mandatory') || ($consentPolicy === 'conditional' && ($hasHumanDirectConsentNeed || $hasCaseReport));
            if ($consentStatus === 'missing_evidence' && ($consentTriggered || ($hasHuman && $consentPolicy === 'recommended'))) {
                $findings[] = $this->makeFinding(
                    'missing_informed_consent',
                    'informed_consent',
                    $consentTriggered ? 'verification_required' : 'editorial_advisory',
                    $hasHumanDirectConsentNeed || $hasCaseReport ? 'high' : 'medium',
                    $hasCaseReport
                        ? 'No patient informed consent (or consent to publish) declaration was detected in this apparent case report.'
                        : 'No informed consent declaration (or formal consent waiver) was detected despite human participant/patient involvement.',
                    $hasCaseReport
                        ? 'لم يُرصد إقرار بالموافقة المستنيرة للمريض (أو موافقة النشر) في هذه الدراسة التي تبدو تقريراً لحالة سريرية.'
                        : 'لم يُرصد بيان للموافقة المستنيرة (أو إعفاء معتمد منها) رغم وجود مؤشرات لمشاركة أفراد أو مرضى.',
                    'Please state whether written/verbal informed consent (and consent for publication where applicable) was obtained from participants or legally authorized representatives, or clarify if a waiver was approved.',
                    'يرجى توضيح ما إذا تم الحصول على الموافقة المستنيرة الخطية أو الشفهية من المشاركين (أو أولياء أمورهم)، أو بيان الإعفاء المعتمد من اللجنة الأخلاقية.',
                    $triggers['human_location'] ?? ['section' => 'manuscript', 'paragraph_index' => 0, 'sentence_index' => 0],
                    (string) ($triggers['human_evidence'] ?? '')
                );
            }
        }

        // 4. Animal Research Approval Statements
        $animalDecl = $declarations['animal_ethics'] ?? [];
        $animalStatus = (string) ($animalDecl['status'] ?? 'missing_evidence');
        $animalPolicy = (string) ($reqs['animal_ethics'] ?? 'conditional');

        if ($animalPolicy !== 'not_required') {
            $animalTriggered = ($animalPolicy === 'mandatory') || ($animalPolicy === 'conditional' && $hasAnimal);
            if ($animalStatus === 'missing_evidence' && $animalTriggered) {
                $findings[] = $this->makeFinding(
                    'missing_animal_ethics_approval',
                    'animal_ethics',
                    'verification_required',
                    'high',
                    'Animal subjects or preclinical animal procedures appear in the manuscript without an explicit animal research ethics approval statement (e.g., IACUC/AWERB).',
                    'وردت إشارات إلى حيوانات تجارب أو نماذج حيوانية دون العثور على تصريح واضح بموافقة لجنة أخلاقيات أبحاث الحيوان (مثل IACUC).',
                    'Please confirm institutional Animal Care and Use Committee (IACUC/animal ethics) approval, including approval number, species welfare compliance, and anesthesia/euthanasia protocol details.',
                    'يرجى تزويد المجلة ببيان موافقة لجنة أخلاقيات أبحاث الحيوان متضمناً رقم الموافقة وإجراءات الرفق بالحيوان والتخدير أو القتل الرحيم.',
                    $triggers['animal_location'] ?? ['section' => 'manuscript', 'paragraph_index' => 0, 'sentence_index' => 0],
                    (string) ($triggers['animal_evidence'] ?? '')
                );
            } elseif ($animalStatus === 'present_incomplete') {
                $findings[] = $this->makeFinding(
                    'incomplete_animal_ethics_details',
                    'animal_ethics',
                    'editorial_advisory',
                    'medium',
                    'Animal research ethics statement is present but appears to lack complete animal welfare/guideline or approval number details.',
                    'بيان أخلاقيات أبحاث الحيوان موجود ولكنه يفتقر إلى بعض التفاصيل مثل رقم الموافقة أو مرجعية الرفق بالحيوان.',
                    'Please ensure the animal ethics statement specifies the committee name, protocol approval number, and applicable animal welfare guidelines.',
                    'يرجى استكمال بيان أخلاقيات الحيوان بذكر اسم اللجنة ورقم البروتوكول والمعايير المعتمدة للرفق بالحيوان.',
                    $animalDecl['location'] ?? ['section' => 'manuscript', 'paragraph_index' => 0, 'sentence_index' => 0],
                    (string) ($animalDecl['excerpt'] ?? '')
                );
            }
        }

        // 5. Clinical Trial / Systematic Review Registration Identifiers
        $trialDecl = $declarations['trial_registration'] ?? [];
        $trialStatus = (string) ($trialDecl['status'] ?? 'missing_evidence');
        $trialPolicy = (string) ($reqs['trial_registration'] ?? 'conditional');
        $trialDetails = is_array($trialDecl['details'] ?? null) ? $trialDecl['details'] : [];

        if (!empty($trialDetails['has_placeholder_id'])) {
            $findings[] = $this->makeFinding(
                'placeholder_trial_registration_id',
                'trial_registration',
                'verification_required',
                'high',
                'A clinical trial or protocol registration identifier appears to use a placeholder/dummy pattern (e.g., NCT00000000) and requires editorial verification.',
                'يبدو أن معرف تسجيل التجربة السريرية أو البروتوكول يحتوي على قيمة مؤقتة أو افتراضية (مثل NCT00000000) ويحتاج إلى تحقق تحريري.',
                'Please verify and supply the genuine public registry identifier (e.g., ClinicalTrials.gov NCT ID, ISRCTN, or PROSPERO CRD ID) and registration date.',
                'يرجى التحقق من المعرف الصحيح لتسجيل الدراسة في السجل العام وتحديثه في المخطوطة.',
                $trialDecl['location'] ?? ['section' => 'manuscript', 'paragraph_index' => 0, 'sentence_index' => 0],
                (string) ($trialDecl['excerpt'] ?? '')
            );
        } elseif ($trialPolicy !== 'not_required') {
            $trialTriggered = ($trialPolicy === 'mandatory') || ($trialPolicy === 'conditional' && $hasClinicalTrial);
            if ($trialStatus === 'missing_evidence' && $trialTriggered) {
                $findings[] = $this->makeFinding(
                    'missing_trial_registration_id',
                    'trial_registration',
                    'verification_required',
                    'high',
                    'The manuscript appears to describe a clinical trial or randomized intervention without an identifiable public trial registration identifier (e.g., NCT, ISRCTN, ACTRN, ChiCTR, IRCT).',
                    'تشير المخطوطة إلى تجربة سريرية أو تدخل علاجي معشّى دون وجود معرف تسجيل علني (مثل NCT أو ISRCTN أو IRCT).',
                    'Please verify whether this study was prospectively registered in a WHO ICTRP / ICMJE-recognized primary registry and provide the registration number and date, or explain why registration was not applicable.',
                    'يرجى تزويد المجلة برقم وتاريخ تسجيل التجربة السريرية في سجل معترف به دولياً (مثل ClinicalTrials.gov أو ISRCTN)، أو توضيح سبب عدم انطباق التسجيل.',
                    $triggers['trial_location'] ?? ['section' => 'manuscript', 'paragraph_index' => 0, 'sentence_index' => 0],
                    (string) ($triggers['trial_evidence'] ?? '')
                );
            } elseif ($hasSystematicReview && $trialStatus === 'missing_evidence') {
                $findings[] = $this->makeFinding(
                    'missing_protocol_registration_prisma',
                    'trial_registration',
                    !empty($policyProfile['strict_guidelines']) ? 'verification_required' : 'editorial_advisory',
                    'medium',
                    'This apparent systematic review/meta-analysis does not cite a protocol registration identifier (e.g., PROSPERO CRD or OSF).',
                    'هذه المراجعة المنهجية أو التحليل البعدي لا تذكر معرف تسجيل البروتوكول (مثل PROSPERO أو OSF).',
                    'Please state whether the systematic review protocol was registered (e.g., PROSPERO ID) or explicitly note that the review was not registered (per PRISMA 2020 item 24).',
                    'يرجى توضيح ما إذا تم تسجيل بروتوكول المراجعة المنهجية (مثل معرف PROSPERO) أو التصريح بعدم تسجيله وفق بنود PRISMA 2020.',
                    $triggers['systematic_location'] ?? ['section' => 'manuscript', 'paragraph_index' => 0, 'sentence_index' => 0],
                    (string) ($triggers['systematic_evidence'] ?? '')
                );
            }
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
