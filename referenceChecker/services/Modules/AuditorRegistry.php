<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Modules;

/**
 * Central Modular Auditor Registry & Dependency-Aware Execution Scheduler.
 *
 * Allows built-in and third-party audit modules to be registered manually,
 * discovered from a filesystem directory, or injected via OJS hooks without
 * editing ReferenceAuditPipeline.php.
 */
final class AuditorRegistry
{
    /** @var array<string, AuditorInterface> */
    private array $modules = [];

    public function register(AuditorInterface $auditor): self
    {
        $id = trim($auditor->getMetadata()->id);
        if ($id === '') {
            throw new \InvalidArgumentException('Auditor module ID cannot be empty.');
        }
        $this->modules[$id] = $auditor;
        return $this;
    }

    public function unregister(string $moduleId): self
    {
        unset($this->modules[$moduleId]);
        return $this;
    }

    public function has(string $moduleId): bool
    {
        return isset($this->modules[$moduleId]);
    }

    public function get(string $moduleId): ?AuditorInterface
    {
        return $this->modules[$moduleId] ?? null;
    }

    /**
     * @return array<string, AuditorInterface>
     */
    public function all(): array
    {
        return $this->modules;
    }

    /**
     * Discovers and registers concrete AuditorInterface classes declared in *.php files
     * inside `$directory` (supports PSR-0/PSR-4 files and standalone plugin module files).
     *
     * @return string[] Registered module IDs discovered from `$directory`
     */
    public function discoverFromDirectory(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $files = glob(rtrim($directory, '/') . '/*.php') ?: [];
        sort($files);
        $beforeClasses = get_declared_classes();

        foreach ($files as $file) {
            if (is_file($file) && is_readable($file)) {
                require_once $file;
            }
        }

        $afterClasses = get_declared_classes();
        $newClasses = array_diff($afterClasses, $beforeClasses);
        $discoveredIds = [];

        foreach ($newClasses as $cls) {
            if (!is_subclass_of($cls, AuditorInterface::class)) {
                continue;
            }
            $ref = new \ReflectionClass($cls);
            if ($ref->isAbstract() || !$ref->isInstantiable()) {
                continue;
            }
            $ctor = $ref->getConstructor();
            if ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0) {
                continue;
            }
            $instance = $ref->newInstance();
            $this->register($instance);
            $discoveredIds[] = $instance->getMetadata()->id;
        }

