<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Modules;

/**
 * Registry of external ProviderAdapterInterface extensions attached to AcademicVerifier.
 */
final class ProviderAdapterRegistry
{
    /** @var array<string, ProviderAdapterInterface> */
    private array $adapters = [];

    public function register(ProviderAdapterInterface $adapter): self
    {
        $this->adapters[$adapter->getProviderId()] = $adapter;
        return $this;
    }

    public function unregister(string $providerId): self
    {
        unset($this->adapters[$providerId]);
        return $this;
    }

    public function get(string $providerId): ?ProviderAdapterInterface
    {
        return $this->adapters[$providerId] ?? null;
    }

    /**
     * @return array<string, ProviderAdapterInterface>
     */
    public function all(): array
    {
        return $this->adapters;
    }

    public function count(): int
    {
        return count($this->adapters);
    }
}
