<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\classes\FeedbackDecisionRepository;

/**
 * Editorial Feedback and Author Correction Assistant.
 *
 * Transforms verified audit findings strictly grounded in `$report` into:
 *   - Clear bilingual (Arabic & English) author-facing correction notes
 *   - Explicit separation between Mandatory Corrections and Recommendations
 *   - Findings grouped by Manuscript Section with exact document location citations
 *   - Structured Pre-Review Assessment Report
 *   - Editor review/modification state & approved/rejected decision ledger
 *   - Copy-ready OJS editorial communication drafts (NEVER auto-sent to authors)
 */
class EditorialFeedbackAssistant
{
    public const LEVEL_MANDATORY = 'mandatory';
    public const LEVEL_RECOMMENDATION = 'recommendation';

    /** @var array<string, array{en: string, ar: string}> */
    public const SECTION_LABELS = [
        'title_abstract' => ['en' => 'Title, Abstract & Keywords', 'ar' => 'العنوان والمستخلص والكلمات المفتاحية'],
        'introduction_literature' => ['en' => 'Introduction & In-Text Citations', 'ar' => 'المقدمة والاستشهادات الداخلية'],
        'methodology_statistics' => ['en' => 'Methodology & Statistical Reporting', 'ar' => 'المنهجية والتقارير الإحصائية'],
        'results_tables_figures' => ['en' => 'Results, Tables, Figures & Images', 'ar' => 'النتائج والجداول والأشكال والصور'],
        'discussion_conclusions' => ['en' => 'Discussion, Limitations & Conclusions', 'ar' => 'المناقشة والمحددات والخاتمة'],
        'ethics_declarations' => ['en' => 'Research Ethics & Declarations', 'ar' => 'أخلاقيات البحث والإفصاحات'],
        'references_bibliography' => ['en' => 'References & Bibliography', 'ar' => 'المصادر والمراجع'],
        'full_manuscript' => ['en' => 'Manuscript Structure, Style & Policy', 'ar' => 'البنية العامة وسياسة المجلة'],
    ];

