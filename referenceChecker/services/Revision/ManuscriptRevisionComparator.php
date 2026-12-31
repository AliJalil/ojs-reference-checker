<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Revision;

use APP\plugins\generic\referenceChecker\services\ReferenceAuditPipeline;
use APP\plugins\generic\referenceChecker\services\TextNormalizer;

/**
 * Manuscript Version Comparison and Revision Tracking Engine.
 *
 * Compares two audited manuscript revisions in Arabic and/or English across:
 *   1. Added and removed references
 *   2. Modified bibliographic entries (field-level diff)
 *   3. Added and removed in-text citations (plus resolved/new orphan citations)
 *   4. Changes in manuscript sections (added, removed, renamed, word/hierarchy deltas)
 *   5. Modified tables and figures (captions, numbers, citation status, table/chart metrics)
 *   6. Changes in research declarations & reporting guidelines
 *   7. Previously reported issues resolved in the revision
 *   8. Newly introduced issues in the revision
 *
 * Read-only guarantee: Never modifies any submitted manuscript file.
 */
class ManuscriptRevisionComparator
{
    /**
     * Runs pipeline on both files (if paths are provided) and compares their reports read-only.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function compareFiles(
        string $baseFilePath,
        string $revisedFilePath,
        ReferenceAuditPipeline $pipeline,
        ?string $baseName = null,
        ?string $revisedName = null,
        array $options = []
    ): array {
        $baseOpts = array_merge($options, [
            'version_label' => (string) ($options['base_version_label'] ?? 'v1'),
            'previous_report' => null,
        ]);
        $revOpts = array_merge($options, [
            'version_label' => (string) ($options['revised_version_label'] ?? 'v2'),
            'previous_report' => null,
        ]);

        $baseReport = $pipeline->run($baseFilePath, $baseName ?? basename($baseFilePath), $baseOpts);
        $revisedReport = $pipeline->run($revisedFilePath, $revisedName ?? basename($revisedFilePath), $revOpts);

        return $this->compareReports($baseReport, $revisedReport, $options);
    }

    /**
     * Compares two structured audit reports and generates a bilingual revision tracking report.
     *
     * @param array<string, mixed> $baseReport
     * @param array<string, mixed> $revisedReport
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function compareReports(array $baseReport, array $revisedReport, array $options = []): array
    {
        $baseMeta = is_array($baseReport['meta'] ?? null) ? $baseReport['meta'] : [];
        $revMeta = is_array($revisedReport['meta'] ?? null) ? $revisedReport['meta'] : [];
        $baseSum = is_array($baseReport['summary'] ?? null) ? $baseReport['summary'] : [];
        $revSum = is_array($revisedReport['summary'] ?? null) ? $revisedReport['summary'] : [];

        $baseHash = (string) ($options['base_file_checksum'] ?? $baseMeta['file_checksum'] ?? '');
        $revHash = (string) ($options['revised_file_checksum'] ?? $revMeta['file_checksum'] ?? '');

        $referencesDiff = $this->compareReferences(
            is_array($baseReport['references'] ?? null) ? $baseReport['references'] : [],
            is_array($revisedReport['references'] ?? null) ? $revisedReport['references'] : []
        );

        $citationsDiff = $this->compareCitations($baseReport, $revisedReport, $referencesDiff['matched_pairs']);

        $sectionsDiff = $this->compareSections(
            is_array($baseReport['manuscript_structure'] ?? null) ? $baseReport['manuscript_structure'] : [],
            is_array($revisedReport['manuscript_structure'] ?? null) ? $revisedReport['manuscript_structure'] : []
        );

        $elementsDiff = $this->compareElements(
            is_array($baseReport['cross_references'] ?? null) ? $baseReport['cross_references'] : [],
            is_array($revisedReport['cross_references'] ?? null) ? $revisedReport['cross_references'] : []
        );

        $declarationsDiff = $this->compareDeclarations(
            is_array($baseReport['ethics_compliance'] ?? null) ? $baseReport['ethics_compliance'] : [],
            is_array($revisedReport['ethics_compliance'] ?? null) ? $revisedReport['ethics_compliance'] : []
        );

        $issuesDiff = $this->compareIssues($baseReport, $revisedReport);

        $scoreDeltas = [
            'integrity_score_delta' => (int) ($revSum['integrity_score'] ?? 0) - (int) ($baseSum['integrity_score'] ?? 0),
            'policy_score_delta' => (int) ($revSum['policy_compliance_score'] ?? 100) - (int) ($baseSum['policy_compliance_score'] ?? 100),
            'ethics_score_delta' => (int) ($revSum['ethics_compliance_score'] ?? 100) - (int) ($baseSum['ethics_compliance_score'] ?? 100),
            'structure_score_delta' => (int) ($revSum['structure_completeness_score'] ?? 100) - (int) ($baseSum['structure_completeness_score'] ?? 100),
            'statistics_score_delta' => (int) ($revSum['stat_integrity_score'] ?? 100) - (int) ($baseSum['stat_integrity_score'] ?? 100),
            'abstract_score_delta' => (int) ($revSum['abstract_consistency_score'] ?? 100) - (int) ($baseSum['abstract_consistency_score'] ?? 100),
        ];

        $verdictEn = $issuesDiff['net_issue_delta'] < 0
            ? "Revision improved manuscript quality ({$issuesDiff['resolved_count']} resolved vs {$issuesDiff['new_issues_count']} new issues)."
            : ($issuesDiff['new_issues_count'] > 0
                ? "Revision introduced {$issuesDiff['new_issues_count']} new issue(s) requiring editorial review ({$issuesDiff['resolved_count']} resolved)."
                : "No new editorial issues detected; {$issuesDiff['resolved_count']} previously flagged issue(s) resolved.");

        $verdictAr = $issuesDiff['net_issue_delta'] < 0
            ? "تحسّنت مؤشرات النسخة المنقحة ({$issuesDiff['resolved_count']} ملاحظة مُعالَجة مقابل {$issuesDiff['new_issues_count']} ملاحظة جديدة)."
            : ($issuesDiff['new_issues_count'] > 0
                ? "ظهرت {$issuesDiff['new_issues_count']} ملاحظة جديدة في النسخة المنقحة تستدعي المراجعة (مع معالجة {$issuesDiff['resolved_count']})."
                : "لم تظهر ملاحظات جديدة في النسخة المنقحة (تمت معالجة {$issuesDiff['resolved_count']} ملاحظة سابقة).");

        return [
            'enabled' => true,
            'auto_modification_performed' => false,
            'compared_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'versions' => [
                'base' => [
                    'report_id' => $baseMeta['report_id'] ?? null,
                    'submission_id' => $baseMeta['submission_id'] ?? ($options['submission_id'] ?? null),
                    'submission_file_id' => $options['base_submission_file_id'] ?? ($baseMeta['submission_file_id'] ?? null),
                    'version_label' => (string) ($options['base_version_label'] ?? $baseMeta['version_label'] ?? 'Base'),
                    'file_name' => (string) ($baseMeta['file_name'] ?? ''),
                    'file_checksum' => $baseHash !== '' ? $baseHash : null,
                    'generated_at' => (string) ($baseMeta['generated_at'] ?? ''),
                    'integrity_score' => (int) ($baseSum['integrity_score'] ?? 0),
                    'recommendation_level' => (string) ($baseSum['recommendation_level'] ?? 'review_needed'),
                ],
                'revised' => [
                    'report_id' => $revMeta['report_id'] ?? null,
                    'submission_id' => $revMeta['submission_id'] ?? ($options['submission_id'] ?? null),
                    'submission_file_id' => $options['revised_submission_file_id'] ?? ($revMeta['submission_file_id'] ?? null),
                    'version_label' => (string) ($options['revised_version_label'] ?? $revMeta['version_label'] ?? 'Revised'),
                    'file_name' => (string) ($revMeta['file_name'] ?? ''),
                    'file_checksum' => $revHash !== '' ? $revHash : null,
                    'generated_at' => (string) ($revMeta['generated_at'] ?? ''),
                    'integrity_score' => (int) ($revSum['integrity_score'] ?? 0),
                    'recommendation_level' => (string) ($revSum['recommendation_level'] ?? 'review_needed'),
                ],
                'identical_file_hash' => $baseHash !== '' && $baseHash === $revHash,
            ],
            'score_deltas' => $scoreDeltas,
            'verdict_en' => $verdictEn,
            'verdict_ar' => $verdictAr,
            'references_diff' => [
                'added' => $referencesDiff['added'],
                'removed' => $referencesDiff['removed'],
                'modified' => $referencesDiff['modified'],
                'unchanged_count' => $referencesDiff['unchanged_count'],
            ],
            'citations_diff' => $citationsDiff,
            'sections_diff' => $sectionsDiff,
            'elements_diff' => $elementsDiff,
            'declarations_diff' => $declarationsDiff,
            'issues_diff' => $issuesDiff,
            'summary' => [
                'references_added_count' => count($referencesDiff['added']),
                'references_removed_count' => count($referencesDiff['removed']),
                'references_modified_count' => count($referencesDiff['modified']),
                'citations_added_count' => count($citationsDiff['added']),
                'citations_removed_count' => count($citationsDiff['removed']),
                'sections_changed_count' => count($sectionsDiff['added']) + count($sectionsDiff['removed']) + count($sectionsDiff['modified']),
                'elements_changed_count' => count($elementsDiff['added']) + count($elementsDiff['removed']) + count($elementsDiff['modified']),
                'declarations_changed_count' => count($declarationsDiff['changed']) + count($declarationsDiff['guidelines_added']) + count($declarationsDiff['guidelines_removed']),
                'resolved_issues_count' => $issuesDiff['resolved_count'],
                'new_issues_count' => $issuesDiff['new_issues_count'],
                'persisting_issues_count' => $issuesDiff['persisting_count'],
                'net_issue_delta' => $issuesDiff['net_issue_delta'],
                'integrity_score_delta' => $scoreDeltas['integrity_score_delta'],
            ],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $baseRefs
     * @param array<int, array<string, mixed>> $revRefs
     * @return array{
     *   added: array<int, array<string, mixed>>,
     *   removed: array<int, array<string, mixed>>,
     *   modified: array<int, array<string, mixed>>,
     *   unchanged_count: int,
     *   matched_pairs: array<int, int>
     * }
     */
    private function compareReferences(array $baseRefs, array $revRefs): array
    {
        $usedRev = [];
        $matchedPairs = []; // baseIdx => revIdx
        $modified = [];
        $unchanged = 0;

        // Pass 1: Match by normalized DOI
        foreach ($baseRefs as $bOffset => $bRef) {
            $bDoi = strtolower(trim((string) ($bRef['doi'] ?? $bRef['verification']['discovered_doi'] ?? '')));
            if ($bDoi === '') {
                continue;
            }
            foreach ($revRefs as $rOffset => $rRef) {
                if (isset($usedRev[$rOffset])) {
                    continue;
                }
                $rDoi = strtolower(trim((string) ($rRef['doi'] ?? $rRef['verification']['discovered_doi'] ?? '')));
                if ($rDoi !== '' && $rDoi === $bDoi) {
                    $usedRev[$rOffset] = true;
                    $matchedPairs[$bOffset] = $rOffset;
                    $diff = $this->diffReferenceEntries($bRef, $rRef);
                    if ($diff !== null) {
                        $modified[] = $diff;
                    } else {
                        $unchanged++;
                    }
                    break;
                }
            }
        }

        // Pass 2: Match remaining references by normalized text similarity (AR + EN safe)
        foreach ($baseRefs as $bOffset => $bRef) {
            if (isset($matchedPairs[$bOffset])) {
                continue;
            }
            $bText = $this->normalizeRefTextForCompare((string) ($bRef['raw_text'] ?? ''));
            $bTitle = $this->normalizeRefTextForCompare((string) ($bRef['title'] ?? ''));
            $bestOffset = null;
            $bestScore = 0.0;

            foreach ($revRefs as $rOffset => $rRef) {
                if (isset($usedRev[$rOffset])) {
                    continue;
                }
                $rText = $this->normalizeRefTextForCompare((string) ($rRef['raw_text'] ?? ''));
                $rTitle = $this->normalizeRefTextForCompare((string) ($rRef['title'] ?? ''));

                $simText = ($bText !== '' && $rText !== '') ? TextNormalizer::similarityScore($bText, $rText) : 0.0;
                $simTitle = ($bTitle !== '' && $rTitle !== '') ? TextNormalizer::similarityScore($bTitle, $rTitle) : 0.0;
                $score = max($simText, $simTitle);

                if ($score >= 0.62 && $score > $bestScore) {
                    $bestScore = $score;
                    $bestOffset = $rOffset;
                }
            }

            if ($bestOffset !== null) {
                $usedRev[$bestOffset] = true;
                $matchedPairs[$bOffset] = $bestOffset;
                $diff = $this->diffReferenceEntries($bRef, $revRefs[$bestOffset]);
                if ($diff !== null) {
                    $modified[] = $diff;
                } else {
                    $unchanged++;
                }
            }
        }

        $removed = [];
        foreach ($baseRefs as $bOffset => $bRef) {
            if (!isset($matchedPairs[$bOffset])) {
                $removed[] = [
                    'base_index' => (int) ($bRef['index'] ?? ($bOffset + 1)),
                    'raw_text' => (string) ($bRef['raw_text'] ?? ''),
                    'doi' => $bRef['doi'] ?? null,
                    'year' => $bRef['year'] ?? null,
                    'verification_status' => (string) ($bRef['verification']['verification_status'] ?? 'unverified'),
                ];
            }
        }

        $added = [];
        foreach ($revRefs as $rOffset => $rRef) {
            if (!isset($usedRev[$rOffset])) {
                $added[] = [
                    'revised_index' => (int) ($rRef['index'] ?? ($rOffset + 1)),
                    'raw_text' => (string) ($rRef['raw_text'] ?? ''),
                    'doi' => $rRef['doi'] ?? ($rRef['verification']['discovered_doi'] ?? null),
                    'year' => $rRef['year'] ?? null,
                    'is_cited' => !empty($rRef['is_cited']),
                    'verification_status' => (string) ($rRef['verification']['verification_status'] ?? 'unverified'),
                ];
            }
        }

        return [
            'added' => $added,
            'removed' => $removed,
            'modified' => $modified,
            'unchanged_count' => $unchanged,
            'matched_pairs' => $matchedPairs,
        ];
    }

