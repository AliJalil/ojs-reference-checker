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
 * Example Custom Reference Auditor Module.
 *
 * Demonstrates:
 * - Depending on `core_reference_verification`
 * - Reading independent module settings (`$options['modules']['custom_reference_auditor']`)
 * - Flagging blocked/deprecated reference domains or missing DOIs for recent works
 */
class CustomReferenceAuditor implements AuditorInterface
{
    public function getMetadata(): AuditorMetadata
    {
        return new AuditorMetadata(
            id: 'custom_reference_auditor',
            name: 'Custom Reference Domain & Recent DOI Auditor',
            version: '1.0.0',
            description: 'Flags references pointing to configurable restricted domains and recent articles missing DOIs.',
            author: 'OJS Extension Developer',
            priority: 65,
            dependencies: ['core_reference_verification'],
            reportKey: 'custom_reference_audit',
            tags: ['references', 'doi', 'custom'],
            defaultEnabled: true,
            configSchema: [
                'enabled' => true,
                'require_doi_after_year' => 2018,
                'blocked_domains' => ['predatory-example.invalid', 'scribd.com'],
                'severity' => AuditorFinding::SEVERITY_WARNING,
            ]
        );
    }

    public function isEnabled(AuditContext $context): bool
    {
        $cfg = $context->getModuleConfig('custom_reference_auditor', $this->getMetadata()->configSchema);
        return !empty($cfg['enabled']);
    }

    public function audit(AuditContext $context): AuditorResult
    {
        $meta = $this->getMetadata();
        $cfg = $context->getModuleConfig($meta->id, $meta->configSchema);
        $cutoffYear = (int) ($cfg['require_doi_after_year'] ?? 2018);
        $blockedDomains = is_array($cfg['blocked_domains'] ?? null) ? $cfg['blocked_domains'] : [];
        $severity = (string) ($cfg['severity'] ?? AuditorFinding::SEVERITY_WARNING);

        $findings = [];
        foreach ($context->verifiedReferences as $ref) {
            if (!empty($ref['is_duplicate'])) {
                continue;
            }
            $idx = (int) ($ref['index'] ?? 0);
            $url = strtolower((string) ($ref['url'] ?? ''));
            foreach ($blockedDomains as $domain) {
                $dom = strtolower(trim((string) $domain));
                if ($dom !== '' && $url !== '' && str_contains($url, $dom)) {
                    $findings[] = AuditorSdk::finding(
                        $meta->id,
                        'restricted_reference_domain',
                        AuditorFinding::SEVERITY_BLOCKING,
                        0.95,
                        "Reference #{$idx} links to restricted domain '{$dom}'.",
                        "المرجع #{$idx} يشير إلى نطاق غير معتمد '{$dom}'.",
                        'Verify academic legitimacy or replace with an authoritative publisher DOI.',
                        'يُرجى التحقق من موثوقية المصدر أو استبداله برابط DOI رسمي.',
                        ['domain' => $dom, 'url' => $url],
                        ['reference_index' => $idx]
                    );
                }
            }

            $year = isset($ref['year']) ? (int) $ref['year'] : null;
            $hasDoi = !empty($ref['doi']) || !empty($ref['verification']['discovered_doi']);
            if ($year !== null && $year >= $cutoffYear && !$hasDoi) {
                $findings[] = AuditorSdk::finding(
                    $meta->id,
                    'recent_reference_missing_doi',
                    $severity,
                    0.82,
                    "Reference #{$idx} ({$year}) is missing a DOI identifier.",
                    "المرجع #{$idx} ({$year}) يفتقد إلى معرف DOI رغم حداثة نشره.",
                    'Append the Crossref/DataCite DOI if available.',
                    'يُوصى بإضافة رابط DOI الرسمي لهذا المرجع.',
                    ['year' => $year, 'cutoff' => $cutoffYear],
                    ['reference_index' => $idx]
                );
            }
        }

        $score = max(0, 100 - (count($findings) * 10));
        return AuditorSdk::result($meta, $findings, $score, [
            'checked_references' => count($context->verifiedReferences),
        ]);
    }
}
