<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\EthicsRules;

/**
 * Contract for modular research ethics and publication compliance rule providers.
 */
interface EthicsRuleInterface
{
    public function getId(): string;

    public function getName(): string;

    /**
     * Evaluates extracted ethics declarations, disclosures, cross-section signals,
     * and reporting guideline cues against the resolved policy & discipline profile.
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $policyProfile
     * @return array<int, array<string, mixed>>
     */
    public function evaluate(array $context, array $policyProfile): array;
}