    /**
     * Generates deterministic bilingual editorial feedback strictly from verified `$report` results,
     * optionally phrased via a local open-source LLM when configured, and overlays persisted
     * approved/modified/rejected editor decisions.
     *
     * @param array<string, mixed> $report
     * @param array<string, array<string, mixed>> $decisionsMap Keyed by `item_key`
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function generate(array $report, array $decisionsMap = [], array $options = []): array
    {
        $rawItems = [];
        $seenKeys = [];

        $addItem = static function (array $item) use (&$rawItems, &$seenKeys): void {
            $k = (string) ($item['item_key'] ?? '');
            if ($k === '' || isset($seenKeys[$k])) {
                return;
            }
            $seenKeys[$k] = true;
            $rawItems[] = $item;
        };

        // 1. Reference verification, DOI anomalies & usage findings
        foreach (is_array($report['references'] ?? null) ? $report['references'] : [] as $ref) {
            $idx = (int) ($ref['index'] ?? 0);
            $dispNum = (string) ($ref['explicit_number'] ?? $idx);
            $ver = is_array($ref['verification'] ?? null) ? $ref['verification'] : [];
            $status = (string) ($ver['verification_status'] ?? 'unverified');
            $reason = (string) ($ver['reason_code'] ?? '');
            $snippet = mb_substr(trim((string) ($ref['raw_text'] ?? '')), 0, 140, 'UTF-8');

            if (!empty($ver['editorial_notices']['is_retracted'])) {
                $addItem($this->makeItem(
                    "ref_retracted_{$idx}",
                    'references_bibliography',
                    self::LEVEL_MANDATORY,
                    'core_reference_verification',
                    'retracted_reference',
                    "References list, Reference #{$dispNum}",
                    "Please clarify or replace Reference #{$dispNum}, which appears associated with an official retraction notice: \"{$snippet}\".",
                    "يُرجى استبدال أو توضيح المرجع رقم #{$dispNum} نظراً لارتباطه بإشعار سحب رسمي (Retraction): \"{$snippet}\".",
                    "Retraction notice recorded in publisher/registry metadata for Ref #{$dispNum}.",
                    0.96
                ));
            } elseif ($status === 'suspicious') {
                $addItem($this->makeItem(
                    "ref_suspicious_{$idx}",
                    'references_bibliography',
                    self::LEVEL_MANDATORY,
                    'core_reference_verification',
                    $reason !== '' ? $reason : 'suspicious_reference',
                    "References list, Reference #{$dispNum}",
                    "Please verify the bibliographic details and DOI of Reference #{$dispNum} ({$reason}): \"{$snippet}\".",
                    "يُرجى التحقق من البيانات الببليوغرافية ومعرف DOI للمرجع رقم #{$dispNum} ({$reason}): \"{$snippet}\".",
                    "Metadata/DOI verification flagged discrepancy ({$reason}).",
                    0.92
                ));
            } elseif ($status === 'unverified') {
                $addItem($this->makeItem(
                    "ref_unverified_{$idx}",
                    'references_bibliography',
                    self::LEVEL_RECOMMENDATION,
                    'core_reference_verification',
                    'unverified_reference',
                    "References list, Reference #{$dispNum}",
                    "Reference #{$dispNum} could not be matched in queried open registries; please confirm exact title, authors, publication year, or URL/DOI: \"{$snippet}\".",
                    "تعذر مطابقة المرجع رقم #{$dispNum} في قواعد البيانات المفتوحة المستعلمة؛ يُوصى بالتأكد من دقة العنوان والمؤلفين وسنة النشر أو إضافة DOI/رابط: \"{$snippet}\".",
                    'Not found in open academic registries (confirmation requested).',
                    0.72
                ));
            }

            if (empty($ref['is_cited'])) {
                $addItem($this->makeItem(
                    "ref_uncited_{$idx}",
                    'references_bibliography',
                    self::LEVEL_RECOMMENDATION,
                    'core_reference_verification',
                    'uncited_reference',
                    "References list, Reference #{$dispNum}",
                    "Reference #{$dispNum} appears in the bibliography but was not cited inside the manuscript body or footnotes; either cite it in text or remove it from the reference list.",
                    "المرجع رقم #{$dispNum} مدرج في قائمة المصادر دون الاستشهاد به في المتن أو الحواشي؛ يُوصى بالإشارة إليه في موضعه أو حذفه من القائمة.",
                    'Zero in-text or footnote occurrences matched.',
                    0.90
                ));
            }

            if (empty($ref['doi']) && !empty($ver['discovered_doi']) && $status === 'verified') {
                $doi = (string) $ver['discovered_doi'];
                $addItem($this->makeItem(
                    "ref_missing_doi_{$idx}",
                    'references_bibliography',
                    self::LEVEL_RECOMMENDATION,
                    'core_reference_verification',
                    'missing_official_doi',
                    "References list, Reference #{$dispNum}",
                    "Consider appending the verified official DOI https://doi.org/{$doi} to Reference #{$dispNum}.",
                    "يُوصى بإضافة معرف DOI الرسمي المُتحقَّق منه (https://doi.org/{$doi}) إلى المرجع رقم #{$dispNum}.",
                    "Verified match returned official DOI {$doi}.",
                    0.94
                ));
            }
        }

        // 2. Orphan citations in body text
        foreach (is_array($report['orphan_citations'] ?? null) ? $report['orphan_citations'] : [] as $oIdx => $orphan) {
            $cit = (string) ($orphan['citation'] ?? '');
            $snip = mb_substr(trim((string) ($orphan['snippet'] ?? '')), 0, 120, 'UTF-8');
            if ($cit === '') {
                continue;
            }
            $addItem($this->makeItem(
                'orphan_cit_' . md5($cit . '|' . $oIdx),
                'introduction_literature',
                self::LEVEL_MANDATORY,
                'citation_matcher',
                'orphan_in_text_citation',
                "Body text citation \"{$cit}\"",
                "The in-text citation \"{$cit}\" (near: \"{$snip}\") has no corresponding entry in the bibliography; please add the complete reference or correct the citation key.",
                "الاستشهاد الداخلي \"{$cit}\" (قرب: \"{$snip}\") لا يقابله مرجع في قائمة المصادر؛ يُرجى إدراج بيانات المرجع كاملة أو تصحيح الإشارة.",
                'In-text citation unresolved against bibliography.',
                0.93
            ));
        }

        // 3. Standardized cross-module findings (grounded directly in real module outputs)
        $stdFindings = is_array($report['modules']['standardized_findings'] ?? null)
            ? $report['modules']['standardized_findings']
            : [];
        foreach ($stdFindings as $fIdx => $finding) {
            $modId = (string) ($finding['module_id'] ?? 'module');
            $code = (string) ($finding['code'] ?? 'finding');
            $sev = (string) ($finding['severity'] ?? 'advisory');
            if ($sev === 'info' || $modId === 'core_revision_tracking') {
                continue;
            }

            $sectionKey = $this->mapFindingToSection($modId, $code, is_array($finding['location'] ?? null) ? $finding['location'] : []);
            $locLabel = $this->formatLocation($finding['location'] ?? [], $sectionKey);
            $reqLevel = $this->classifyRequirementLevel($sev, $modId, $code);

            $actionEn = trim((string) ($finding['suggested_action_en'] ?? ''));
            $msgEn = trim((string) ($finding['message_en'] ?? ''));
            $commentEn = $actionEn !== '' ? "{$msgEn} Action: {$actionEn}" : $msgEn;

            $actionAr = trim((string) ($finding['suggested_action_ar'] ?? ''));
            $msgAr = trim((string) ($finding['message_ar'] ?? $msgEn));
            $commentAr = $actionAr !== '' ? "{$msgAr} الإجراء المطلوب: {$actionAr}" : $msgAr;

            if ($commentEn === '' && $commentAr === '') {
                continue;
            }

            $itemKey = 'mod_' . substr(hash('sha256', $modId . '|' . $code . '|' . $locLabel . '|' . mb_substr($msgEn, 0, 80, 'UTF-8')), 0, 20);
            $addItem($this->makeItem(
                $itemKey,
                $sectionKey,
                $reqLevel,
                $modId,
                $code,
                $locLabel,
                $commentEn,
                $commentAr,
                $msgEn,
                (float) ($finding['confidence'] ?? 0.80)
            ));
        }

        // Optional local LLM comment refinement when explicitly configured & enabled
        $llmClient = $this->resolveOptionalLlmClient($options);
        if ($llmClient !== null && !empty($options['enable_llm_feedback_refinement'])) {
            $maxPolish = min(10, count($rawItems));
            for ($i = 0; $i < $maxPolish; $i++) {
                $refinedEn = $llmClient->refineEditorialComment($rawItems[$i]['comment_en'], $rawItems[$i]['source_evidence'], 'en');
                if ($refinedEn !== null) {
                    $rawItems[$i]['comment_en'] = $refinedEn;
                    $rawItems[$i]['llm_refined'] = true;
                }
            }
        }

        // Overlay persisted editor decisions (approved / modified / rejected / pending)
        $items = [];
        $groupedBySection = [];
        foreach (array_keys(self::SECTION_LABELS) as $secK) {
            $groupedBySection[$secK] = [
                'section_key' => $secK,
                'title_en' => self::SECTION_LABELS[$secK]['en'],
                'title_ar' => self::SECTION_LABELS[$secK]['ar'],
                'mandatory_count' => 0,
                'recommendation_count' => 0,
                'items' => [],
            ];
        }

        $counts = [
            'total_items' => 0,
            'mandatory_count' => 0,
            'recommendation_count' => 0,
            'approved_count' => 0,
            'modified_count' => 0,
            'rejected_count' => 0,
            'pending_count' => 0,
        ];

        foreach ($rawItems as $item) {
            $key = (string) $item['item_key'];
            $dec = $decisionsMap[$key] ?? null;
            $decStatus = is_array($dec)
                ? (string) ($dec['decision_status'] ?? FeedbackDecisionRepository::STATUS_PENDING)
                : FeedbackDecisionRepository::STATUS_PENDING;
            $editedText = is_array($dec) && isset($dec['edited_comment']) && trim((string) $dec['edited_comment']) !== ''
                ? trim((string) $dec['edited_comment'])
                : null;
            $editorNote = is_array($dec) && isset($dec['editor_note']) ? (string) $dec['editor_note'] : '';

            $item['decision_status'] = $decStatus;
            $item['edited_comment'] = $editedText;
            $item['editor_note'] = $editorNote;
            $item['decided_at'] = is_array($dec) ? ($dec['decided_at'] ?? null) : null;
            $item['effective_comment_en'] = $editedText ?? $item['comment_en'];
            $item['effective_comment_ar'] = $editedText ?? $item['comment_ar'];

            $items[] = $item;
            $counts['total_items']++;

            match ($decStatus) {
                FeedbackDecisionRepository::STATUS_APPROVED => $counts['approved_count']++,
                FeedbackDecisionRepository::STATUS_MODIFIED => $counts['modified_count']++,
                FeedbackDecisionRepository::STATUS_REJECTED => $counts['rejected_count']++,
                default => $counts['pending_count']++,
            };

            if ($decStatus !== FeedbackDecisionRepository::STATUS_REJECTED) {
                if ($item['requirement_level'] === self::LEVEL_MANDATORY) {
                    $counts['mandatory_count']++;
                    $groupedBySection[$item['section_key']]['mandatory_count']++;
                } else {
                    $counts['recommendation_count']++;
                    $groupedBySection[$item['section_key']]['recommendation_count']++;
                }
            }
            $groupedBySection[$item['section_key']]['items'][] = $item;
        }

        // Remove empty sections from output grouping to keep report crisp
        $activeSections = array_values(array_filter(
            $groupedBySection,
            static fn(array $sec): bool => $sec['items'] !== []
        ));

        $approvedOnlyDraftEn = $this->compileAuthorLetter($activeSections, $counts, 'en', true, $report);
        $approvedOnlyDraftAr = $this->compileAuthorLetter($activeSections, $counts, 'ar', true, $report);
        $fullDraftEn = $this->compileAuthorLetter($activeSections, $counts, 'en', false, $report);
        $fullDraftAr = $this->compileAuthorLetter($activeSections, $counts, 'ar', false, $report);

        $preReview = $this->buildPreReviewAssessment($report, $activeSections, $counts);

        return [
            'enabled' => true,
            'auto_send_enabled' => false,
            'requires_manual_editorial_send' => true,
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'llm_refinement_used' => $llmClient !== null && !empty($options['enable_llm_feedback_refinement']),
            'summary' => $counts,
            'mandatory_items' => array_values(array_filter($items, static fn(array $i): bool => $i['requirement_level'] === self::LEVEL_MANDATORY)),
            'recommendation_items' => array_values(array_filter($items, static fn(array $i): bool => $i['requirement_level'] === self::LEVEL_RECOMMENDATION)),
            'items' => $items,
            'sections' => $activeSections,
            'pre_review_assessment' => $preReview,
            'copy_ready' => [
                'full_draft_en' => $fullDraftEn,
                'full_draft_ar' => $fullDraftAr,
                'approved_only_en' => $approvedOnlyDraftEn,
                'approved_only_ar' => $approvedOnlyDraftAr,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function makeItem(
        string $itemKey,
        string $sectionKey,
        string $requirementLevel,
        string $moduleId,
        string $code,
        string $location,
        string $commentEn,
        string $commentAr,
        string $sourceEvidence,
        float $confidence
    ): array {
        return [
            'item_key' => $itemKey,
            'section_key' => isset(self::SECTION_LABELS[$sectionKey]) ? $sectionKey : 'full_manuscript',
            'section_title_en' => self::SECTION_LABELS[$sectionKey]['en'] ?? self::SECTION_LABELS['full_manuscript']['en'],
            'section_title_ar' => self::SECTION_LABELS[$sectionKey]['ar'] ?? self::SECTION_LABELS['full_manuscript']['ar'],
            'requirement_level' => $requirementLevel,
            'module_id' => $moduleId,
            'code' => $code,
            'location' => $location,
            'comment_en' => $commentEn,
            'comment_ar' => $commentAr,
            'source_evidence' => $sourceEvidence,
            'confidence' => round(max(0.0, min(1.0, $confidence)), 3),
            'llm_refined' => false,
        ];
    }

    /**
     * @param array<string, mixed> $location
     */
    private function mapFindingToSection(string $moduleId, string $code, array $location): string
    {
        if (isset($location['abstract_location']) || $moduleId === 'core_abstract' || str_contains($code, 'abstract') || str_contains($code, 'keyword')) {
            return 'title_abstract';
        }
        if ($moduleId === 'core_ethics' || str_contains($code, 'ethics') || str_contains($code, 'consent') || str_contains($code, 'disclosure')) {
            return 'ethics_declarations';
        }
        if ($moduleId === 'core_statistics' || str_contains($code, 'sample') || str_contains($code, 'method')) {
            return 'methodology_statistics';
        }
        if ($moduleId === 'core_elements' || $moduleId === 'core_images') {
            return 'results_tables_figures';
        }
        if ($moduleId === 'core_reference_verification' || $moduleId === 'core_anomalies' || $moduleId === 'core_forensics') {
            return 'references_bibliography';
        }
        if ($moduleId === 'core_citation_context') {
            return 'introduction_literature';
        }
        $sec = strtolower(trim((string) ($location['section'] ?? '')));
        if ($sec !== '') {
            if (str_contains($sec, 'intro') || str_contains($sec, 'literature')) {
                return 'introduction_literature';
            }
            if (str_contains($sec, 'method')) {
                return 'methodology_statistics';
            }
            if (str_contains($sec, 'result') || str_contains($sec, 'table') || str_contains($sec, 'fig')) {
                return 'results_tables_figures';
            }
            if (str_contains($sec, 'discuss') || str_contains($sec, 'conclu') || str_contains($sec, 'limit')) {
                return 'discussion_conclusions';
            }
        }
        return 'full_manuscript';
    }

