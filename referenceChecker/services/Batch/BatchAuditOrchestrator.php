<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\services\Batch;

use APP\plugins\generic\referenceChecker\classes\BatchJobRepository;
use APP\plugins\generic\referenceChecker\services\AcademicVerifier;
use APP\plugins\generic\referenceChecker\services\ReferenceAuditPipeline;
use Throwable;

/**
 * Batch Manuscript Auditing Orchestrator.
 *
 * Coordinates non-blocking OJS job dispatch, bounded concurrency execution,
 * shared L1/L2 API caching across batch manuscripts, safe cancellation checkpoints,
 * retry classification, and interrupted job recovery.
 */
class BatchAuditOrchestrator
{
    private BatchJobRepository $batchRepo;

    /** @var array<string, array<string, mixed>> Shared in-run L1 API cache across manuscripts */
    private array $sharedApiCache = [];

    private int $apiCacheHits = 0;
    private int $apiCacheWrites = 0;

    public function __construct(?BatchJobRepository $batchRepo = null)
    {
        $this->batchRepo = $batchRepo ?? new BatchJobRepository();
    }

    public function getRepository(): BatchJobRepository
    {
        return $this->batchRepo;
    }

    /**
     * Processes a batch up to completion or until `maxTicks`, using bounded concurrency slots,
     * a custom file/submission resolver callable (making OJS & offline test execution unified),
     * and a shared API cache across every submission in the batch.
     *
     * @param callable(array<string, mixed>, callable, callable): array<string, mixed> $executor
     *        Receives ($item, $sharedCacheGet, $sharedCacheSet) OR null to run default ReferenceAuditPipeline with `$fileResolver`
     * @param ?callable(array<string, mixed>): array{file_path: string, file_name?: string, report_id?: ?int, options?: array<string, mixed>} $fileResolver
     * @return array<string, mixed> Summary metrics + updated batch snapshot
     */
    public function processBatch(
        int $contextId,
        int $batchId,
        ?callable $fileResolver = null,
        ?callable $httpTransport = null,
        int $maxTicks = 500,
        ?callable $customExecutor = null
    ): array {
        $batch = $this->batchRepo->getBatch($contextId, $batchId, false);
        if ($batch === null) {
            throw new \RuntimeException("Batch #{$batchId} not found in context {$contextId}.");
        }

        $maxConcurrency = max(1, (int) ($batch['max_concurrency'] ?? 2));
        $baseOptions = is_array($batch['options'] ?? null) ? $batch['options'] : [];
        $ticks = 0;
        $processedOrder = [];

        $sharedGet = function (string $key): ?array {
            if (isset($this->sharedApiCache[$key])) {
                $this->apiCacheHits++;
                return $this->sharedApiCache[$key];
            }
            return null;
        };
        $sharedSet = function (string $key, array $data, int $ttl): void {
            $this->sharedApiCache[$key] = $data;
            $this->apiCacheWrites++;
        };

        while ($ticks < $maxTicks) {
            $ticks++;
            $workerToken = 'worker_' . bin2hex(random_bytes(8));
            $claimed = $this->batchRepo->claimNextReadyItems($contextId, $maxConcurrency, $workerToken, $batchId);

            if ($claimed === []) {
                // Stop if there are no queued items or remaining retries scheduled for future
                break;
            }

            foreach ($claimed as $item) {
                $itemId = (int) $item['item_id'];
                if ($this->batchRepo->isCancellationRequested($itemId)) {
                    $this->batchRepo->markItemCancelled($itemId, 'Cancelled safely before starting execution');
                    continue;
                }

                $processedOrder[] = $itemId;
                try {
                    if ($customExecutor !== null) {
                        $this->batchRepo->updateItemProgress($itemId, 25, 'executing_custom_executor', $workerToken);
                        if ($this->batchRepo->isCancellationRequested($itemId)) {
                            $this->batchRepo->markItemCancelled($itemId, 'Cancelled safely at checkpoint');
                            continue;
                        }
                        $res = $customExecutor($item, $sharedGet, $sharedSet, $this->batchRepo, $workerToken);
                        if ($this->batchRepo->isCancellationRequested($itemId)) {
                            $this->batchRepo->markItemCancelled($itemId, 'Cancelled safely before persistence');
                            continue;
                        }
                        $this->batchRepo->markItemCompleted(
                            $itemId,
                            isset($res['report_id']) ? (int) $res['report_id'] : null,
                            isset($res['file_checksum']) ? (string) $res['file_checksum'] : null
                        );
                    } else {
                        if ($fileResolver === null) {
                            throw new \RuntimeException('No submission file resolver provided for batch execution.');
                        }
                        $this->batchRepo->updateItemProgress($itemId, 15, 'resolving_submission_file', $workerToken);
                        $resolved = $fileResolver($item);
                        $filePath = (string) ($resolved['file_path'] ?? '');
                        $fileName = (string) ($resolved['file_name'] ?? $item['file_name'] ?? basename($filePath));
                        $itemOpts = array_merge($baseOptions, is_array($resolved['options'] ?? null) ? $resolved['options'] : [], [
                            'submission_id' => (int) $item['submission_id'],
                            'submission_file_id' => (int) $item['submission_file_id'],
                        ]);

                        if ($filePath === '' || !is_file($filePath)) {
                            throw new \InvalidArgumentException("Submission file missing on storage: {$filePath}");
                        }
                        if ($this->batchRepo->isCancellationRequested($itemId)) {
                            $this->batchRepo->markItemCancelled($itemId, 'Cancelled safely before extraction & verification');
                            continue;
                        }

                        $this->batchRepo->updateItemProgress($itemId, 50, 'auditing_manuscript', $workerToken);
                        $verifier = new AcademicVerifier($itemOpts, $sharedGet, $sharedSet, $httpTransport);
                        $pipeline = new ReferenceAuditPipeline(null, null, null, $verifier);
                        $report = $pipeline->run($filePath, $fileName, $itemOpts);

                        $this->batchRepo->updateItemProgress($itemId, 90, 'finalizing_report', $workerToken);
                        if ($this->batchRepo->isCancellationRequested($itemId)) {
                            $this->batchRepo->markItemCancelled($itemId, 'Cancelled safely before finalizing report');
                            continue;
                        }

                        $this->batchRepo->markItemCompleted(
                            $itemId,
                            isset($resolved['report_id']) ? (int) $resolved['report_id'] : null,
                            isset($report['meta']['file_checksum']) ? (string) $report['meta']['file_checksum'] : null
                        );
                    }
                } catch (Throwable $e) {
                    $retryable = self::isRetryableException($e);
                    $this->batchRepo->recordItemFailure(
                        $itemId,
                        $e->getMessage(),
                        get_class($e),
                        $retryable,
                        ['submission_id' => (int) $item['submission_id']]
                    );
                }
            }
        }

        return [
            'batch' => $this->batchRepo->getBatch($contextId, $batchId, true),
            'processed_item_ids' => $processedOrder,
            'ticks' => $ticks,
            'api_cache_hits' => $this->apiCacheHits,
            'api_cache_writes' => $this->apiCacheWrites,
        ];
    }

