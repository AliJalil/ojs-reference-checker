<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\referenceChecker\classes\jobs\RunReferenceAuditJob;
use APP\plugins\generic\referenceChecker\ReferenceCheckerPlugin;
use APP\plugins\generic\referenceChecker\services\AcademicVerifier;
use APP\plugins\generic\referenceChecker\services\ManuscriptElementAuditor;
use APP\plugins\generic\referenceChecker\services\ReferenceAuditPipeline;
use APP\plugins\generic\referenceChecker\services\ReportExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as IlluminateRequest;
use Illuminate\Http\Response;
use PKP\facades\Locale;
use PKP\handler\APIHandler;
use PKP\security\Role;
use PKP\submission\PKPSubmission;
use PKP\submissionFile\SubmissionFile;
use Throwable;

class ApiController
{
    private const SUPPORTED_EXTENSIONS = ['docx', 'pdf', 'tex', 'bib', 'doc', 'rtf'];

    private ReferenceCheckerPlugin $plugin;
    private ReportRepository $repository;

    public function __construct(ReferenceCheckerPlugin $plugin)
    {
        $this->plugin = $plugin;
        $this->repository = new ReportRepository();
    }

    public function registerRoutes(APIHandler $apiHandler): void
    {
        $allowedRoles = [
            Role::ROLE_ID_SITE_ADMIN,
            Role::ROLE_ID_MANAGER,
            Role::ROLE_ID_SUB_EDITOR,
            Role::ROLE_ID_ASSISTANT,
        ];

        $apiHandler->addRoute(
            'GET',
            '{submissionId}/reference-checker',
            fn(IlluminateRequest $request): JsonResponse => $this->getStatus($request, (int) $request->route('submissionId')),
            'submissions.referenceChecker.status',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'POST',
            '{submissionId}/reference-checker/run',
            fn(IlluminateRequest $request): JsonResponse => $this->runAudit($request, (int) $request->route('submissionId')),
            'submissions.referenceChecker.run',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'GET',
            '{submissionId}/reference-checker/export',
            fn(IlluminateRequest $request): Response => $this->exportHtml($request, (int) $request->route('submissionId')),
            'submissions.referenceChecker.export',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'POST',
            '{submissionId}/reference-checker/sync-citations',
            fn(IlluminateRequest $request): JsonResponse => $this->syncCitations($request, (int) $request->route('submissionId')),
            'submissions.referenceChecker.syncCitations',
            $allowedRoles
        );
    }

