<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes\tasks;

use APP\plugins\generic\referenceChecker\classes\ReportRepository;
use PKP\scheduledTask\ScheduledTask;
use Throwable;

class ReferenceCheckerCleanupTask extends ScheduledTask
{
    public function getName(): string
    {
        return 'ReferenceCheckerCleanupTask';
    }

    protected function executeActions(): bool
    {
        try {
            $repository = new ReportRepository();
            $repository->cleanupExpiredData(1800);
            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
