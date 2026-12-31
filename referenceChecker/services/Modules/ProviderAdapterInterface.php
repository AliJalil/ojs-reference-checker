<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Modules;

/**
 * Extension point contract for third-party external bibliographic metadata providers
 * (institutional repositories, national citation databases, local registries, etc.).
 */
interface ProviderAdapterInterface
{
    /**
     * Unique stable machine identifier (e.g. 'custom_open_repo', 'national_index').
     */
    public function getProviderId(): string;

    /**
     * Human-readable provider display name shown in matched_source & provenance logs.
     */
    public function getLabel(): string;

    /**
     * Source reliability weight [0.10..1.00] used by ReferenceIntelligenceEngine.
     */
    public function getReliabilityWeight(): float;

    /**
     * Returns true if this provider should be queried for the given parsed reference.
     *
     * @param array<string, mixed> $reference
     */
    public function supportsReference(array $reference): bool;

    /**
     * Queries the external provider and returns a normalized bibliographic record candidate
     * or null when no matching record exists or the endpoint is temporarily unreachable.
     *
     * Normalized keys (optional):
     * - title (string)
     * - authors (string[])
     * - year (?int)
     * - venue (string)
     * - volume (string)
     * - issue (string)
     * - pages (string)
     * - doi (?string)
     * - url (?string)
     * - publisher (string)
     * - abstract (?string)
     * - is_retracted (bool)
     * - editorial_notices (array<string, mixed>)
     * - http_status (int)
     * - error (string)
     *
     * @param array<string, mixed> $reference
     * @param array<string, mixed> $options
     * @return array<string, mixed>|null
     */
    public function lookup(array $reference, array $options = []): ?array;
}
