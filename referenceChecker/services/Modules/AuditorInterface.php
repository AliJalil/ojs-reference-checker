<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Modules;

/**
 * Common interface implemented by all built-in and third-party audit modules.
 */
interface AuditorInterface
{
    public function getMetadata(): AuditorMetadata;

    /**
     * Determines whether this module should run for the active submission and options.
     */
    public function isEnabled(AuditContext $context): bool;

    /**
     * Executes module logic against the shared AuditContext and returns a standardized AuditorResult.
     */
    public function audit(AuditContext $context): AuditorResult;
}