    /**
     * Classifies errors into transient/retryable vs permanent/non-retryable.
     */
    public static function isRetryableException(Throwable $e): bool
    {
        if ($e instanceof \InvalidArgumentException) {
            return false;
        }
        $msg = strtolower($e->getMessage());
        foreach (['not found', 'missing on server storage', 'unsupported', 'malformed', 'cancelled'] as $permanentNeedle) {
            if (str_contains($msg, $permanentNeedle)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Dispatches pending ready items into OJS 3.5 Queued Jobs without blocking HTTP requests,
     * honoring `max_concurrency` so workers never flood external databases or DB connections.
     *
     * @param callable(int, int, int, string, array<string, mixed>, int): void $ojsJobDispatcher
     * @return int Number of jobs dispatched in this non-blocking pass
     */
    public function dispatchPendingSlots(
        int $contextId,
        int $maxConcurrency,
        callable $ojsJobDispatcher,
        ?int $batchId = null,
        array $defaultOptions = []
    ): int {
        $workerToken = 'dispatch_' . bin2hex(random_bytes(6));
        // Inspect active workers vs concurrency without locking long-term
        $active = $this->batchRepo->countActiveWorkers($contextId, $batchId);
        $slots = max(0, $maxConcurrency - $active);
        if ($slots === 0) {
            return 0;
        }

        // Claim only to reserve queue slots; actual RunReferenceAuditJob re-uses this lease token or claims safely
        $claimed = $this->batchRepo->claimNextReadyItems($contextId, $maxConcurrency, $workerToken, $batchId);
        $dispatched = 0;
        foreach ($claimed as $item) {
            $batch = !empty($item['batch_id']) ? $this->batchRepo->getBatch($contextId, (int) $item['batch_id'], false) : null;
            $opts = array_merge($defaultOptions, is_array($batch['options'] ?? null) ? $batch['options'] : [], [
                'worker_token' => $workerToken,
                'batch_id' => $item['batch_id'],
            ]);
            try {
                $ojsJobDispatcher(
                    (int) ($item['report_id'] ?? 0),
                    (int) $item['submission_id'],
                    (int) $item['submission_file_id'],
                    (string) ($item['file_name'] ?? ''),
                    $opts,
                    (int) $item['item_id']
                );
                $dispatched++;
            } catch (Throwable $e) {
                $this->batchRepo->recordItemFailure(
                    (int) $item['item_id'],
                    'Queue dispatch failed: ' . $e->getMessage(),
                    get_class($e),
                    true,
                    ['stage' => 'dispatchPendingSlots']
                );
            }
        }
        return $dispatched;
    }

    public function getApiCacheHits(): int
    {
        return $this->apiCacheHits;
    }
}