    private function syncCitations(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        $pkpRequest = Application::get()->getRequest();
        $context = $pkpRequest->getContext();
        if (!$context) {
            return response()->json(['error' => 'Missing journal context.'], Response::HTTP_BAD_REQUEST);
        }

        $submission = Repo::submission()->get($submissionId);
        if (!$submission || (int) $submission->getData('contextId') !== (int) $context->getId()) {
            return response()->json(['error' => 'Submission not found.'], Response::HTTP_NOT_FOUND);
        }

        $publication = $submission->getCurrentPublication();
        if (!$publication) {
            return response()->json(['error' => 'Current publication not found.'], Response::HTTP_NOT_FOUND);
        }

        if ((int) $publication->getData('status') === PKPSubmission::STATUS_PUBLISHED) {
            return response()->json([
                'error' => 'Cannot modify citations of an already published version. Please create a new publication version first.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $fileId = $request->input('submissionFileId') !== null ? (int) $request->input('submissionFileId') : null;
        $report = $this->repository->getLatestReport($submissionId, $fileId);
        if ($report === null) {
            return response()->json([
                'error' => 'Run the reference check first before syncing citations.',
            ], Response::HTTP_NOT_FOUND);
        }

        $isNumberedStyle = !empty($report['meta']['is_numbered_style']);
        $lines = [];
        $enrichedDoiCount = 0;

        foreach ($report['references'] ?? [] as $ref) {
            if (!empty($ref['is_duplicate'])) {
                continue;
            }
            $text = trim((string) ($ref['enriched_text'] ?? $ref['raw_text'] ?? ''));
            if ($text === '') {
                continue;
            }
            if (empty($ref['doi']) && !empty($ref['verification']['discovered_doi'])) {
                $enrichedDoiCount++;
            }
            if ($isNumberedStyle) {
                $num = (int) ($ref['explicit_number'] ?? $ref['index'] ?? (count($lines) + 1));
                $lines[] = '[' . $num . '] ' . $text;
            } else {
                $lines[] = $text;
            }
        }

        if ($lines === []) {
            return response()->json(['error' => 'No references available to sync.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        Repo::publication()->edit($publication, [
            'citationsRaw' => implode("\n", $lines),
        ]);

        return response()->json([
            'success' => true,
            'syncedCount' => count($lines),
            'enrichedDoiCount' => $enrichedDoiCount,
        ], Response::HTTP_OK);
    }

    private function getStatus(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        $pkpRequest = Application::get()->getRequest();
        $context = $pkpRequest->getContext();
        if (!$context) {
            return response()->json(['error' => 'Missing journal context.'], Response::HTTP_BAD_REQUEST);
        }

        $submission = Repo::submission()->get($submissionId);
        if (!$submission || (int) $submission->getData('contextId') !== (int) $context->getId()) {
            return response()->json(['error' => 'Submission not found.'], Response::HTTP_NOT_FOUND);
        }

        $files = $this->collectEligibleFiles($submissionId);
        $selectedFileId = $request->query('submissionFileId') !== null ? (int) $request->query('submissionFileId') : null;
        $report = $this->repository->getLatestReport($submissionId, $selectedFileId);

        return response()->json([
            'submissionId' => $submissionId,
            'files' => $files,
            'report' => $report,
        ], Response::HTTP_OK);
    }

    private function runAudit(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $pkpRequest = Application::get()->getRequest();
        $context = $pkpRequest->getContext();
        if (!$context) {
            return response()->json(['error' => 'Missing journal context.'], Response::HTTP_BAD_REQUEST);
        }

        $contextId = (int) $context->getId();
        $submission = Repo::submission()->get($submissionId);
        if (!$submission || (int) $submission->getData('contextId') !== $contextId) {
            return response()->json(['error' => 'Submission not found.'], Response::HTTP_NOT_FOUND);
        }

        $files = $this->collectEligibleFiles($submissionId);
        if ($files === []) {
            return response()->json(['error' => 'No supported Word (.docx/.doc/.rtf) or PDF submission files found.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $requestedFileId = (int) ($request->input('submissionFileId') ?? 0);
        $targetFileId = $requestedFileId > 0 ? $requestedFileId : (int) $files[0]['id'];
        $submissionFile = Repo::submissionFile()->get($targetFileId);

        if (!$submissionFile || (int) $submissionFile->getData('submissionId') !== $submissionId) {
            return response()->json(['error' => 'Selected submission file was not found.'], Response::HTTP_NOT_FOUND);
        }

        $relativePath = (string) $submissionFile->getData('path');
        $fileService = app()->get('file');
        if ($relativePath === '' || !$fileService->fs->has($relativePath)) {
            return response()->json(['error' => 'Physical submission file is missing on server storage.'], Response::HTTP_NOT_FOUND);
        }

        $displayName = $this->resolveFileName($submissionFile);
        $ext = strtolower(pathinfo($displayName, PATHINFO_EXTENSION) ?: pathinfo($relativePath, PATHINFO_EXTENSION));
        $tmpPath = tempnam(sys_get_temp_dir(), 'ojs_rc_');
        if ($tmpPath === false) {
            return response()->json(['error' => 'Failed to create temporary workspace file.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        $tmpFile = $tmpPath . '.' . ($ext !== '' ? $ext : 'bin');
        @rename($tmpPath, $tmpFile);

        try {
            $stream = $fileService->fs->readStream($relativePath);
            if (!is_resource($stream)) {
                return response()->json(['error' => 'Unable to read submission file stream.'], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            $out = fopen($tmpFile, 'wb');
            if ($out === false) {
                fclose($stream);
                return response()->json(['error' => 'Unable to write temporary copy of file.'], Response::HTTP_INTERNAL_SERVER_ERROR);
            }
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);

            $options = $this->plugin->getPluginOptions($contextId);
            $requestedTypes = $request->input('crossRefTypes');
            if (is_array($requestedTypes)) {
                $options['cross_ref_types'] = ManuscriptElementAuditor::sanitizeTypes($requestedTypes);
            }
            $options['submission_authors'] = $this->extractSubmissionAuthorNames($submission);

            $checksum = @hash_file('sha256', $tmpFile) ?: null;
            $forceRefresh = (bool) ($request->input('forceRefresh') ?? false);
            $syncFallback = (bool) ($request->input('syncFallback') ?? false);

            if (!$forceRefresh && $checksum !== null) {
                $existing = $this->repository->getReportByChecksum($submissionId, $targetFileId, $checksum);
                $cachedTypes = $existing['cross_references']['enabled_types'] ?? null;
                if (
                    $existing !== null
                    && is_array($cachedTypes)
                    && $cachedTypes === $options['cross_ref_types']
                ) {
                    return response()->json([
                        'submissionId' => $submissionId,
                        'files' => $files,
                        'report' => $existing,
                    ], Response::HTTP_OK);
                }
            }

            $user = $pkpRequest->getUser();
            $userId = $user ? (int) $user->getId() : null;

            // Optional OJS 3.5 Background Queued Job execution (skippable via syncFallback=true)
            if (!empty($options['enable_async_jobs']) && !$syncFallback && class_exists(\PKP\jobs\BaseJob::class) && function_exists('dispatch')) {
                $reportId = $this->repository->createPendingReport(
                    $contextId,
                    $submissionId,
                    $targetFileId,
                    $displayName,
                    $checksum,
                    $userId,
                    $options['cross_ref_types']
                );
                dispatch(new RunReferenceAuditJob($reportId, $submissionId, $targetFileId, $displayName, $options));
                $pending = $this->repository->getLatestReport($submissionId, $targetFileId);

                return response()->json([
                    'submissionId' => $submissionId,
                    'files' => $files,
                    'status' => 'queued',
                    'report' => $pending,
                ], Response::HTTP_ACCEPTED);
            }

            $verifier = new AcademicVerifier(
                $options,
                fn(string $key): ?array => $this->repository->getCache($key),
                function (string $key, array $data, int $ttl): void {
                    $this->repository->setCache($key, $data, $ttl);
                }
            );

            $pipeline = new ReferenceAuditPipeline(null, null, null, $verifier);
            $report = $pipeline->run($tmpFile, $displayName, $options);

            $reportId = $this->repository->saveReport(
                $contextId,
                $submissionId,
                $targetFileId,
                $displayName,
                $checksum,
                $userId,
                $report
            );

            $report['meta']['report_id'] = $reportId;
            $report['meta']['submission_id'] = $submissionId;
            $report['meta']['submission_file_id'] = $targetFileId;
            $report['meta']['file_name'] = $displayName;

            return response()->json([
                'submissionId' => $submissionId,
                'files' => $files,
                'report' => $report,
            ], Response::HTTP_OK);
        } catch (Throwable $e) {
            return response()->json([
                'error' => 'Failed to run reference verification: ' . $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    private function exportHtml(IlluminateRequest $request, int $submissionId): Response
    {
        $pkpRequest = Application::get()->getRequest();
        $context = $pkpRequest->getContext();
        if (!$context) {
            return response('Missing context.', Response::HTTP_BAD_REQUEST);
        }

        $submission = Repo::submission()->get($submissionId);
        if (!$submission || (int) $submission->getData('contextId') !== (int) $context->getId()) {
            return response('Submission not found.', Response::HTTP_NOT_FOUND);
        }

        $fileId = $request->query('submissionFileId') !== null ? (int) $request->query('submissionFileId') : null;
        $report = $this->repository->getLatestReport($submissionId, $fileId);
        if ($report === null) {
            return response('No reference check report exists yet for this submission.', Response::HTTP_NOT_FOUND);
        }

        $locale = (string) ($request->query('locale') ?: Locale::getLocale());
        $format = strtolower((string) ($request->query('format') ?: 'html'));
        $exporter = new ReportExporter();

        if ($format === 'csv') {
            $csv = $exporter->toCsv($report, $locale);
            return response($csv, Response::HTTP_OK, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="reference-report-' . $submissionId . '.csv"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $publication = $submission->getCurrentPublication();
        $subTitle = $publication ? (string) $publication->getLocalizedFullTitle() : '';
        $html = $exporter->toPrintableHtml($report, $locale, $subTitle);

        return response($html, Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Collects eligible submission files, prioritizing Submission stage manuscripts (.docx before .pdf).
     *
     * @return array<int, array{id: int, name: string, ext: string, fileStage: int, isPrimary: bool}>
     */
    private function collectEligibleFiles(int $submissionId): array
    {
        $collection = Repo::submissionFile()
            ->getCollector()
            ->filterBySubmissionIds([$submissionId])
            ->getMany();

        $files = [];
        foreach ($collection as $sf) {
            $name = $this->resolveFileName($sf);
            $path = (string) $sf->getData('path');
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION) ?: pathinfo($path, PATHINFO_EXTENSION));
            if (!in_array($ext, self::SUPPORTED_EXTENSIONS, true)) {
                continue;
            }
            $stage = (int) $sf->getData('fileStage');
            $files[] = [
                'id' => (int) $sf->getId(),
                'name' => $name,
                'ext' => $ext,
                'fileStage' => $stage,
                'isPrimary' => $stage === SubmissionFile::SUBMISSION_FILE_SUBMISSION,
            ];
        }

        // Prioritize Submission stage, then .docx over .pdf, then newest ID
        usort($files, static function (array $a, array $b): int {
            if ($a['isPrimary'] !== $b['isPrimary']) {
                return $a['isPrimary'] ? -1 : 1;
            }
            $extRank = static fn(string $ext): int => match ($ext) {
                'docx' => 1,
                'tex' => 2,
                'bib' => 3,
                'pdf' => 4,
                'rtf' => 5,
                'doc' => 6,
                default => 7,
            };
            $ra = $extRank($a['ext']);
            $rb = $extRank($b['ext']);
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return $b['id'] <=> $a['id'];
        });

        return $files;
    }

    private function resolveFileName(SubmissionFile $sf): string
    {
        $localized = $sf->getLocalizedData('name');
        if (is_string($localized) && trim($localized) !== '') {
            return trim($localized);
        }
        $names = $sf->getData('name');
        if (is_array($names)) {
            foreach ($names as $val) {
                if (is_string($val) && trim($val) !== '') {
                    return trim($val);
                }
            }
        }
        $path = (string) $sf->getData('path');
        return basename($path);
    }

    /**
     * Extracts localized author names from the OJS submission's current publication for self-citation checks.
     *
     * @param mixed $submission
     * @return string[]
     */
    private function extractSubmissionAuthorNames($submission): array
    {
        $names = [];
        try {
            $publication = $submission->getCurrentPublication();
            if (!$publication) {
                return [];
            }
            $authors = $publication->getData('authors');
            if (!$authors) {
                return [];
            }
            foreach ($authors as $author) {
                if (method_exists($author, 'getFullName')) {
                    $full = trim((string) $author->getFullName(false));
                    if ($full !== '') {
                        $names[] = $full;
                    }
                }
                if (method_exists($author, 'getData')) {
                    $familyMap = $author->getData('familyName');
                    if (is_array($familyMap)) {
                        foreach ($familyMap as $fam) {
                            if (is_string($fam) && trim($fam) !== '') {
                                $names[] = trim($fam);
                            }
                        }
                    }
                }
            }
        } catch (Throwable) {
            return [];
        }
        return array_values(array_unique($names));
    }
}