        return $discoveredIds;
    }

    /**
     * Resolves execution order using Kahn's topological sort + configurable priority ordering.
     *
     * - Respects `$options['modules'][$id]['priority']` overrides
     * - Throws `\LogicException` on cyclic dependency graphs
     * - Flags modules with missing (unregistered) dependencies instead of crashing execution
     *
     * @param array<string, mixed> $options
     * @return array{
     *   ordered: array<int, array{auditor: AuditorInterface, priority: int}>,
     *   missing_dependencies: array<string, string[]>
     * }
     */
    public function resolveExecutionPlan(array $options = []): array
    {
        $priorityOf = function (AuditorInterface $a) use ($options): int {
            $meta = $a->getMetadata();
            if (isset($options['modules'][$meta->id]['priority'])) {
                return (int) $options['modules'][$meta->id]['priority'];
            }
            return $meta->priority;
        };

        $missingDeps = [];
        $eligible = [];
        foreach ($this->modules as $id => $auditor) {
            $missing = [];
            foreach ($auditor->getMetadata()->dependencies as $dep) {
                if (!isset($this->modules[$dep])) {
                    $missing[] = $dep;
                }
            }
            if ($missing !== []) {
                $missingDeps[$id] = $missing;
                continue;
            }
            $eligible[$id] = $auditor;
        }

        // Propagate missing dependency closure cleanly
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($eligible as $id => $auditor) {
                foreach ($auditor->getMetadata()->dependencies as $dep) {
                    if (isset($missingDeps[$dep])) {
                        $missingDeps[$id] = array_values(array_unique([$dep, ...$missingDeps[$dep]]));
                        unset($eligible[$id]);
                        $changed = true;
                        break;
                    }
                }
            }
        }

        // Build DAG edges (dependency -> dependents)
        $inDegree = [];
        $dependents = [];
        foreach ($eligible as $id => $auditor) {
            $deps = array_values(array_unique($auditor->getMetadata()->dependencies));
            $inDegree[$id] = count($deps);
            foreach ($deps as $dep) {
                $dependents[$dep][] = $id;
            }
        }

        // Priority-ordered Kahn's topological sort
        $ready = [];
        foreach ($inDegree as $id => $deg) {
            if ($deg === 0) {
                $ready[] = $id;
            }
        }

        $sortReady = function (array &$ids) use ($eligible, $priorityOf): void {
            usort($ids, static function (string $a, string $b) use ($eligible, $priorityOf): int {
                $pa = $priorityOf($eligible[$a]);
                $pb = $priorityOf($eligible[$b]);
                if ($pa !== $pb) {
                    return $pa <=> $pb;
                }
                return strcmp($a, $b);
            });
        };

        $ordered = [];
        while ($ready !== []) {
            $sortReady($ready);
            $currentId = array_shift($ready);
            $auditor = $eligible[$currentId];
            $ordered[] = [
                'auditor' => $auditor,
                'priority' => $priorityOf($auditor),
            ];

            foreach ($dependents[$currentId] ?? [] as $nextId) {
                $inDegree[$nextId]--;
                if ($inDegree[$nextId] === 0) {
                    $ready[] = $nextId;
                }
            }
        }

        if (count($ordered) !== count($eligible)) {
            $cyclicIds = [];
            foreach ($inDegree as $id => $deg) {
                if ($deg > 0) {
                    $cyclicIds[] = $id;
                }
            }
            throw new \LogicException('Circular dependency detected among audit modules: ' . implode(', ', $cyclicIds));
        }

        return [
            'ordered' => $ordered,
            'missing_dependencies' => $missingDeps,
        ];
    }

    /**
     * Executes all registered modules in resolved order against `$context`,
     * populating `$context->moduleResults`, `$context->reportSections`, and standardized output.
     *
     * @return array{
     *   execution_order: array<int, array<string, mixed>>,
     *   registry: array<int, array<string, mixed>>,
     *   results: array<string, array<string, mixed>>,
     *   custom_modules: array<string, array<string, mixed>>,
     *   standardized_findings: array<int, array<string, mixed>>
     * }
     */
    public function executeAll(AuditContext $context): array
    {
        $plan = $this->resolveExecutionPlan($context->options);
        $executionOrder = [];
        $registryCatalog = [];
        $resultsPayload = [];
        $customModules = [];
        $allFindings = [];

        // Record skipped modules due to missing upstream dependencies first
        foreach ($plan['missing_dependencies'] as $id => $missing) {
            $auditor = $this->modules[$id];
            $meta = $auditor->getMetadata();
            $res = AuditorResult::skippedDependency($meta, $missing);
            $context->moduleResults[$id] = $res;
            $resArr = $res->toArray();
            $resultsPayload[$id] = $resArr;
            $registryCatalog[] = $meta->toArray();
            $executionOrder[] = [
                'module_id' => $id,
                'version' => $meta->version,
                'priority' => $meta->priority,
                'status' => AuditorResult::STATUS_SKIPPED_DEPENDENCY,
                'duration_ms' => 0,
            ];
            if (!$meta->isCore) {
                $customModules[$id] = $resArr;
            }
        }

        foreach ($plan['ordered'] as $entry) {
            /** @var AuditorInterface $auditor */
            $auditor = $entry['auditor'];
            $priority = (int) $entry['priority'];
            $meta = $auditor->getMetadata();
            $registryCatalog[] = $meta->toArray($priority);

            $t0 = microtime(true);
            try {
                if (!$auditor->isEnabled($context)) {
                    $result = AuditorResult::disabled($meta);
                } else {
                    $rawResult = $auditor->audit($context);
                    $elapsedMs = (int) round((microtime(true) - $t0) * 1000);
                    $result = new AuditorResult(
                        $meta,
                        $rawResult->status,
                        $rawResult->score,
                        $rawResult->findings,
                        $rawResult->summary,
                        $rawResult->data,
                        $rawResult->durationMs > 0 ? $rawResult->durationMs : $elapsedMs,
                        $rawResult->error
                    );
                }
            } catch (\Throwable $e) {
                $elapsedMs = (int) round((microtime(true) - $t0) * 1000);
                $result = AuditorResult::failed($meta, $e->getMessage(), $elapsedMs);
            }

            $context->moduleResults[$meta->id] = $result;
            $reportKey = $meta->resolvedReportKey();
            if ($result->data !== []) {
                $context->reportSections[$reportKey] = $result->data;
            }

            $resArr = $result->toArray();
            $resultsPayload[$meta->id] = $resArr;
            $executionOrder[] = [
                'module_id' => $meta->id,
                'version' => $meta->version,
                'priority' => $priority,
                'status' => $result->status,
                'duration_ms' => $result->durationMs,
            ];

            if (!$meta->isCore) {
                $customModules[$meta->id] = $resArr;
            }

            foreach ($resArr['findings'] as $finding) {
                $allFindings[] = $finding;
            }
        }

        usort($allFindings, static function (array $a, array $b): int {
            $ra = AuditorFinding::severityRank((string) ($a['severity'] ?? 'info'));
            $rb = AuditorFinding::severityRank((string) ($b['severity'] ?? 'info'));
            if ($ra !== $rb) {
                return $rb <=> $ra;
            }
            return ($b['confidence'] ?? 0.0) <=> ($a['confidence'] ?? 0.0);
        });

        return [
            'execution_order' => $executionOrder,
            'registry' => $registryCatalog,
            'results' => $resultsPayload,
            'custom_modules' => $customModules,
            'standardized_findings' => $allFindings,
        ];
    }
}