    /**
     * @param array<string, mixed> $baseRef
     * @param array<string, mixed> $revRef
     * @return array<string, mixed>|null
     */
    private function diffReferenceEntries(array $baseRef, array $revRef): ?array
    {
        $bRaw = trim((string) ($baseRef['raw_text'] ?? ''));
        $rRaw = trim((string) ($revRef['raw_text'] ?? ''));
        $bNorm = $this->normalizeRefTextForCompare($bRaw);
        $rNorm = $this->normalizeRefTextForCompare($rRaw);

        $fieldChanges = [];
        foreach (['title', 'authors', 'year', 'journal', 'volume', 'issue', 'pages', 'doi', 'url'] as $field) {
            $oldVal = $baseRef[$field] ?? '';
            $newVal = $revRef[$field] ?? '';
            if (is_array($oldVal)) {
                $oldVal = implode(', ', $oldVal);
            }
            if (is_array($newVal)) {
                $newVal = implode(', ', $newVal);
            }
            $oldStr = trim((string) $oldVal);
            $newStr = trim((string) $newVal);
            if (mb_strtolower($oldStr, 'UTF-8') !== mb_strtolower($newStr, 'UTF-8')) {
                $fieldChanges[$field] = ['before' => $oldStr, 'after' => $newStr];
            }
        }

        $sim = TextNormalizer::similarityScore($bNorm, $rNorm);
        if ($fieldChanges === [] && $sim >= 0.985) {
            return null;
        }

        return [
            'base_index' => (int) ($baseRef['index'] ?? 0),
            'revised_index' => (int) ($revRef['index'] ?? 0),
            'similarity_pct' => round($sim * 100, 1),
            'before_text' => $bRaw,
            'after_text' => $rRaw,
            'field_changes' => $fieldChanges,
        ];
    }

