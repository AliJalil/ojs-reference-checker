<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\examples\providers;

use APP\plugins\generic\referenceChecker\services\Modules\ProviderAdapterInterface;

/**
 * Example external metadata ProviderAdapterInterface for institutional, regional,
 * or national citation repositories. Plugs directly into AcademicVerifier without
 * modifying core verification pipelines.
 */
class CustomInstitutionalRepoProvider implements ProviderAdapterInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $localIndex;

    /**
     * @param array<string, array<string, mixed>> $localIndex Optional in-memory catalog for local index or testing
     */
    public function __construct(array $localIndex = [])
    {
        $this->localIndex = $localIndex;
    }

    public function getProviderId(): string
    {
        return 'custom_institutional_repo';
    }

    public function getLabel(): string
    {
        return 'Custom Institutional Repository';
    }

    public function getReliabilityWeight(): float
    {
        return 0.88;
    }

    public function supportsReference(array $reference): bool
    {
        return trim((string) ($reference['title'] ?? $reference['doi'] ?? '')) !== '';
    }

    public function lookup(array $reference, array $options = []): ?array
    {
        $doi = strtolower(trim((string) ($reference['doi'] ?? '')));
        if ($doi !== '' && isset($this->localIndex['doi:' . $doi])) {
            return $this->localIndex['doi:' . $doi];
        }

        $title = mb_strtolower(trim((string) ($reference['title'] ?? '')), 'UTF-8');
        foreach ($this->localIndex as $record) {
            $candTitle = mb_strtolower(trim((string) ($record['title'] ?? '')), 'UTF-8');
            if ($candTitle !== '' && $title !== '' && (str_contains($candTitle, $title) || str_contains($title, $candTitle))) {
                return $record;
            }
        }

        return null;
    }
}
