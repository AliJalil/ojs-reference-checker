<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Modules;

/**
 * Standardized execution result returned by every registered AuditorInterface module.
 */
final class AuditorResult
{
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_DISABLED = 'disabled';
    public const STATUS_SKIPPED_DEPENDENCY = 'skipped_dependency';
    public const STATUS_ERROR = 'error';

    /**
     * @param array<int, AuditorFinding|array<string, mixed>> $findings
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly AuditorMetadata $metadata,
        public readonly string $status,
        public readonly int $score = 100,
        public readonly array $findings = [],
        public readonly array $summary = [],
        public readonly array $data = [],
        public readonly int $durationMs = 0,
        public readonly string $error = ''
    ) {
    }

    public static function disabled(AuditorMetadata $meta): self
    {
        return new self($meta, self::STATUS_DISABLED, 100, [], ['enabled' => false], ['enabled' => false]);
    }

    /**
     * @param string[] $missingDependencies
     */
    public static function skippedDependency(AuditorMetadata $meta, array $missingDependencies): self
    {
        return new self(
            $meta,
            self::STATUS_SKIPPED_DEPENDENCY,
            100,
            [],
            ['enabled' => false, 'missing_dependencies' => $missingDependencies],
            ['enabled' => false, 'missing_dependencies' => $missingDependencies]
        );
    }

    public static function failed(AuditorMetadata $meta, string $errorMessage, int $durationMs = 0): self
    {
        return new self(
            $meta,
            self::STATUS_ERROR,
            100,
            [],
            ['error' => $errorMessage],
            ['enabled' => true, 'error' => $errorMessage],
            $durationMs,
            $errorMessage
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function normalizedFindings(): array
    {
        $out = [];
        foreach ($this->findings as $f) {
            if ($f instanceof AuditorFinding) {
                $out[] = $f->toArray();
            } elseif (is_array($f)) {
                $finding = new AuditorFinding(
                    (string) ($f['module_id'] ?? $this->metadata->id),
                    (string) ($f['code'] ?? 'finding'),
                    (string) ($f['severity'] ?? AuditorFinding::SEVERITY_ADVISORY),
                    $f['confidence'] ?? 0.75,
                    (string) ($f['message_en'] ?? $f['message'] ?? ''),
                    (string) ($f['message_ar'] ?? ''),
                    (string) ($f['title_en'] ?? $f['title'] ?? ''),
                    (string) ($f['title_ar'] ?? ''),
                    is_array($f['evidence'] ?? null) ? $f['evidence'] : [],
                    is_array($f['location'] ?? null) ? $f['location'] : [],
                    (string) ($f['suggested_action_en'] ?? $f['suggested_action'] ?? ''),
                    (string) ($f['suggested_action_ar'] ?? '')
                );
                $out[] = $finding->toArray();
            }
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $normFindings = $this->normalizedFindings();
        $counts = [
            AuditorFinding::SEVERITY_BLOCKING => 0,
            AuditorFinding::SEVERITY_WARNING => 0,
            AuditorFinding::SEVERITY_ADVISORY => 0,
            AuditorFinding::SEVERITY_INFO => 0,
        ];
        foreach ($normFindings as $f) {
            $sev = (string) ($f['severity'] ?? AuditorFinding::SEVERITY_INFO);
            if (isset($counts[$sev])) {
                $counts[$sev]++;
            }
        }

        return [
            'module_id' => $this->metadata->id,
            'name' => $this->metadata->name,
            'version' => $this->metadata->version,
            'report_key' => $this->metadata->resolvedReportKey(),
            'is_core' => $this->metadata->isCore,
            'status' => $this->status,
            'enabled' => $this->status !== self::STATUS_DISABLED && $this->status !== self::STATUS_SKIPPED_DEPENDENCY,
            'score' => max(0, min(100, $this->score)),
            'counts_by_severity' => $counts,
            'findings_count' => count($normFindings),
            'findings' => $normFindings,
            'summary' => $this->summary,
            'data' => $this->data,
            'duration_ms' => $this->durationMs,
            'error' => $this->error,
        ];
    }
}
