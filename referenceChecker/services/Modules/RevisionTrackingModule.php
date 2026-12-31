<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Modules;

use APP\plugins\generic\referenceChecker\services\Revision\ManuscriptRevisionComparator;

/**
 * Modular Auditor implementation integrating Manuscript Version Comparison &
 * Revision Tracking directly into the AuditorRegistry pipeline when a prior
 * submission revision report (`$options['previous_report']`) is available.
 */
final class RevisionTrackingModule implements AuditorInterface
{
    private ManuscriptRevisionComparator $comparator;

    public function __construct(?ManuscriptRevisionComparator $comparator = null)
    {
        $this->comparator = $comparator ?? new ManuscriptRevisionComparator();
    }

    public function getMetadata(): AuditorMetadata
    {
        return new AuditorMetadata(
            id: 'core_revision_tracking',
            name: 'Manuscript Version Comparison & Revision Tracker',
            version: '1.0.0',
            description: 'Compares revised manuscript versions against prior OJS submission reports across references, citations, sections, elements, declarations, and issue resolution.',
            author: 'OJS Reference Checker Core',
            priority: 95,
            dependencies: ['core_reference_verification', 'core_policy'],
            reportKey: 'revision_comparison',
            tags: ['revisions', 'versioning', 'diff'],
            defaultEnabled: true,
            configSchema: [
                'enabled' => true,
            ],
            isCore: true
        );
    }

    public function isEnabled(AuditContext $context): bool
    {
        $cfg = $context->getModuleConfig('core_revision_tracking', $this->getMetadata()->configSchema);
        return !empty($cfg['enabled']) && is_array($context->options['previous_report'] ?? null);
    }

    public function audit(AuditContext $context): AuditorResult
    {
        $meta = $this->getMetadata();
        /** @var array<string, mixed> $previousReport */
        $previousReport = $context->options['previous_report'];

        $revisedSnapshot = [
            'meta' => [
                'file_name' => $context->originalFileName,
                'file_checksum' => $context->options['file_checksum'] ?? (is_file($context->filePath) ? (@hash_file('sha256', $context->filePath) ?: null) : null),
                'submission_id' => $context->options['submission_id'] ?? null,
                'submission_file_id' => $context->options['submission_file_id'] ?? null,
                'version_label' => $context->options['version_label'] ?? 'Revised',
                'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ],
            'references' => $context->verifiedReferences,
            'orphan_citations' => $context->matched['orphan_citations'] ?? [],
            'citation_context' => $context->citationContext,
            'cross_references' => $context->crossRefs,
            'ethics_compliance' => $context->getReportSection('ethics_compliance'),
            'manuscript_structure' => $context->getReportSection('manuscript_structure'),
            'statistical_audit' => $context->getReportSection('statistical_audit'),
            'abstract_consistency' => $context->getReportSection('abstract_consistency'),
            'editorial_policy' => $context->getReportSection('editorial_policy'),
            'modules' => [
                'standardized_findings' => $this->collectFindingsSoFar($context),
            ],
            'summary' => [
                'integrity_score' => (int) ($context->options['computed_integrity_score'] ?? 0),
                'recommendation_level' => (string) ($context->options['recommendation_level'] ?? 'review_needed'),
                'policy_compliance_score' => (int) ($context->getReportSection('editorial_policy')['compliance_score'] ?? 100),
                'ethics_compliance_score' => (int) ($context->getReportSection('ethics_compliance')['summary']['compliance_score'] ?? 100),
                'structure_completeness_score' => (int) ($context->getReportSection('manuscript_structure')['summary']['completeness_score'] ?? 100),
                'stat_integrity_score' => (int) ($context->getReportSection('statistical_audit')['summary']['statistical_integrity_score'] ?? 100),
                'abstract_consistency_score' => (int) ($context->getReportSection('abstract_consistency')['summary']['consistency_score'] ?? 100),
            ],
        ];

        $comparison = $this->comparator->compareReports($previousReport, $revisedSnapshot, [
            'submission_id' => $context->options['submission_id'] ?? null,
            'base_submission_file_id' => $context->options['previous_submission_file_id'] ?? null,
            'revised_submission_file_id' => $context->options['submission_file_id'] ?? null,
            'base_file_checksum' => $previousReport['meta']['file_checksum'] ?? null,
            'revised_file_checksum' => $revisedSnapshot['meta']['file_checksum'] ?? null,
            'base_version_label' => $context->options['previous_version_label'] ?? 'Previous',
            'revised_version_label' => $context->options['version_label'] ?? 'Current',
        ]);

        $findings = [];
        $newCount = (int) ($comparison['summary']['new_issues_count'] ?? 0);
        if ($newCount > 0) {
            $findings[] = AuditorSdk::finding(
                $meta->id,
                'revision_introduced_new_issues',
                AuditorFinding::SEVERITY_WARNING,
                0.90,
                "Revised version introduced {$newCount} new issue(s) compared to prior submission.",
                "أضافت النسخة المنقحة {$newCount} ملاحظة جديدة مقارنة بالنسخة السابقة.",
                'Review newly introduced issues in the Revision Comparison report.',
                'يُرجى مراجعة الملاحظات الجديدة في تبويب مقارنة النسخ.',
                ['new_issues_count' => $newCount, 'resolved_count' => $comparison['summary']['resolved_issues_count'] ?? 0]
            );
        }

        return new AuditorResult(
            metadata: $meta,
            status: AuditorResult::STATUS_COMPLETED,
            score: 100,
            findings: $findings,
            summary: $comparison['summary'],
            data: $comparison
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function collectFindingsSoFar(AuditContext $context): array
    {
        $out = [];
        foreach ($context->moduleResults as $res) {
            foreach ($res->normalizedFindings() as $f) {
                $out[] = $f;
            }
        }
        return $out;
    }
}
