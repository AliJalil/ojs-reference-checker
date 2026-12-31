<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes\tasks;

use APP\plugins\generic\referenceChecker\classes\BatchJobRepository;
use APP\plugins\generic\referenceChecker\classes\jobs\RunReferenceAuditJob;
use APP\plugins\generic\referenceChecker\classes\ReportRepository;
use APP\plugins\generic\referenceChecker\services\Batch\BatchAuditOrchestrator;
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

            $batchRepo = new BatchJobRepository();
            $recovered = $batchRepo->recoverInterruptedJobs(300);
            if ($recovered['requeued'] !== [] && function_exists('dispatch')) {
                $orchestrator = new BatchAuditOrchestrator($batchRepo);
                $byContext = [];
                foreach ($recovered['requeued'] as $itemId) {
                    $item = $batchRepo->getItem($itemId);
                    if ($item) {
                        $byContext[(int) $item['context_id']] = true;
                    }
                }
                foreach (array_keys($byContext) as $ctxId) {
                    $orchestrator->dispatchPendingSlots(
                        $ctxId,
                        2,
                        static function (int $repId, int $subId, int $fileId, string $name, array $opts, int $nextItemId): void {
                            dispatch(new RunReferenceAuditJob($repId, $subId, $fileId, $name, $opts, $nextItemId));
                        },
                        null,
                        ['context_id' => $ctxId]
                    );
                }
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