    /**
     * @param array<string, mixed> $baseReport
     * @param array<string, mixed> $revisedReport
     * @param array<int, int> $matchedRefPairs
     * @return array<string, mixed>
     */
    private function compareCitations(array $baseReport, array $revisedReport, array $matchedRefPairs): array
    {
        $extractOccs = static function (array $rep): array {
            $occs = is_array($rep['citation_context']['occurrences'] ?? null)
                ? $rep['citation_context']['occurrences']
                : [];
            $out = [];
            foreach ($occs as $occ) {
                $label = trim((string) ($occ['citation_text'] ?? $occ['label'] ?? ''));
                $sent = TextNormalizer::normalizeForComparison(mb_strtolower(trim((string) ($occ['sentence'] ?? '')), 'UTF-8'));
                $sig = mb_strtolower($label, 'UTF-8') . '|' . mb_substr($sent, 0, 90, 'UTF-8');
                $out[] = [
                    'sig' => $sig,
                    'citation' => $label,
                    'format' => (string) ($occ['citation_format'] ?? $occ['format'] ?? ''),
                    'section' => (string) ($occ['section_heading'] ?? ''),
                    'sentence' => trim((string) ($occ['sentence'] ?? '')),
                    'reference_index' => $occ['matched_reference_index'] ?? null,
                ];
            }
            return $out;
        };

        $baseOccs = $extractOccs($baseReport);
        $revOccs = $extractOccs($revisedReport);

        $baseSigs = array_column($baseOccs, 'sig');
        $revSigs = array_column($revOccs, 'sig');

        // Also track ref-level citation count deltas if context occurrences were empty
        $added = [];
        $removed = [];
        if ($baseOccs !== [] || $revOccs !== []) {
            $baseCountMap = array_count_values($baseSigs);
            $revCountMap = array_count_values($revSigs);

            $seenAdded = [];
            foreach ($revOccs as $o) {
                $s = $o['sig'];
                $diff = ($revCountMap[$s] ?? 0) - ($baseCountMap[$s] ?? 0);
                if ($diff > 0 && ($seenAdded[$s] ?? 0) < $diff) {
                    $added[] = $o;
                    $seenAdded[$s] = ($seenAdded[$s] ?? 0) + 1;
                }
            }

            $seenRem = [];
            foreach ($baseOccs as $o) {
                $s = $o['sig'];
                $diff = ($baseCountMap[$s] ?? 0) - ($revCountMap[$s] ?? 0);
                if ($diff > 0 && ($seenRem[$s] ?? 0) < $diff) {
                    $removed[] = $o;
                    $seenRem[$s] = ($seenRem[$s] ?? 0) + 1;
                }
            }
        }

        // Compare orphan citations across versions
        $baseOrphans = [];
        foreach (is_array($baseReport['orphan_citations'] ?? null) ? $baseReport['orphan_citations'] : [] as $bo) {
            $k = mb_strtolower(trim((string) ($bo['citation'] ?? '')), 'UTF-8');
            if ($k !== '') {
                $baseOrphans[$k] = $bo;
            }
        }
        $revOrphans = [];
        foreach (is_array($revisedReport['orphan_citations'] ?? null) ? $revisedReport['orphan_citations'] : [] as $ro) {
            $k = mb_strtolower(trim((string) ($ro['citation'] ?? '')), 'UTF-8');
            if ($k !== '') {
                $revOrphans[$k] = $ro;
            }
        }

        $orphansResolved = array_values(array_diff_key($baseOrphans, $revOrphans));
        $orphansIntroduced = array_values(array_diff_key($revOrphans, $baseOrphans));

        return [
            'base_occurrences_count' => count($baseOccs),
            'revised_occurrences_count' => count($revOccs),
            'added' => $added,
            'removed' => $removed,
            'orphans_resolved' => $orphansResolved,
            'orphans_introduced' => $orphansIntroduced,
            'matched_reference_pairs_count' => count($matchedRefPairs),
        ];
    }

