# Extensible Modular Auditor Framework & SDK

**SDK Version:** `1.0.0` (`APP\plugins\generic\referenceChecker\services\Modules`)

The OJS Reference Checker architecture separates manuscript extraction/parsing from pluggable audit execution via a dependency-aware `AuditorRegistry` and extensible `ProviderAdapterRegistry`. New audit modules and external metadata providers can be added **without editing `ReferenceAuditPipeline.php` or `AcademicVerifier.php`**.

---

## Architecture Overview

1. **Extraction & Parsing** (`DocumentExtractor`, `ReferenceParser`, `CitationMatcher`): Runs once and populates a shared `AuditContext`.
2. **Dependency & Priority Scheduler** (`AuditorRegistry::resolveExecutionPlan()`):
   - Sorts all registered core and third-party modules via Kahn's topological sort + configurable execution priority (`options['modules'][$id]['priority']`).
   - Detects circular dependencies (`\LogicException`) and skips modules whose required upstream dependencies are missing (`STATUS_SKIPPED_DEPENDENCY`).
3. **Standardized Findings & Results**:
   - Every module returns `AuditorResult` containing normalized `AuditorFinding` objects (`severity`: `blocking | warning | advisory | info`, `confidence`: `0.0..1.0` + `high | medium | low` tier).
   - Pipeline output retains all legacy top-level keys (`references`, `statistical_audit`, `ethics_compliance`, etc.) while adding a unified `modules` envelope (`execution_order`, `registry`, `results`, `custom_modules`, `standardized_findings`).
4. **Automatic Recommendation Escalation**:
   - Custom modules emitting `blocking` findings automatically escalate `summary.recommendation_level` to `high_risk` (`warning` escalates from `ready` to `review_needed`) with zero core pipeline edits.

---

## Creating a Custom Auditor Module

Implement `AuditorInterface` (`referenceChecker/services/Modules/AuditorInterface.php`) using helpers from `AuditorSdk`:

```php
<?php

use APP\plugins\generic\referenceChecker\services\Modules\AuditContext;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorFinding;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorInterface;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorMetadata;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorResult;
use APP\plugins\generic\referenceChecker\services\Modules\AuditorSdk;

class MyCustomAuditor implements AuditorInterface
{
    public function getMetadata(): AuditorMetadata
    {
        return new AuditorMetadata(
            id: 'my_custom_auditor',
            name: 'My Custom Check',
            version: '1.0.0',
            description: 'Custom domain audit.',
            author: 'Your Lab',
            priority: 70,
            dependencies: ['core_reference_verification'],
            reportKey: 'my_custom_report',
            tags: ['custom'],
            defaultEnabled: true,
            configSchema: [
                'enabled' => true,
                'threshold' => 10,
            ]
        );
    }

    public function isEnabled(AuditContext $context): bool
    {
        $cfg = $context->getModuleConfig('my_custom_auditor', $this->getMetadata()->configSchema);
        return !empty($cfg['enabled']);
    }

    public function audit(AuditContext $context): AuditorResult
    {
        $meta = $this->getMetadata();
        $cfg = $context->getModuleConfig($meta->id, $meta->configSchema);
        $findings = [];

        if (count($context->verifiedReferences) < (int) $cfg['threshold']) {
            $findings[] = AuditorSdk::finding(
                $meta->id,
                'below_custom_threshold',
                AuditorFinding::SEVERITY_WARNING,
                0.90,
                'Fewer references than custom module threshold.',
                'عدد المراجع أقل من الحد المخصص.'
            );
        }

        return AuditorSdk::result($meta, $findings, $findings === [] ? 100 : 80);
    }
}
```

---

## Three Ways to Register Third-Party Modules

1. **Drop-in Auto-Discovery Directory**:
   Place `.php` classes implementing `AuditorInterface` inside `referenceChecker/custom_modules/` (or pass `$options['module_directories']`). `AuditorRegistry::discoverFromDirectory()` loads and registers them automatically.
2. **OJS 3.5 Plugin Extension Hooks**:
   From another OJS plugin's `register()` method:
   ```php
   Hook::add('ReferenceChecker::registerModules', function ($hookName, $args) {
       /** @var AuditorRegistry $registry */
       [$registry, $options] = $args;
       $registry->register(new MyCustomAuditor());
       return Hook::CONTINUE;
   });

   Hook::add('ReferenceChecker::registerProviders', function ($hookName, $args) {
       /** @var ProviderAdapterRegistry $providers */
       [$providers, $options] = $args;
       $providers->register(new CustomInstitutionalRepoProvider());
       return Hook::CONTINUE;
   });
   ```
3. **Programmatic Registration / Per-Run Injection**:
   ```php
   $pipeline->registerModule(new MyCustomAuditor());
   $pipeline->registerProviderAdapter(new CustomInstitutionalRepoProvider());
   ```

---

## Independent Module Configuration

Each module reads isolated configuration via `$context->getModuleConfig($moduleId, $defaults)` from `$options['modules'][$moduleId]` or `$effectivePolicy['module_configs'][$moduleId]`, including runtime priority overrides:

```php
$report = $pipeline->run($docxPath, 'paper.docx', [
    'modules' => [
        'custom_reference_auditor' => [
            'enabled' => true,
            'priority' => 62,
            'require_doi_after_year' => 2020,
        ],
        'custom_ethics_auditor' => [
            'enabled' => false,
        ],
    ],
]);
```

---

## Example Modules Included

- `referenceChecker/examples/modules/CustomReferenceAuditor.php`
- `referenceChecker/examples/modules/CustomEthicsAuditor.php`
- `referenceChecker/examples/modules/CustomStatisticalAuditor.php`
- `referenceChecker/examples/modules/CustomJournalPolicyAuditor.php`
- `referenceChecker/examples/providers/CustomInstitutionalRepoProvider.php`
