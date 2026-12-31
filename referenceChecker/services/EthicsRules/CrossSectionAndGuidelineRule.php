<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\EthicsRules;

/**
 * Detects cross-section declaration conflicts (without concluding ethical misconduct)
 * and evaluates PRISMA, CONSORT, STROBE, CARE, and ARRIVE reporting guideline completeness.
 */
class CrossSectionAndGuidelineRule implements EthicsRuleInterface
{
    public function getId(): string
    {
        return 'cross_section_and_guidelines';
    }

    public function getName(): string
    {
        return 'Cross-Section Conflict Detector & PRISMA/CONSORT/STROBE/CARE/ARRIVE Guidelines';
    }

    public function evaluate(array $context, array $policyProfile): array
    {
        $findings = [];
        $declarations = is_array($context['declarations'] ?? null) ? $context['declarations'] : [];
        $triggers = is_array($context['triggers'] ?? null) ? $context['triggers'] : [];
        $crossSignals = is_array($context['cross_signals'] ?? null) ? $context['cross_signals'] : [];
        $guidelines = is_array($context['guidelines'] ?? null) ? $context['guidelines'] : [];

        // A. Cross-section declaration conflicts
        $funding = $declarations['funding'] ?? [];
        $coi = $declarations['conflict_of_interest'] ?? [];
        $ethics = $declarations['ethics_approval'] ?? [];
        $commId = $declarations['ethics_committee_and_id'] ?? [];
        $consent = $declarations['informed_consent'] ?? [];
        $animal = $declarations['animal_ethics'] ?? [];
        $dataAvail = $declarations['data_availability'] ?? [];
        $trial = $declarations['trial_registration'] ?? [];

        // 1. "No funding" declared vs grant/sponsor acknowledged elsewhere
        if (!empty($funding['details']['has_internal_conflict']) || (($funding['status'] ?? '') === 'exempt_or_negative' && !empty($crossSignals['grant_or_sponsor_in_other_sections']))) {
            $sig = $crossSignals['grant_or_sponsor_in_other_sections'];
            $findings[] = $this->makeFinding(
                'conflict_no_funding_vs_acknowledged_support',
                'cross_section_conflict',
                'verification_required',
                'high',
                'Potential cross-section inconsistency: the Funding statement indicates no external funding, whereas another section mentions financial support or a grant.',
                'تعارض محتمل بين الأقسام: ينص بيان التمويل على عدم تلقي تمويل خارجي، بينما يذكر قسم آخر وجود دعم مالي أو منحة بحثية.',
                'Please clarify the apparent discrepancy between the Funding declaration ("no funding") and the support/grant referenced elsewhere in the manuscript.',
                'يرجى توضيح التباين بين إفادة عدم وجود تمويل وبين الإشارة إلى منحة أو دعم مالي في موضع آخر من المخطوطة.',
                $sig['location'] ?? ($funding['location'] ?? ['section' => 'acknowledgements', 'paragraph_index' => 0, 'sentence_index' => 0]),
                (string) ($sig['excerpt'] ?? ($funding['excerpt'] ?? ''))
            );
        }

        // 2. "No conflict of interest" declared vs commercial/industry/patent disclosure elsewhere
        if (!empty($crossSignals['commercial_tie_or_disclosure_elsewhere'])
            && (($coi['status'] ?? '') === 'exempt_or_negative' || !empty($coi['details']['has_no_coi_claim']))) {
            $sig = $crossSignals['commercial_tie_or_disclosure_elsewhere'];
            $findings[] = $this->makeFinding(
                'conflict_no_coi_vs_commercial_tie',
                'cross_section_conflict',
                'verification_required',
                'high',
                'Potential cross-section inconsistency requiring editorial verification: "no conflict of interest" is stated alongside industry sponsorship, consulting/honoraria, employment, or patent disclosures in another section.',
                'تعارض محتمل يستدعي التحقق التحريري: صُرّح بعدم وجود تضارب مصالح، في حين تشير فقرة أخرى إلى دعم صناعي أو براءة اختراع أو أتعاب استشارية.',
                'Please verify and reconcile the "no competing interests" declaration with the commercial/patent/industry sponsorship relationship noted in the manuscript.',
                'يرجى مراجعة وتوفيق إقرار عدم وجود تضارب مصالح مع العلاقة التجارية أو الصناعية أو براءة الاختراع المذكورة في النص.',
                $sig['location'] ?? ($coi['location'] ?? ['section' => 'declarations', 'paragraph_index' => 0, 'sentence_index' => 0]),
                (string) ($sig['excerpt'] ?? ($coi['excerpt'] ?? ''))
            );
        }

        // 3. Conflicting multiple COI assertions (e.g. "no conflicts" AND a disclosed conflict in different sections)
        if (!empty($coi['details']['has_internal_conflict'])) {
            $findings[] = $this->makeFinding(
                'conflicting_coi_statements',
                'cross_section_conflict',
                'verification_required',
                'high',
                'Conflicting Conflict of Interest statements appear across different parts of the manuscript (both "no conflict" and an affirmative interest disclosure were found).',
                'وُجدت إفادتان متعارضتان حول تضارب المصالح في مواضع مختلفة من المخطوطة (إقرار بعدم التضارب مقابل إفصاح عن مصلحة ذات صلة).',
                'Please verify which Conflict of Interest statement accurately reflects all authors\' disclosures and harmonize both sections.',
                'يرجى مراجعة وتوحيد إفادتي تضارب المصالح في المخطوطة للتأكد من دقة الإفصاح.',
                $coi['location'] ?? ['section' => 'declarations', 'paragraph_index' => 0, 'sentence_index' => 0],
                (string) ($coi['excerpt'] ?? '')
            );
        }

        // 4. Multiple distinct IRB / Ethics approval numbers across sections
        $approvalNumbers = is_array($commId['details']['approval_numbers'] ?? null) ? $commId['details']['approval_numbers'] : [];
        if (count($approvalNumbers) >= 2) {
            $listStr = implode(', ', array_slice($approvalNumbers, 0, 4));
            $findings[] = $this->makeFinding(
                'multiple_ethics_approval_numbers',
                'cross_section_conflict',
                'verification_required',
                'high',
                "Multiple distinct ethics approval/protocol identifiers were detected across sections ({$listStr}); editorial verification is advised to confirm whether they correspond to separate approvals or a typo.",
                "تم رصد عدة أرقام مختلفة للموافقات الأخلاقية عبر أقسام المخطوطة ({$listStr})، ويُنصح بالتحقق من كونها لموافقات متعددة أو خطأً كتابياً.",
                "Please confirm why multiple ethics protocol identifiers ({$listStr}) appear in the manuscript and verify the correct approval number(s).",
                "يرجى توضيح سبب ورود عدة أرقام لموافقات لجنة الأخلاقيات ({$listStr}) والتأكد من الرقم الصحيح.",
                $commId['location'] ?? ['section' => 'ethics', 'paragraph_index' => 0, 'sentence_index' => 0],
                (string) ($commId['excerpt'] ?? '')
            );
        }

        // 5. "Ethics Not Applicable" or "Consent Not Applicable" vs human participant involvement
        if (($ethics['status'] ?? '') === 'exempt_or_negative' && !empty($ethics['details']['is_not_applicable_claim']) && !empty($triggers['has_human_subjects'])) {
            $findings[] = $this->makeFinding(
                'conflict_ethics_na_vs_human_subjects',
                'cross_section_conflict',
                'verification_required',
                'high',
                'Ethics approval is stated as "not applicable", whereas the Methods/text describes human participants or patient data.',
                'ورد أن الموافقة الأخلاقية "غير منطبقة"، بينما يشير النص/المنهجية إلى مشاركين بشريين أو بيانات مرضى.',
                'Please clarify the basis on which ethics review was deemed not applicable (e.g., anonymized public secondary data or formal IRB exemption letter) given the human participant terms in the text.',
                'يرجى توضيح مسوّغ عدم انطباق الموافقة الأخلاقية (مثل استخدام بيانات ثانوية عامة مجهولة الهوية أو خطاب إعفاء رسمي) نظراً لورود إشارات لمشاركين بشريين.',
                $ethics['location'] ?? ($triggers['human_location'] ?? ['section' => 'ethics', 'paragraph_index' => 0, 'sentence_index' => 0]),
                (string) ($ethics['excerpt'] ?? '')
            );
        }

        if (($consent['status'] ?? '') === 'exempt_or_negative' && !empty($consent['details']['is_not_applicable_claim']) && !empty($triggers['has_consent_eligible_subjects'])) {
            $findings[] = $this->makeFinding(
                'conflict_consent_na_vs_human_subjects',
                'cross_section_conflict',
                'verification_required',
                'high',
                'Informed consent is declared as "not applicable" without an explicit committee waiver, despite descriptions of directly recruited patients/participants.',
                'صُرّح بأن الموافقة المستنيرة "غير منطبقة" دون إرفاق مبرر إعفاء من اللجنة، رغم وصف التعامل مع مشاركين أو مرضى.',
                'Please verify whether an ethics committee granted a waiver of informed consent or update the Informed Consent statement accordingly.',
                'يرجى توضيح ما إذا كانت لجنة الأخلاقيات قد أصدرت إعفاءً من الموافقة المستنيرة أو تحديث البيان وفقاً لذلك.',
                $consent['location'] ?? ['section' => 'ethics', 'paragraph_index' => 0, 'sentence_index' => 0],
                (string) ($consent['excerpt'] ?? '')
            );
        }

        // 6. "Animal ethics not applicable / no animals" vs animal study methods
        if (($animal['status'] ?? '') === 'exempt_or_negative' && !empty($triggers['has_animal_subjects'])) {
            $findings[] = $this->makeFinding(
                'conflict_animal_na_vs_animal_methods',
                'cross_section_conflict',
                'verification_required',
                'high',
                'Animal ethics is marked as not applicable/not involving animals, whereas animal models or species appear in the Methods/text.',
                'ذُكر أن أخلاقيات الحيوان غير منطبقة، في حين تشير المنهجية إلى نماذج حيوانية أو حيوانات تجارب.',
                'Please clarify the apparent contradiction between the animal ethics disclaimer and the animal procedures described in the manuscript.',
                'يرجى توضيح التعارض بين بيان عدم انطباق أخلاقيات الحيوان والإجراءات الحيوانية الموصوفة في المنهجية.',
                $animal['location'] ?? ($triggers['animal_location'] ?? ['section' => 'ethics', 'paragraph_index' => 0, 'sentence_index' => 0]),
                (string) ($animal['excerpt'] ?? '')
            );
        }

        // 7. Contradictory Data Availability statements ("fully open" vs "restricted/no data")
        if (!empty($dataAvail['details']['has_internal_conflict'])) {
            $findings[] = $this->makeFinding(
                'conflicting_data_availability_statements',
                'cross_section_conflict',
                'verification_required',
                'high',
                'Potentially contradictory Data Availability assertions were detected across the manuscript (e.g., unrestricted public sharing alongside restricted/unavailable or "no data generated").',
                'توجد إفادات متعارضة حول إتاحة البيانات عبر أقسام المخطوطة (مثل التصريح بالإتاحة العامة الكاملة مع قيود الوصول أو عدم وجود بيانات).',
                'Please harmonize the Data Availability statements so editors and readers have a single unambiguous access policy.',
                'يرجى توحيد صياغة بيان إتاحة البيانات لإزالة التعارض حول شروط الوصول إلى البيانات.',
                $dataAvail['location'] ?? ['section' => 'data_availability', 'paragraph_index' => 0, 'sentence_index' => 0],
                (string) ($dataAvail['excerpt'] ?? '')
            );
        }

        // 8. Multiple conflicting trial registration IDs
        $trialIds = is_array($trial['details']['registry_ids'] ?? null) ? $trial['details']['registry_ids'] : [];
        if (count($trialIds) >= 2 && empty($triggers['has_systematic_review'])) {
            $idList = implode(', ', array_slice($trialIds, 0, 4));
            $findings[] = $this->makeFinding(
                'multiple_trial_registration_ids',
                'cross_section_conflict',
                'editorial_advisory',
                'medium',
                "Multiple trial registration identifiers ({$idList}) appear in the manuscript; please verify whether secondary studies or protocol amendments are referenced.",
                "وردت عدة معرفات لتسجيل التجارب السريرية ({$idList})؛ يرجى التحقق مما إذا كانت تشير إلى دراسات أخرى أو تسجيلات مزدوجة.",
                "Please confirm which trial registration ID ({$idList}) corresponds primarily to the present study.",
                "يرجى تحديد المعرف الأساسي الخاص بهذه الدراسة من بين المعرفات المذكورة ({$idList}).",
                $trial['location'] ?? ['section' => 'methods', 'paragraph_index' => 0, 'sentence_index' => 0],
                (string) ($trial['excerpt'] ?? '')
            );
        }

        // B. Reporting Guidelines Compliance (PRISMA, CONSORT, STROBE, CARE, ARRIVE)
        $strictGuidelines = !empty($policyProfile['strict_guidelines']);
        foreach ($guidelines as $gKey => $gInfo) {
            if (empty($gInfo['applicable']) && empty($gInfo['explicitly_claimed'])) {
                continue;
            }
            $missingItems = is_array($gInfo['missing_items'] ?? null) ? $gInfo['missing_items'] : [];
            $loc = is_array($gInfo['location'] ?? null) ? $gInfo['location'] : ['section' => 'methods', 'paragraph_index' => 0, 'sentence_index' => 0];

            // Claimed guideline doesn't match design (e.g. PRISMA mentioned without review cues, or ARRIVE without animals)
            if (!empty($gInfo['explicitly_claimed']) && empty($gInfo['design_cues_matched'])) {
                $findings[] = $this->makeFinding(
                    'guideline_design_mismatch_' . strtolower($gKey),
                    'reporting_guideline',
                    'editorial_advisory',
                    'medium',
                    "{$gKey} reporting guideline is mentioned, yet expected {$gKey} study-design indicators were not strongly detected in the Methods section; editorial check advised.",
                    "تم ذكر إرشادات {$gKey} دون رصد مؤشرات تصميم الدراسة المعتادة لها في قسم المنهجية؛ يُنصح بالتحقق التحريري.",
                    "Please verify that {$gKey} is the appropriate reporting guideline for this study design and ensure key design descriptors appear in the Title/Methods.",
                    "يرجى التأكد من أن إرشادات {$gKey} هي الإرشادات المناسبة لتصميم هذه الدراسة وإيضاح خصائص التصميم في العنوان والمنهجية.",
                    $loc,
                    (string) ($gInfo['evidence'] ?? '')
                );
            }

            if ($missingItems !== []) {
                $itemLabelsEn = array_map(static fn(array $it): string => (string) $it['en'], $missingItems);
                $itemLabelsAr = array_map(static fn(array $it): string => (string) $it['ar'], $missingItems);
                $sev = ($strictGuidelines || !empty($gInfo['enforced_by_policy']) || count($missingItems) >= 2)
                    ? 'verification_required'
                    : 'editorial_advisory';

                $findings[] = $this->makeFinding(
                    'incomplete_guideline_reporting_' . strtolower($gKey),
                    'reporting_guideline',
                    $sev,
                    count($missingItems) >= 2 ? 'high' : 'medium',
                    "{$gKey} guideline items needing verification: missing evidence for " . implode('; ', $itemLabelsEn) . '.',
                    "بنود إرشادات {$gKey} التي تحتاج إلى استيفاء: ينقص النص دلائل واضحة على: " . implode('؛ ', $itemLabelsAr) . '.',
                    "Please submit a completed {$gKey} checklist and address the missing reporting elements in the manuscript: " . implode('; ', $itemLabelsEn) . '.',
                    "يرجى إرفاق قائمة التحقق الخاصة بإرشادات {$gKey} واستيفاء العناصر الناقصة التالية في المخطوطة: " . implode('؛ ', $itemLabelsAr) . '.',
                    $loc,
                    (string) ($gInfo['evidence'] ?? '')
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