    /**
     * @param array<string, mixed> $baseStruct
     * @param array<string, mixed> $revStruct
     * @return array<string, mixed>
     */
    private function compareSections(array $baseStruct, array $revStruct): array
    {
        $normSections = static function (array $struct): array {
            $list = is_array($struct['sections'] ?? null) ? $struct['sections'] : [];
            $out = [];
            foreach ($list as $s) {
                $type = strtolower(trim((string) ($s['canonical_type'] ?? $s['section_type'] ?? 'other')));
                $heading = trim((string) ($s['heading'] ?? ''));
                $normHead = TextNormalizer::normalizeForComparison(mb_strtolower(preg_replace('/^\s*\d+(?:\.\d+)*\.?\s*/u', '', $heading) ?? $heading, 'UTF-8'));
                $key = ($type !== 'other' && $type !== '') ? $type : $normHead;
                if ($key === '') {
                    continue;
                }
                $suffix = 1;
                $uniqKey = $key;
                while (isset($out[$uniqKey])) {
                    $suffix++;
                    $uniqKey = $key . '#' . $suffix;
                }
                $out[$uniqKey] = [
                    'key' => $uniqKey,
                    'canonical_type' => $type,
                    'heading' => $heading,
                    'level' => (int) ($s['level'] ?? 1),
                    'word_count' => (int) ($s['word_count'] ?? 0),
                ];
            }
            return $out;
        };

        $baseMap = $normSections($baseStruct);
        $revMap = $normSections($revStruct);

        $added = [];
        $removed = [];
        $modified = [];

        foreach ($revMap as $k => $rSec) {
            if (!isset($baseMap[$k])) {
                $added[] = $rSec;
                continue;
            }
            $bSec = $baseMap[$k];
            $wordDelta = $rSec['word_count'] - $bSec['word_count'];
            $headingChanged = TextNormalizer::normalizeForComparison(mb_strtolower($bSec['heading'], 'UTF-8'))
                !== TextNormalizer::normalizeForComparison(mb_strtolower($rSec['heading'], 'UTF-8'));
            $levelChanged = $bSec['level'] !== $rSec['level'];
            $significantWordChange = abs($wordDelta) >= max(15, (int) round(max(1, $bSec['word_count']) * 0.15));

            if ($headingChanged || $levelChanged || $significantWordChange) {
                $modified[] = [
                    'section_key' => $k,
                    'canonical_type' => $rSec['canonical_type'],
                    'before_heading' => $bSec['heading'],
                    'after_heading' => $rSec['heading'],
                    'before_words' => $bSec['word_count'],
                    'after_words' => $rSec['word_count'],
                    'word_delta' => $wordDelta,
                    'level_changed' => $levelChanged,
                ];
            }
        }

        foreach ($baseMap as $k => $bSec) {
            if (!isset($revMap[$k])) {
                $removed[] = $bSec;
            }
        }

        $baseOrder = array_keys($baseMap);
        $revOrder = array_keys($revMap);
        $commonBase = array_values(array_intersect($baseOrder, $revOrder));
        $commonRev = array_values(array_intersect($revOrder, $baseOrder));

        return [
            'added' => $added,
            'removed' => $removed,
            'modified' => $modified,
            'order_changed' => $commonBase !== $commonRev,
        ];
    }

