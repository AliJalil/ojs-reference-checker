<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\examples\modules;

use APP\plugins\generic\referenceChecker\services\Modules\AuditContext;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorFinding;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorInterface;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorMetadata;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorResult;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorSdk;

/**
 * Example Custom Journal Policy Auditor Module.
 *
 * Demonstrates:
 * - Multi-dependency coordination (`core_policy` + `core_ethics`)
 * - Evaluating specialized editorial rubrics independently of EditorialPolicyEngine
 */
class CustomJournalPolicyAuditor implements AuditorInterface
{
    public function getMetadata(): AuditorMetadata
    {
        return new AuditorMetadata(
            id: 'custom_journal_policy_auditor',
            name: 'Custom Journal Rubric & Special-Issue Gatekeeper',
            version: '1.0.0',
            description: 'Enforces supplementary journal-level rules such as minimum policy compliance score or mandatory Data/Code repository links.',
            author: 'OJS Extension Developer',
            priority: 95,
            dependencies: ['core_policy', 'core_ethics'],
            reportKey: 'custom_journal_policy_audit',
            tags: ['policy', 'governance', 'custom'],
            defaultEnabled: true,
            configSchema: [
                'enabled' => true,
                'min_policy_score' => 75,
                'require_public_code_repo' => false,
            ]
        );
    }

    public function isEnabled(AuditContext $context): bool
    {
        $cfg = $context->getModuleConfig('custom_journal_policy_auditor', $this->getMetadata()->configSchema);
        return !empty($cfg['enabled']);
    }

    public function audit(AuditContext $context): AuditorResult
    {
        $meta = $this->getMetadata();
        $cfg = $context->getModuleConfig($meta->id, $meta->configSchema);
        $minScore = (int) ($cfg['min_policy_score'] ?? 75);

        $corePolicy = $context->getReportSection('editorial_policy');
        $coreScore = (int) ($corePolicy['compliance_score'] ?? 100);
        $findings = [];

        if ($coreScore < $minScore) {
            $findings[] = AuditorSdk::finding(
                $meta->id,
                'custom_policy_score_gate',
                AuditorFinding::SEVERITY_BLOCKING,
                0.96,
                "Core editorial policy score ({$coreScore}%) falls below custom editorial gate ({$minScore}%).",
                "درجة الالتزام بسياسة المجلة ({$coreScore}%) أقل من حد التمرير المخصص ({$minScore}%).",
                'Hold submission for editorial desk review until policy deficiencies are resolved.',
                'تُعلّق إحالة البحث للتحكيم لحين استيفاء بنود سياسة المجلة.',
                ['policy_score' => $coreScore, 'gate_threshold' => $minScore],
                ['context_id' => $context->effectivePolicy['context_id'] ?? 0]
            );
        }

        if (!empty($cfg['require_public_code_repo'])) {
            $fullText = implode("\n", $context->parsed['body_paragraphs'] ?? []);
            if (preg_match('/https?:\/\/(?:github\.com|gitlab\.com|zenodo\.org|figshare\.com)\//i', $fullText) !== 1) {
                $findings[] = AuditorSdk::finding(
                    $meta->id,
                    'missing_public_code_repository',
                    AuditorFinding::SEVERITY_WARNING,
                    0.85,
                    'Special-issue policy expects a public repository link (GitHub/GitLab/Zenodo/Figshare).',
                    'تشترط سياسة العدد الخاص وجود رابط مستودع مفتوح (GitHub/Zenodo/Figshare).',
                    'Request artifact repository URL from submitting authors.',
                    'يُرجى مطالبة المؤلفين بإدراج رابط الشيفرة أو البيانات.',
                    ['checked_hosts' => ['github.com', 'gitlab.com', 'zenodo.org', 'figshare.com']]
                );
            }
        }

        return AuditorSdk::result($meta, $findings, $coreScore, [
            'evaluated_policy_score' => $coreScore,
            'gate_passed' => $findings === [],
        ]);
    }
}
