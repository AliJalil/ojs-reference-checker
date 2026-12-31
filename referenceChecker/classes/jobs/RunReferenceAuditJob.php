<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes\jobs;

use APP\facades\Repo;
use APP\plugins\generic\referenceChecker\classes\BatchJobRepository;
use APP\plugins\generic\referenceChecker\classes\ReportRepository;
use APP\plugins\generic\referenceChecker\services\AcademicVerifier;
use APP\plugins\generic\referenceChecker\services\Batch\BatchAuditOrchestrator;
use APP\plugins\generic\referenceChecker\services\ReferenceAuditPipeline;
use PKP\jobs\BaseJob;
use Throwable;

class RunReferenceAuditJob extends BaseJob
{
    public int $timeout = 300;
    public int $tries = 1;

    private int $reportId;
    private int $submissionId;
    private int $submissionFileId;
    private string $displayName;
    private int $batchItemId;
    /** @var array<string, mixed> */
    private array $options;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        int $reportId,
        int $submissionId,
        int $submissionFileId,
        string $displayName,
        array $options,
        int $batchItemId = 0
    ) {
        parent::__construct();
        $this->reportId = $reportId;
        $this->submissionId = $submissionId;
        $this->submissionFileId = $submissionFileId;
        $this->displayName = $displayName;
        $this->options = $options;
        $this->batchItemId = $batchItemId;
    }

    public function handle(): void
    {
        $repository = new ReportRepository();
        $batchRepo = new BatchJobRepository();
        $workerToken = (string) ($this->options['worker_token'] ?? ('ojs_job_' . bin2hex(random_bytes(6))));

        if ($this->batchItemId > 0) {
            if ($batchRepo->isCancellationRequested($this->batchItemId)) {
                $batchRepo->markItemCancelled($this->batchItemId, 'Cancelled safely before starting queued job');
                return;
            }
            $item = $batchRepo->getItem($this->batchItemId);
            if ($item && $item['worker_token'] === null) {
                if (!$batchRepo->acquireWorkerLease($this->batchItemId, $workerToken)) {
                    // Another worker or duplicate dispatch already owns or completed this item
                    return;
                }
            } elseif ($item && $item['status'] !== BatchJobRepository::STATUS_PROCESSING) {
                return;
            }
            $batchRepo->updateItemProgress($this->batchItemId, 15, 'fetching_submission_file', $workerToken);
        }

        if ($this->reportId > 0) {
            $repository->markReportProcessing($this->reportId);
        }

        $submissionFile = Repo::submissionFile()->get($this->submissionFileId);
        if (!$submissionFile || (int) $submissionFile->getData('submissionId') !== $this->submissionId) {
            $msg = 'Submission file not found when executing background job.';
            if ($this->reportId > 0) {
                $repository->markReportFailed($this->reportId, $msg);
            }
            if ($this->batchItemId > 0) {
                $batchRepo->recordItemFailure($this->batchItemId, $msg, 'InvalidArgumentException', false);
                $this->dispatchNextSlot($batchRepo);
            }
            return;
        }

        $relativePath = (string) $submissionFile->getData('path');
        $fileService = app()->get('file');
        if ($relativePath === '' || !$fileService->fs->has($relativePath)) {
            $msg = 'Physical submission file is missing on server storage.';
            if ($this->reportId > 0) {
                $repository->markReportFailed($this->reportId, $msg);
            }
            if ($this->batchItemId > 0) {
                $batchRepo->recordItemFailure($this->batchItemId, $msg, 'RuntimeException', false);
                $this->dispatchNextSlot($batchRepo);
            }
            return;
        }

        $ext = strtolower(pathinfo($this->displayName, PATHINFO_EXTENSION) ?: pathinfo($relativePath, PATHINFO_EXTENSION));
        $tmpPath = tempnam(sys_get_temp_dir(), 'ojs_rc_job_');
        if ($tmpPath === false) {
            $msg = 'Failed to allocate temporary file for background audit.';
            if ($this->reportId > 0) {
                $repository->markReportFailed($this->reportId, $msg);
            }
            if ($this->batchItemId > 0) {
                $batchRepo->recordItemFailure($this->batchItemId, $msg, 'RuntimeException', true);
                $this->dispatchNextSlot($batchRepo);
            }
            return;
        }
        $tmpFile = $tmpPath . '.' . ($ext !== '' ? $ext : 'bin');
        @rename($tmpPath, $tmpFile);

        try {
            $stream = $fileService->fs->readStream($relativePath);
            if (!is_resource($stream)) {
                throw new \RuntimeException('Unable to read submission file stream.');
            }
            $out = fopen($tmpFile, 'wb');
            if ($out === false) {
                fclose($stream);
                throw new \RuntimeException('Unable to write temporary file.');
            }
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);

            if ($this->batchItemId > 0) {
                if ($batchRepo->isCancellationRequested($this->batchItemId)) {
                    $batchRepo->markItemCancelled($this->batchItemId, 'Cancelled safely before pipeline audit');
                    $this->dispatchNextSlot($batchRepo);
                    return;
                }
                $batchRepo->updateItemProgress($this->batchItemId, 45, 'running_audit_pipeline', $workerToken);
            }

            $verifier = new AcademicVerifier(
                $this->options,
                fn(string $key): ?array => $repository->getCache($key),
                function (string $key, array $data, int $ttl) use ($repository): void {
                    $repository->setCache($key, $data, $ttl);
                }
            );

            $pipeline = new ReferenceAuditPipeline(null, null, null, $verifier);
            $report = $pipeline->run($tmpFile, $this->displayName, $this->options);

            if ($this->batchItemId > 0 && $batchRepo->isCancellationRequested($this->batchItemId)) {
                $batchRepo->markItemCancelled($this->batchItemId, 'Cancelled safely prior to saving report');
                $this->dispatchNextSlot($batchRepo);
                return;
            }

            if ($this->batchItemId > 0) {
                $batchRepo->updateItemProgress($this->batchItemId, 88, 'persisting_report', $workerToken);
            }

            $contextId = (int) ($this->options['context_id'] ?? $report['meta']['context_id'] ?? 0);
            $checksum = $report['meta']['file_checksum'] ?? (@hash_file('sha256', $tmpFile) ?: null);

            if ($this->reportId <= 0) {
                $this->reportId = $repository->saveReport(
                    $contextId,
                    $this->submissionId,
                    $this->submissionFileId,
                    $this->displayName,
                    $checksum,
                    null,
                    $report
                );
            } else {
                $report['meta']['report_id'] = $this->reportId;
                $report['meta']['submission_id'] = $this->submissionId;
                $report['meta']['submission_file_id'] = $this->submissionFileId;
                $report['meta']['file_name'] = $this->displayName;
                $report['meta']['status'] = 'completed';
                $repository->updateCompletedReport($this->reportId, $report);
            }

            if ($this->batchItemId > 0) {
                $batchRepo->markItemCompleted($this->batchItemId, $this->reportId, $checksum);
                $this->dispatchNextSlot($batchRepo);
            }
        } catch (Throwable $e) {
            if ($this->reportId > 0) {
                $repository->markReportFailed($this->reportId, $e->getMessage());
            }
            if ($this->batchItemId > 0) {
                $retryable = BatchAuditOrchestrator::isRetryableException($e);
                $res = $batchRepo->recordItemFailure($this->batchItemId, $e->getMessage(), get_class($e), $retryable);
                if ($res['will_retry'] && function_exists('dispatch')) {
                    $delaySec = max(5, (int) ((strtotime((string) $res['next_retry_at']) ?: time()) - time()));
                    $job = new self($this->reportId, $this->submissionId, $this->submissionFileId, $this->displayName, $this->options, $this->batchItemId);
                    if (method_exists($job, 'delay')) {
                        $job->delay($delaySec);
                    }
                    dispatch($job);
                }
                $this->dispatchNextSlot($batchRepo);
            }
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    public function failed(Throwable $exception): void
    {
        $repository = new ReportRepository();
        if ($this->reportId > 0) {
            $repository->markReportFailed($this->reportId, $exception->getMessage());
        }
        if ($this->batchItemId > 0) {
            $batchRepo = new BatchJobRepository();
            $retryable = BatchAuditOrchestrator::isRetryableException($exception);
            $batchRepo->recordItemFailure($this->batchItemId, $exception->getMessage(), get_class($exception), $retryable);
            $this->dispatchNextSlot($batchRepo);
        }
    }

    private function dispatchNextSlot(BatchJobRepository $batchRepo): void
    {
        if ($this->batchItemId <= 0 || !function_exists('dispatch')) {
            return;
        }
        $contextId = (int) ($this->options['context_id'] ?? 0);
        $batchId = isset($this->options['batch_id']) ? (int) $this->options['batch_id'] : null;
        if ($contextId <= 0 || $batchId === null || $batchId <= 0) {
            return;
        }
        $batch = $batchRepo->getBatch($contextId, $batchId, false);
        if (!$batch) {
            return;
        }
        $maxConc = max(1, (int) ($batch['max_concurrency'] ?? 2));
        $orchestrator = new BatchAuditOrchestrator($batchRepo);
        $orchestrator->dispatchPendingSlots(
            $contextId,
            $maxConc,
            static function (int $repId, int $subId, int $fileId, string $name, array $opts, int $nextItemId): void {
                dispatch(new self($repId, $subId, $fileId, $name, $opts, $nextItemId));
            },
            $batchId,
            $this->options
        );
    }
}