    /**
     * @param array<string, mixed> $baseCr
     * @param array<string, mixed> $revCr
     * @return array<string, mixed>
     */
    private function compareElements(array $baseCr, array $revCr): array
    {
        $indexElements = static function (array $cr): array {
            $map = [];
            foreach (is_array($cr['elements'] ?? null) ? $cr['elements'] : [] as $el) {
                $type = (string) ($el['type'] ?? 'other');
                $num = (string) ($el['display_number'] ?? $el['number'] ?? '');
                $k = strtolower($type . ':' . $num);
                if ($k === ':') {
                    continue;
                }
                $map[$k] = [
                    'key' => $k,
                    'type' => $type,
                    'display_number' => $num,
                    'caption' => trim((string) ($el['caption'] ?? '')),
                    'is_cited' => !empty($el['is_cited']),
                    'source_attribution' => (string) ($el['source_attribution'] ?? ''),
                ];
            }
            return $map;
        };

        $baseMap = $indexElements($baseCr);
        $revMap = $indexElements($revCr);

        $added = [];
        $removed = [];
        $modified = [];

        foreach ($revMap as $k => $rEl) {
            if (!isset($baseMap[$k])) {
                $added[] = $rEl;
                continue;
            }
            $bEl = $baseMap[$k];
            $bCap = TextNormalizer::normalizeForComparison(mb_strtolower($bEl['caption'], 'UTF-8'));
            $rCap = TextNormalizer::normalizeForComparison(mb_strtolower($rEl['caption'], 'UTF-8'));
            if ($bCap !== $rCap || $bEl['is_cited'] !== $rEl['is_cited']) {
                $modified[] = [
                    'type' => $rEl['type'],
                    'display_number' => $rEl['display_number'],
                    'before_caption' => $bEl['caption'],
                    'after_caption' => $rEl['caption'],
                    'before_cited' => $bEl['is_cited'],
                    'after_cited' => $rEl['is_cited'],
                ];
            }
        }

        foreach ($baseMap as $k => $bEl) {
            if (!isset($revMap[$k])) {
                $removed[] = $bEl;
            }
        }

        $bTables = (int) ($baseCr['summary']['docx_tables_detected'] ?? 0);
        $rTables = (int) ($revCr['summary']['docx_tables_detected'] ?? 0);
        $bImgs = (int) ($baseCr['summary']['docx_images_detected'] ?? 0);
        $rImgs = (int) ($revCr['summary']['docx_images_detected'] ?? 0);

        return [
            'added' => $added,
            'removed' => $removed,
            'modified' => $modified,
            'docx_tables_delta' => $rTables - $bTables,
            'docx_images_delta' => $rImgs - $bImgs,
        ];
    }

