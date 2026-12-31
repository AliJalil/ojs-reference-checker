<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Modules;

/**
 * Developer SDK facade providing ergonomic constructors & helpers for third-party
 * AuditorInterface module and ProviderAdapterInterface authors.
 */
final class AuditorSdk
{
    public const SDK_VERSION = '1.0.0';

    /**
     * Builds a standardized cross-module finding with normalized severity & confidence.
     *
     * @param array<string, mixed> $evidence
     * @param array<string, mixed> $location
     */
    public static function finding(
        string $moduleId,
        string $code,
        string $severity,
        float|int|string $confidence,
        string $messageEn,
        string $messageAr = '',
        string $suggestedActionEn = '',
        string $suggestedActionAr = '',
        array $evidence = [],
        array $location = []
    ): AuditorFinding {
        $conf = AuditorFinding::normalizeConfidence($confidence);
        return new AuditorFinding(
            moduleId: $moduleId,
            code: $code,
            severity: AuditorFinding::normalizeSeverity($severity),
            confidence: $conf['score'],
            messageEn: $messageEn,
            messageAr: $messageAr,
            titleEn: $code,
            titleAr: $code,
            evidence: $evidence,
            location: $location,
            suggestedActionEn: $suggestedActionEn,
            suggestedActionAr: $suggestedActionAr
        );
    }

    /**
     * Builds a standardized AuditorResult for custom modules with auto-computed severity counts.
     *
     * @param AuditorFinding[] $findings
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $extraData
     */
    public static function result(
        AuditorMetadata $metadata,
        array $findings,
        int $score = 100,
        array $summary = [],
        array $extraData = []
    ): AuditorResult {
        $normSummary = array_merge([
            'findings_count' => count($findings),
        ], $summary);

        $data = array_merge([
            'enabled' => true,
            'module_id' => $metadata->id,
            'version' => $metadata->version,
            'findings' => array_map(static fn(AuditorFinding $f): array => $f->toArray(), $findings),
            'summary' => $normSummary,
        ], $extraData);

        return new AuditorResult(
            metadata: $metadata,
            status: AuditorResult::STATUS_COMPLETED,
            score: max(0, min(100, $score)),
            findings: $findings,
            summary: $normSummary,
            data: $data
        );
    }

    /**
     * Returns SDK capabilities & extension hook documentation for inspection/CLI tools.
     *
     * @return array<string, mixed>
     */
    public static function getCapabilities(): array
    {
        return [
            'sdk_version' => self::SDK_VERSION,
            'interfaces' => [
                AuditorInterface::class,
                ProviderAdapterInterface::class,
            ],
            'hooks' => [
                'ReferenceChecker::registerModules' => 'Receives (AuditorRegistry $registry, array $options)',
                'ReferenceChecker::registerProviders' => 'Receives (ProviderAdapterRegistry $providers, array $options)',
            ],
            'severities' => AuditorFinding::VALID_SEVERITIES,
            'discovery_directory' => 'referenceChecker/custom_modules/',
        ];
    }
}
