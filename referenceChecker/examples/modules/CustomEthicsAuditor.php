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
 * Example Custom Ethics Auditor Module.
 *
 * Demonstrates:
 * - Depending on `core_ethics`
 * - Enforcing journal/community ethical prerequisites (e.g. OSF/PROSPERO preregistration or AI disclosure)
 */
class CustomEthicsAuditor implements AuditorInterface
{
    public function getMetadata(): AuditorMetadata
    {
        return new AuditorMetadata(
            id: 'custom_ethics_auditor',
            name: 'Custom Preregistration & AI Disclosure Ethics Auditor',
            version: '1.1.0',
            description: 'Checks manuscripts for configurable preregistration identifiers and generative-AI disclosure statements.',
            author: 'OJS Extension Developer',
            priority: 66,
            dependencies: ['core_ethics'],
            reportKey: 'custom_ethics_audit',
            tags: ['ethics', 'ai_disclosure', 'preregistration'],
            defaultEnabled: true,
            configSchema: [
                'enabled' => true,
                'require_ai_disclosure' => true,
                'require_preregistration' => false,
            ]
        );
    }

    public function isEnabled(AuditContext $context): bool
    {
        $cfg = $context->getModuleConfig('custom_ethics_auditor', $this->getMetadata()->configSchema);
        return !empty($cfg['enabled']);
    }

    public function audit(AuditContext $context): AuditorResult
    {
        $meta = $this->getMetadata();
        $cfg = $context->getModuleConfig($meta->id, $meta->configSchema);

        $fullText = implode("\n", array_merge(
            $context->parsed['body_paragraphs'] ?? [],
            array_map(static fn(array $p): string => (string) ($p['text'] ?? ''), $context->parsed['post_reference_items'] ?? [])
        ));

        $findings = [];
        if (!empty($cfg['require_ai_disclosure'])) {
            $hasAiDisclosure = preg_match('/\b(generative ai|large language model|chatgpt|ai tools?|الذكاء الاصطناعي التوليدي)\b/ui', $fullText) === 1;
            if (!$hasAiDisclosure) {
                $findings[] = AuditorSdk::finding(
                    $meta->id,
                    'missing_ai_use_disclosure',
                    AuditorFinding::SEVERITY_ADVISORY,
                    0.88,
                    'No explicit generative-AI usage or non-usage disclosure statement was detected.',
                    'لم يُرصد إفصاح صريح حول استخدام أو عدم استخدام أدوات الذكاء الاصطناعي التوليدي.',
                    'Ask authors to include a standard AI-tool disclosure declaration.',
                    'يُوصى بمطالبة المؤلفين بإدراج بند إفصاح عن أدوات الذكاء الاصطناعي.',
                    ['checked_regex' => 'ai_disclosure'],
                    ['scope' => 'manuscript']
                );
            }
        }

        if (!empty($cfg['require_preregistration'])) {
            $hasPrereg = preg_match('/\b(OSF\.io|PROSPERO|CRD4\d{7}|AsPredicted|ClinicalTrials\.gov|NCT\d{8})\b/i', $fullText) === 1;
            if (!$hasPrereg) {
                $findings[] = AuditorSdk::finding(
                    $meta->id,
                    'missing_study_preregistration',
                    AuditorFinding::SEVERITY_WARNING,
                    0.84,
                    'Study preregistration identifier (e.g., OSF, PROSPERO, NCT) was not found.',
                    'لم يتم العثور على معرف تسجيل مسبق للدراسة (مثل PROSPERO أو OSF أو NCT).',
                    'Verify whether this study design required prior public protocol registration.',
                    'يُرجى التحقق من وجود تسجيل مسبق لبروتوكول الدراسة.',
                    ['core_ethics_status' => $context->getReportSection('ethics_compliance')['status'] ?? 'unknown'],
                    ['scope' => 'methods_or_declarations']
                );
            }
        }

        return AuditorSdk::result($meta, $findings, max(0, 100 - (count($findings) * 12)));
    }
}