    /**
     * @param array<string, mixed> $baseEthics
     * @param array<string, mixed> $revEthics
     * @return array<string, mixed>
     */
    private function compareDeclarations(array $baseEthics, array $revEthics): array
    {
        $bDecls = is_array($baseEthics['declarations'] ?? null) ? $baseEthics['declarations'] : [];
        $rDecls = is_array($revEthics['declarations'] ?? null) ? $revEthics['declarations'] : [];
        $allKeys = array_values(array_unique(array_merge(array_keys($bDecls), array_keys($rDecls))));

        $changed = [];
        foreach ($allKeys as $declKey) {
            $bItem = is_array($bDecls[$declKey] ?? null) ? $bDecls[$declKey] : [];
            $rItem = is_array($rDecls[$declKey] ?? null) ? $rDecls[$declKey] : [];
            $bStatus = (string) ($bItem['status'] ?? 'not_applicable');
            $rStatus = (string) ($rItem['status'] ?? 'not_applicable');
            $bEv = trim((string) ($bItem['evidence'] ?? ''));
            $rEv = trim((string) ($rItem['evidence'] ?? ''));

            if ($bStatus !== $rStatus || TextNormalizer::normalizeForComparison($bEv) !== TextNormalizer::normalizeForComparison($rEv)) {
                $changed[] = [
                    'declaration' => $declKey,
                    'before_status' => $bStatus,
                    'after_status' => $rStatus,
                    'before_evidence' => $bEv,
                    'after_evidence' => $rEv,
                ];
            }
        }

        $normGuides = static function (array $ethics): array {
            $list = is_array($ethics['guidelines_detected'] ?? null) ? $ethics['guidelines_detected'] : [];
            $out = [];
            foreach ($list as $g) {
                $name = is_array($g) ? (string) ($g['guideline'] ?? '') : (string) $g;
                if ($name !== '') {
                    $out[] = strtoupper(trim($name));
                }
            }
            return array_values(array_unique($out));
        };

        $bGuides = $normGuides($baseEthics);
        $rGuides = $normGuides($revEthics);

        return [
            'changed' => $changed,
            'guidelines_added' => array_values(array_diff($rGuides, $bGuides)),
            'guidelines_removed' => array_values(array_diff($bGuides, $rGuides)),
        ];
    }

