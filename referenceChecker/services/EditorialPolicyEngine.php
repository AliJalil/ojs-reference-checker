<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services;

use APP\plugins\generic\referenceChecker\services\Policy\PolicyTemplateRegistry;

/**
 * Configurable Journal-Specific Editorial Policy Engine.
 *
 * Resolves journal-scoped policies (template + journal-specific overrides + version info)
 * and evaluates completed audit findings against active rules without hardcoding
 * journal-specific policies inside individual auditors.
 */
class EditorialPolicyEngine
{
    /**
     * Resolves the effective policy to apply for an audit run.
     *
     * Priority:
     * 1. Pre-loaded repository policy in `$options['editorial_policy']`
     * 2. Explicit `$options['policy_template']` + `$options['policy_overrides']`
     * 3. Default `standard_peer_review` template merged with legacy option settings
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function resolvePolicy(array $options = []): array
    {
        $contextId = (int) ($options['context_id'] ?? 0);

        if (is_array($options['editorial_policy'] ?? null)) {
            $base = $options['editorial_policy'];
            if (!isset($base['context_id'])) {
                $base['context_id'] = $contextId;
            }
            if (is_array($options['policy_overrides'] ?? null) && $options['policy_overrides'] !== []) {
                $base['overrides'] = $options['policy_overrides'];
            }
            return PolicyTemplateRegistry::sanitizePolicy($base, (int) $base['context_id']);
        }

        $templateId = trim((string) ($options['policy_template'] ?? 'standard_peer_review'));
        $payload = [
            'context_id' => $contextId,
            'template_id' => $templateId,
            'policy_name' => (string) ($options['policy_name'] ?? ''),
            'overrides' => is_array($options['policy_overrides'] ?? null) ? $options['policy_overrides'] : [],
        ];

        $policy = PolicyTemplateRegistry::sanitizePolicy($payload, $contextId);

        // Respect explicit legacy option settings when no explicit repository policy object was passed
        if (!isset($options['policy_overrides']['reference_recency']) && isset($options['min_recent_references_pct'])) {
            $policy['rules']['reference_recency']['min_recent_5y_pct'] = max(0, min(100, (int) $options['min_recent_references_pct']));
        }
        if (!isset($options['policy_overrides']['discipline_rules'])) {
            if (isset($options['max_self_citation_pct'])) {
                $policy['rules']['discipline_rules']['max_self_citation_pct'] = max(0, min(100, (int) $options['max_self_citation_pct']));
            }
            if (!empty($options['statistical_discipline']) && $options['statistical_discipline'] !== 'auto') {
                $policy['rules']['discipline_rules']['statistical_discipline'] = (string) $options['statistical_discipline'];
            }
            if (!empty($options['structure_discipline']) && $options['structure_discipline'] !== 'auto') {
                $policy['rules']['discipline_rules']['structure_discipline'] = (string) $options['structure_discipline'];
            }
            if (!empty($options['structure_template']) && $options['structure_template'] !== 'auto_by_discipline') {
                $policy['rules']['discipline_rules']['structure_template'] = (string) $options['structure_template'];
            }
            if (!empty($options['ethics_discipline']) && $options['ethics_discipline'] !== 'auto') {
                $policy['rules']['discipline_rules']['discipline'] = (string) $options['ethics_discipline'];
            }
        }
        if (!isset($options['policy_overrides']['ethics_disclosures'])) {
            if (!empty($options['ethics_policy'])) {
                $policy['rules']['ethics_disclosures']['ethics_policy'] = (string) $options['ethics_policy'];
            }
            if (!empty($options['ethics_custom_mandatory'])) {
                $rawM = is_array($options['ethics_custom_mandatory'])
                    ? $options['ethics_custom_mandatory']
                    : explode(',', (string) $options['ethics_custom_mandatory']);
                $cleanM = array_values(array_filter(array_map('trim', $rawM)));
                if ($cleanM !== []) {
                    $policy['rules']['ethics_disclosures']['mandatory_declarations'] = $cleanM;
                }
            }
        }
        if (!isset($options['policy_overrides']['required_sections']) && !empty($options['structure_custom_sections'])) {
            $rawS = is_array($options['structure_custom_sections'])
                ? $options['structure_custom_sections']
                : explode(',', (string) $options['structure_custom_sections']);
            $cleanS = array_values(array_filter(array_map('trim', $rawS)));
            if ($cleanS !== []) {
                $policy['rules']['required_sections']['sections'] = $cleanS;
            }
        }

        $policy['policy_hash'] = PolicyTemplateRegistry::computeHash($policy['rules'], (string) $policy['template_id']);
        return $policy;
    }

    /**
     * Evaluates a manuscript audit report against the resolved journal policy.
     *
     * @param array<string, mixed> $report Partial or complete pipeline output
     * @param array<string, mixed> $policy Effective canonical policy
     * @param array<string, mixed> $metrics Extra extraction metrics (e.g. body_word_count)
     * @return array<string, mixed>
     */
    public function evaluate(array $report, array $policy, array $metrics = []): array
    {
        $policy = PolicyTemplateRegistry::sanitizePolicy($policy, (int) ($policy['context_id'] ?? 0));
        $rules = $policy['rules'];

        $evaluations = [
            $this->evalReferenceCount($report, $rules['reference_count']),
            $this->evalReferenceRecency($report, $rules['reference_recency']),
            $this->evalCitationStyle($report, $rules['citation_style']),
            $this->evalAbstractLength($report, $rules['abstract_length']),
            $this->evalKeywordCount($report, $rules['keyword_count']),
            $this->evalManuscriptWordLimit($report, $rules['manuscript_word_limit'], $metrics),
            $this->evalFigureTableLimits($report, $rules['figure_table_limits']),
            $this->evalRequiredSections($report, $rules['required_sections']),
            $this->evalEthicsDisclosures($report, $rules['ethics_disclosures']),
            $this->evalReportingGuidelines($report, $rules['reporting_guidelines']),
            $this->evalDisciplineRules($report, $rules['discipline_rules']),
        ];

        $blockingViolations = [];
        $warnings = [];
        $recommendations = [];
        $passedCount = 0;
        $disabledCount = 0;
        $failedCount = 0;

        foreach ($evaluations as $item) {
            if ($item['status'] === 'disabled') {
                $disabledCount++;
                continue;
            }
            if ($item['status'] === 'passed' || $item['status'] === 'not_applicable') {
                $passedCount++;
                continue;
            }

            $failedCount++;
            match ($item['severity']) {
                PolicyTemplateRegistry::SEVERITY_BLOCKING => $blockingViolations[] = $item,
                PolicyTemplateRegistry::SEVERITY_WARNING => $warnings[] = $item,
                default => $recommendations[] = $item,
            };
        }

        $score = 100
            - (count($blockingViolations) * 20)
            - (count($warnings) * 10)
            - (count($recommendations) * 4);
        $score = max(0, min(100, $score));

        if ($blockingViolations !== []) {
            $complianceStatus = 'blocked';
        } elseif ($warnings !== []) {
            $complianceStatus = 'warnings_present';
        } elseif ($recommendations !== []) {
            $complianceStatus = 'advisory';
        } else {
            $complianceStatus = 'compliant';
        }

        return [
            'enabled' => true,
            'policy_meta' => [
                'context_id' => (int) ($policy['context_id'] ?? 0),
                'policy_id' => $policy['policy_id'] ?? null,
                'policy_name' => (string) ($policy['policy_name'] ?? ''),
                'template_id' => (string) ($policy['template_id'] ?? 'standard_peer_review'),
                'version_number' => (int) ($policy['version_number'] ?? 1),
                'policy_hash' => (string) ($policy['policy_hash'] ?? ''),
                'evaluated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ],
            'compliance_status' => $complianceStatus,
            'compliance_score' => $score,
            'rules_evaluated' => $evaluations,
            'blocking_violations' => $blockingViolations,
            'warnings' => $warnings,
            'recommendations' => $recommendations,
            'summary' => [
                'total_rules' => count($evaluations),
                'enabled_rules' => count($evaluations) - $disabledCount,
                'disabled_rules' => $disabledCount,
                'passed_count' => $passedCount,
                'failed_count' => $failedCount,
                'blocking_count' => count($blockingViolations),
                'warnings_count' => count($warnings),
                'recommendations_count' => count($recommendations),
                'compliance_score' => $score,
                'compliance_status' => $complianceStatus,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function evalReferenceCount(array $report, array $rule): array
    {
        $titleEn = 'Reference Count Limits';
        $titleAr = 'حدود عدد المراجع';
        if (empty($rule['enabled'])) {
            return $this->disabledResult('reference_count', $titleEn, $titleAr, $rule);
        }

        $refs = is_array($report['references'] ?? null) ? $report['references'] : [];
        $uniqueCount = 0;
        foreach ($refs as $r) {
            if (empty($r['is_duplicate'])) {
                $uniqueCount++;
            }
        }
        $min = (int) ($rule['min'] ?? 15);
        $max = (int) ($rule['max'] ?? 120);

        if ($uniqueCount < $min) {
            return $this->failedResult(
                'reference_count',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $uniqueCount,
                "{$min}..{$max}",
                "Manuscript contains {$uniqueCount} unique references, below journal minimum ({$min}).",
                "يحتوي البحث على {$uniqueCount} مرجعاً فقط، وهو أقل من الحد الأدنى المعتمد للمجلة ({$min}).",
                "Add supporting scholarly references to meet the minimum threshold of {$min} references.",
                "يُوصى بتدعيم البحث بمراجع علمية إضافية للوصول إلى الحد الأدنى ({$min} مرجعاً)."
            );
        }
        if ($uniqueCount > $max) {
            return $this->failedResult(
                'reference_count',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $uniqueCount,
                "{$min}..{$max}",
                "Manuscript contains {$uniqueCount} unique references, exceeding journal maximum ({$max}).",
                "يحتوي البحث على {$uniqueCount} مرجعاً، متجاوزاً الحد الأقصى المعتمد للمجلة ({$max}).",
                "Trim peripheral citations to remain within the journal limit of {$max} references.",
                "يُرجى اختصار المراجع الثانوية للالتزام بالحد الأقصى ({$max} مرجعاً)."
            );
        }

        return $this->passedResult(
            'reference_count',
            $titleEn,
            $titleAr,
            (string) $rule['severity'],
            $uniqueCount,
            "{$min}..{$max}",
            "{$uniqueCount} unique references fall within journal limits ({$min}–{$max}).",
            "عدد المراجع ({$uniqueCount}) يقع ضمن النطاق المعتمد للمجلة ({$min}–{$max})."
        );
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function evalReferenceRecency(array $report, array $rule): array
    {
        $titleEn = 'Reference Recency Requirements';
        $titleAr = 'حداثة المراجع العلمية';
        if (empty($rule['enabled'])) {
            return $this->disabledResult('reference_recency', $titleEn, $titleAr, $rule);
        }

        $recency = is_array($report['forensics']['recency'] ?? null) ? $report['forensics']['recency'] : [];
        $datedCount = (int) ($recency['dated_count'] ?? 0);
        if ($datedCount === 0) {
            return $this->notApplicableResult(
                'reference_recency',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                'No dated references available to evaluate recency.',
                'لا توجد سنوات نشر مستخلصة لتقييم حداثة المراجع.'
            );
        }

        $recentPct = (int) ($recency['recent_5y_pct'] ?? 0);
        $medianAge = $recency['median_age'] ?? null;
        $minRecent = (int) ($rule['min_recent_5y_pct'] ?? 25);
        $maxMedianAge = (int) ($rule['max_median_age_years'] ?? 12);

        $issuesEn = [];
        $issuesAr = [];
        if ($recentPct < $minRecent) {
            $issuesEn[] = "last-5-year share is {$recentPct}% (minimum {$minRecent}%)";
            $issuesAr[] = "نسبة مراجع آخر 5 سنوات هي {$recentPct}% (الحد الأدنى {$minRecent}%)";
        }
        if ($medianAge !== null && (float) $medianAge > $maxMedianAge) {
            $issuesEn[] = "median reference age is {$medianAge} years (max {$maxMedianAge})";
            $issuesAr[] = "وسيط عمر المراجع {$medianAge} سنة (الأقصى {$maxMedianAge})";
        }

        $actual = ['recent_5y_pct' => $recentPct, 'median_age' => $medianAge];
        $expected = ['min_recent_5y_pct' => $minRecent, 'max_median_age_years' => $maxMedianAge];

        if ($issuesEn !== []) {
            return $this->failedResult(
                'reference_recency',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $actual,
                $expected,
                'Reference recency below policy target: ' . implode('; ', $issuesEn) . '.',
                'حداثة المراجع دون المستهدف: ' . implode('؛ ', $issuesAr) . '.',
                'Incorporate recent peer-reviewed literature from the past 5 years where applicable.',
                'يُستحسن تحديث قائمة المراجع بدراسات حديثة منشورة خلال السنوات الخمس الأخيرة.'
            );
        }

        return $this->passedResult(
            'reference_recency',
            $titleEn,
            $titleAr,
            (string) $rule['severity'],
            $actual,
            $expected,
            "Reference recency complies ({$recentPct}% within 5 years).",
            "حداثة المراجع متوافقة مع السياسة ({$recentPct}% خلال آخر 5 سنوات)."
        );
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function evalCitationStyle(array $report, array $rule): array
    {
        $titleEn = 'Citation Style Consistency';
        $titleAr = 'نمط التوثيق واتساقه';
        if (empty($rule['enabled'])) {
            return $this->disabledResult('citation_style', $titleEn, $titleAr, $rule);
        }

        $style = is_array($report['forensics']['style_consistency'] ?? null)
            ? $report['forensics']['style_consistency']
            : [];
        $dominant = (string) ($style['dominant_style'] ?? 'none');
        $isMixed = !empty($style['is_mixed_style']);
        $allowed = is_array($rule['allowed_styles'] ?? null) ? $rule['allowed_styles'] : ['numbered', 'author_year', 'footnotes'];
        $disallowMixed = !empty($rule['disallow_mixed']);

        if ($dominant === 'none') {
            return $this->notApplicableResult(
                'citation_style',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                'No in-text citation style pattern detected.',
                'لم يُرصد نمط توثيق داخلي محدد.'
            );
        }

        if ($disallowMixed && ($isMixed || $dominant === 'mixed')) {
            return $this->failedResult(
                'citation_style',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $dominant,
                implode(' / ', $allowed),
                'Mixed citation styles detected; journal policy requires a single consistent citation style (' . implode(', ', $allowed) . ').',
                'تم رصد خلط بين أنماط التوثيق؛ سياسة المجلة تشترط توحيد نمط التوثيق (' . implode(' أو ', $allowed) . ').',
                'Standardize all in-text citations and bibliography entries to an approved style.',
                'يُرجى توحيد كافة الاستشهادات وقائمة المراجع على نمط توثيق واحد معتمد.'
            );
        }

        if ($dominant !== 'mixed' && !in_array($dominant, $allowed, true)) {
            return $this->failedResult(
                'citation_style',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $dominant,
                implode(' / ', $allowed),
                "Detected citation style '{$dominant}' is not permitted by this journal (allowed: " . implode(', ', $allowed) . ').',
                "نمط التوثيق المرصود ({$dominant}) غير مطابق لنمط المجلة المعتمد (" . implode(' / ', $allowed) . ').',
                'Convert citations to one of the journal-approved styles: ' . implode(', ', $allowed) . '.',
                'يُرجى تعديل التوثيق ليطابق النمط المعتمد في المجلة.'
            );
        }

        return $this->passedResult(
            'citation_style',
            $titleEn,
            $titleAr,
            (string) $rule['severity'],
            $dominant,
            implode(' / ', $allowed),
            "Citation style '{$dominant}' matches journal requirements.",
            "نمط التوثيق ({$dominant}) متوافق مع متطلبات المجلة."
        );
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function evalAbstractLength(array $report, array $rule): array
    {
        $titleEn = 'Abstract Length & Format';
        $titleAr = 'طول المستخلص وبنيته';
        if (empty($rule['enabled'])) {
            return $this->disabledResult('abstract_length', $titleEn, $titleAr, $rule);
        }

        $absAnalysis = is_array($report['manuscript_structure']['abstract_analysis'] ?? null)
            ? $report['manuscript_structure']['abstract_analysis']
            : [];
        $absAudit = is_array($report['abstract_consistency'] ?? null) ? $report['abstract_consistency'] : [];
        $wordCount = (int) ($absAnalysis['word_count'] ?? 0);
        $absType = (string) ($absAnalysis['type'] ?? $absAudit['abstract_type'] ?? 'not_found');

        if ($absType === 'not_found' && $wordCount === 0) {
            return $this->failedResult(
                'abstract_length',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                0,
                "{$rule['min_words']}..{$rule['max_words']}",
                'Abstract was not detected for length/format validation.',
                'لم يتم العثور على قسم المستخلص للتحقق من طوله وبنيته.',
                'Include a clear Abstract heading matching the journal word limit.',
                'يُرجى إضافة قسم المستخلص بوضوح وضمن حدود الكلمات المعتمدة.'
            );
        }

        $min = (int) ($rule['min_words'] ?? 120);
        $max = (int) ($rule['max_words'] ?? 350);
        $reqStructured = !empty($rule['require_structured']);

        $issuesEn = [];
        $issuesAr = [];
        if ($wordCount < $min || $wordCount > $max) {
            $issuesEn[] = "abstract is {$wordCount} words (allowed {$min}–{$max})";
            $issuesAr[] = "عدد كلمات المستخلص {$wordCount} كلمة (المسموح {$min}–{$max})";
        }
        if ($reqStructured && $absType !== 'structured') {
            $issuesEn[] = "unstructured abstract detected (journal requires structured headings)";
            $issuesAr[] = "المستخلص غير مهيكل (المجلة تشترط مستخلصاً مهيكلاً بعناوين فرعية)";
        }

        $actual = ['word_count' => $wordCount, 'type' => $absType];
        $expected = ['min_words' => $min, 'max_words' => $max, 'require_structured' => $reqStructured];

        if ($issuesEn !== []) {
            return $this->failedResult(
                'abstract_length',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $actual,
                $expected,
                'Abstract policy issue: ' . implode('; ', $issuesEn) . '.',
                'ملاحظة على سياسة المستخلص: ' . implode('؛ ', $issuesAr) . '.',
                "Revise the abstract to stay within {$min}–{$max} words" . ($reqStructured ? ' using structured subheadings.' : '.'),
                "يُرجى ضبط المستخلص ليكون بين {$min} و{$max} كلمة" . ($reqStructured ? ' مع استخدام التبويب المهيكل.' : '.')
            );
        }

        return $this->passedResult(
            'abstract_length',
            $titleEn,
            $titleAr,
            (string) $rule['severity'],
            $actual,
            $expected,
            "Abstract ({$wordCount} words, {$absType}) satisfies policy requirements.",
            "المستخلص ({$wordCount} كلمة، {$absType}) مستوفٍ لمتطلبات المجلة."
        );
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function evalKeywordCount(array $report, array $rule): array
    {
        $titleEn = 'Keywords Count Limits';
        $titleAr = 'عدد الكلمات المفتاحية';
        if (empty($rule['enabled'])) {
            return $this->disabledResult('keyword_count', $titleEn, $titleAr, $rule);
        }

        $kw = is_array($report['manuscript_structure']['keywords_analysis'] ?? null)
            ? $report['manuscript_structure']['keywords_analysis']
            : [];
        $count = (int) ($kw['count'] ?? 0);
        $min = (int) ($rule['min'] ?? 3);
        $max = (int) ($rule['max'] ?? 8);

        if ($count < $min || $count > $max) {
            return $this->failedResult(
                'keyword_count',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $count,
                "{$min}..{$max}",
                "Manuscript lists {$count} keywords (journal requires {$min}–{$max}).",
                "يتضمن البحث {$count} كلمة مفتاحية (المطلوب في المجلة {$min}–{$max}).",
                "Provide between {$min} and {$max} separated keywords below the abstract.",
                "يُرجى إدراج ما بين {$min} و{$max} كلمات مفتاحية مفصولة أسفل المستخلص."
            );
        }

        return $this->passedResult(
            'keyword_count',
            $titleEn,
            $titleAr,
            (string) $rule['severity'],
            $count,
            "{$min}..{$max}",
            "{$count} keywords meet journal policy ({$min}–{$max}).",
            "عدد الكلمات المفتاحية ({$count}) مطابق لسياسة المجلة ({$min}–{$max})."
        );
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $metrics
     * @return array<string, mixed>
     */
    private function evalManuscriptWordLimit(array $report, array $rule, array $metrics): array
    {
        $titleEn = 'Manuscript Word Count Limits';
        $titleAr = 'حدود عدد كلمات البحث';
        if (empty($rule['enabled'])) {
            return $this->disabledResult('manuscript_word_limit', $titleEn, $titleAr, $rule);
        }

        $words = (int) ($metrics['body_word_count'] ?? $report['meta']['body_word_count'] ?? 0);
        if ($words === 0) {
            $sections = is_array($report['manuscript_structure']['sections'] ?? null)
                ? $report['manuscript_structure']['sections']
                : [];
            foreach ($sections as $sec) {
                $words += (int) ($sec['word_count'] ?? 0);
            }
        }

        $min = (int) ($rule['min_words'] ?? 2000);
        $max = (int) ($rule['max_words'] ?? 10000);

        if ($words === 0) {
            return $this->notApplicableResult(
                'manuscript_word_limit',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                'Body word count could not be measured.',
                'تعذر احتساب عدد كلمات متن البحث.'
            );
        }

        if ($words < $min || $words > $max) {
            return $this->failedResult(
                'manuscript_word_limit',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $words,
                "{$min}..{$max}",
                "Manuscript body length is {$words} words (journal policy permits {$min}–{$max}).",
                "يبلغ طول متن البحث {$words} كلمة (الحد المعتمد في المجلة {$min}–{$max} كلمة).",
                "Adjust manuscript length to comply with the {$min}–{$max} word limit.",
                "يُرجى مواءمة حجم البحث ليكون ضمن النطاق المعتمد ({$min}–{$max} كلمة)."
            );
        }

        return $this->passedResult(
            'manuscript_word_limit',
            $titleEn,
            $titleAr,
            (string) $rule['severity'],
            $words,
            "{$min}..{$max}",
            "Manuscript body word count ({$words}) is within policy range ({$min}–{$max}).",
            "حجم متن البحث ({$words} كلمة) يقع ضمن الحدود المعتمدة ({$min}–{$max})."
        );
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function evalFigureTableLimits(array $report, array $rule): array
    {
        $titleEn = 'Figure & Table Limits';
        $titleAr = 'حدود الأشكال والجداول';
        if (empty($rule['enabled'])) {
            return $this->disabledResult('figure_table_limits', $titleEn, $titleAr, $rule);
        }

        $crSum = is_array($report['cross_references']['summary'] ?? null) ? $report['cross_references']['summary'] : [];
        $byType = is_array($crSum['by_type'] ?? null) ? $crSum['by_type'] : [];

        $tables = max((int) ($byType['tables']['total'] ?? 0), (int) ($crSum['docx_tables_detected'] ?? 0));
        $figures = max(
            (int) ($byType['figures']['total'] ?? 0) + (int) ($byType['images']['total'] ?? 0),
            (int) ($crSum['docx_images_detected'] ?? 0)
        );
        $total = $tables + $figures;

        $maxT = (int) ($rule['max_tables'] ?? 8);
        $maxF = (int) ($rule['max_figures'] ?? 8);
        $maxAll = (int) ($rule['max_total'] ?? 12);

        $issuesEn = [];
        $issuesAr = [];
        if ($tables > $maxT) {
            $issuesEn[] = "{$tables} tables exceed maximum {$maxT}";
            $issuesAr[] = "عدد الجداول ({$tables}) يتجاوز الحد الأقصى ({$maxT})";
        }
        if ($figures > $maxF) {
            $issuesEn[] = "{$figures} figures/images exceed maximum {$maxF}";
            $issuesAr[] = "عدد الأشكال/الصور ({$figures}) يتجاوز الحد الأقصى ({$maxF})";
        }
        if ($total > $maxAll) {
            $issuesEn[] = "combined {$total} tables+figures exceed journal limit ({$maxAll})";
            $issuesAr[] = "مجموع الجداول والأشكال ({$total}) يتجاوز الحد المسموح ({$maxAll})";
        }

        $actual = ['tables' => $tables, 'figures' => $figures, 'total' => $total];
        $expected = ['max_tables' => $maxT, 'max_figures' => $maxF, 'max_total' => $maxAll];

        if ($issuesEn !== []) {
            return $this->failedResult(
                'figure_table_limits',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $actual,
                $expected,
                'Visual element limit exceeded: ' . implode('; ', $issuesEn) . '.',
                'تجاوز في عدد العناصر الإيضاحية: ' . implode('؛ ', $issuesAr) . '.',
                'Consolidate figures/tables or move supplementary items to an appendix.',
                'يُوصى بدمج بعض الجداول/الأشكال أو نقل العناصر الإضافية إلى الملاحق.'
            );
        }

        return $this->passedResult(
            'figure_table_limits',
            $titleEn,
            $titleAr,
            (string) $rule['severity'],
            $actual,
            $expected,
            "Tables ({$tables}) and figures ({$figures}) comply with journal limits.",
            "عدد الجداول ({$tables}) والأشكال ({$figures}) متوافق مع حدود المجلة."
        );
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function evalRequiredSections(array $report, array $rule): array
    {
        $titleEn = 'Required Manuscript Sections';
        $titleAr = 'أقسام البحث المطلوبة';
        if (empty($rule['enabled'])) {
            return $this->disabledResult('required_sections', $titleEn, $titleAr, $rule);
        }

        $required = is_array($rule['sections'] ?? null) ? $rule['sections'] : [];
        if ($required === []) {
            return $this->passedResult('required_sections', $titleEn, $titleAr, (string) $rule['severity'], [], [], 'No required sections configured.', 'لا توجد أقسام إلزامية محددة.');
        }

        $detected = is_array($report['manuscript_structure']['detected_section_types'] ?? null)
            ? $report['manuscript_structure']['detected_section_types']
            : [];

        $missing = [];
        foreach ($required as $sec) {
            $norm = strtolower(trim((string) $sec));
            if ($norm === 'references' && !empty($report['meta']['section_found'])) {
                continue;
            }
            if (!in_array($norm, $detected, true)) {
                $missing[] = $norm;
            }
        }

        if ($missing !== []) {
            return $this->failedResult(
                'required_sections',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $detected,
                $required,
                'Missing mandatory journal sections: ' . implode(', ', $missing) . '.',
                'أقسام إلزامية غير موجودة وفق سياسة المجلة: ' . implode('، ', $missing) . '.',
                'Add or clearly label the required sections before editorial progression.',
                'يُرجى إضافة الأقسام الإلزامية المفقودة أو عنونتها بوضوح.'
            );
        }

        return $this->passedResult(
            'required_sections',
            $titleEn,
            $titleAr,
            (string) $rule['severity'],
            $detected,
            $required,
            'All journal-required manuscript sections are present.',
            'كافة أقسام البحث المطلوبة في سياسة المجلة متوفرة.'
        );
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function evalEthicsDisclosures(array $report, array $rule): array
    {
        $titleEn = 'Ethics & Disclosure Requirements';
        $titleAr = 'الإفصاحات والأخلاقيات البحثية';
        if (empty($rule['enabled'])) {
            return $this->disabledResult('ethics_disclosures', $titleEn, $titleAr, $rule);
        }

        $ethics = is_array($report['ethics_compliance'] ?? null) ? $report['ethics_compliance'] : [];
        if (empty($ethics['enabled'])) {
            return $this->notApplicableResult(
                'ethics_disclosures',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                'Ethics auditor was disabled in pipeline execution.',
                'تم تعطيل مدقق الأخلاقيات في هذا التشغيل.'
            );
        }

        $mandatory = is_array($rule['mandatory_declarations'] ?? null) ? $rule['mandatory_declarations'] : [];
        $declarations = is_array($ethics['declarations'] ?? null) ? $ethics['declarations'] : [];
        $missing = [];

        foreach ($mandatory as $declKey) {
            $item = $declarations[$declKey] ?? null;
            $status = is_array($item) ? (string) ($item['status'] ?? 'missing') : 'missing';
            if (in_array($status, ['missing', 'missing_or_incomplete', 'incomplete'], true)) {
                $missing[] = $declKey;
            }
        }

        $conflicts = (int) ($ethics['summary']['conflicts_count'] ?? 0);
        if ($missing !== [] || $conflicts > 0) {
            $partsEn = [];
            $partsAr = [];
            if ($missing !== []) {
                $partsEn[] = 'missing mandatory disclosures (' . implode(', ', $missing) . ')';
                $partsAr[] = 'إفصاحات إلزامية مفقودة (' . implode('، ', $missing) . ')';
            }
            if ($conflicts > 0) {
                $partsEn[] = "{$conflicts} cross-section declaration conflict(s)";
                $partsAr[] = "{$conflicts} تعارض في الإفصاحات بين أقسام البحث";
            }

            return $this->failedResult(
                'ethics_disclosures',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                ['missing' => $missing, 'conflicts' => $conflicts],
                $mandatory,
                'Ethics & disclosure policy gap: ' . implode('; ', $partsEn) . '.',
                'نقص في متطلبات الأخلاقيات والإفصاح: ' . implode('؛ ', $partsAr) . '.',
                'Request author confirmation and explicit declarations required by journal policy.',
                'يُرجى توجيه استفسار للمؤلفين لاستكمال الإفصاحات المعتمدة وحسم أي تعارض.'
            );
        }

        return $this->passedResult(
            'ethics_disclosures',
            $titleEn,
            $titleAr,
            (string) $rule['severity'],
            $mandatory,
            $mandatory,
            'All journal-mandated ethics and disclosure statements were verified present.',
            'جميع الإفصاحات الأخلاقية والشفافية المطلوبة متوفرة في البحث.'
        );
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function evalReportingGuidelines(array $report, array $rule): array
    {
        $titleEn = 'Reporting Guidelines (CONSORT/PRISMA/STROBE/CARE/ARRIVE)';
        $titleAr = 'إرشادات التقارير العلمية المعتمدة';
        if (empty($rule['enabled'])) {
            return $this->disabledResult('reporting_guidelines', $titleEn, $titleAr, $rule);
        }

        $required = array_map('strtoupper', is_array($rule['required_guidelines'] ?? null) ? $rule['required_guidelines'] : []);
        if ($required === []) {
            return $this->passedResult('reporting_guidelines', $titleEn, $titleAr, (string) $rule['severity'], [], [], 'No specific reporting guideline mandated.', 'لا توجد إرشادات تقارير محددة مشروطة.');
        }

        $ethics = is_array($report['ethics_compliance'] ?? null) ? $report['ethics_compliance'] : [];
        $detectedList = [];
        $rawDetected = is_array($ethics['guidelines_detected'] ?? null) ? $ethics['guidelines_detected'] : [];
        foreach ($rawDetected as $g) {
            if (is_string($g)) {
                $detectedList[] = strtoupper(trim($g));
            } elseif (is_array($g) && isset($g['guideline'])) {
                $detectedList[] = strtoupper(trim((string) $g['guideline']));
            }
        }
        $rawMap = is_array($ethics['guidelines'] ?? null) ? $ethics['guidelines'] : [];
        foreach ($rawMap as $gKey => $gData) {
            if (is_string($gKey) && (!is_array($gData) || !empty($gData['detected']))) {
                $up = strtoupper(trim($gKey));
                if (!in_array($up, $detectedList, true)) {
                    $detectedList[] = $up;
                }
            }
        }

        $mode = (string) ($rule['mode'] ?? 'any');
        $matched = array_values(array_intersect($required, $detectedList));
        $satisfied = $mode === 'all'
            ? count($matched) === count($required)
            : count($matched) > 0;

        if (!$satisfied) {
            return $this->failedResult(
                'reporting_guidelines',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $detectedList,
                $required,
                'Required reporting guideline declaration missing (' . ($mode === 'all' ? 'all of: ' : 'one of: ') . implode(', ', $required) . ').',
                'لم يُرصد تصريح بالالتزام بإرشادات التقارير المطلوبة (' . implode(' / ', $required) . ').',
                'Ask authors to declare compliance and submit the appropriate reporting checklist.',
                'يُرجى مطالبة المؤلفين بإرفاق قائمة التحقق المعيارية والتصريح بالالتزام بها في المتن.'
            );
        }

        return $this->passedResult(
            'reporting_guidelines',
            $titleEn,
            $titleAr,
            (string) $rule['severity'],
            $matched,
            $required,
            'Reporting guideline compliance detected: ' . implode(', ', $matched) . '.',
            'تم رصد الالتزام بإرشادات التقارير: ' . implode('، ', $matched) . '.'
        );
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function evalDisciplineRules(array $report, array $rule): array
    {
        $titleEn = 'Discipline-Specific Validation Rules';
        $titleAr = 'قواعد التحقق الخاصة بالتخصص العلمي';
        if (empty($rule['enabled'])) {
            return $this->disabledResult('discipline_rules', $titleEn, $titleAr, $rule);
        }

        $issuesEn = [];
        $issuesAr = [];

        $selfPct = (int) ($report['forensics']['self_citation']['self_citation_pct'] ?? 0);
        $maxSelf = (int) ($rule['max_self_citation_pct'] ?? 25);
        if ($selfPct > $maxSelf) {
            $issuesEn[] = "author self-citation rate is {$selfPct}% (journal cap {$maxSelf}%)";
            $issuesAr[] = "نسبة الاستشهاد الذاتي {$selfPct}% (الحد الأقصى {$maxSelf}%)";
        }

        $statAudit = is_array($report['statistical_audit'] ?? null) ? $report['statistical_audit'] : [];
        if (!empty($statAudit['enabled']) && !empty($statAudit['summary']['has_statistical_tests'])) {
            $measures = is_array($statAudit['reported_measures'] ?? null) ? $statAudit['reported_measures'] : [];
            if (!empty($rule['require_sample_size']) && empty($measures['sample_sizes'])) {
                $issuesEn[] = 'discipline policy requires sample size (n/N) reporting alongside statistical tests';
                $issuesAr[] = 'سياسة التخصص تشترط الإبلاغ عن حجم العينة (n/N) مع الاختبارات الإحصائية';
            }
            if (!empty($rule['require_effect_size_and_ci']) && empty($measures['effect_sizes']) && empty($measures['confidence_intervals'])) {
                $issuesEn[] = 'discipline policy requires effect sizes or confidence intervals with inferential tests';
                $issuesAr[] = 'سياسة التخصص تشترط ذكر حجم الأثر أو فترات الثقة مع الاختبارات الاستدلالية';
            }
        }

        $actual = [
            'discipline' => $rule['discipline'],
            'self_citation_pct' => $selfPct,
        ];
        $expected = [
            'discipline' => $rule['discipline'],
            'max_self_citation_pct' => $maxSelf,
        ];

        if ($issuesEn !== []) {
            return $this->failedResult(
                'discipline_rules',
                $titleEn,
                $titleAr,
                (string) $rule['severity'],
                $actual,
                $expected,
                'Discipline rule notice: ' . implode('; ', $issuesEn) . '.',
                'ملاحظة قواعد التخصص: ' . implode('؛ ', $issuesAr) . '.',
                'Review statistical reporting completeness and citation balance against discipline standards.',
                'يُرجى مراجعة اكتمال المؤشرات الإحصائية وتوازن الاستشهادات وفق معايير التخصص.'
            );
        }

        return $this->passedResult(
            'discipline_rules',
            $titleEn,
            $titleAr,
            (string) $rule['severity'],
            $actual,
            $expected,
            'Discipline-specific thresholds and reporting expectations satisfied.',
            'القواعد والمعايير الخاصة بالتخصص العلمي مستوفاة.'
        );
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function disabledResult(string $key, string $titleEn, string $titleAr, array $rule): array
    {
        return [
            'rule_key' => $key,
            'title_en' => $titleEn,
            'title_ar' => $titleAr,
            'enabled' => false,
            'severity' => (string) ($rule['severity'] ?? PolicyTemplateRegistry::SEVERITY_RECOMMENDATION),
            'status' => 'disabled',
            'actual_value' => null,
            'expected_rule' => null,
            'message_en' => 'Rule disabled by journal policy.',
            'message_ar' => 'هذه القاعدة معطّلة في سياسة المجلة.',
            'suggested_action_en' => '',
            'suggested_action_ar' => '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function notApplicableResult(string $key, string $titleEn, string $titleAr, string $severity, string $msgEn, string $msgAr): array
    {
        return [
            'rule_key' => $key,
            'title_en' => $titleEn,
            'title_ar' => $titleAr,
            'enabled' => true,
            'severity' => $severity,
            'status' => 'not_applicable',
            'actual_value' => null,
            'expected_rule' => null,
            'message_en' => $msgEn,
            'message_ar' => $msgAr,
            'suggested_action_en' => '',
            'suggested_action_ar' => '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function passedResult(string $key, string $titleEn, string $titleAr, string $severity, mixed $actual, mixed $expected, string $msgEn, string $msgAr): array
    {
        return [
            'rule_key' => $key,
            'title_en' => $titleEn,
            'title_ar' => $titleAr,
            'enabled' => true,
            'severity' => $severity,
            'status' => 'passed',
            'actual_value' => $actual,
            'expected_rule' => $expected,
            'message_en' => $msgEn,
            'message_ar' => $msgAr,
            'suggested_action_en' => '',
            'suggested_action_ar' => '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function failedResult(
        string $key,
        string $titleEn,
        string $titleAr,
        string $severity,
        mixed $actual,
        mixed $expected,
        string $msgEn,
        string $msgAr,
        string $actionEn,
        string $actionAr
    ): array {
        return [
            'rule_key' => $key,
            'title_en' => $titleEn,
            'title_ar' => $titleAr,
            'enabled' => true,
            'severity' => $severity,
            'status' => 'failed',
            'actual_value' => $actual,
            'expected_rule' => $expected,
            'message_en' => $msgEn,
            'message_ar' => $msgAr,
            'suggested_action_en' => $actionEn,
            'suggested_action_ar' => $actionAr,
        ];
    }
}
