<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\AbstractAudit\AbstractAndSectionSegmenter;
use APP\plugins\generic\referenceChecker\services\AbstractAudit\FactualSignalExtractor;

/**
 * Independent Abstract and Manuscript Consistency Auditor.
 *
 * Analyzes factual consistency between the manuscript Abstract (structured or
 * unstructured, Arabic or English) and full-text sections (Introduction, Methods,
 * Results, Discussion/Conclusions, and Tables):
 *   1. Objectives alignment (Abstract vs. Introduction)
 *   2. Methodology consistency (Abstract vs. Methods)
 *   3. Results traceability (Abstract results vs. Results section)
 *   4. Numerical discrepancies (metrics, percentages, p-values)
 *   5. Unsupported or overstated conclusions in Abstract
 *   6. Missing key/primary findings in Abstract
 *   7. Sample size, research dates/durations, study design & outcome mismatches
 *
 * Epistemic safeguard: Uses rule-based factual NLP (plus optional local open-source
 * LLM) and explicitly avoids treating mere semantic/topical similarity as proof
 * of factual consistency.
 */
class AbstractConsistencyAuditor
{
    private AbstractAndSectionSegmenter $segmenter;
    private FactualSignalExtractor $signalExtractor;

    public function __construct(
        ?AbstractAndSectionSegmenter $segmenter = null,
        ?FactualSignalExtractor $signalExtractor = null
    ) {
        $this->segmenter = $segmenter ?? new AbstractAndSectionSegmenter();
        $this->signalExtractor = $signalExtractor ?? new FactualSignalExtractor();
    }

