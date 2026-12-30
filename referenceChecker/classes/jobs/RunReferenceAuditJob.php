<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes\jobs;

use APP\facades\Repo;
use APP\plugins\generic\referenceChecker\classes\ReportRepository;
use APP\plugins\generic\referenceChecker\services\AcademicVerifier;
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
        array $options
    ) {
        parent::__construct();
        $this->reportId = $reportId;
        $this->submissionId = $submissionId;
        $this->submissionFileId = $submissionFileId;
        $this->displayName = $displayName;
        $this->options = $options;
    }

    public function handle(): void
    {
        $repository = new ReportRepository();
        $repository->markReportProcessing($this->reportId);

        $submissionFile = Repo::submissionFile()->get($this->submissionFileId);
        if (!$submissionFile || (int) $submissionFile->getData('submissionId') !== $this->submissionId) {
            $repository->markReportFailed($this->reportId, 'Submission file not found when executing background job.');
            return;
        }

        $relativePath = (string) $submissionFile->getData('path');
        $fileService = app()->get('file');
        if ($relativePath === '' || !$fileService->fs->has($relativePath)) {
            $repository->markReportFailed($this->reportId, 'Physical submission file is missing on server storage.');
            return;
        }

        $ext = strtolower(pathinfo($this->displayName, PATHINFO_EXTENSION) ?: pathinfo($relativePath, PATHINFO_EXTENSION));
        $tmpPath = tempnam(sys_get_temp_dir(), 'ojs_rc_job_');
        if ($tmpPath === false) {
            $repository->markReportFailed($this->reportId, 'Failed to allocate temporary file for background audit.');
            return;
        }
        $tmpFile = $tmpPath . '.' . ($ext !== '' ? $ext : 'bin');
        @rename($tmpPath, $tmpFile);

        try {
            $stream = $fileService->fs->readStream($relativePath);
            if (!is_resource($stream)) {
                $repository->markReportFailed($this->reportId, 'Unable to read submission file stream.');
                return;
            }
            $out = fopen($tmpFile, 'wb');
            if ($out === false) {
                fclose($stream);
                $repository->markReportFailed($this->reportId, 'Unable to write temporary file.');
                return;
            }
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);

            $verifier = new AcademicVerifier(
                $this->options,
                fn(string $key): ?array => $repository->getCache($key),
                function (string $key, array $data, int $ttl) use ($repository): void {
                    $repository->setCache($key, $data, $ttl);
                }
            );

            $pipeline = new ReferenceAuditPipeline(null, null, null, $verifier);
            $report = $pipeline->run($tmpFile, $this->displayName, $this->options);
            $report['meta']['report_id'] = $this->reportId;
            $report['meta']['submission_id'] = $this->submissionId;
            $report['meta']['submission_file_id'] = $this->submissionFileId;
            $report['meta']['file_name'] = $this->displayName;
            $report['meta']['status'] = 'completed';

            $repository->updateCompletedReport($this->reportId, $report);
        } catch (Throwable $e) {
            $repository->markReportFailed($this->reportId, $e->getMessage());
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    public function failed(Throwable $exception): void
    {
        $repository = new ReportRepository();
        $repository->markReportFailed($this->reportId, $exception->getMessage());
    }
}
