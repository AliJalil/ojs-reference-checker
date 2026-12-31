<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes;

use APP\plugins\generic\referenceChecker\classes\migration\ReferenceCheckerMigration;
use APP\plugins\generic\referenceChecker\services\SecurityGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Durable multi-submission Batch Job & Queue Repository.
 *
 * Manages prioritized submission queues, distributed worker leases (preventing duplicate
 * execution), fine-grained per-submission progress, safe cancellation checkpoints,
 * retry backoff schedules, interrupted worker recovery, and structured failure diagnostics.
 *
 * Supports OJS Illuminate DB (with batched writes and selective projections) as well as
 * in-memory storage for high-speed unit, concurrency, recovery, and load testing.
 */
class BatchJobRepository
{
    public const BATCHES_TABLE = 'reference_checker_batches';
    public const ITEMS_TABLE = 'reference_checker_batch_items';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_RETRY_SCHEDULED = 'retry_scheduled';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_INTERRUPTED = 'interrupted';

    public const ACTIVE_STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_PROCESSING,
        self::STATUS_RETRY_SCHEDULED,
    ];

    public const TERMINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
        self::STATUS_INTERRUPTED,
    ];

    private bool $inMemory;
    private static bool $tablesVerified = false;
    private int $nextBatchId = 1;
    private int $nextItemId = 1;

    /** @var array<int, array<string, mixed>> */
    private array $memoryBatches = [];

    /** @var array<int, array<string, mixed>> */
    private array $memoryItems = [];

    public function __construct(bool $inMemory = false)
    {
        $this->inMemory = $inMemory;
    }

    public static function normalizePriority(int|string $priority): int
    {
        if (is_string($priority) && !is_numeric($priority)) {
            return match (strtolower(trim($priority))) {
                'urgent', 'critical' => 95,
                'high' => 75,
                'low' => 25,
                default => 50,
            };
        }
        return max(1, min(100, (int) $priority));
    }

    public static function buildDedupKey(int $contextId, int $submissionId, int $submissionFileId, ?string $checksum = null): string
    {
        $parts = [$contextId, $submissionId, $submissionFileId, trim((string) ($checksum ?? ''))];
        return hash('sha256', implode(':', $parts));
    }

    /**
     * Creates a batch and bulk-enqueues items while strictly preventing active duplicates.
     *
     * @param array<int, array<string, mixed>> $rawItems Each: ['submission_id'=>int, 'submission_file_id'=>?int, 'file_name'=>?string, 'file_checksum'=>?string, 'priority'=>?int|string]
     * @param array<string, mixed> $config
     * @return array<string, mixed> Created batch record with enrolled items & skipped duplicate info
     */
    public function createBatch(int $contextId, array $rawItems, array $config = []): array
    {
        if ($contextId <= 0) {
            throw new \InvalidArgumentException("Invalid journal context_id ({$contextId}).");
        }

        $now = (string) ($config['now'] ?? gmdate('Y-m-d H:i:s'));
        $batchPriority = self::normalizePriority($config['priority'] ?? 50);
        $maxConcurrency = max(1, min(16, (int) ($config['max_concurrency'] ?? 2)));
        $maxRetries = max(0, min(5, (int) ($config['max_retries'] ?? 2)));
        $backoffSec = max(1, min(600, (int) ($config['retry_backoff_seconds'] ?? 30)));
        $allowDuplicates = !empty($config['allow_duplicates']);
        $batchName = trim((string) ($config['batch_name'] ?? ('Batch Audit ' . $now)));
        $createdBy = isset($config['created_by_user_id']) ? (int) $config['created_by_user_id'] : null;
        $optionsJson = json_encode($config['options'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        // Deduplicate payload items and compute dedup_keys in memory first
        $candidates = [];
        $seenInPayload = [];
        $skippedDuplicates = 0;

        foreach ($rawItems as $row) {
            $subId = (int) ($row['submission_id'] ?? 0);
            if ($subId <= 0) {
                continue;
            }
            $fileId = max(0, (int) ($row['submission_file_id'] ?? 0));
            $checksum = isset($row['file_checksum']) && is_string($row['file_checksum']) && $row['file_checksum'] !== ''
                ? trim($row['file_checksum'])
                : null;
            $dedupKey = self::buildDedupKey($contextId, $subId, $fileId, $checksum);

            if (!$allowDuplicates && isset($seenInPayload[$dedupKey])) {
                $skippedDuplicates++;
                continue;
            }
            $seenInPayload[$dedupKey] = true;

            $candidates[] = [
                'submission_id' => $subId,
                'submission_file_id' => $fileId,
                'file_name' => mb_substr(trim((string) ($row['file_name'] ?? '')), 0, 512, 'UTF-8'),
                'file_checksum' => $checksum,
                'dedup_key' => $dedupKey,
                'report_id' => isset($row['report_id']) ? (int) $row['report_id'] : null,
                'priority' => self::normalizePriority($row['priority'] ?? $batchPriority),
                'max_attempts' => max(1, (int) ($row['max_attempts'] ?? ($maxRetries + 1))),
            ];
        }

        // Single query check against currently active queue items to prevent duplicate execution
        $existingActiveKeys = [];
        if (!$allowDuplicates && $candidates !== []) {
            $dedupKeys = array_column($candidates, 'dedup_key');
            $existingActiveKeys = $this->findActiveDedupKeys($contextId, $dedupKeys);
        }

        $toInsert = [];
        foreach ($candidates as $cand) {
            if (!$allowDuplicates && isset($existingActiveKeys[$cand['dedup_key']])) {
                $skippedDuplicates++;
                continue;
            }
            $toInsert[] = $cand;
        }

        $batchStatus = $toInsert === [] ? self::STATUS_COMPLETED : self::STATUS_QUEUED;

        if ($this->inMemory) {
            $batchId = $this->nextBatchId++;
            $batch = [
                'batch_id' => $batchId,
                'context_id' => $contextId,
                'batch_name' => $batchName,
                'status' => $batchStatus,
                'priority' => $batchPriority,
                'max_concurrency' => $maxConcurrency,
                'max_retries' => $maxRetries,
                'retry_backoff_seconds' => $backoffSec,
                'total_items' => count($toInsert),
                'completed_items' => 0,
                'failed_items' => 0,
                'cancelled_items' => 0,
                'skipped_duplicates' => $skippedDuplicates,
                'cancel_requested' => false,
                'created_by_user_id' => $createdBy,
                'options' => is_array($config['options'] ?? null) ? $config['options'] : [],
                'started_at' => null,
                'finished_at' => $toInsert === [] ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $this->memoryBatches[$batchId] = $batch;

            $enrolledItems = [];
            foreach ($toInsert as $c) {
                $itemId = $this->nextItemId++;
                $item = [
                    'item_id' => $itemId,
                    'batch_id' => $batchId,
                    'context_id' => $contextId,
                    'submission_id' => $c['submission_id'],
                    'submission_file_id' => $c['submission_file_id'],
                    'file_name' => $c['file_name'],
                    'file_checksum' => $c['file_checksum'],
                    'dedup_key' => $c['dedup_key'],
                    'report_id' => $c['report_id'],
                    'status' => self::STATUS_QUEUED,
                    'priority' => $c['priority'],
                    'progress_pct' => 0,
                    'current_stage' => 'queued',
                    'attempts' => 0,
                    'max_attempts' => $c['max_attempts'],
                    'next_retry_at' => null,
                    'worker_token' => null,
                    'heartbeat_at' => null,
                    'cancel_requested' => false,
                    'last_error' => null,
                    'failure_diagnostics' => [],
                    'started_at' => null,
                    'finished_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $this->memoryItems[$itemId] = $item;
                $enrolledItems[] = $item;
            }

            $batch['items'] = $enrolledItems;
            return $batch;
        }

        $this->ensureTablesExist();
        $batchId = DB::transaction(static function () use (
            $contextId,
            $batchName,
            $batchStatus,
            $batchPriority,
            $maxConcurrency,
            $maxRetries,
            $backoffSec,
            $toInsert,
            $skippedDuplicates,
            $createdBy,
            $optionsJson,
            $now
        ): int {
            $id = (int) DB::table(self::BATCHES_TABLE)->insertGetId([
                'context_id' => $contextId,
                'batch_name' => mb_substr($batchName, 0, 190, 'UTF-8'),
                'status' => $batchStatus,
                'priority' => $batchPriority,
                'max_concurrency' => $maxConcurrency,
                'max_retries' => $maxRetries,
                'retry_backoff_seconds' => $backoffSec,
                'total_items' => count($toInsert),
                'completed_items' => 0,
                'failed_items' => 0,
                'cancelled_items' => 0,
                'skipped_duplicates' => $skippedDuplicates,
                'cancel_requested' => 0,
                'created_by_user_id' => $createdBy,
                'options_json' => $optionsJson,
                'started_at' => null,
                'finished_at' => $toInsert === [] ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ], 'batch_id');

            $rowsToInsert = [];
            foreach ($toInsert as $c) {
                $rowsToInsert[] = [
                    'batch_id' => $id,
                    'context_id' => $contextId,
                    'submission_id' => $c['submission_id'],
                    'submission_file_id' => $c['submission_file_id'],
                    'file_name' => $c['file_name'],
                    'file_checksum' => $c['file_checksum'],
                    'dedup_key' => $c['dedup_key'],
                    'report_id' => $c['report_id'],
                    'status' => self::STATUS_QUEUED,
                    'priority' => $c['priority'],
                    'progress_pct' => 0,
                    'current_stage' => 'queued',
                    'attempts' => 0,
                    'max_attempts' => $c['max_attempts'],
                    'next_retry_at' => null,
                    'worker_token' => null,
                    'heartbeat_at' => null,
                    'cancel_requested' => 0,
                    'last_error' => null,
                    'failure_diagnostics_json' => '[]',
                    'started_at' => null,
                    'finished_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rowsToInsert, 200) as $chunk) {
                DB::table(self::ITEMS_TABLE)->insert($chunk);
            }

            return $id;
        });

        return $this->getBatch($contextId, $batchId, true) ?? ['batch_id' => $batchId, 'items' => []];
    }

    /**
     * Enqueues a single queued audit item cleanly linked to duplicate-prevention & progress tracking.
     *
     * @return array<string, mixed>
     */
    public function enqueueSingleItem(
        int $contextId,
        int $submissionId,
        int $submissionFileId,
        string $fileName,
        ?string $fileChecksum,
        int $reportId,
        ?int $userId = null,
        int|string $priority = 60,
        int $maxRetries = 2
    ): array {
        return $this->createBatch($contextId, [[
            'submission_id' => $submissionId,
            'submission_file_id' => $submissionFileId,
            'file_name' => $fileName,
            'file_checksum' => $fileChecksum,
            'report_id' => $reportId,
            'priority' => $priority,
        ]], [
            'batch_name' => "Submission #{$submissionId} Audit",
            'priority' => $priority,
            'max_concurrency' => 1,
            'max_retries' => $maxRetries,
            'created_by_user_id' => $userId,
            'allow_duplicates' => false,
        ]);
    }

    /**
     * Atomically claims an exclusive worker lease on a specific item. Returns false if another
     * worker already holds the lease or the item is cancelled/terminal.
     */
    public function acquireWorkerLease(int $itemId, string $workerToken, ?string $now = null): bool
    {
        $ts = $now ?? gmdate('Y-m-d H:i:s');
        if ($this->inMemory) {
            if (!isset($this->memoryItems[$itemId])) {
                return false;
            }
            $item = &$this->memoryItems[$itemId];
            if (!in_array($item['status'], [self::STATUS_QUEUED, self::STATUS_RETRY_SCHEDULED], true)
                || $item['worker_token'] !== null
                || !empty($item['cancel_requested'])
            ) {
                return false;
            }
            $item['status'] = self::STATUS_PROCESSING;
            $item['worker_token'] = $workerToken;
            $item['heartbeat_at'] = $ts;
            $item['attempts']++;
            $item['started_at'] = $item['started_at'] ?? $ts;
            $item['progress_pct'] = max(5, (int) $item['progress_pct']);
            $item['current_stage'] = 'claimed';
            $item['updated_at'] = $ts;
            if (!empty($item['batch_id']) && isset($this->memoryBatches[$item['batch_id']])) {
                $b = &$this->memoryBatches[$item['batch_id']];
                if ($b['status'] === self::STATUS_QUEUED) {
                    $b['status'] = 'running';
                    $b['started_at'] = $b['started_at'] ?? $ts;
                    $b['updated_at'] = $ts;
                }
            }
            return true;
        }

        $ts = SecurityGuard::sanitizeUtcTimestamp($now);
        $this->ensureTablesExist();
        $affected = DB::table(self::ITEMS_TABLE)
            ->where('item_id', $itemId)
            ->whereIn('status', [self::STATUS_QUEUED, self::STATUS_RETRY_SCHEDULED])
            ->whereNull('worker_token')
            ->where('cancel_requested', 0)
            ->update([
                'status' => self::STATUS_PROCESSING,
                'worker_token' => $workerToken,
                'heartbeat_at' => $ts,
                'attempts' => DB::raw('attempts + 1'),
                'progress_pct' => 5,
                'current_stage' => 'claimed',
                'updated_at' => $ts,
            ]);

        if ($affected > 0) {
            DB::table(self::ITEMS_TABLE)
                ->where('item_id', $itemId)
                ->whereNull('started_at')
                ->update(['started_at' => $ts]);
            $item = $this->getItem($itemId);
            if ($item && !empty($item['batch_id'])) {
                DB::table(self::BATCHES_TABLE)
                    ->where('batch_id', (int) $item['batch_id'])
                    ->where('status', self::STATUS_QUEUED)
                    ->update([
                        'status' => 'running',
                        'updated_at' => $ts,
                    ]);
                DB::table(self::BATCHES_TABLE)
                    ->where('batch_id', (int) $item['batch_id'])
                    ->whereNull('started_at')
                    ->update(['started_at' => $ts]);
            }
            return true;
        }
        return false;
    }

    /**
     * Claims up to available concurrency slots of highest-priority due items for `$contextId`
     * (and optionally scoped to `$batchId`).
     *
     * @return array<int, array<string, mixed>>
     */
    public function claimNextReadyItems(
        int $contextId,
        int $maxConcurrency,
        string $workerToken,
        ?int $batchId = null,
        ?string $now = null
    ): array {
        $ts = $now ?? gmdate('Y-m-d H:i:s');
        $activeCount = $this->countActiveWorkers($contextId, $batchId);
        $slots = max(0, $maxConcurrency - $activeCount);
        if ($slots === 0) {
            return [];
        }

        $candidates = $this->listDueCandidates($contextId, $slots * 2, $batchId, $ts);
        $claimed = [];
        foreach ($candidates as $cand) {
            if (count($claimed) >= $slots) {
                break;
            }
            if ($this->acquireWorkerLease((int) $cand['item_id'], $workerToken, $ts)) {
                $fresh = $this->getItem((int) $cand['item_id']);
                if ($fresh !== null) {
                    $claimed[] = $fresh;
                }
            }
        }
        return $claimed;
    }

    public function updateItemProgress(int $itemId, int $progressPct, string $stage, ?string $workerToken = null, ?string $now = null): void
    {
        $ts = $now ?? gmdate('Y-m-d H:i:s');
        $pct = max(0, min(100, $progressPct));

        if ($this->inMemory) {
            if (!isset($this->memoryItems[$itemId])) {
                return;
            }
            $item = &$this->memoryItems[$itemId];
            if ($workerToken !== null && $item['worker_token'] !== $workerToken) {
                return;
            }
            $item['progress_pct'] = $pct;
            $item['current_stage'] = $stage;
            $item['heartbeat_at'] = $ts;
            $item['updated_at'] = $ts;
            return;
        }

        $this->ensureTablesExist();
        $q = DB::table(self::ITEMS_TABLE)->where('item_id', $itemId);
        if ($workerToken !== null) {
            $q->where('worker_token', $workerToken);
        }
        $q->update([
            'progress_pct' => $pct,
            'current_stage' => mb_substr($stage, 0, 64, 'UTF-8'),
            'heartbeat_at' => $ts,
            'updated_at' => $ts,
        ]);
    }

    public function isCancellationRequested(int $itemId): bool
    {
        if ($this->inMemory) {
            $item = $this->memoryItems[$itemId] ?? null;
            if (!$item) {
                return false;
            }
            if (!empty($item['cancel_requested']) || $item['status'] === self::STATUS_CANCELLED) {
                return true;
            }
            $batch = !empty($item['batch_id']) ? ($this->memoryBatches[$item['batch_id']] ?? null) : null;
            return $batch !== null && !empty($batch['cancel_requested']);
        }

        $this->ensureTablesExist();
        $item = DB::table(self::ITEMS_TABLE)->select(['batch_id', 'status', 'cancel_requested'])->where('item_id', $itemId)->first();
        if (!$item) {
            return false;
        }
        if ((int) $item->cancel_requested === 1 || $item->status === self::STATUS_CANCELLED) {
            return true;
        }
        if ($item->batch_id !== null) {
            $bCancel = DB::table(self::BATCHES_TABLE)->where('batch_id', (int) $item->batch_id)->value('cancel_requested');
            return (int) $bCancel === 1;
        }
        return false;
    }

    public function markItemCompleted(int $itemId, ?int $reportId = null, ?string $checksum = null, ?string $now = null): void
    {
        $ts = $now ?? gmdate('Y-m-d H:i:s');
        $batchId = null;

        if ($this->inMemory) {
            if (!isset($this->memoryItems[$itemId])) {
                return;
            }
            $item = &$this->memoryItems[$itemId];
            $batchId = $item['batch_id'];
            $item['status'] = self::STATUS_COMPLETED;
            $item['progress_pct'] = 100;
            $item['current_stage'] = 'done';
            $item['worker_token'] = null;
            $item['report_id'] = $reportId ?? $item['report_id'];
            if ($checksum !== null && $checksum !== '') {
                $item['file_checksum'] = $checksum;
            }
            $item['finished_at'] = $ts;
            $item['updated_at'] = $ts;
        } else {
            $this->ensureTablesExist();
            $existing = $this->getItem($itemId);
            $batchId = $existing['batch_id'] ?? null;
            $upd = [
                'status' => self::STATUS_COMPLETED,
                'progress_pct' => 100,
                'current_stage' => 'done',
                'worker_token' => null,
                'finished_at' => $ts,
                'updated_at' => $ts,
            ];
            if ($reportId !== null) {
                $upd['report_id'] = $reportId;
            }
            if ($checksum !== null && $checksum !== '') {
                $upd['file_checksum'] = $checksum;
            }
            DB::table(self::ITEMS_TABLE)->where('item_id', $itemId)->update($upd);
        }

        if ($batchId !== null) {
            $this->recomputeBatchState((int) $batchId, $ts);
        }
    }

    public function markItemCancelled(int $itemId, string $reason = 'Cancelled safely by editorial user', ?string $now = null): void
    {
        $ts = $now ?? gmdate('Y-m-d H:i:s');
        $batchId = null;

        if ($this->inMemory) {
            if (!isset($this->memoryItems[$itemId])) {
                return;
            }
            $item = &$this->memoryItems[$itemId];
            if ($item['status'] === self::STATUS_COMPLETED) {
                return;
            }
            $batchId = $item['batch_id'];
            $item['status'] = self::STATUS_CANCELLED;
            $item['cancel_requested'] = true;
            $item['worker_token'] = null;
            $item['current_stage'] = 'cancelled';
            $item['last_error'] = $reason;
            $item['finished_at'] = $ts;
            $item['updated_at'] = $ts;
        } else {
            $this->ensureTablesExist();
            $existing = $this->getItem($itemId);
            if (!$existing || $existing['status'] === self::STATUS_COMPLETED) {
                return;
            }
            $batchId = $existing['batch_id'] ?? null;
            DB::table(self::ITEMS_TABLE)
                ->where('item_id', $itemId)
                ->where('status', '!=', self::STATUS_COMPLETED)
                ->update([
                    'status' => self::STATUS_CANCELLED,
                    'cancel_requested' => 1,
                    'worker_token' => null,
                    'current_stage' => 'cancelled',
                    'last_error' => mb_substr($reason, 0, 500, 'UTF-8'),
                    'finished_at' => $ts,
                    'updated_at' => $ts,
                ]);
        }

        if ($batchId !== null) {
            $this->recomputeBatchState((int) $batchId, $ts);
        }
    }

    /**
     * Records a failure on an item and applies retry policy with exponential backoff
     * when `$retryable === true` and `attempts < max_attempts`.
     *
     * @param array<string, mixed> $diagnosticContext
     * @return array{status: string, will_retry: bool, next_retry_at: ?string, attempts: int}
     */
    public function recordItemFailure(
        int $itemId,
        string $errorMessage,
        string $errorClass = 'RuntimeException',
        bool $retryable = true,
        array $diagnosticContext = [],
        ?string $now = null
    ): array {
        $ts = $now ?? gmdate('Y-m-d H:i:s');
        $tsEpoch = strtotime($ts) ?: time();
        $item = $this->getItem($itemId);
        if ($item === null) {
            return ['status' => self::STATUS_FAILED, 'will_retry' => false, 'next_retry_at' => null, 'attempts' => 0];
        }

        $batchId = $item['batch_id'];
        $batch = $batchId !== null ? $this->getBatch((int) $item['context_id'], (int) $batchId, false) : null;
        $baseBackoff = max(1, (int) ($batch['retry_backoff_seconds'] ?? 30));

        $attempts = max(1, (int) $item['attempts']);
        $maxAttempts = max(1, (int) $item['max_attempts']);
        $canRetry = $retryable && ($attempts < $maxAttempts) && empty($item['cancel_requested']);

        $backoffSeconds = $canRetry ? min(3600, $baseBackoff * (2 ** max(0, $attempts - 1))) : 0;
        $nextRetryAt = $canRetry ? gmdate('Y-m-d H:i:s', $tsEpoch + $backoffSeconds) : null;
        $newStatus = $canRetry ? self::STATUS_RETRY_SCHEDULED : self::STATUS_FAILED;

        $diagnostics = is_array($item['failure_diagnostics'] ?? null) ? $item['failure_diagnostics'] : [];
        $diagnostics[] = [
            'attempt' => $attempts,
            'stage' => (string) ($item['current_stage'] ?? 'unknown'),
            'error_class' => $errorClass,
            'error_message' => mb_substr($errorMessage, 0, 500, 'UTF-8'),
            'retryable' => $retryable,
            'will_retry' => $canRetry,
            'backoff_seconds' => $backoffSeconds,
            'next_retry_at' => $nextRetryAt,
            'timestamp' => $ts,
            'context' => $diagnosticContext,
        ];

        if ($this->inMemory) {
            $m = &$this->memoryItems[$itemId];
            $m['status'] = $newStatus;
            $m['worker_token'] = null;
            $m['next_retry_at'] = $nextRetryAt;
            $m['last_error'] = mb_substr($errorMessage, 0, 500, 'UTF-8');
            $m['failure_diagnostics'] = $diagnostics;
            $m['current_stage'] = $canRetry ? 'retry_scheduled' : 'failed';
            $m['finished_at'] = $canRetry ? null : $ts;
            $m['updated_at'] = $ts;
        } else {
            $this->ensureTablesExist();
            DB::table(self::ITEMS_TABLE)
                ->where('item_id', $itemId)
                ->update([
                    'status' => $newStatus,
                    'worker_token' => null,
                    'next_retry_at' => $nextRetryAt,
                    'last_error' => mb_substr($errorMessage, 0, 500, 'UTF-8'),
                    'failure_diagnostics_json' => json_encode($diagnostics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
                    'current_stage' => $canRetry ? 'retry_scheduled' : 'failed',
                    'finished_at' => $canRetry ? null : $ts,
                    'updated_at' => $ts,
                ]);
        }

        if ($batchId !== null) {
            $this->recomputeBatchState((int) $batchId, $ts);
        }

        return [
            'status' => $newStatus,
            'will_retry' => $canRetry,
            'next_retry_at' => $nextRetryAt,
            'attempts' => $attempts,
        ];
    }

    /**
     * Requests safe cancellation of a batch (and optionally a single item inside it).
     * Already completed items remain preserved; queued items cancel immediately;
     * active processing items are flagged to halt cleanly at their next checkpoint.
     *
     * @return array<string, mixed>
     */
    public function requestCancellation(int $contextId, int $batchId, ?int $itemId = null, ?string $now = null): array
    {
        $ts = $now ?? gmdate('Y-m-d H:i:s');
        $batch = $this->getBatch($contextId, $batchId, true);
        if ($batch === null) {
            throw new \RuntimeException("Batch #{$batchId} not found in journal context {$contextId}.");
        }

        $immediateCancelled = 0;
        $flaggedProcessing = 0;

        if ($itemId !== null) {
            $item = $this->getItem($itemId);
            if ($item === null || (int) $item['batch_id'] !== $batchId || (int) $item['context_id'] !== $contextId) {
                throw new \RuntimeException("Batch item #{$itemId} not found in batch #{$batchId}.");
            }
            if (in_array($item['status'], [self::STATUS_QUEUED, self::STATUS_RETRY_SCHEDULED], true)) {
                $this->markItemCancelled($itemId, 'Cancelled safely while queued', $ts);
                $immediateCancelled++;
            } elseif ($item['status'] === self::STATUS_PROCESSING) {
                $this->flagItemCancelRequested($itemId, $ts);
                $flaggedProcessing++;
            }
            $this->recomputeBatchState($batchId, $ts);
            return [
                'batch_id' => $batchId,
                'cancelled_immediately' => $immediateCancelled,
                'flagged_in_flight' => $flaggedProcessing,
                'batch' => $this->getBatch($contextId, $batchId, true),
            ];
        }

        if ($this->inMemory) {
            $this->memoryBatches[$batchId]['cancel_requested'] = true;
            $this->memoryBatches[$batchId]['updated_at'] = $ts;
            foreach ($this->memoryItems as &$it) {
                if ((int) $it['batch_id'] !== $batchId) {
                    continue;
                }
                if (in_array($it['status'], [self::STATUS_QUEUED, self::STATUS_RETRY_SCHEDULED], true)) {
                    $it['status'] = self::STATUS_CANCELLED;
                    $it['cancel_requested'] = true;
                    $it['current_stage'] = 'cancelled';
                    $it['finished_at'] = $ts;
                    $it['updated_at'] = $ts;
                    $immediateCancelled++;
                } elseif ($it['status'] === self::STATUS_PROCESSING) {
                    $it['cancel_requested'] = true;
                    $it['updated_at'] = $ts;
                    $flaggedProcessing++;
                }
            }
            unset($it);
        } else {
            $this->ensureTablesExist();
            DB::table(self::BATCHES_TABLE)
                ->where('batch_id', $batchId)
                ->where('context_id', $contextId)
                ->update(['cancel_requested' => 1, 'updated_at' => $ts]);

            $immediateCancelled = (int) DB::table(self::ITEMS_TABLE)
                ->where('batch_id', $batchId)
                ->where('context_id', $contextId)
                ->whereIn('status', [self::STATUS_QUEUED, self::STATUS_RETRY_SCHEDULED])
                ->update([
                    'status' => self::STATUS_CANCELLED,
                    'cancel_requested' => 1,
                    'worker_token' => null,
                    'current_stage' => 'cancelled',
                    'finished_at' => $ts,
                    'updated_at' => $ts,
                ]);

            $flaggedProcessing = (int) DB::table(self::ITEMS_TABLE)
                ->where('batch_id', $batchId)
                ->where('context_id', $contextId)
                ->where('status', self::STATUS_PROCESSING)
                ->update(['cancel_requested' => 1, 'updated_at' => $ts]);
        }

        $this->recomputeBatchState($batchId, $ts);

        return [
            'batch_id' => $batchId,
            'cancelled_immediately' => $immediateCancelled,
            'flagged_in_flight' => $flaggedProcessing,
            'batch' => $this->getBatch($contextId, $batchId, true),
        ];
    }

    /**
     * Detects and recovers interrupted jobs whose worker lease heartbeat is stale
     * (e.g., PHP timeout, OOM kill, container restart). Re-queues within retry limit
     * or marks as interrupted/failed with structured diagnostic evidence.
     *
     * @return array{requeued: int[], exhausted: int[], scanned: int}
     */
    public function recoverInterruptedJobs(int $staleHeartbeatSeconds = 300, ?int $contextId = null, ?string $now = null): array
    {
        $ts = $now ?? gmdate('Y-m-d H:i:s');
        $cutoffEpoch = (strtotime($ts) ?: time()) - max(5, $staleHeartbeatSeconds);
        $cutoff = gmdate('Y-m-d H:i:s', $cutoffEpoch);

        $staleItems = $this->findStaleProcessingItems($cutoff, $contextId);
        $requeued = [];
        $exhausted = [];

        foreach ($staleItems as $item) {
            $itemId = (int) $item['item_id'];
            $attempts = (int) $item['attempts'];
            $maxAttempts = max(1, (int) $item['max_attempts']);
            $lastWorker = (string) ($item['worker_token'] ?? 'unknown');

            if (!empty($item['cancel_requested'])) {
                $this->markItemCancelled($itemId, 'Interrupted worker reclaimed under cancellation request', $ts);
                $exhausted[] = $itemId;
                continue;
            }

            $res = $this->recordItemFailure(
                $itemId,
                "Worker process interrupted (stale heartbeat before {$cutoff}, last worker {$lastWorker}).",
                'InterruptedWorkerException',
                true,
                [
                    'recovered_at' => $ts,
                    'stale_cutoff' => $cutoff,
                    'previous_stage' => $item['current_stage'] ?? 'unknown',
                    'previous_progress_pct' => $item['progress_pct'] ?? 0,
                    'abandoned_worker_token' => $lastWorker,
                ],
                $ts
            );

            // Make recovered retries immediately eligible without extra backoff delay unless configured
            if ($res['will_retry']) {
                $this->setImmediateRetryDue($itemId, $ts);
                $requeued[] = $itemId;
            } else {
                $this->markItemInterrupted($itemId, $ts);
                $exhausted[] = $itemId;
            }
        }

        return [
            'requeued' => $requeued,
            'exhausted' => $exhausted,
            'scanned' => count($staleItems),
        ];
    }

    /**
     * Re-queues failed or interrupted items on demand for manual editorial recovery.
     *
     * @return int Number of items requeued
     */
    public function requeueFailedItems(int $contextId, int $batchId, ?string $now = null): int
    {
        $ts = $now ?? gmdate('Y-m-d H:i:s');
        $batch = $this->getBatch($contextId, $batchId, true);
        if ($batch === null) {
            return 0;
        }

        $count = 0;
        if ($this->inMemory) {
            foreach ($this->memoryItems as &$it) {
                if ((int) $it['batch_id'] === $batchId && in_array($it['status'], [self::STATUS_FAILED, self::STATUS_INTERRUPTED], true)) {
                    $it['status'] = self::STATUS_QUEUED;
                    $it['attempts'] = 0;
                    $it['worker_token'] = null;
                    $it['next_retry_at'] = null;
                    $it['cancel_requested'] = false;
                    $it['current_stage'] = 'manual_requeue';
                    $it['progress_pct'] = 0;
                    $it['finished_at'] = null;
                    $it['updated_at'] = $ts;
                    $count++;
                }
            }
            unset($it);
            if ($count > 0) {
                $this->memoryBatches[$batchId]['cancel_requested'] = false;
                $this->memoryBatches[$batchId]['status'] = self::STATUS_QUEUED;
                $this->memoryBatches[$batchId]['finished_at'] = null;
            }
        } else {
            $this->ensureTablesExist();
            $count = (int) DB::table(self::ITEMS_TABLE)
                ->where('batch_id', $batchId)
                ->where('context_id', $contextId)
                ->whereIn('status', [self::STATUS_FAILED, self::STATUS_INTERRUPTED])
                ->update([
                    'status' => self::STATUS_QUEUED,
                    'attempts' => 0,
                    'worker_token' => null,
                    'next_retry_at' => null,
                    'cancel_requested' => 0,
                    'current_stage' => 'manual_requeue',
                    'progress_pct' => 0,
                    'finished_at' => null,
                    'updated_at' => $ts,
                ]);
            if ($count > 0) {
                DB::table(self::BATCHES_TABLE)
                    ->where('batch_id', $batchId)
                    ->update([
                        'cancel_requested' => 0,
                        'status' => self::STATUS_QUEUED,
                        'finished_at' => null,
                        'updated_at' => $ts,
                    ]);
            }
        }

        if ($count > 0) {
            $this->recomputeBatchState($batchId, $ts);
        }
        return $count;
    }

    /**
     * Retrieves a single item strictly or by ID.
     *
     * @return array<string, mixed>|null
     */
    public function getItem(int $itemId): ?array
    {
        if ($this->inMemory) {
            return $this->memoryItems[$itemId] ?? null;
        }
        $this->ensureTablesExist();
        $row = DB::table(self::ITEMS_TABLE)->where('item_id', $itemId)->first();
        return $row ? $this->hydrateItemRow($row) : null;
    }

    /**
     * Retrieves batch details strictly scoped to `$contextId`.
     *
     * @return array<string, mixed>|null
     */
    public function getBatch(int $contextId, int $batchId, bool $includeItems = true): ?array
    {
        if ($this->inMemory) {
            $b = $this->memoryBatches[$batchId] ?? null;
            if ($b === null || (int) $b['context_id'] !== $contextId) {
                return null;
            }
            if ($includeItems) {
                $items = array_values(array_filter(
                    $this->memoryItems,
                    static fn(array $it): bool => (int) $it['batch_id'] === $batchId
                ));
                usort($items, static fn(array $a, array $b): int => $a['item_id'] <=> $b['item_id']);
                $b['items'] = $items;
                $b['progress'] = $this->summarizeItemsProgress($items);
            }
            return $b;
        }

        $this->ensureTablesExist();
        $row = DB::table(self::BATCHES_TABLE)
            ->where('batch_id', $batchId)
            ->where('context_id', $contextId)
            ->first();
        if (!$row) {
            return null;
        }
        $batch = $this->hydrateBatchRow($row);
        if ($includeItems) {
            $itemRows = DB::table(self::ITEMS_TABLE)
                ->where('batch_id', $batchId)
                ->where('context_id', $contextId)
                ->orderBy('item_id')
                ->get();
            $items = [];
            foreach ($itemRows as $ir) {
                $items[] = $this->hydrateItemRow($ir);
            }
            $batch['items'] = $items;
            $batch['progress'] = $this->summarizeItemsProgress($items);
        }
        return $batch;
    }

    /**
     * Selective projection batch history listing strictly isolated by `$contextId`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getBatchesByContext(int $contextId, int $limit = 30): array
    {
        if ($this->inMemory) {
            $list = array_values(array_filter(
                $this->memoryBatches,
                static fn(array $b): bool => (int) $b['context_id'] === $contextId
            ));
            usort($list, static fn(array $a, array $b): int => $b['batch_id'] <=> $a['batch_id']);
            return array_slice($list, 0, $limit);
        }

        $this->ensureTablesExist();
        $rows = DB::table(self::BATCHES_TABLE)
            ->where('context_id', $contextId)
            ->orderByDesc('batch_id')
            ->limit($limit)
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateBatchRow($row);
        }
        return $out;
    }

    public function countActiveWorkers(int $contextId, ?int $batchId = null): int
    {
        if ($this->inMemory) {
            $count = 0;
            foreach ($this->memoryItems as $it) {
                if ((int) $it['context_id'] === $contextId
                    && $it['status'] === self::STATUS_PROCESSING
                    && ($batchId === null || (int) $it['batch_id'] === $batchId)
                ) {
                    $count++;
                }
            }
            return $count;
        }

        $this->ensureTablesExist();
        $q = DB::table(self::ITEMS_TABLE)
            ->where('context_id', $contextId)
            ->where('status', self::STATUS_PROCESSING);
        if ($batchId !== null) {
            $q->where('batch_id', $batchId);
        }
        return (int) $q->count();
    }

    /**
     * @return array<string, bool> Map of active dedup_key => true
     */
    private function findActiveDedupKeys(int $contextId, array $dedupKeys): array
    {
        $found = [];
        if ($dedupKeys === []) {
            return [];
        }
        if ($this->inMemory) {
            $lookup = array_flip($dedupKeys);
            foreach ($this->memoryItems as $it) {
                if ((int) $it['context_id'] === $contextId
                    && in_array($it['status'], self::ACTIVE_STATUSES, true)
                    && isset($lookup[$it['dedup_key']])
                ) {
                    $found[$it['dedup_key']] = true;
                }
            }
            return $found;
        }

        $this->ensureTablesExist();
        foreach (array_chunk($dedupKeys, 200) as $chunk) {
            $rows = DB::table(self::ITEMS_TABLE)
                ->select('dedup_key')
                ->where('context_id', $contextId)
                ->whereIn('status', self::ACTIVE_STATUSES)
                ->whereIn('dedup_key', $chunk)
                ->get();
            foreach ($rows as $r) {
                $found[(string) $r->dedup_key] = true;
            }
        }
        return $found;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listDueCandidates(int $contextId, int $limit, ?int $batchId, string $now): array
    {
        if ($this->inMemory) {
            $due = [];
            foreach ($this->memoryItems as $it) {
                if ((int) $it['context_id'] !== $contextId || $it['worker_token'] !== null || !empty($it['cancel_requested'])) {
                    continue;
                }
                if ($batchId !== null && (int) $it['batch_id'] !== $batchId) {
                    continue;
                }
                $isReady = $it['status'] === self::STATUS_QUEUED
                    || ($it['status'] === self::STATUS_RETRY_SCHEDULED && ($it['next_retry_at'] === null || $it['next_retry_at'] <= $now));
                if ($isReady) {
                    $due[] = $it;
                }
            }
            usort($due, static function (array $a, array $b): int {
                if ($a['priority'] !== $b['priority']) {
                    return $b['priority'] <=> $a['priority'];
                }
                return $a['item_id'] <=> $b['item_id'];
            });
            return array_slice($due, 0, $limit);
        }

        $this->ensureTablesExist();
        $q = DB::table(self::ITEMS_TABLE)
            ->where('context_id', $contextId)
            ->whereNull('worker_token')
            ->where('cancel_requested', 0)
            ->where(static function ($sub) use ($now): void {
                $sub->where('status', self::STATUS_QUEUED)
                    ->orWhere(static function ($retry) use ($now): void {
                        $retry->where('status', self::STATUS_RETRY_SCHEDULED)
                            ->where(static function ($timeQ) use ($now): void {
                                $timeQ->whereNull('next_retry_at')
                                    ->orWhere('next_retry_at', '<=', $now);
                            });
                    });
            });

        if ($batchId !== null) {
            $q->where('batch_id', $batchId);
        }

        $rows = $q->orderByDesc('priority')->orderBy('item_id')->limit($limit)->get();
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->hydrateItemRow($r);
        }
        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function findStaleProcessingItems(string $cutoff, ?int $contextId): array
    {
        if ($this->inMemory) {
            $out = [];
            foreach ($this->memoryItems as $it) {
                if ($it['status'] !== self::STATUS_PROCESSING) {
                    continue;
                }
                if ($contextId !== null && (int) $it['context_id'] !== $contextId) {
                    continue;
                }
                $hb = (string) ($it['heartbeat_at'] ?? $it['started_at'] ?? $it['updated_at'] ?? '');
                if ($hb === '' || $hb < $cutoff) {
                    $out[] = $it;
                }
            }
            return $out;
        }

        $this->ensureTablesExist();
        $q = DB::table(self::ITEMS_TABLE)
            ->where('status', self::STATUS_PROCESSING)
            ->where(static function ($w) use ($cutoff): void {
                $w->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<', $cutoff);
            });
        if ($contextId !== null) {
            $q->where('context_id', $contextId);
        }
        $rows = $q->get();
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->hydrateItemRow($r);
        }
        return $out;
    }

    private function flagItemCancelRequested(int $itemId, string $now): void
    {
        if ($this->inMemory) {
            if (isset($this->memoryItems[$itemId])) {
                $this->memoryItems[$itemId]['cancel_requested'] = true;
                $this->memoryItems[$itemId]['updated_at'] = $now;
            }
            return;
        }
        DB::table(self::ITEMS_TABLE)->where('item_id', $itemId)->update([
            'cancel_requested' => 1,
            'updated_at' => $now,
        ]);
    }

    private function setImmediateRetryDue(int $itemId, string $now): void
    {
        if ($this->inMemory) {
            if (isset($this->memoryItems[$itemId])) {
                $this->memoryItems[$itemId]['next_retry_at'] = $now;
                $this->memoryItems[$itemId]['current_stage'] = 'recovered_from_interruption';
            }
            return;
        }
        DB::table(self::ITEMS_TABLE)->where('item_id', $itemId)->update([
            'next_retry_at' => $now,
            'current_stage' => 'recovered_from_interruption',
            'updated_at' => $now,
        ]);
    }

    private function markItemInterrupted(int $itemId, string $now): void
    {
        if ($this->inMemory) {
            if (isset($this->memoryItems[$itemId])) {
                $this->memoryItems[$itemId]['status'] = self::STATUS_INTERRUPTED;
                $this->memoryItems[$itemId]['current_stage'] = 'interrupted_exhausted';
                $this->memoryItems[$itemId]['finished_at'] = $now;
            }
            return;
        }
        DB::table(self::ITEMS_TABLE)->where('item_id', $itemId)->update([
            'status' => self::STATUS_INTERRUPTED,
            'current_stage' => 'interrupted_exhausted',
            'finished_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function recomputeBatchState(int $batchId, string $now): void
    {
        if ($this->inMemory) {
            if (!isset($this->memoryBatches[$batchId])) {
                return;
            }
            $items = array_filter($this->memoryItems, static fn(array $it): bool => (int) $it['batch_id'] === $batchId);
            $summary = $this->summarizeItemsProgress(array_values($items));
            $b = &$this->memoryBatches[$batchId];
            $b['total_items'] = $summary['total'];
            $b['completed_items'] = $summary['completed'];
            $b['failed_items'] = $summary['failed'] + $summary['interrupted'];
            $b['cancelled_items'] = $summary['cancelled'];
            $b['status'] = $this->deriveBatchStatus($summary, !empty($b['cancel_requested']));
            if (in_array($b['status'], ['completed', 'completed_with_errors', 'cancelled'], true)) {
                $b['finished_at'] = $b['finished_at'] ?? $now;
            }
            $b['updated_at'] = $now;
            return;
        }

        $this->ensureTablesExist();
        $rows = DB::table(self::ITEMS_TABLE)
            ->select(['status', 'progress_pct'])
            ->where('batch_id', $batchId)
            ->get();
        $items = [];
        foreach ($rows as $r) {
            $items[] = ['status' => (string) $r->status, 'progress_pct' => (int) $r->progress_pct];
        }
        $summary = $this->summarizeItemsProgress($items);
        $cancelReq = (int) DB::table(self::BATCHES_TABLE)->where('batch_id', $batchId)->value('cancel_requested') === 1;
        $newStatus = $this->deriveBatchStatus($summary, $cancelReq);
        $upd = [
            'total_items' => $summary['total'],
            'completed_items' => $summary['completed'],
            'failed_items' => $summary['failed'] + $summary['interrupted'],
            'cancelled_items' => $summary['cancelled'],
            'status' => $newStatus,
            'updated_at' => $now,
        ];
        $ts = SecurityGuard::sanitizeUtcTimestamp($now);
        DB::table(self::BATCHES_TABLE)->where('batch_id', $batchId)->update($upd);
        if (in_array($newStatus, ['completed', 'completed_with_errors', 'cancelled'], true)) {
            DB::table(self::BATCHES_TABLE)
                ->where('batch_id', $batchId)
                ->whereNull('finished_at')
                ->update(['finished_at' => $ts]);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<string, int>
     */
    private function summarizeItemsProgress(array $items): array
    {
        $counts = [
            'total' => count($items),
            'queued' => 0,
            'processing' => 0,
            'retry_scheduled' => 0,
            'completed' => 0,
            'failed' => 0,
            'cancelled' => 0,
            'interrupted' => 0,
            'overall_progress_pct' => 0,
        ];
        if ($items === []) {
            $counts['overall_progress_pct'] = 100;
            return $counts;
        }
        $sumPct = 0;
        foreach ($items as $it) {
            $st = (string) ($it['status'] ?? self::STATUS_QUEUED);
            if (isset($counts[$st])) {
                $counts[$st]++;
            }
            $sumPct += in_array($st, self::TERMINAL_STATUSES, true) ? 100 : (int) ($it['progress_pct'] ?? 0);
        }
        $counts['overall_progress_pct'] = (int) round($sumPct / count($items));
        return $counts;
    }

    /**
     * @param array<string, int> $summary
     */
    private function deriveBatchStatus(array $summary, bool $cancelRequested): string
    {
        $active = $summary['queued'] + $summary['processing'] + $summary['retry_scheduled'];
        if ($active > 0) {
            return $summary['processing'] > 0 ? 'running' : ($cancelRequested ? 'cancelling' : 'queued');
        }
        if ($summary['total'] === 0) {
            return 'completed';
        }
        if ($cancelRequested && $summary['cancelled'] > 0 && $summary['completed'] === 0 && $summary['failed'] === 0) {
            return 'cancelled';
        }
        if (($summary['failed'] + $summary['interrupted'] + $summary['cancelled']) > 0) {
            return $summary['completed'] > 0 || $summary['failed'] > 0 || $summary['interrupted'] > 0
                ? 'completed_with_errors'
                : 'cancelled';
        }
        return 'completed';
    }

    private function hydrateBatchRow(object $row): array
    {
        return [
            'batch_id' => (int) $row->batch_id,
            'context_id' => (int) $row->context_id,
            'batch_name' => (string) $row->batch_name,
            'status' => (string) $row->status,
            'priority' => (int) $row->priority,
            'max_concurrency' => (int) $row->max_concurrency,
            'max_retries' => (int) $row->max_retries,
            'retry_backoff_seconds' => (int) $row->retry_backoff_seconds,
            'total_items' => (int) $row->total_items,
            'completed_items' => (int) $row->completed_items,
            'failed_items' => (int) $row->failed_items,
            'cancelled_items' => (int) $row->cancelled_items,
            'skipped_duplicates' => (int) $row->skipped_duplicates,
            'cancel_requested' => (bool) $row->cancel_requested,
            'created_by_user_id' => $row->created_by_user_id !== null ? (int) $row->created_by_user_id : null,
            'options' => json_decode((string) ($row->options_json ?? '{}'), true) ?: [],
            'started_at' => $row->started_at !== null ? (string) $row->started_at : null,
            'finished_at' => $row->finished_at !== null ? (string) $row->finished_at : null,
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    private function hydrateItemRow(object $row): array
    {
        return [
            'item_id' => (int) $row->item_id,
            'batch_id' => $row->batch_id !== null ? (int) $row->batch_id : null,
            'context_id' => (int) $row->context_id,
            'submission_id' => (int) $row->submission_id,
            'submission_file_id' => (int) $row->submission_file_id,
            'file_name' => (string) $row->file_name,
            'file_checksum' => $row->file_checksum !== null ? (string) $row->file_checksum : null,
            'dedup_key' => (string) $row->dedup_key,
            'report_id' => $row->report_id !== null ? (int) $row->report_id : null,
            'status' => (string) $row->status,
            'priority' => (int) $row->priority,
            'progress_pct' => (int) $row->progress_pct,
            'current_stage' => (string) $row->current_stage,
            'attempts' => (int) $row->attempts,
            'max_attempts' => (int) $row->max_attempts,
            'next_retry_at' => $row->next_retry_at !== null ? (string) $row->next_retry_at : null,
            'worker_token' => $row->worker_token !== null ? (string) $row->worker_token : null,
            'heartbeat_at' => $row->heartbeat_at !== null ? (string) $row->heartbeat_at : null,
            'cancel_requested' => (bool) $row->cancel_requested,
            'last_error' => $row->last_error !== null ? (string) $row->last_error : null,
            'failure_diagnostics' => json_decode((string) ($row->failure_diagnostics_json ?? '[]'), true) ?: [],
            'started_at' => $row->started_at !== null ? (string) $row->started_at : null,
            'finished_at' => $row->finished_at !== null ? (string) $row->finished_at : null,
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    private function ensureTablesExist(): void
    {
        if (self::$tablesVerified) {
            return;
        }
        if (!Schema::hasTable(self::BATCHES_TABLE) || !Schema::hasTable(self::ITEMS_TABLE)) {
            (new ReferenceCheckerMigration())->up();
        }
        self::$tablesVerified = true;
    }
}