    /**
     * @param array<int, array<string, mixed>> $bodyParagraphItems
     * @param array<int, array<string, mixed>> $postReferenceItems
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function audit(
        array $bodyParagraphItems,
        array $postReferenceItems = [],
        array $options = []
    ): array {
        $enabled = !array_key_exists('enable_abstract_audit', $options) || !empty($options['enable_abstract_audit']);
        if (!$enabled) {
            return [
                'enabled' => false,
                'status' => 'disabled',
                'abstract_found' => false,
                'abstract_type' => 'disabled',
                'findings' => [],
                'summary' => [
                    'consistency_score' => 100,
                    'major_discrepancies_count' => 0,
                    'verification_needed_count' => 0,
                    'advisory_count' => 0,
                    'total_findings_count' => 0,
                ],
                'editorial_disclaimer_en' => 'Abstract consistency screening verifies factual alignment (numbers, sample sizes, dates, methods, outcomes) rather than relying on topical similarity alone.',
                'editorial_disclaimer_ar' => 'يتحقق التدقيق من التطابق الفعلي للحقائق والأرقام والعينات والمنهجية والنتائج بين المستخلص ومتن البحث، ولا يكتفي بالتشابه الدلالي.',
            ];
        }

        $llmClient = $this->resolveLlmClient($options);

        // 1. Segment manuscript into structured/unstructured Abstract + body sections
        $seg = $this->segmenter->segment($bodyParagraphItems, $postReferenceItems);
        $abstractFound = !empty($seg['abstract_found']);
        $abstractType = (string) ($seg['abstract_type'] ?? 'not_found');
        $absSentences = is_array($seg['abstract_sentences'] ?? null) ? $seg['abstract_sentences'] : [];
        $sections = is_array($seg['sections'] ?? null) ? $seg['sections'] : [];

        if (!$abstractFound) {
            $finding = $this->makeFinding(
                'missing_abstract_section',
                'missing_abstract',
                'verification_needed',
                'medium',
                ['subsection' => 'abstract', 'paragraph_index' => 0, 'sentence_index' => 0, 'excerpt' => ''],
                ['section' => 'body', 'paragraph_index' => 0, 'sentence_index' => 0, 'excerpt' => ''],
                'No distinct Abstract/Summary section heading was detected for automated Abstract-vs-Manuscript consistency auditing.',
                'لم يُرصد عنوان مستقل للمستخلص/ملخص البحث لإجراء المقارنة التلقائية مع متن المخطوطة.',
                'Verify that the manuscript includes a clearly labeled Abstract ("Abstract" or "ملخص البحث") before peer review.',
                'يرجى التحقق من تضمين عنوان واضح للمستخلص ("ملخص البحث" أو "Abstract") قبل التحكيم.',
                ['abstract_found' => false]
            );
            return [
                'enabled' => true,
                'status' => 'abstract_not_found',
                'abstract_found' => false,
                'abstract_type' => 'not_found',
                'abstract_sentences' => [],
                'findings' => [$finding],
                'summary' => [
                    'consistency_score' => 85,
                    'major_discrepancies_count' => 0,
                    'verification_needed_count' => 1,
                    'advisory_count' => 0,
                    'total_findings_count' => 1,
                ],
                'editorial_disclaimer_en' => 'Factual consistency screening verifies explicit numbers, entities, methods, and outcome polarity rather than relying on semantic similarity alone.',
                'editorial_disclaimer_ar' => 'يعتمد فحص الاتساق على مطابقة الأرقام والكيانات والمنهجية واتجاه النتائج بدلاً من الاكتفاء بالتشابه الدلالي.',
            ];
        }

        // Partition Abstract sentences by rhetorical role
        $absByRole = ['objective' => [], 'methods' => [], 'results' => [], 'conclusion' => [], 'background' => []];
        foreach ($absSentences as $as) {
            $r = (string) ($as['subsection'] ?? 'background');
            if (!isset($absByRole[$r])) {
                $r = 'background';
            }
            $absByRole[$r][] = array_merge($as, ['section' => 'abstract:' . $r]);
        }

        // Extract factual signals for Abstract & each manuscript section
        $absAllNormalized = array_map(static fn(array $s): array => array_merge($s, ['section' => 'abstract:' . ($s['subsection'] ?? 'general')]), $absSentences);
        $absSignals = $this->signalExtractor->extractFromUnits($absAllNormalized);
        $absObjSignals = $this->signalExtractor->extractFromUnits($absByRole['objective']);
        $absMetSignals = $this->signalExtractor->extractFromUnits($absByRole['methods']);
        $absResSignals = $this->signalExtractor->extractFromUnits($absByRole['results']);
        $absConSignals = $this->signalExtractor->extractFromUnits($absByRole['conclusion']);

        $introUnits = $sections['introduction'] ?? [];
        $methodsUnits = $sections['methods'] ?? [];
        $resultsUnits = $sections['results'] ?? [];
        $discussionUnits = $sections['discussion'] ?? [];
        $otherUnits = $sections['other'] ?? [];

        // If structured headings were partial, allow 'other' sentences as fallback context where needed
        $bodyMethodsPool = $methodsUnits !== [] ? $methodsUnits : $otherUnits;
        $bodyResultsPool = $resultsUnits !== [] ? $resultsUnits : array_merge($discussionUnits, $otherUnits);
        $bodyIntroPool = $introUnits !== [] ? $introUnits : $otherUnits;

        $introSignals = $this->signalExtractor->extractFromUnits($bodyIntroPool);
        $methodsSignals = $this->signalExtractor->extractFromUnits($bodyMethodsPool);
        $resultsSignals = $this->signalExtractor->extractFromUnits($bodyResultsPool);
        $discussionSignals = $this->signalExtractor->extractFromUnits(array_merge($bodyResultsPool, $discussionUnits));
        $fullBodySignals = $this->signalExtractor->extractFromUnits(array_merge($introUnits, $methodsUnits, $resultsUnits, $discussionUnits, $otherUnits));

        $findings = [];

        // Check 1: Objectives (Abstract vs Introduction)
        $findings = array_merge($findings, $this->checkObjectivesAlignment($absByRole['objective'], $bodyIntroPool, $llmClient));

        // Check 2 & 7: Methodology, Study Design, Analytical Methods, Sample Size & Research Dates
        $findings = array_merge($findings, $this->checkMethodologyAlignment($absSignals, $absMetSignals, $methodsSignals, $fullBodySignals, $absByRole['methods'], $bodyMethodsPool));
        $findings = array_merge($findings, $this->checkSampleSizesAndDates($absSignals, $fullBodySignals));

        // Check 3 & 4: Abstract Results Traceability & Numerical Discrepancies
        $findings = array_merge($findings, $this->checkResultsAndNumbers($absByRole['results'], $absSignals, $resultsSignals, $bodyResultsPool, $llmClient));

        // Check 5: Unsupported / Overstated Conclusions in Abstract
        $findings = array_merge($findings, $this->checkConclusionSupport($absByRole['conclusion'], $absConSignals, $resultsSignals, $methodsSignals, $discussionSignals, $bodyResultsPool, $discussionUnits, $llmClient));

        // Check 6: Missing Key Findings in Abstract
        $findings = array_merge($findings, $this->checkMissingKeyFindings($absSentences, $absSignals, $bodyResultsPool, $resultsSignals));

        // Deduplicate findings by code + excerpt
        $deduped = [];
        $seen = [];
        foreach ($findings as $f) {
            $k = ($f['code'] ?? '') . ':' . ($f['abstract_location']['paragraph_index'] ?? -1) . ':' . ($f['abstract_location']['sentence_index'] ?? -1) . ':' . ($f['manuscript_location']['paragraph_index'] ?? -1);
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $deduped[] = $f;
        }

        $majorCount = count(array_filter($deduped, static fn(array $f): bool => ($f['severity'] ?? '') === 'major_discrepancy'));
        $verifCount = count(array_filter($deduped, static fn(array $f): bool => ($f['severity'] ?? '') === 'verification_needed'));
        $advisoryCount = count(array_filter($deduped, static fn(array $f): bool => ($f['severity'] ?? '') === 'advisory'));

        $penalty = ($majorCount * 16) + ($verifCount * 9) + ($advisoryCount * 4);
        $score = max(0, min(100, 100 - $penalty));
        $status = $majorCount > 0 ? 'major_discrepancies' : ($verifCount > 0 ? 'verification_needed' : ($advisoryCount > 0 ? 'advisory_notes' : 'consistent'));

        return [
            'enabled' => true,
            'status' => $status,
            'abstract_found' => true,
            'abstract_type' => $abstractType,
            'abstract_sentences' => $absSentences,
            'sections_coverage' => [
                'introduction_sentences' => count($introUnits),
                'methods_sentences' => count($methodsUnits),
                'results_sentences' => count($resultsUnits),
                'discussion_sentences' => count($discussionUnits),
            ],
            'findings' => $deduped,
            'summary' => [
                'consistency_score' => $score,
                'major_discrepancies_count' => $majorCount,
                'verification_needed_count' => $verifCount,
                'advisory_count' => $advisoryCount,
                'total_findings_count' => count($deduped),
            ],
            'editorial_disclaimer_en' => 'Consistency checks verify factual signals (objectives, designs, sample sizes, dates, numbers, outcome polarity) and avoid equating topical similarity with factual accuracy.',
            'editorial_disclaimer_ar' => 'تتحقق هذه الفحوصات من تطابق الحقائق (الأهداف والتصاميم وأحجام العينات والتواريخ والأرقام واتجاه النتائج)، ولا تعدّ التشابه الموضوعي دليلاً على الاتساق الفعلي.',
        ];
    }

    /**
     * 1. Compare Research Objectives in Abstract vs. Introduction (entity/factual check beyond semantic similarity).
     *
     * @param array<int, array<string, mixed>> $absObjectives
     * @param array<int, array<string, mixed>> $introUnits
     * @return array<int, array<string, mixed>>
     */
    private function checkObjectivesAlignment(array $absObjectives, array $introUnits, ?LocalLlmClient $llmClient): array
    {
        if ($absObjectives === [] || $introUnits === []) {
            return [];
        }

        $introObjCandidates = array_values(array_filter($introUnits, static function (array $u): bool {
            return (bool) preg_match('/\b(?:aim(?:s|ed)?|objective|purpose|goal|investigate|examine|evaluate|assess|explore|research\s+question|hypothes[ie]s)\b|(?:هدف|تهدف|أهداف|تسعى|سعت|أسئلة\s+الدراسة|فرضيات)/iu', (string) $u['text']);
        }));
        $comparePool = $introObjCandidates !== [] ? $introObjCandidates : $introUnits;

        $findings = [];
        foreach ($absObjectives as $absObj) {
            $absText = (string) $absObj['text'];
            $absToks = $this->signalExtractor->contentTokens($absText);
            if (count($absToks) < 3) {
                continue;
            }

            $bestUnit = null;
            $bestRatio = -1.0;
            foreach ($comparePool as $iu) {
                $iToks = $this->signalExtractor->contentTokens((string) $iu['text']);
                $ratio = $this->signalExtractor->tokenOverlapRatio($absToks, $iToks);
                if ($ratio > $bestRatio) {
                    $bestRatio = $ratio;
                    $bestUnit = $iu;
                }
            }

            $absLoc = $this->locFromUnit($absObj, 'abstract:objective');
            $manLoc = $bestUnit !== null ? $this->locFromUnit($bestUnit) : $this->locFromUnit($comparePool[0]);

            // Check explicit factual divergence (conflicting targets/populations/drugs/grades even when verb overlap exists)
            $absPop = $this->extractTargetEntities($absText);
            $manPop = $bestUnit !== null ? $this->extractTargetEntities((string) $bestUnit['text']) : [];
            $popConflict = $this->detectPopulationOrTopicConflict($absPop, $manPop);

            $llmVerdict = null;
            if ($llmClient !== null && $bestUnit !== null && ($bestRatio < 0.55 || $popConflict !== null)) {
                $llmVerdict = $llmClient->evaluateAbstractConsistency('research_objectives', $absText, (string) $bestUnit['text']);
            }

            if ($popConflict !== null || ($llmVerdict !== null && $llmVerdict['factual_status'] === 'inconsistent')) {
                $detail = $popConflict ?? ($llmVerdict['rationale'] ?? 'divergent scope/population');
                $findings[] = $this->makeFinding(
                    'objective_target_mismatch',
                    'objective_inconsistency',
                    'major_discrepancy',
                    'high',
                    $absLoc,
                    $manLoc,
                    "Research objective discrepancy between Abstract and Introduction ({$detail}). Surface wording overlap does not resolve the differing study targets.",
                    "تباين في هدف الدراسة بين المستخلص والمقدمة ({$detail})، ولا يكفي التشابه اللفظي العام لتغطية اختلاف نطاق العينة أو المتغير.",
                    'Harmonize the stated study aim, target population, or intervention across both the Abstract and Introduction.',
                    'يرجى توحيد صياغة هدف الدراسة ومجتمع البحث أو المتغير المدروس بين المستخلص والمقدمة.',
                    ['overlap_ratio' => $bestRatio, 'conflict' => $detail]
                );
            } elseif ($bestRatio < 0.28) {
                $findings[] = $this->makeFinding(
                    'abstract_objective_not_reflected_in_intro',
                    'objective_inconsistency',
                    'verification_needed',
                    'medium',
                    $absLoc,
                    $manLoc,
                    'The research objective stated in the Abstract could not be clearly traced to a matching aim statement in the Introduction.',
                    'هدف الدراسة المذكور في المستخلص لم يُرصد بصورة مطابقة واضحة ضمن أهداف المقدمة.',
                    'Verify that all aims/objectives declared in the Abstract are explicitly stated in the Introduction section.',
                    'يرجى التأكد من ورود كافة أهداف الدراسة المعلنة في المستخلص بوضوح داخل قسم المقدمة.',
                    ['overlap_ratio' => $bestRatio]
                );
            }
        }

        return $findings;
    }

