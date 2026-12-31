<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Modules;

/**
 * Shared execution context passed sequentially across dependency-ordered AuditorInterface modules.
 */
final class AuditContext
{
    /** @var array<string, AuditorResult> */
    public array $moduleResults = [];

    /** @var array<string, mixed> */
    public array $reportSections = [];

    /** @var array<int, array<string, mixed>> */
    public array $verifiedReferences = [];

    /** @var array<string, mixed> */
    public array $crossRefs = [];

    /** @var array<string, mixed> */
    public array $citationContext = [];

    /** @var array<string, mixed> */
    public array $forensics = [];

    /** @var array<int, string> */
    public array $warnings = [];

    /** @var array<string, mixed> */
    public array $effectivePolicy = [];

    public int $bodyWordCount = 0;

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $extracted
     * @param array<string, mixed> $parsed
     * @param array<string, mixed> $matched
     * @param array<int, array<string, mixed>> $metadataPool
     */
    public function __construct(
        public readonly string $filePath,
        public readonly string $originalFileName,
        public readonly string $format,
        public array $options,
        public array $extracted,
        public array $parsed,
        public array $matched,
        public array $metadataPool = [],
        public ?ProviderAdapterRegistry $providerRegistry = null
    ) {
        $this->warnings = is_array($extracted['warnings'] ?? null) ? $extracted['warnings'] : [];
        $bodyWords = preg_split('/\s+/u', trim(implode(' ', $parsed['body_paragraphs'] ?? [])), -1, PREG_SPLIT_NO_EMPTY);
        $this->bodyWordCount = is_array($bodyWords) ? count($bodyWords) : 0;
    }

    /**
     * Resolves independent module configuration by merging:
     * module configSchema defaults -> journal policy custom module config (if any) -> $options['modules'][$moduleId].
     *
     * @param array<string, mixed> $schemaDefaults
     * @return array<string, mixed>
     */
    public function getModuleConfig(string $moduleId, array $schemaDefaults = []): array
    {
        $fromOptions = is_array($this->options['modules'][$moduleId] ?? null)
            ? $this->options['modules'][$moduleId]
            : [];
        $fromPolicy = is_array($this->effectivePolicy['module_configs'][$moduleId] ?? null)
            ? $this->effectivePolicy['module_configs'][$moduleId]
            : [];

        return array_merge($schemaDefaults, $fromPolicy, $fromOptions);
    }

    public function hasCompleted(string $moduleId): bool
    {
        return isset($this->moduleResults[$moduleId])
            && $this->moduleResults[$moduleId]->status === AuditorResult::STATUS_COMPLETED;
    }

    public function getModuleResult(string $moduleId): ?AuditorResult
    {
        return $this->moduleResults[$moduleId] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getReportSection(string $reportKey): array
    {
        return is_array($this->reportSections[$reportKey] ?? null)
            ? $this->reportSections[$reportKey]
            : [];
    }
}
