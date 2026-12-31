<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Modules;

/**
 * Immutable metadata descriptor for an editorial audit module.
 */
final class AuditorMetadata
{
    /**
     * @param string[] $dependencies Module IDs that must execute before this module
     * @param string[] $tags Functional tags (e.g. 'citations', 'ethics', 'statistics', 'custom')
     * @param array<string, mixed> $configSchema Independent default configuration schema for this module
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $version = '1.0.0',
        public readonly string $description = '',
        public readonly string $author = 'Third-Party Developer',
        public readonly int $priority = 50,
        public readonly array $dependencies = [],
        public readonly string $reportKey = '',
        public readonly array $tags = [],
        public readonly bool $defaultEnabled = true,
        public readonly array $configSchema = [],
        public readonly bool $isCore = false
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(?int $effectivePriority = null): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'version' => $this->version,
            'description' => $this->description,
            'author' => $this->author,
            'priority' => $effectivePriority ?? $this->priority,
            'dependencies' => $this->dependencies,
            'report_key' => $this->resolvedReportKey(),
            'tags' => $this->tags,
            'default_enabled' => $this->defaultEnabled,
            'config_schema' => $this->configSchema,
            'is_core' => $this->isCore,
        ];
    }

    public function resolvedReportKey(): string
    {
        return $this->reportKey !== '' ? $this->reportKey : $this->id;
    }
}
