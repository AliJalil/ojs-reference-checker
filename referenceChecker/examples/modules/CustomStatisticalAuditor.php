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
 * Example Custom Statistical Auditor Module.
 *
 * Demonstrates:
 * - Depending on `core_statistics`
 * - Enforcing custom quantitative checks (e.g. minimum sample threshold or Bayesian BayesFactor / VIF reporting)
 */
class CustomStatisticalAuditor implements AuditorInterface
{
    public function getMetadata(): AuditorMetadata
    {
        return new AuditorMetadata(
            id: 'custom_statistical_auditor',
            name: 'Custom Statistical Power & Minimum Sample Auditor',
            version: '1.0.0',
            description: 'Checks extracted sample sizes and regression diagnostics against custom statistical thresholds.',
            author: 'OJS Extension Developer',
            priority: 67,
            dependencies: ['core_statistics'],
            reportKey: 'custom_statistical_audit',
            tags: ['statistics', 'sample_size', 'regression'],
            defaultEnabled: true,
            configSchema: [
                'enabled' => true,
                'min_sample_size' => 30,
                'require_power_analysis_below_n' => 50,
            ]
        );
    }

    public function isEnabled(AuditContext $context): bool
    {
        $cfg = $context->getModuleConfig('custom_statistical_auditor', $this->getMetadata()->configSchema);
        return !empty($cfg['enabled']) && $context->hasCompleted('core_statistics');
    }

    public function audit(AuditContext $context): AuditorResult
    {
        $meta = $this->getMetadata();
        $cfg = $context->getModuleConfig($meta->id, $meta->configSchema);
        $minN = max(1, (int) ($cfg['min_sample_size'] ?? 30));

        $coreStats = $context->getReportSection('statistical_audit');
        $sampleEntries = is_array($coreStats['reported_measures']['sample_sizes'] ?? null)
            ? $coreStats['reported_measures']['sample_sizes']
            : [];

        $findings = [];
        $observedSamples = [];
        foreach ($sampleEntries as $entry) {
            if (is_array($entry) && isset($entry['value'])) {
                $observedSamples[] = (int) $entry['value'];
            }
        }

        foreach ($observedSamples as $n) {
            if ($n > 0 && $n < $minN) {
                $findings[] = AuditorSdk::finding(
                    $meta->id,
                    'small_sample_threshold_notice',
                    AuditorFinding::SEVERITY_WARNING,
                    0.80,
                    "Reported sample size n={$n} is below configured custom minimum ({$minN}).",
                    "حجم العينة المبلّغ عنه (n={$n}) أقل من الحد المخصص ({$minN}).",
                    'Confirm statistical power calculation justifies this sample size.',
                    'يُرجى إرفاق مبرر القوة الإحصائية لاختيار حجم العينة.',
                    ['observed_n' => $n, 'min_required_n' => $minN],
                    ['module_dependency' => 'core_statistics']
                );
                break;
            }
        }

        return AuditorSdk::result($meta, $findings, max(0, 100 - (count($findings) * 15)), [
            'samples_inspected' => $observedSamples,
        ]);
    }
}