    /**
     * 2. Compare study design and named analytical/statistical methods (Abstract vs Methods).
     *
     * @param array<string, mixed> $absSignals
     * @param array<string, mixed> $absMetSignals
     * @param array<string, mixed> $methodsSignals
     * @param array<string, mixed> $fullBodySignals
     * @param array<int, array<string, mixed>> $absMethodUnits
     * @param array<int, array<string, mixed>> $bodyMethodUnits
     * @return array<int, array<string, mixed>>
     */
    private function checkMethodologyAlignment(
        array $absSignals,
        array $absMetSignals,
        array $methodsSignals,
        array $fullBodySignals,
        array $absMethodUnits,
        array $bodyMethodUnits
    ): array {
        $findings = [];
        $absDesigns = is_array($absSignals['study_designs'] ?? null) ? $absSignals['study_designs'] : [];
        $bodyDesigns = is_array($methodsSignals['study_designs'] ?? null) ? $methodsSignals['study_designs'] : ($fullBodySignals['study_designs'] ?? []);

        // Conflicting study design pairs (e.g., RCT vs cross_sectional / retrospective; prospective vs retrospective; qualitative vs RCT)
        $mutuallyExclusive = [
            ['rct', 'cross_sectional'],
            ['rct', 'retrospective'],
            ['rct', 'case_control'],
            ['cohort_prospective', 'retrospective'],
            ['cohort_prospective', 'cross_sectional'],
            ['qualitative', 'rct'],
        ];

        if ($absDesigns !== [] && $bodyDesigns !== []) {
            foreach ($mutuallyExclusive as [$d1, $d2]) {
                if ((isset($absDesigns[$d1]) && isset($bodyDesigns[$d2]) && !isset($bodyDesigns[$d1]))
                    || (isset($absDesigns[$d2]) && isset($bodyDesigns[$d1]) && !isset($bodyDesigns[$d2]))) {
                    $aDesign = isset($absDesigns[$d1]) ? $absDesigns[$d1] : $absDesigns[$d2];
                    $bDesign = isset($bodyDesigns[$d2]) ? $bodyDesigns[$d2] : $bodyDesigns[$d1];
                    $findings[] = $this->makeFinding(
                        'study_design_contradiction',
                        'methodology_inconsistency',
                        'major_discrepancy',
                        'high',
                        $aDesign['location'],
                        $bDesign['location'],
                        "Study design inconsistency: Abstract states \"{$aDesign['raw']}\" while the Methods section describes \"{$bDesign['raw']}\".",
                        "تعارض في تصميم الدراسة: يذكر المستخلص \"{$aDesign['raw']}\" بينما تصف المنهجية \"{$bDesign['raw']}\".",
                        'Verify the actual study design and ensure identical design terminology in both Abstract and Methods.',
                        'يرجى مراجعة التصميم البحثي الفعلي وتوحيد المصطلح المنهجي بين المستخلص وقسم المنهجية.',
                        ['abstract_design' => $aDesign['design'], 'methods_design' => $bDesign['design']]
                    );
                }
            }
        }

        // Methods/tests mentioned in Abstract vs actual Methods section
        $absMethods = is_array($absSignals['analytical_methods'] ?? null) ? $absSignals['analytical_methods'] : [];
        $bodyMethods = is_array($methodsSignals['analytical_methods'] ?? null) ? $methodsSignals['analytical_methods'] : ($fullBodySignals['analytical_methods'] ?? []);

        foreach ($absMethods as $mKey => $mInfo) {
            if (!isset($bodyMethods[$mKey]) && $bodyMethodUnits !== []) {
                $findings[] = $this->makeFinding(
                    'abstract_method_missing_from_methods_section',
                    'methodology_inconsistency',
                    'verification_needed',
                    'high',
                    $mInfo['location'],
                    $this->locFromUnit($bodyMethodUnits[0]),
                    "Analytical method \"{$mInfo['raw']}\" reported in the Abstract was not found in the Methods section.",
                    "المنهج/الاختبار التحليلي \"{$mInfo['raw']}\" المذكور في المستخلص غير موجود في قسم المنهجية.",
                    "Describe \"{$mInfo['raw']}\" in detail in the Methods section or update the Abstract to match the methods actually performed.",
                    "يرجى تفصيل \"{$mInfo['raw']}\" داخل قسم المنهجية أو تعديل المستخلص ليعكس الإجراءات المطبقة فعلياً.",
                    ['missing_method' => $mKey]
                );
            }
        }

        // Check if Abstract Methods sentence has virtually no grounding in body Methods
        if ($absMethodUnits !== [] && $bodyMethodUnits !== []) {
            $bodyAllTokens = [];
            foreach ($bodyMethodUnits as $bu) {
                $bodyAllTokens = array_merge($bodyAllTokens, $this->signalExtractor->contentTokens((string) $bu['text']));
            }
            $bodyAllTokens = array_values(array_unique($bodyAllTokens));

            foreach ($absMethodUnits as $am) {
                $amToks = $this->signalExtractor->contentTokens((string) $am['text']);
                if (count($amToks) < 4) {
                    continue;
                }
                $ov = $this->signalExtractor->tokenOverlapRatio($amToks, $bodyAllTokens);
                if ($ov < 0.22) {
                    $findings[] = $this->makeFinding(
                        'abstract_methodology_untraced',
                        'methodology_inconsistency',
                        'verification_needed',
                        'medium',
                        $this->locFromUnit($am, 'abstract:methods'),
                        $this->locFromUnit($bodyMethodUnits[0]),
                        'A methodological procedure described in the Abstract has very low factual overlap with the manuscript Methods section.',
                        'الإجراء المنهجي الموصوف في المستخلص ضعيف الارتباط بما ورد في قسم المنهجية بالمتن.',
                        'Ensure every procedural step, instrument, or dataset summarized in the Abstract is documented in the Methods section.',
                        'يرجى التحقق من توثيق كافة الإجراءات والأدوات والبيانات المذكورة في المستخلص داخل قسم المنهجية.',
                        ['overlap_ratio' => $ov]
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * 7. Check sample sizes (N) and research date ranges / durations between Abstract & Manuscript.
     *
     * @param array<string, mixed> $absSignals
     * @param array<string, mixed> $bodySignals
     * @return array<int, array<string, mixed>>
     */
    private function checkSampleSizesAndDates(array $absSignals, array $bodySignals): array
    {
        $findings = [];

        // Sample size comparison
        $absSizes = is_array($absSignals['sample_sizes'] ?? null) ? $absSignals['sample_sizes'] : [];
        $bodySizes = is_array($bodySignals['sample_sizes'] ?? null) ? $bodySignals['sample_sizes'] : [];

        if ($absSizes !== [] && $bodySizes !== []) {
            $bodyVals = array_map(static fn(array $s): int => (int) $s['value'], $bodySizes);
            $absVals = array_map(static fn(array $s): int => (int) $s['value'], $absSizes);

            // Identify primary total N in Abstract (prefers explicit total_N or largest sample count)
            $absPrimary = $absSizes[0];
            foreach ($absSizes as $as) {
                if ($as['kind'] === 'total_N' || (int) $as['value'] > (int) $absPrimary['value']) {
                    $absPrimary = $as;
                }
            }
            $aVal = (int) $absPrimary['value'];

            // Find closest matching value in body
            $exactMatchFound = in_array($aVal, $bodyVals, true);
            if (!$exactMatchFound) {
                $closest = $bodySizes[0];
                $minDiff = abs($aVal - (int) $closest['value']);
                foreach ($bodySizes as $bs) {
                    $diff = abs($aVal - (int) $bs['value']);
                    if ($diff < $minDiff) {
                        $minDiff = $diff;
                        $closest = $bs;
                    }
                }
                $bVal = (int) $closest['value'];
                // Also verify that $aVal isn't simply equal to sum of 2 body subgroups
                $isSumOfTwoSubgroups = false;
                $nB = count($bodyVals);
                for ($i = 0; $i < $nB; $i++) {
                    for ($j = $i + 1; $j < $nB; $j++) {
                        if ($bodyVals[$i] + $bodyVals[$j] === $aVal) {
                            $isSumOfTwoSubgroups = true;
                            break 2;
                        }
                    }
                }

                if (!$isSumOfTwoSubgroups && $bVal > 0 && ($minDiff / max(1, $aVal, $bVal)) > 0.02) {
                    $findings[] = $this->makeFinding(
                        'sample_size_discrepancy',
                        'sample_size_mismatch',
                        'major_discrepancy',
                        'high',
                        $absPrimary['location'],
                        $closest['location'],
                        "Sample size discrepancy: Abstract reports {$absPrimary['raw']} ({$aVal}) whereas manuscript text reports {$closest['raw']} ({$bVal}).",
                        "تعارض في حجم العينة: يذكر المستخلص ({$absPrimary['raw']} = {$aVal}) بينما يذكر متن البحث ({$closest['raw']} = {$bVal}).",
                        "Reconcile the sample size reported in the Abstract ({$aVal}) with the Methods/Results sections ({$bVal}) or clarify any exclusions.",
                        "يرجى توفيق حجم العينة المذكور في المستخلص ({$aVal}) مع ما ورد في المنهجية والنتائج ({$bVal}) أو توضيح حالات الاستبعاد.",
                        ['abstract_n' => $aVal, 'manuscript_closest_n' => $bVal, 'all_body_n' => array_values(array_unique($bodyVals))]
                    );
                }
            }
        }

        // Research dates / study periods comparison
        $absDates = is_array($absSignals['dates'] ?? null) ? $absSignals['dates'] : [];
        $bodyDates = is_array($bodySignals['dates'] ?? null) ? $bodySignals['dates'] : [];

        if ($absDates !== [] && $bodyDates !== []) {
            foreach ($absDates as $ad) {
                $matched = false;
                $closestDate = $bodyDates[0];
                foreach ($bodyDates as $bd) {
                    if ($ad['start_year'] === $bd['start_year'] && $ad['end_year'] === $bd['end_year']) {
                        $matched = true;
                        break;
                    }
                    // Allow single year contained cleanly within body year range
                    if ($ad['kind'] === 'single_year' && $ad['start_year'] >= $bd['start_year'] && $ad['end_year'] <= $bd['end_year']) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    $findings[] = $this->makeFinding(
                        'research_date_discrepancy',
                        'date_period_mismatch',
                        'major_discrepancy',
                        'high',
                        $ad['location'],
                        $closestDate['location'],
                        "Research timeframe mismatch: Abstract specifies \"{$ad['raw']}\" ({$ad['start_year']}–{$ad['end_year']}) while the manuscript records \"{$closestDate['raw']}\" ({$closestDate['start_year']}–{$closestDate['end_year']}).",
                        "تعارض في الفترة الزمنية للدراسة: يذكر المستخلص \"{$ad['raw']}\" بينما يرد في المتن \"{$closestDate['raw']}\".",
                        'Verify the exact data collection / study period years and align them across the Abstract and Methods.',
                        'يرجى التحقق من سنوات تنفيذ الدراسة أو جمع البيانات وتوحيدها بين المستخلص والمنهجية.',
                        ['abstract_period' => $ad['start_year'] . '-' . $ad['end_year'], 'body_period' => $closestDate['start_year'] . '-' . $closestDate['end_year']]
                    );
                    break;
                }
            }
        }

        // Study/follow-up duration mismatch (e.g., 12 weeks in Abstract vs 6 months in Methods)
        $absDur = is_array($absSignals['durations'] ?? null) ? $absSignals['durations'] : [];
        $bodyDur = is_array($bodySignals['durations'] ?? null) ? $bodySignals['durations'] : [];
        if ($absDur !== [] && $bodyDur !== []) {
            foreach ($absDur as $ad) {
                $matched = false;
                foreach ($bodyDur as $bd) {
                    $relDiff = abs($ad['days'] - $bd['days']) / max(1, $ad['days'], $bd['days']);
                    if ($relDiff <= 0.15) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    $findings[] = $this->makeFinding(
                        'followup_duration_discrepancy',
                        'date_period_mismatch',
                        'verification_needed',
                        'medium',
                        $ad['location'],
                        $bodyDur[0]['location'],
                        "Study/follow-up duration mismatch: Abstract mentions \"{$ad['raw']}\" (~{$ad['days']} days) vs. \"{$bodyDur[0]['raw']}\" (~{$bodyDur[0]['days']} days) in the manuscript.",
                        "تباين في مدة التدخل أو المتابعة: يذكر المستخلص \"{$ad['raw']}\" مقابل \"{$bodyDur[0]['raw']}\" في المتن.",
                        'Confirm the exact intervention/follow-up length and ensure consistent reporting between Abstract and Methods.',
                        'يرجى التأكد من المدة الزمنية الدقيقة للتدخل أو المتابعة وتوحيدها بين المستخلص والمنهجية.',
                        ['abstract_days' => $ad['days'], 'body_days' => $bodyDur[0]['days']]
                    );
                    break;
                }
            }
        }

        return $findings;
    }

    /**
     * 3 & 4. Trace Abstract results to Results section & catch numerical/p-value discrepancies.
     *
     * @param array<int, array<string, mixed>> $absResultUnits
     * @param array<string, mixed> $absSignals
     * @param array<string, mixed> $resultsSignals
     * @param array<int, array<string, mixed>> $bodyResultUnits
     * @return array<int, array<string, mixed>>
     */
    private function checkResultsAndNumbers(
        array $absResultUnits,
        array $absSignals,
        array $resultsSignals,
        array $bodyResultUnits,
        ?LocalLlmClient $llmClient
    ): array {
        $findings = [];
        $absMetrics = is_array($absSignals['metric_values'] ?? null) ? $absSignals['metric_values'] : [];
        $bodyMetrics = is_array($resultsSignals['metric_values'] ?? null) ? $resultsSignals['metric_values'] : [];

        // Compare named metrics first (exact metric keys: accuracy, auc, odds_ratio, etc.)
        $namedKeys = ['accuracy', 'auc', 'sensitivity', 'specificity', 'odds_ratio', 'hazard_ratio', 'correlation_r', 'r_squared', 'mean', 'sd', 'change_pct'];
        foreach ($namedKeys as $key) {
            $aList = array_values(array_filter($absMetrics, static fn(array $m): bool => $m['metric'] === $key));
            $bList = array_values(array_filter($bodyMetrics, static fn(array $m): bool => $m['metric'] === $key));
            if ($aList === [] || $bList === []) {
                continue;
            }
            foreach ($aList as $am) {
                $aVal = (float) $am['value'];
                $matched = false;
                $closest = $bList[0];
                $minDiff = abs($aVal - (float) $closest['value']);
                foreach ($bList as $bm) {
                    $bVal = (float) $bm['value'];
                    $diff = abs($aVal - $bVal);
                    if ($diff <= 0.05 || (abs($aVal) > 10 && $diff <= 0.2)) {
                        $matched = true;
                        break;
                    }
                    if ($diff < $minDiff) {
                        $minDiff = $diff;
                        $closest = $bm;
                    }
                }
                if (!$matched) {
                    $findings[] = $this->makeFinding(
                        'numerical_metric_discrepancy',
                        'numerical_discrepancy',
                        'major_discrepancy',
                        'high',
                        $am['location'],
                        $closest['location'],
                        "Numerical discrepancy for {$key}: Abstract states {$am['raw']} whereas the Results section reports {$closest['raw']}.",
                        "تعارض رقمي في قيمة ({$key}): يذكر المستخلص {$am['raw']} بينما يذكر قسم النتائج {$closest['raw']}.",
                        "Reconcile the {$key} value between the Abstract ({$am['value']}) and Results ({$closest['value']}).",
                        "يرجى مطابقة وتصحيح قيمة ({$key}) بين المستخلص ({$am['value']}) وقسم النتائج ({$closest['value']}).",
                        ['metric' => $key, 'abstract_value' => $aVal, 'manuscript_value' => (float) $closest['value']]
                    );
                }
            }
        }

        // Compare general percentages not already verified if body Results contains percentages
        $absPcts = array_values(array_filter($absMetrics, static fn(array $m): bool => $m['metric'] === 'percentage'));
        $bodyPcts = array_values(array_filter($bodyMetrics, static fn(array $m): bool => $m['metric'] === 'percentage'));
        if ($absPcts !== [] && $bodyPcts !== []) {
            foreach ($absPcts as $ap) {
                $aVal = (float) $ap['value'];
                // Skip threshold numbers like 95% (often 95% CI) or 80% power
                if (in_array((int) round($aVal), [90, 95, 99], true) && str_contains(strtolower((string) ($ap['location']['excerpt'] ?? '')), 'ci')) {
                    continue;
                }
                $exactFound = false;
                $bestContextMatch = null;
                $bestCtxScore = 0.0;
                foreach ($bodyPcts as $bp) {
                    if (abs($aVal - (float) $bp['value']) <= 0.15) {
                        $exactFound = true;
                        break;
                    }
                    $ctxOverlap = $this->signalExtractor->tokenOverlapRatio($ap['context_tokens'] ?? [], $bp['context_tokens'] ?? []);
                    if ($ctxOverlap > $bestCtxScore) {
                        $bestCtxScore = $ctxOverlap;
                        $bestContextMatch = $bp;
                    }
                }
                if (!$exactFound && $bestContextMatch !== null && $bestCtxScore >= 0.34) {
                    $bVal = (float) $bestContextMatch['value'];
                    $findings[] = $this->makeFinding(
                        'percentage_discrepancy',
                        'numerical_discrepancy',
                        'major_discrepancy',
                        'high',
                        $ap['location'],
                        $bestContextMatch['location'],
                        "Percentage discrepancy in matching context: Abstract reports {$ap['raw']} while Results/Tables report {$bestContextMatch['raw']}.",
                        "تعارض في النسبة المئوية لنفس المتغير: يذكر المستخلص {$ap['raw']} بينما يذكر قسم النتائج/الجداول {$bestContextMatch['raw']}.",
                        "Verify whether {$ap['raw']} in the Abstract or {$bestContextMatch['raw']} in the Results is accurate.",
                        "يرجى مراجعة النسبة المئوية وتصحيح الاختلاف بين {$ap['raw']} في المستخلص و{$bestContextMatch['raw']} في النتائج.",
                        ['abstract_pct' => $aVal, 'manuscript_pct' => $bVal, 'context_overlap' => $bestCtxScore]
                    );
                } elseif (!$exactFound && $bodyResultUnits !== []) {
                    // Percentage in Abstract has no exact numerical match anywhere in Results
                    $findings[] = $this->makeFinding(
                        'untraced_abstract_percentage',
                        'untraced_result',
                        'verification_needed',
                        'medium',
                        $ap['location'],
                        $this->locFromUnit($bodyResultUnits[0]),
                        "Percentage value ({$ap['raw']}) reported in the Abstract could not be traced in the Results section.",
                        "القيمة المئوية ({$ap['raw']}) الواردة في المستخلص لم يُعثر على مقابل لها في قسم النتائج.",
                        "Verify that {$ap['raw']} appears explicitly in the Results section or Tables.",
                        "يرجى التأكد من ورود القيمة ({$ap['raw']}) بوضوح في قسم النتائج أو الجداول.",
                        ['abstract_pct' => $aVal]
                    );
                }
            }
        }

        // Compare P-value significance mismatch
        $absP = is_array($absSignals['p_values'] ?? null) ? $absSignals['p_values'] : [];
        $bodyP = is_array($resultsSignals['p_values'] ?? null) ? $resultsSignals['p_values'] : [];
        if ($absP !== [] && $bodyP !== []) {
            $bodySigCount = count(array_filter($bodyP, static fn(array $p): bool => !empty($p['is_significant'])));
            foreach ($absP as $ap) {
                $matched = false;
                foreach ($bodyP as $bp) {
                    if ($ap['is_significant'] === $bp['is_significant'] && abs((float) $ap['value'] - (float) $bp['value']) <= 0.015) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched && !empty($ap['is_significant']) && $bodySigCount === 0) {
                    $findings[] = $this->makeFinding(
                        'pvalue_significance_contradiction',
                        'numerical_discrepancy',
                        'major_discrepancy',
                        'high',
                        $ap['location'],
                        $bodyP[0]['location'],
                        "P-value contradiction: Abstract reports a significant p-value ({$ap['raw']}) while the Results section reports only non-significant p-values (e.g., {$bodyP[0]['raw']}).",
                        "تعارض في مستوى الدلالة (p-value): يذكر المستخلص قيمة دالة ({$ap['raw']}) في حين يُظهر قسم النتائج قيماً غير دالة إحصائياً ({$bodyP[0]['raw']}).",
                        'Verify all reported p-values in the Results and correct either the Abstract significance claim or the Results value.',
                        'يرجى مراجعة قيم الدلالة الإحصائية (p-value) وتصحيح التعارض بين المستخلص وقسم النتائج.',
                        ['abstract_p' => $ap['raw'], 'manuscript_p' => $bodyP[0]['raw']]
                    );
                }
            }
        }

        // General Abstract Result traceability (non-numerical or substantive outcomes)
        if ($absResultUnits !== [] && $bodyResultUnits !== []) {
            foreach ($absResultUnits as $ar) {
                $arToks = $this->signalExtractor->contentTokens((string) $ar['text']);
                if (count($arToks) < 3) {
                    continue;
                }
                $bestUnit = null;
                $bestRatio = -1.0;
                foreach ($bodyResultUnits as $br) {
                    $r = $this->signalExtractor->tokenOverlapRatio($arToks, $this->signalExtractor->contentTokens((string) $br['text']));
                    if ($r > $bestRatio) {
                        $bestRatio = $r;
                        $bestUnit = $br;
                    }
                }
                if ($llmClient !== null && $bestUnit !== null && $bestRatio < 0.55) {
                    $llmRes = $llmClient->evaluateAbstractConsistency('results_traceability', (string) $ar['text'], (string) $bestUnit['text']);
                    if ($llmRes !== null && $llmRes['factual_status'] === 'inconsistent') {
                        $findings[] = $this->makeFinding(
                            'semantic_flagged_result_inconsistency',
                            'untraced_result',
                            'verification_needed',
                            $llmRes['confidence'],
                            $this->locFromUnit($ar, 'abstract:results'),
                            $this->locFromUnit($bestUnit),
                            'Local semantic model flagged a factual discrepancy between this Abstract result and the Results section: ' . $llmRes['rationale'],
                            'رصد النموذج الدلالي المحلي تبايناً فعلياً بين هذه النتيجة في المستخلص وقسم النتائج: ' . $llmRes['rationale'],
                            'Verify the wording and empirical figures between the Abstract and Results.',
                            'يرجى مطابقة الصياغة والأرقام بين المستخلص وقسم النتائج.',
                            ['llm_rationale' => $llmRes['rationale']]
                        );
                        continue;
                    }
                }
                if ($bestRatio < 0.25 && $bestUnit !== null) {
                    $findings[] = $this->makeFinding(
                        'untraced_abstract_result_claim',
                        'untraced_result',
                        'verification_needed',
                        'medium',
                        $this->locFromUnit($ar, 'abstract:results'),
                        $this->locFromUnit($bestUnit),
                        'A result statement in the Abstract could not be factually traced to supporting text in the Results section.',
                        'عبارة نتائج مذكورة في المستخلص لم يُعثر على ما يطابقها بوضوح في قسم النتائج.',
                        'Verify that every outcome reported in the Abstract is presented with supporting data in the Results section.',
                        'يرجى التحقق من توثيق كل نتيجة مذكورة في المستخلص داخل قسم النتائج.',
                        ['overlap_ratio' => $bestRatio]
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * 5. Detect conclusions in Abstract not adequately supported by Results (polarity contradictions, causal overreach, ungrounded claims).
     *
     * @param array<int, array<string, mixed>> $absConclUnits
     * @param array<string, mixed> $absConSignals
     * @param array<string, mixed> $resultsSignals
     * @param array<string, mixed> $methodsSignals
     * @param array<string, mixed> $discussionSignals
     * @param array<int, array<string, mixed>> $bodyResultUnits
     * @param array<int, array<string, mixed>> $discussionUnits
     * @return array<int, array<string, mixed>>
     */
    private function checkConclusionSupport(
        array $absConclUnits,
        array $absConSignals,
        array $resultsSignals,
        array $methodsSignals,
        array $discussionSignals,
        array $bodyResultUnits,
        array $discussionUnits,
        ?LocalLlmClient $llmClient
    ): array {
        if ($absConclUnits === []) {
            return [];
        }

        $findings = [];
        $resPolarities = is_array($resultsSignals['polarity_signals'] ?? null) ? $resultsSignals['polarity_signals'] : [];
        $resPvals = is_array($resultsSignals['p_values'] ?? null) ? $resultsSignals['p_values'] : [];
        $hasResNull = count(array_filter($resPolarities, static fn(array $p): bool => $p['polarity'] === 'null_or_non_significant')) > 0;
        $hasResPos = count(array_filter($resPolarities, static fn(array $p): bool => $p['polarity'] === 'positive_significant')) > 0
            || count(array_filter($resPvals, static fn(array $p): bool => !empty($p['is_significant']))) > 0;

        $bodyDesigns = is_array($methodsSignals['study_designs'] ?? null) ? $methodsSignals['study_designs'] : [];
        $isObservationalOnly = (isset($bodyDesigns['cross_sectional']) || isset($bodyDesigns['case_control']) || isset($bodyDesigns['retrospective']))
            && !isset($bodyDesigns['rct']);

        $supportPool = array_merge($bodyResultUnits, $discussionUnits);
        $supportTokens = [];
        foreach ($supportPool as $su) {
            $supportTokens = array_merge($supportTokens, $this->signalExtractor->contentTokens((string) $su['text']));
        }
        $supportTokens = array_values(array_unique($supportTokens));

        $conPolarities = is_array($absConSignals['polarity_signals'] ?? null) ? $absConSignals['polarity_signals'] : [];
        foreach ($conPolarities as $cp) {
            // A. Positive/effective conclusion despite non-significant/null Results (without significant result in body)
            if ($cp['polarity'] === 'positive_significant' && $hasResNull && !$hasResPos) {
                $nullLoc = $resPolarities[0]['location'] ?? ($bodyResultUnits !== [] ? $this->locFromUnit($bodyResultUnits[0]) : ['section' => 'results', 'paragraph_index' => 0, 'sentence_index' => 0, 'excerpt' => '']);
                $findings[] = $this->makeFinding(
                    'conclusion_unsupported_by_null_results',
                    'unsupported_conclusion',
                    'major_discrepancy',
                    'high',
                    $cp['location'],
                    $nullLoc,
                    'Abstract conclusion asserts significant efficacy or improvement, whereas the Results section reports non-significant or null outcomes.',
                    'خاتمة المستخلص تؤكد وجود أثر دال أو تحسن جوهري، في حين يظهر قسم النتائج عدم وجود فروق دالة إحصائياً.',
                    'Revise the Abstract conclusion so it accurately reflects the non-significant empirical findings in the Results section.',
                    'يرجى تعديل استنتاج المستخلص ليعكس بدقة عدم وجود دلالة إحصائية في قسم النتائج.',
                    ['conclusion_polarity' => $cp['polarity'], 'results_has_significant' => $hasResPos]
                );
            }

            // B. Causal conclusion from cross-sectional / observational design
            if (!empty($cp['causal_claim']) && $isObservationalOnly) {
                $firstObs = reset($bodyDesigns);
                $findings[] = $this->makeFinding(
                    'overstated_causal_conclusion',
                    'unsupported_conclusion',
                    'verification_needed',
                    'high',
                    $cp['location'],
                    is_array($firstObs) ? $firstObs['location'] : ['section' => 'methods', 'paragraph_index' => 0, 'sentence_index' => 0, 'excerpt' => ''],
                    'Abstract conclusion makes a causal claim despite the study relying on an observational/cross-sectional/retrospective design.',
                    'يتضمن استنتاج المستخلص ادعاءً سببياً قاطعاً رغم اعتماد الدراسة على تصميم وصفي مقطعي أو استرجاعي.',
                    'Tone down causal phrasing in the Abstract conclusion to reflect observational association rather than causal proof.',
                    'يرجى تخفيف الصياغة السببية في استنتاج المستخلص لتعكس الارتباط الإحصائي بما يتناسب مع التصميم البحثي.',
                    ['design' => array_keys($bodyDesigns)]
                );
            }
        }

        // C. Ungrounded conclusion claim (not supported in Results or Discussion)
        if ($supportPool !== []) {
            foreach ($absConclUnits as $ac) {
                $acToks = $this->signalExtractor->contentTokens((string) $ac['text']);
                if (count($acToks) < 4) {
                    continue;
                }
                $ov = $this->signalExtractor->tokenOverlapRatio($acToks, $supportTokens);
                if ($ov < 0.22) {
                    $findings[] = $this->makeFinding(
                        'ungrounded_abstract_conclusion',
                        'unsupported_conclusion',
                        'verification_needed',
                        'medium',
                        $this->locFromUnit($ac, 'abstract:conclusion'),
                        $this->locFromUnit($supportPool[0]),
                        'A concluding claim in the Abstract lacks clear supporting evidence in the Results or Discussion sections.',
                        'استنتاج وارد في المستخلص يفتقر إلى سند واضح في قسمي النتائج والمناقشة.',
                        'Ensure every conclusion in the Abstract is directly supported by data and interpretation in Results/Discussion.',
                        'يرجى التأكد من استناد كل استنتاج في المستخلص إلى الأدلة والنتائج الواردة في المتن.',
                        ['overlap_ratio' => $ov]
                    );
                } elseif ($llmClient !== null && $ov < 0.50) {
                    $llmRes = $llmClient->evaluateAbstractConsistency('conclusion_support', (string) $ac['text'], (string) ($bodyResultUnits[0]['text'] ?? ($supportPool[0]['text'] ?? '')));
                    if ($llmRes !== null && $llmRes['factual_status'] === 'inconsistent') {
                        $findings[] = $this->makeFinding(
                            'llm_unsupported_conclusion',
                            'unsupported_conclusion',
                            'verification_needed',
                            $llmRes['confidence'],
                            $this->locFromUnit($ac, 'abstract:conclusion'),
                            $this->locFromUnit($supportPool[0]),
                            'Local semantic assessment flagged an unsupported Abstract conclusion: ' . $llmRes['rationale'],
                            'أشار التقييم الدلالي المحلي إلى عدم اتساق الاستنتاج في المستخلص: ' . $llmRes['rationale'],
                            'Verify that the Abstract conclusion aligns strictly with the empirical Results.',
                            'يرجى التحقق من توافق استنتاج المستخلص مع النتائج الفعلية.',
                            ['llm_rationale' => $llmRes['rationale']]
                        );
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * 6. Identify key/primary findings in Results missing from the Abstract (including omitted null/adverse primary results).
     *
     * @param array<int, array<string, mixed>> $absSentences
     * @param array<string, mixed> $absSignals
     * @param array<int, array<string, mixed>> $bodyResultUnits
     * @param array<string, mixed> $resultsSignals
     * @return array<int, array<string, mixed>>
     */
    private function checkMissingKeyFindings(
        array $absSentences,
        array $absSignals,
        array $bodyResultUnits,
        array $resultsSignals
    ): array {
        if ($absSentences === [] || $bodyResultUnits === []) {
            return [];
        }

        $absAllTokens = [];
        foreach ($absSentences as $as) {
            $absAllTokens = array_merge($absAllTokens, $this->signalExtractor->contentTokens((string) $as['text']));
        }
        $absAllTokens = array_values(array_unique($absAllTokens));
        $absPolarities = is_array($absSignals['polarity_signals'] ?? null) ? $absSignals['polarity_signals'] : [];
        $absHasNull = count(array_filter($absPolarities, static fn(array $p): bool => $p['polarity'] === 'null_or_non_significant')) > 0;

        $findings = [];
        $firstAbsLoc = $this->locFromUnit($absSentences[0], 'abstract');

        foreach ($bodyResultUnits as $ru) {
            $t = (string) $ru['text'];
            if (!empty($ru['in_table'])) {
                continue;
            }
            $isKeyFindingCue = (bool) preg_match('/\b(?:primary\s+(?:outcome|endpoint|finding)|main\s+(?:finding|result)|most\s+notably|importantly|adverse\s+events?|no\s+significant\s+difference\s+in\s+(?:the\s+)?primary)\b|(?:النتيجة\s+الرئيسة|المخرج\s+الأساسي|أبرز\s+النتائج|الآثار\s+الجانبية|لم\s+تظهر\s+فروق\s+دالة\s+في\s+(?:المتغير|المخرج)\s+الرئيسي)/iu', $t);
            if (!$isKeyFindingCue) {
                continue;
            }

            $rToks = $this->signalExtractor->contentTokens($t);
            $ov = $this->signalExtractor->tokenOverlapRatio($rToks, $absAllTokens);
            $isNullInResults = (bool) preg_match('/\b(?:no\s+significant|non[\-\s]?significant|did\s+not\s+differ|failed\s+to)\b|(?:لا\s+توجد\s+فروق|غير\s+دال|لم\s+تظهر\s+فروق)/iu', $t);

            if ($ov < 0.30 || ($isNullInResults && !$absHasNull)) {
                $findings[] = $this->makeFinding(
                    'missing_key_finding_in_abstract',
                    'missing_key_finding',
                    $isNullInResults ? 'major_discrepancy' : 'verification_needed',
                    $isNullInResults ? 'high' : 'medium',
                    $firstAbsLoc,
                    $this->locFromUnit($ru),
                    $isNullInResults
                        ? 'Key primary/null finding reported in the Results section appears omitted from the Abstract.'
                        : 'A prominent primary finding identified in the Results section is missing from the Abstract.',
                    $isNullInResults
                        ? 'نتيجة رئيسة (أو عدم وجود دلالة إحصائية في المخرج الرئيسي) مذكورة في قسم النتائج ولم تُدرج في المستخلص.'
                        : 'إحدى النتائج الرئيسة البارزة في قسم النتائج غير مذكورة في المستخلص.',
                    'Include the primary outcome finding (including non-significant or adverse results if applicable) in the Abstract Results to ensure balanced reporting.',
                    'يوصى بتضمين النتيجة الرئيسة (بما في ذلك النتائج غير الدالة إحصائياً إن وجدت) في المستخلص لتحقيق التوازن العلمي.',
                    ['overlap_ratio' => $ov, 'omitted_null_outcome' => $isNullInResults]
                );
                if (count($findings) >= 2) {
                    break;
                }
            }
        }

        return $findings;
    }

    /**
     * Extracts explicit domain/target nouns/tags (e.g. Pediatric vs Elderly, Drug A vs Drug B, Online vs Face-to-Face)
     * so factual divergence isn't hidden by overlapping action verbs.
     *
     * @return array<string, string[]>
     */
    private function extractTargetEntities(string $text): array
    {
        $groups = [
            'age_pop' => [
                'pediatric' => '/\b(?:pediatric|children|child|infants?|adolescents?|الأطفال|المراهقين|أطفال)\b/iu',
                'elderly' => '/\b(?:elderly|geriatric|older\s+adults?|seniors?|المسنين|كبار\s+السن)\b/iu',
                'university' => '/\b(?:university\s+students?|undergraduate|college|طلبة\s+الجامعة|الجامعيين)\b/iu',
                'primary_school' => '/\b(?:elementary\s+school|primary\s+school|kindergarten|المرحلة\s+الابتدائية)\b/iu',
            ],
            'named_drug_or_model' => [],
        ];

        $found = ['age_pop' => [], 'tokens' => []];
        foreach ($groups['age_pop'] as $tag => $rx) {
            if (preg_match($rx, $text)) {
                $found['age_pop'][] = $tag;
            }
        }
        // Capture capitalized drug/intervention/acronym tokens (Drug A, Drug X, BERT, CRISPR, etc.)
        if (preg_match_all('/\b([A-Z][a-z]+\s+[A-Z0-9]{1,4}|[A-Z]{3,10}(?:\-\d+)?)\b/', $text, $cm)) {
            $found['tokens'] = array_values(array_unique($cm[1]));
        }
        return $found;
    }

    /**
     * @param array<string, string[]> $absPop
     * @param array<string, string[]> $manPop
     */
    private function detectPopulationOrTopicConflict(array $absPop, array $manPop): ?string
    {
        if (!empty($absPop['age_pop']) && !empty($manPop['age_pop'])) {
            $diffA = array_diff($absPop['age_pop'], $manPop['age_pop']);
            $diffB = array_diff($manPop['age_pop'], $absPop['age_pop']);
            if ($diffA !== [] && $diffB !== []) {
                return 'population mismatch: ' . implode('/', $diffA) . ' vs ' . implode('/', $diffB);
            }
        }
        if (!empty($absPop['tokens']) && !empty($manPop['tokens'])) {
            $shared = array_intersect($absPop['tokens'], $manPop['tokens']);
            if ($shared === []) {
                return 'named entity/intervention mismatch: ' . implode(', ', array_slice($absPop['tokens'], 0, 2)) . ' vs ' . implode(', ', array_slice($manPop['tokens'], 0, 2));
            }
        }
        return null;
    }

    private function resolveLlmClient(array $options): ?LocalLlmClient
    {
        if (isset($options['local_llm_client']) && $options['local_llm_client'] instanceof LocalLlmClient) {
            return $options['local_llm_client']->isConfigured() ? $options['local_llm_client'] : null;
        }
        $url = trim((string) ($options['local_llm_url'] ?? ''));
        $model = trim((string) ($options['local_llm_model'] ?? ''));
        if ($url === '') {
            return null;
        }
        $client = new LocalLlmClient($url, $model);
        return $client->isConfigured() ? $client : null;
    }

    /**
     * @param array<string, mixed> $unit
     * @return array<string, mixed>
     */
    private function locFromUnit(array $unit, ?string $sectionOverride = null): array
    {
        $sec = $sectionOverride ?? (string) ($unit['section'] ?? 'body');
        $out = [
            'section' => $sec,
            'paragraph_index' => (int) ($unit['paragraph_index'] ?? 0),
            'sentence_index' => (int) ($unit['sentence_index'] ?? 0),
            'excerpt' => mb_substr((string) ($unit['text'] ?? ''), 0, 200, 'UTF-8'),
        ];
        if (isset($unit['subsection'])) {
            $out['subsection'] = (string) $unit['subsection'];
        } elseif (str_starts_with($sec, 'abstract:')) {
            $out['subsection'] = substr($sec, strlen('abstract:'));
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $abstractLoc
     * @param array<string, mixed> $manuscriptLoc
     * @param array<string, mixed> $evidenceDetails
     * @return array<string, mixed>
     */
    private function makeFinding(
        string $code,
        string $type,
        string $severity,
        string $confidence,
        array $abstractLoc,
        array $manuscriptLoc,
        string $msgEn,
        string $msgAr,
        string $actionEn,
        string $actionAr,
        array $evidenceDetails = []
    ): array {
        return [
            'code' => $code,
            'inconsistency_type' => $type,
            'severity' => $severity,
            'confidence' => $confidence,
            'abstract_location' => $abstractLoc,
            'manuscript_location' => $manuscriptLoc,
            'message_en' => $msgEn,
            'message_ar' => $msgAr,
            'suggested_action_en' => $actionEn,
            'suggested_action_ar' => $actionAr,
            'evidence_details' => $evidenceDetails,
        ];
    }
}
