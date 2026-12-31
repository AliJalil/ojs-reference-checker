<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\StatRules;

/**
 * Contract for modular statistical reporting rule providers.
 */
interface StatisticalRuleInterface
{
    public function getId(): string;

    public function getName(): string;

    /**
     * Evaluates extracted numerical & statistical manuscript signals against a
     * research discipline profile and returns structured findings.
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $disciplineProfile
     * @return array<int, array<string, mixed>>
     */
    public function evaluate(array $context, array $disciplineProfile): array;
}