    /**
     * @param mixed $location
     */
    private function formatLocation(mixed $location, string $sectionKey): string
    {
        if (is_string($location) && trim($location) !== '') {
            return trim($location);
        }
        if (!is_array($location) || $location === []) {
            return self::SECTION_LABELS[$sectionKey]['en'] ?? 'Manuscript';
        }
        $parts = [];
        foreach (['section', 'abstract_location', 'manuscript_location', 'paragraph', 'paragraph_index', 'element', 'images', 'references', 'scope'] as $k) {
            if (!isset($location[$k]) || $location[$k] === '' || $location[$k] === []) {
                continue;
            }
            $val = is_array($location[$k]) ? implode(', ', $location[$k]) : (string) $location[$k];
            $parts[] = "{$k}: {$val}";
        }
        if ($parts === []) {
            $encoded = json_encode($location, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return ($encoded !== false && $encoded !== '[]') ? mb_substr($encoded, 0, 110, 'UTF-8') : (self::SECTION_LABELS[$sectionKey]['en'] ?? 'Manuscript');
        }
        return implode(' | ', $parts);
    }

    private function classifyRequirementLevel(string $severity, string $moduleId, string $code): string
    {
        if ($severity === 'blocking') {
            return self::LEVEL_MANDATORY;
        }
        if ($severity === 'warning' && (str_contains($code, 'missing_') || str_contains($code, 'mismatch') || str_contains($code, 'conflict') || $moduleId === 'core_policy')) {
            return self::LEVEL_MANDATORY;
        }
        return self::LEVEL_RECOMMENDATION;
    }

    /**
     * @param array<int, array<string, mixed>> $sections
     * @param array<string, int> $counts
     * @param array<string, mixed> $report
     */
    private function compileAuthorLetter(array $sections, array $counts, string $locale, bool $approvedOnly, array $report): string
    {
        $isAr = str_starts_with(strtolower($locale), 'ar');
        $fileName = (string) ($report['meta']['file_name'] ?? 'manuscript');
        $mandatoryLines = [];
        $recLines = [];

        foreach ($sections as $sec) {
            $secTitle = $isAr ? $sec['title_ar'] : $sec['title_en'];
            foreach ($sec['items'] as $it) {
                $status = (string) $it['decision_status'];
                if ($status === FeedbackDecisionRepository::STATUS_REJECTED) {
                    continue;
                }
                if ($approvedOnly && !in_array($status, [FeedbackDecisionRepository::STATUS_APPROVED, FeedbackDecisionRepository::STATUS_MODIFIED], true)) {
                    continue;
                }
                $text = $isAr ? $it['effective_comment_ar'] : $it['effective_comment_en'];
                $loc = (string) $it['location'];
                $entry = "- [{$secTitle} | {$loc}] {$text}";
                if ($it['requirement_level'] === self::LEVEL_MANDATORY) {
                    $mandatoryLines[] = $entry;
                } else {
                    $recLines[] = $entry;
                }
            }
        }

        if ($mandatoryLines === [] && $recLines === []) {
            return '';
        }

        $out = [];
        if ($isAr) {
            $out[] = "تقرير الملاحظات والتصحيحات المطلوبة للمؤلفين — الملف: {$fileName}";
            $out[] = '';
            if ($mandatoryLines !== []) {
                $out[] = 'أولاً: تصحيحات إلزامية مطلوبة قبل استكمال مسار التحكيم / النشر (' . count($mandatoryLines) . '):';
                $out = array_merge($out, $mandatoryLines);
                $out[] = '';
            }
            if ($recLines !== []) {
                $out[] = 'ثانياً: توصيات وملاحظات تحسينية (' . count($recLines) . '):';
                $out = array_merge($out, $recLines);
            }
        } else {
            $out[] = "Editorial Revision & Author Correction Notes — Manuscript: {$fileName}";
            $out[] = '';
            if ($mandatoryLines !== []) {
                $out[] = 'Section A — Mandatory Corrections Required (' . count($mandatoryLines) . '):';
                $out = array_merge($out, $mandatoryLines);
                $out[] = '';
            }
            if ($recLines !== []) {
                $out[] = 'Section B — Editorial Recommendations (' . count($recLines) . '):';
                $out = array_merge($out, $recLines);
            }
        }

        return implode("\n", $out);
    }

    /**
     * @param array<int, array<string, mixed>> $sections
     * @param array<string, int> $counts
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function buildPreReviewAssessment(array $report, array $sections, array $counts): array
    {
        $s = is_array($report['summary'] ?? null) ? $report['summary'] : [];
        $recLevel = (string) ($s['recommendation_level'] ?? 'review_needed');
        $mandatoryCnt = (int) ($counts['mandatory_count'] ?? 0);
        $recCnt = (int) ($counts['recommendation_count'] ?? 0);

        $readinessEn = match (true) {
            $recLevel === 'high_risk' || $mandatoryCnt > 0 => "Pre-Review Hold Advised ({$mandatoryCnt} mandatory correction(s) and {$recCnt} recommendation(s) across " . count($sections) . ' manuscript section(s)).',
            $recCnt > 0 => "Minor Pre-Review Clarifications Suggested ({$recCnt} recommendation(s); zero mandatory blockers).",
            default => 'Ready for Peer Review (no unresolved editorial audit findings).',
        };

        $readinessAr = match (true) {
            $recLevel === 'high_risk' || $mandatoryCnt > 0 => "يُوصى باستيفاء التصحيحات قبل التحكيم ({$mandatoryCnt} تصحيح إلزامي و{$recCnt} توصية موزعة على " . count($sections) . ' أقسام).',
            $recCnt > 0 => "جاهز مع ملاحظات تحسينية طفيفة ({$recCnt} توصية؛ دون معوقات إلزامية).",
            default => 'جاهز للتحكيم (لم تُسجل معوقات في التدقيق التحريري).',
        };

        return [
            'recommendation_level' => $recLevel,
            'integrity_score' => (int) ($s['integrity_score'] ?? 0),
            'sections_with_findings' => count($sections),
            'mandatory_count' => $mandatoryCnt,
            'recommendation_count' => $recCnt,
            'readiness_summary_en' => $readinessEn,
            'readiness_summary_ar' => $readinessAr,
            'auto_send_disabled' => true,
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveOptionalLlmClient(array $options): ?LocalLlmClient
    {
        $url = trim((string) ($options['local_llm_url'] ?? ''));
        if ($url === '') {
            return null;
        }
        $model = trim((string) ($options['local_llm_model'] ?? ''));
        $transport = is_callable($options['local_llm_transport'] ?? null) ? $options['local_llm_transport'] : null;
        $client = new LocalLlmClient($url, $model, 6, $transport);
        return $client->isConfigured() ? $client : null;
    }
}