    /**
     * @param array<string, mixed> $baseReport
     * @param array<string, mixed> $revisedReport
     * @return array<string, mixed>
     */
    private function compareIssues(array $baseReport, array $revisedReport): array
    {
        $bIssues = $this->collectIssueSignatures($baseReport);
        $rIssues = $this->collectIssueSignatures($revisedReport);

        $resolved = [];
        $persisting = [];
        $new = [];

        foreach ($bIssues as $sig => $issue) {
            if (isset($rIssues[$sig])) {
                $persisting[] = $issue;
            } else {
                $resolved[] = $issue;
            }
        }

        foreach ($rIssues as $sig => $issue) {
            if (!isset($bIssues[$sig])) {
                $new[] = $issue;
            }
        }

        return [
            'resolved_issues' => $resolved,
            'new_issues' => $new,
            'persisting_issues' => $persisting,
            'resolved_count' => count($resolved),
            'new_issues_count' => count($new),
            'persisting_count' => count($persisting),
            'net_issue_delta' => count($new) - count($resolved),
        ];
    }

    /**
     * Collects canonical deduplicated issue signatures across references, orphans, and standardized module findings.
     *
     * @param array<string, mixed> $report
     * @return array<string, array<string, mixed>>
     */
    private function collectIssueSignatures(array $report): array
    {
        $out = [];

        foreach (is_array($report['references'] ?? null) ? $report['references'] : [] as $ref) {
            $ver = is_array($ref['verification'] ?? null) ? $ref['verification'] : [];
            $status = (string) ($ver['verification_status'] ?? 'unverified');
            $refKey = TextNormalizer::normalizeForComparison(mb_strtolower(mb_substr((string) ($ref['title'] ?? $ref['raw_text'] ?? ''), 0, 80, 'UTF-8'), 'UTF-8'));
            if (in_array($status, ['suspicious', 'unverified'], true)) {
                $code = (string) ($ver['reason_code'] ?? $status);
                $sig = "ref:{$code}:{$refKey}";
                $out[$sig] = [
                    'signature' => $sig,
                    'module_id' => 'core_reference_verification',
                    'code' => $code,
                    'severity' => $status === 'suspicious' ? 'blocking' : 'warning',
                    'message_en' => "Reference ({$code}): " . mb_substr((string) ($ref['raw_text'] ?? ''), 0, 110, 'UTF-8'),
                    'message_ar' => "مرجع ({$code}): " . mb_substr((string) ($ref['raw_text'] ?? ''), 0, 110, 'UTF-8'),
                ];
            }
            if (empty($ref['is_cited'])) {
                $sig = "ref_uncited:{$refKey}";
                $out[$sig] = [
                    'signature' => $sig,
                    'module_id' => 'core_reference_verification',
                    'code' => 'uncited_reference',
                    'severity' => 'warning',
                    'message_en' => 'Uncited reference: ' . mb_substr((string) ($ref['raw_text'] ?? ''), 0, 110, 'UTF-8'),
                    'message_ar' => 'مرجع غير مستخدم في المتن: ' . mb_substr((string) ($ref['raw_text'] ?? ''), 0, 110, 'UTF-8'),
                ];
            }
        }

        foreach (is_array($report['orphan_citations'] ?? null) ? $report['orphan_citations'] : [] as $orp) {
            $cit = mb_strtolower(trim((string) ($orp['citation'] ?? '')), 'UTF-8');
            if ($cit !== '') {
                $sig = "orphan:{$cit}";
                $out[$sig] = [
                    'signature' => $sig,
                    'module_id' => 'citation_matcher',
                    'code' => 'orphan_citation',
                    'severity' => 'warning',
                    'message_en' => "Orphan in-text citation: {$cit}",
                    'message_ar' => "استشهاد يتيم بلا مقابل: {$cit}",
                ];
            }
        }

        $stdFindings = is_array($report['modules']['standardized_findings'] ?? null)
            ? $report['modules']['standardized_findings']
            : [];
        foreach ($stdFindings as $f) {
            $modId = (string) ($f['module_id'] ?? 'module');
            if ($modId === 'core_revision_tracking') {
                continue;
            }
            $code = (string) ($f['code'] ?? 'issue');
            $sev = (string) ($f['severity'] ?? 'warning');
            if ($sev === 'info') {
                continue;
            }
            $msgKey = TextNormalizer::normalizeForComparison(mb_strtolower(mb_substr((string) ($f['message_en'] ?? ''), 0, 90, 'UTF-8'), 'UTF-8'));
            $sig = "{$modId}:{$code}:{$msgKey}";
            $out[$sig] = [
                'signature' => $sig,
                'module_id' => $modId,
                'code' => $code,
                'severity' => $sev,
                'message_en' => (string) ($f['message_en'] ?? ''),
                'message_ar' => (string) ($f['message_ar'] ?? $f['message_en'] ?? ''),
            ];
        }

        return $out;
    }

    private function normalizeRefTextForCompare(string $text): string
    {
        $clean = preg_replace('/^\s*(?:\[\d+\]|\(\d+\)|\d+[\.\)])\s*/u', '', trim($text)) ?? trim($text);
        return TextNormalizer::normalizeForComparison(mb_strtolower($clean, 'UTF-8'));
    }
}
