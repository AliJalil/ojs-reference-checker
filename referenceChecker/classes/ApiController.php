<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\referenceChecker\classes\jobs\RunReferenceAuditJob;
use APP\plugins\generic\referenceChecker\ReferenceCheckerPlugin;
use APP\plugins\generic\referenceChecker\services\AcademicVerifier;
use APP\plugins\generic\referenceChecker\services\Batch\BatchAuditOrchestrator;
use APP\plugins\generic\referenceChecker\services\DashboardAnalyticsService;
use APP\plugins\generic\referenceChecker\services\EditorialFeedbackAssistant;
use APP\plugins\generic\referenceChecker\services\ManuscriptElementAuditor;
use APP\plugins\generic\referenceChecker\services\Policy\PolicyTemplateRegistry;
use APP\plugins\generic\referenceChecker\services\ReferenceAuditPipeline;
use APP\plugins\generic\referenceChecker\services\ReportExporter;
use APP\plugins\generic\referenceChecker\services\Revision\ManuscriptRevisionComparator;
use APP\plugins\generic\referenceChecker\services\SecurityGuard;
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
    private EditorialPolicyRepository $policyRepository;
    private BatchJobRepository $batchRepository;
    private FeedbackDecisionRepository $feedbackRepository;

    public function __construct(ReferenceCheckerPlugin $plugin)
    {
        $this->plugin = $plugin;
        $this->repository = new ReportRepository();
        $this->policyRepository = new EditorialPolicyRepository();
        $this->batchRepository = new BatchJobRepository();
        $this->feedbackRepository = new FeedbackDecisionRepository();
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

        $managerRoles = [
            Role::ROLE_ID_SITE_ADMIN,
            Role::ROLE_ID_MANAGER,
        ];

        $apiHandler->addRoute(
            'GET',
            '{submissionId}/reference-checker/policy',
            fn(IlluminateRequest $request): JsonResponse => $this->getJournalPolicy($request),
            'submissions.referenceChecker.policyGet',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'POST',
            '{submissionId}/reference-checker/policy',
            fn(IlluminateRequest $request): JsonResponse => $this->saveJournalPolicy($request),
            'submissions.referenceChecker.policySave',
            $managerRoles
        );

        $apiHandler->addRoute(
            'POST',
            '{submissionId}/reference-checker/policy/restore',
            fn(IlluminateRequest $request): JsonResponse => $this->restoreJournalPolicy($request),
            'submissions.referenceChecker.policyRestore',
            $managerRoles
        );

        $apiHandler->addRoute(
            'GET',
            '{submissionId}/reference-checker/revisions',
            fn(IlluminateRequest $request): JsonResponse => $this->getSubmissionRevisions($request, (int) $request->route('submissionId')),
            'submissions.referenceChecker.revisions',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'GET',
            '{submissionId}/reference-checker/revisions/compare',
            fn(IlluminateRequest $request): JsonResponse => $this->compareSubmissionRevisions($request, (int) $request->route('submissionId')),
            'submissions.referenceChecker.revisionsCompare',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'GET',
            '{submissionId}/reference-checker/batches',
            fn(IlluminateRequest $request): JsonResponse => $this->listBatches($request, (int) $request->route('submissionId')),
            'submissions.referenceChecker.batchesList',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'POST',
            '{submissionId}/reference-checker/batches',
            fn(IlluminateRequest $request): JsonResponse => $this->enqueueBatch($request, (int) $request->route('submissionId')),
            'submissions.referenceChecker.batchesCreate',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'GET',
            '{submissionId}/reference-checker/batches/{batchId}',
            fn(IlluminateRequest $request): JsonResponse => $this->getBatchDetail($request, (int) $request->route('submissionId'), (int) $request->route('batchId')),
            'submissions.referenceChecker.batchesDetail',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'POST',
            '{submissionId}/reference-checker/batches/{batchId}/cancel',
            fn(IlluminateRequest $request): JsonResponse => $this->cancelBatch($request, (int) $request->route('submissionId'), (int) $request->route('batchId')),
            'submissions.referenceChecker.batchesCancel',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'POST',
            '{submissionId}/reference-checker/batches/{batchId}/retry',
            fn(IlluminateRequest $request): JsonResponse => $this->retryBatch($request, (int) $request->route('submissionId'), (int) $request->route('batchId')),
            'submissions.referenceChecker.batchesRetry',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'GET',
            '{submissionId}/reference-checker/analytics',
            fn(IlluminateRequest $request): JsonResponse => $this->getJournalAnalytics($request),
            'submissions.referenceChecker.analytics',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'GET',
            '{submissionId}/reference-checker/feedback',
            fn(IlluminateRequest $request): JsonResponse => $this->getSubmissionFeedback($request, (int) $request->route('submissionId')),
            'submissions.referenceChecker.feedbackGet',
            $allowedRoles
        );

        $apiHandler->addRoute(
            'POST',
            '{submissionId}/reference-checker/feedback/decision',
            fn(IlluminateRequest $request): JsonResponse => $this->saveFeedbackDecision($request, (int) $request->route('submissionId')),
            'submissions.referenceChecker.feedbackDecision',
            $allowedRoles
        );
    }

    /**
     * Authorizes authenticated user context, optional CSRF header check on cookie-backed
     * POST requests (defense-in-depth alongside OJS middleware), and submission stage assignment.
     *
     * @return array{pkpRequest: mixed, context: mixed, contextId: int, user: mixed, userId: int, error: ?JsonResponse}
     */
    private function authorizeContextAndUser(IlluminateRequest $request, bool $verifyCsrfOnCookiePost = false): array
    {
        $pkpRequest = Application::get()->getRequest();
        $context = $pkpRequest->getContext();
        if (!$context) {
            return ['pkpRequest' => $pkpRequest, 'context' => null, 'contextId' => 0, 'user' => null, 'userId' => 0, 'error' => response()->json(['error' => 'Missing journal context.'], Response::HTTP_BAD_REQUEST)];
        }
        $user = $pkpRequest->getUser();
        if (!$user) {
            return ['pkpRequest' => $pkpRequest, 'context' => $context, 'contextId' => (int) $context->getId(), 'user' => null, 'userId' => 0, 'error' => response()->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED)];
        }
        if ($verifyCsrfOnCookiePost && strtoupper($request->getMethod()) === 'POST') {
            $authHeader = (string) $request->header('Authorization', '');
            $isBearerApi = stripos($authHeader, 'Bearer ') === 0;
            $session = method_exists($pkpRequest, 'getSession') ? $pkpRequest->getSession() : null;
            if (!$isBearerApi && $session !== null && method_exists($session, 'token')) {
                $expected = (string) $session->token();
                $provided = (string) $request->header('X-Csrf-Token', '');
                if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
                    return ['pkpRequest' => $pkpRequest, 'context' => $context, 'contextId' => (int) $context->getId(), 'user' => $user, 'userId' => (int) $user->getId(), 'error' => response()->json(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN)];
                }
            }
        }
        return [
            'pkpRequest' => $pkpRequest,
            'context' => $context,
            'contextId' => (int) $context->getId(),
            'user' => $user,
            'userId' => (int) $user->getId(),
            'error' => null,
        ];
    }

    private function userHasManagerOrAdminRole(mixed $user, int $contextId): bool
    {
        if (!$user || !method_exists($user, 'hasRole')) {
            return false;
        }
        return (bool) $user->hasRole([Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER], $contextId)
            || (bool) $user->hasRole([Role::ROLE_ID_SITE_ADMIN], \PKP\core\PKPApplication::SITE_CONTEXT_ID);
    }

    /**
     * Verifies that `$submissionId` exists in `$contextId` AND that the authenticated user
     * is either a Site Admin / Journal Manager OR holds a StageAssignment on that submission.
     *
     * @return array{submission: mixed, error: ?JsonResponse}
     */
    private function resolveAuthorizedSubmission(mixed $user, int $contextId, int $submissionId): array
    {
        $submission = Repo::submission()->get($submissionId);
        if (!$submission || (int) $submission->getData('contextId') !== $contextId) {
            return ['submission' => null, 'error' => response()->json(['error' => 'Submission not found.'], Response::HTTP_NOT_FOUND)];
        }
        if ($this->userHasManagerOrAdminRole($user, $contextId)) {
            return ['submission' => $submission, 'error' => null];
        }
        $userId = $user ? (int) $user->getId() : 0;
        if ($userId > 0 && method_exists(Repo::class, 'stageAssignment')) {
            try {
                $assignments = Repo::stageAssignment()
                    ->getCollector()
                    ->filterBySubmissionIds([$submissionId])
                    ->filterByUserIds([$userId])
                    ->getMany();
                if ($assignments && count($assignments) > 0) {
                    return ['submission' => $submission, 'error' => null];
                }
            } catch (Throwable) {
                // Fall through to 403 fail-closed
            }
        }
        return ['submission' => null, 'error' => response()->json(['error' => 'Access denied: you are not assigned to this submission.'], Response::HTTP_FORBIDDEN)];
    }

    private function getSubmissionFeedback(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, false);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $contextId = $auth['contextId'];
        $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $contextId, $submissionId);
        if ($subAuth['error'] !== null) {
            return $subAuth['error'];
        }

        $fileId = $request->query('submissionFileId') !== null ? (int) $request->query('submissionFileId') : null;
        $report = $this->repository->getLatestReport($submissionId, $fileId);
        if ($report === null) {
            return response()->json(['error' => 'Run an audit first before viewing feedback assistant.'], Response::HTTP_NOT_FOUND);
        }

        $decisions = $this->feedbackRepository->getDecisionsForSubmission($contextId, $submissionId);
        $options = $this->plugin->getPluginOptions($contextId);
        $feedback = (new EditorialFeedbackAssistant())->generate($report, $decisions, $options);

        return response()->json([
            'submissionId' => $submissionId,
            'editorial_feedback' => $feedback,
            'decision_audit_trail' => $this->feedbackRepository->getDecisionAuditTrail($contextId, $submissionId),
        ], Response::HTTP_OK);
    }

    private function saveFeedbackDecision(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, true);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $contextId = $auth['contextId'];
        $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $contextId, $submissionId);
        if ($subAuth['error'] !== null) {
            return $subAuth['error'];
        }
        $userId = $auth['userId'] > 0 ? $auth['userId'] : null;
        $payload = $request->all();

        try {
            if (is_array($payload['decisions'] ?? null)) {
                $this->feedbackRepository->saveBatchDecisions($contextId, $submissionId, $payload['decisions'], $userId);
            } else {
                $itemKey = (string) ($payload['item_key'] ?? $payload['itemKey'] ?? '');
                $status = (string) ($payload['decision_status'] ?? $payload['decisionStatus'] ?? 'pending');
                $this->feedbackRepository->saveDecision($contextId, $submissionId, $itemKey, $status, $payload, $userId);
            }
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $fileId = $request->input('submissionFileId') !== null ? (int) $request->input('submissionFileId') : null;
        $report = $this->repository->getLatestReport($submissionId, $fileId);
        $decisions = $this->feedbackRepository->getDecisionsForSubmission($contextId, $submissionId);
        $feedback = $report !== null
            ? (new EditorialFeedbackAssistant())->generate($report, $decisions, $this->plugin->getPluginOptions($contextId))
            : null;

        return response()->json([
            'success' => true,
            'auto_send_enabled' => false,
            'editorial_feedback' => $feedback,
            'decisions' => $decisions,
            'decision_audit_trail' => $this->feedbackRepository->getDecisionAuditTrail($contextId, $submissionId),
        ], Response::HTTP_OK);
    }

    private function getJournalAnalytics(IlluminateRequest $request): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, false);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $contextId = $auth['contextId'];
        $activePolicy = $this->policyRepository->getActivePolicy($contextId);
        $analytics = $this->repository->getJournalAnalytics($contextId, 500, $activePolicy);

        return response()->json($analytics, Response::HTTP_OK);
    }

    private function listBatches(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, false);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $contextId = $auth['contextId'];
        if ($submissionId > 0) {
            $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $contextId, $submissionId);
            if ($subAuth['error'] !== null) {
                return $subAuth['error'];
            }
        }
        $this->batchRepository->recoverInterruptedJobs(300, $contextId);
        $limit = max(1, min(100, (int) ($request->query('limit') ?? 30)));

        return response()->json([
            'context_id' => $contextId,
            'batches' => $this->batchRepository->getBatchesByContext($contextId, $limit),
        ], Response::HTTP_OK);
    }

    private function enqueueBatch(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, true);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $contextId = $auth['contextId'];
        $user = $auth['user'];
        $userId = $auth['userId'] > 0 ? $auth['userId'] : null;

        $requestedItems = is_array($request->input('submissions')) ? $request->input('submissions') : [];
        if ($requestedItems === [] && is_array($request->input('submissionIds'))) {
            foreach ($request->input('submissionIds') as $sid) {
                $requestedItems[] = ['submission_id' => (int) $sid];
            }
        }
        if ($requestedItems === [] && $submissionId > 0) {
            $requestedItems[] = [
                'submission_id' => $submissionId,
                'submission_file_id' => (int) ($request->input('submissionFileId') ?? 0),
                'priority' => $request->input('priority') ?? 50,
            ];
        }

        $queueItems = [];
        foreach ($requestedItems as $entry) {
            $sid = (int) ($entry['submission_id'] ?? $entry['submissionId'] ?? 0);
            if ($sid <= 0) {
                continue;
            }
            $subAuth = $this->resolveAuthorizedSubmission($user, $contextId, $sid);
            if ($subAuth['error'] !== null) {
                continue;
            }
            $files = $this->collectEligibleFiles($sid);
            if ($files === []) {
                continue;
            }
            $reqFileId = (int) ($entry['submission_file_id'] ?? $entry['submissionFileId'] ?? 0);
            $targetFile = $files[0];
            if ($reqFileId > 0) {
                foreach ($files as $f) {
                    if ((int) $f['id'] === $reqFileId) {
                        $targetFile = $f;
                        break;
                    }
                }
            }
            $queueItems[] = [
                'submission_id' => $sid,
                'submission_file_id' => (int) $targetFile['id'],
                'file_name' => (string) $targetFile['name'],
                'priority' => $entry['priority'] ?? ($request->input('priority') ?? 50),
            ];
        }

        if ($queueItems === []) {
            return response()->json(['error' => 'No eligible submissions with supported files found in this journal context.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $options = $this->plugin->getPluginOptions($contextId);
        $options['context_id'] = $contextId;
        $options['editorial_policy'] = $this->policyRepository->getActivePolicy($contextId);
        $maxConc = max(1, min(8, (int) ($request->input('maxConcurrency') ?? $options['batch_max_concurrency'] ?? 2)));
        $maxRetries = max(0, min(5, (int) ($request->input('maxRetries') ?? $options['batch_max_retries'] ?? 2)));
        $backoff = max(5, min(600, (int) ($request->input('retryBackoffSeconds') ?? $options['batch_retry_backoff_seconds'] ?? 30)));

        $batch = $this->batchRepository->createBatch($contextId, $queueItems, [
            'batch_name' => trim((string) ($request->input('batchName') ?? '')),
            'priority' => $request->input('priority') ?? 50,
            'max_concurrency' => $maxConc,
            'max_retries' => $maxRetries,
            'retry_backoff_seconds' => $backoff,
            'created_by_user_id' => $userId,
            'options' => $options,
        ]);

        // Non-blocking enqueue into OJS 3.5 Queued Jobs bounded by max_concurrency
        $dispatched = 0;
        if (function_exists('dispatch') && !empty($batch['batch_id'])) {
            $orchestrator = new BatchAuditOrchestrator($this->batchRepository);
            $dispatched = $orchestrator->dispatchPendingSlots(
                $contextId,
                $maxConc,
                static function (int $repId, int $subId, int $fileId, string $name, array $opts, int $itemId): void {
                    dispatch(new RunReferenceAuditJob($repId, $subId, $fileId, $name, $opts, $itemId));
                },
                (int) $batch['batch_id'],
                $options
            );
        }

        return response()->json([
            'status' => 'accepted',
            'dispatched_jobs' => $dispatched,
            'batch' => $this->batchRepository->getBatch($contextId, (int) $batch['batch_id'], true),
        ], Response::HTTP_ACCEPTED);
    }

    private function getBatchDetail(IlluminateRequest $request, int $submissionId, int $batchId): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, false);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $contextId = $auth['contextId'];
        if ($submissionId > 0) {
            $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $contextId, $submissionId);
            if ($subAuth['error'] !== null) {
                return $subAuth['error'];
            }
        }
        $this->batchRepository->recoverInterruptedJobs(300, $contextId);
        $batch = $this->batchRepository->getBatch($contextId, $batchId, true);
        if ($batch === null) {
            return response()->json(['error' => 'Batch not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->userHasManagerOrAdminRole($auth['user'], $contextId) && (int) ($batch['created_by_user_id'] ?? 0) !== $auth['userId']) {
            return response()->json(['error' => 'Access denied for this batch.'], Response::HTTP_FORBIDDEN);
        }
        return response()->json(['batch' => $batch], Response::HTTP_OK);
    }

    private function cancelBatch(IlluminateRequest $request, int $submissionId, int $batchId): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, true);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $contextId = $auth['contextId'];
        if ($submissionId > 0) {
            $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $contextId, $submissionId);
            if ($subAuth['error'] !== null) {
                return $subAuth['error'];
            }
        }
        $batch = $this->batchRepository->getBatch($contextId, $batchId, false);
        if ($batch === null) {
            return response()->json(['error' => 'Batch not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->userHasManagerOrAdminRole($auth['user'], $contextId) && (int) ($batch['created_by_user_id'] ?? 0) !== $auth['userId']) {
            return response()->json(['error' => 'Only journal managers or batch creators can cancel this batch.'], Response::HTTP_FORBIDDEN);
        }
        $itemId = $request->input('itemId') !== null ? (int) $request->input('itemId') : null;
        try {
            $res = $this->batchRepository->requestCancellation($contextId, $batchId, $itemId);
            return response()->json($res, Response::HTTP_OK);
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }
    }

    private function retryBatch(IlluminateRequest $request, int $submissionId, int $batchId): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, true);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $contextId = $auth['contextId'];
        if ($submissionId > 0) {
            $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $contextId, $submissionId);
            if ($subAuth['error'] !== null) {
                return $subAuth['error'];
            }
        }
        $batch = $this->batchRepository->getBatch($contextId, $batchId, false);
        if ($batch === null) {
            return response()->json(['error' => 'Batch not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->userHasManagerOrAdminRole($auth['user'], $contextId) && (int) ($batch['created_by_user_id'] ?? 0) !== $auth['userId']) {
            return response()->json(['error' => 'Only journal managers or batch creators can retry this batch.'], Response::HTTP_FORBIDDEN);
        }
        $requeued = $this->batchRepository->requeueFailedItems($contextId, $batchId);
        $dispatched = 0;
        if ($requeued > 0 && $batch !== null && function_exists('dispatch')) {
            $options = $this->plugin->getPluginOptions($contextId);
            $options['context_id'] = $contextId;
            $orchestrator = new BatchAuditOrchestrator($this->batchRepository);
            $dispatched = $orchestrator->dispatchPendingSlots(
                $contextId,
                max(1, (int) ($batch['max_concurrency'] ?? 2)),
                static function (int $repId, int $subId, int $fileId, string $name, array $opts, int $itemId): void {
                    dispatch(new RunReferenceAuditJob($repId, $subId, $fileId, $name, $opts, $itemId));
                },
                $batchId,
                $options
            );
        }

        return response()->json([
            'requeued_items' => $requeued,
            'dispatched_jobs' => $dispatched,
            'batch' => $this->batchRepository->getBatch($contextId, $batchId, true),
        ], Response::HTTP_ACCEPTED);
    }

    private function getSubmissionRevisions(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, false);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $auth['contextId'], $submissionId);
        if ($subAuth['error'] !== null) {
            return $subAuth['error'];
        }

        return response()->json([
            'submissionId' => $submissionId,
            'files' => $this->collectEligibleFiles($submissionId),
            'revisions' => $this->repository->getReportsBySubmission($submissionId),
        ], Response::HTTP_OK);
    }

    private function compareSubmissionRevisions(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, false);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $auth['contextId'], $submissionId);
        if ($subAuth['error'] !== null) {
            return $subAuth['error'];
        }

        $history = $this->repository->getReportsBySubmission($submissionId, 20);
        $baseId = (int) ($request->query('baseReportId') ?? 0);
        $revId = (int) ($request->query('revisedReportId') ?? 0);

        if ($baseId <= 0 || $revId <= 0) {
            if (count($history) < 2) {
                return response()->json(['error' => 'At least two audited submission revisions are required for comparison.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $revId = (int) $history[0]['report_id'];
            $baseId = (int) $history[1]['report_id'];
        }

        $baseReport = $this->repository->getReportById($submissionId, $baseId);
        $revReport = $this->repository->getReportById($submissionId, $revId);
        if ($baseReport === null || $revReport === null) {
            return response()->json(['error' => 'Selected revision report(s) not found for this submission.'], Response::HTTP_NOT_FOUND);
        }

        $comparator = new ManuscriptRevisionComparator();
        $comparison = $comparator->compareReports($baseReport, $revReport, [
            'submission_id' => $submissionId,
        ]);

        return response()->json([
            'submissionId' => $submissionId,
            'revisions' => $history,
            'comparison' => $comparison,
        ], Response::HTTP_OK);
    }

    private function getJournalPolicy(IlluminateRequest $request): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, false);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }

        $contextId = $auth['contextId'];
        $active = $this->policyRepository->getActivePolicy($contextId);
        $history = $this->policyRepository->getPolicyHistory($contextId, 20);

        return response()->json([
            'context_id' => $contextId,
            'active_policy' => $active,
            'templates' => PolicyTemplateRegistry::getTemplateCatalog(),
            'history' => $history,
        ], Response::HTTP_OK);
    }

    private function saveJournalPolicy(IlluminateRequest $request): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, true);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $contextId = $auth['contextId'];
        if (!$this->userHasManagerOrAdminRole($auth['user'], $contextId)) {
            return response()->json(['error' => 'Insufficient role permissions to edit journal policy.'], Response::HTTP_FORBIDDEN);
        }

        $payload = $request->all();
        if (isset($payload['context_id']) && (int) $payload['context_id'] > 0 && (int) $payload['context_id'] !== $contextId) {
            return response()->json(['error' => 'Context isolation violation: cross-journal policy edits are forbidden.'], Response::HTTP_FORBIDDEN);
        }

        $userId = $auth['userId'] > 0 ? $auth['userId'] : null;
        $note = trim((string) ($payload['change_note'] ?? 'Updated via Editorial Policy API'));

        $saved = $this->policyRepository->savePolicyVersion($contextId, $payload, $userId, $note, 'update');
        $history = $this->policyRepository->getPolicyHistory($contextId, 20);

        return response()->json([
            'success' => true,
            'context_id' => $contextId,
            'active_policy' => $saved,
            'history' => $history,
        ], Response::HTTP_OK);
    }

    private function restoreJournalPolicy(IlluminateRequest $request): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, true);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $contextId = $auth['contextId'];
        if (!$this->userHasManagerOrAdminRole($auth['user'], $contextId)) {
            return response()->json(['error' => 'Insufficient role permissions to restore journal policy.'], Response::HTTP_FORBIDDEN);
        }

        $versionNumber = (int) ($request->input('version_number') ?? 0);
        if ($versionNumber <= 0) {
            return response()->json(['error' => 'Invalid target version_number.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $userId = $auth['userId'] > 0 ? $auth['userId'] : null;
        $note = trim((string) ($request->input('change_note') ?? ''));

        try {
            $restored = $this->policyRepository->restorePolicyVersion($contextId, $versionNumber, $userId, $note);
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'success' => true,
            'context_id' => $contextId,
            'active_policy' => $restored,
            'history' => $this->policyRepository->getPolicyHistory($contextId, 20),
        ], Response::HTTP_OK);
    }

    private function syncCitations(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, true);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $auth['contextId'], $submissionId);
        if ($subAuth['error'] !== null) {
            return $subAuth['error'];
        }
        $submission = $subAuth['submission'];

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
        $approvedIndicesRaw = $request->input('approvedReferenceIndices');
        $approvedMap = [];
        if (is_array($approvedIndicesRaw)) {
            foreach ($approvedIndicesRaw as $idxVal) {
                $approvedMap[(int) $idxVal] = true;
            }
        }
        $hasExplicitApprovalList = is_array($approvedIndicesRaw);

        $lines = [];
        $enrichedDoiCount = 0;
        $appliedCorrectionsCount = 0;

        foreach ($report['references'] ?? [] as $ref) {
            if (!empty($ref['is_duplicate'])) {
                continue;
            }
            $refIndex = (int) ($ref['index'] ?? 0);
            $suggestedAfter = trim((string) ($ref['verification']['suggested_correction']['after'] ?? ''));
            $hasSuggestion = !empty($ref['verification']['suggested_correction']['has_suggestion']) && $suggestedAfter !== '';

            // Apply suggested corrections ONLY when explicitly approved by editor; otherwise preserve original or DOI-appended text
            if ($hasExplicitApprovalList) {
                if ($hasSuggestion && !empty($approvedMap[$refIndex])) {
                    $text = $suggestedAfter;
                    $appliedCorrectionsCount++;
                } else {
                    $text = trim((string) ($ref['raw_text'] ?? ''));
                }
            } else {
                $text = trim((string) ($ref['enriched_text'] ?? $ref['raw_text'] ?? ''));
            }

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
            'appliedCorrectionsCount' => $appliedCorrectionsCount,
        ], Response::HTTP_OK);
    }

    private function getStatus(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        $auth = $this->authorizeContextAndUser($request, false);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $auth['contextId'], $submissionId);
        if ($subAuth['error'] !== null) {
            return $subAuth['error'];
        }

        $files = $this->collectEligibleFiles($submissionId);
        $selectedFileId = $request->query('submissionFileId') !== null ? (int) $request->query('submissionFileId') : null;
        $report = $this->repository->getLatestReport($submissionId, $selectedFileId);

        return response()->json([
            'submissionId' => $submissionId,
            'files' => $files,
            'report' => $report,
            'active_policy' => $this->policyRepository->getActivePolicy($auth['contextId']),
            'revisions' => $this->repository->getReportsBySubmission($submissionId, 20),
        ], Response::HTTP_OK);
    }

    private function runAudit(IlluminateRequest $request, int $submissionId): JsonResponse
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $auth = $this->authorizeContextAndUser($request, true);
        if ($auth['error'] !== null) {
            return $auth['error'];
        }
        $pkpRequest = $auth['pkpRequest'];
        $contextId = $auth['contextId'];
        $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $contextId, $submissionId);
        if ($subAuth['error'] !== null) {
            return $subAuth['error'];
        }
        $submission = $subAuth['submission'];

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
            $copiedBytes = 0;
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    break;
                }
                $copiedBytes += strlen($chunk);
                if ($copiedBytes > SecurityGuard::MAX_UPLOAD_BYTES) {
                    fclose($out);
                    fclose($stream);
                    return response()->json(['error' => 'Manuscript file exceeds maximum allowed audit size (50 MB).'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
                }
                fwrite($out, $chunk);
            }
            fclose($out);
            fclose($stream);

            $options = $this->plugin->getPluginOptions($contextId);
            $options['context_id'] = $contextId;
            $options['editorial_policy'] = $this->policyRepository->getActivePolicy($contextId);
            $requestedTypes = $request->input('crossRefTypes');
            if (is_array($requestedTypes)) {
                $options['cross_ref_types'] = ManuscriptElementAuditor::sanitizeTypes($requestedTypes);
            }
            $options['submission_authors'] = $this->extractSubmissionAuthorNames($submission);
            $ctxObj = $pkpRequest->getContext();
            if ($ctxObj !== null && method_exists($ctxObj, 'getLocalizedName')) {
                $ctxName = trim((string) $ctxObj->getLocalizedName());
                if ($ctxName !== '') {
                    $options['target_journal_name'] = $ctxName;
                }
            }

            $checksum = @hash_file('sha256', $tmpFile) ?: null;
            $forceRefresh = (bool) ($request->input('forceRefresh') ?? false);
            $syncFallback = (bool) ($request->input('syncFallback') ?? false);

            $options['submission_id'] = $submissionId;
            $options['submission_file_id'] = $targetFileId;
            $options['file_checksum'] = $checksum;
            $options['feedback_decisions'] = $this->feedbackRepository->getDecisionsForSubmission($contextId, $submissionId);
            $priorHistory = $this->repository->getReportsBySubmission($submissionId, 20);
            $options['version_label'] = 'v' . (count($priorHistory) + 1);
            $prevReport = $this->repository->getPreviousReportForRevision($submissionId, $targetFileId, $checksum);
            if ($prevReport !== null) {
                $options['previous_report'] = $prevReport;
                $options['previous_submission_file_id'] = $prevReport['meta']['submission_file_id'] ?? null;
                $options['previous_version_label'] = (string) ($prevReport['meta']['version_label'] ?? 'Previous');
            }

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
                $batch = $this->batchRepository->enqueueSingleItem(
                    $contextId,
                    $submissionId,
                    $targetFileId,
                    $displayName,
                    $checksum,
                    $reportId,
                    $userId,
                    65,
                    (int) ($options['batch_max_retries'] ?? 2)
                );
                $batchItemId = (int) ($batch['items'][0]['item_id'] ?? 0);
                if ($batchItemId > 0) {
                    $options['batch_id'] = $batch['batch_id'];
                    dispatch(new RunReferenceAuditJob($reportId, $submissionId, $targetFileId, $displayName, $options, $batchItemId));
                }
                $pending = $this->repository->getLatestReport($submissionId, $targetFileId);

                return response()->json([
                    'submissionId' => $submissionId,
                    'files' => $files,
                    'status' => $batchItemId > 0 ? 'queued' : 'already_queued',
                    'batch' => $batch,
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
            error_log('[OJS ReferenceChecker] runAudit failed for submission ' . $submissionId . ': ' . $e->getMessage());
            return response()->json([
                'error' => 'Failed to run reference verification. Please inspect the server logs or re-upload the file.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    private function exportHtml(IlluminateRequest $request, int $submissionId): Response
    {
        $auth = $this->authorizeContextAndUser($request, false);
        if ($auth['error'] !== null) {
            return response('Unauthorized editorial export request.', $auth['error']->getStatusCode());
        }
        $subAuth = $this->resolveAuthorizedSubmission($auth['user'], $auth['contextId'], $submissionId);
        if ($subAuth['error'] !== null) {
            return response('Forbidden or missing submission.', $subAuth['error']->getStatusCode());
        }
        $submission = $subAuth['submission'];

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

        if ($format === 'pdf') {
            $publication = $submission->getCurrentPublication();
            $subTitle = $publication ? (string) $publication->getLocalizedFullTitle() : '';
            $pdfBytes = $exporter->toPdfBinary($report, $locale, $subTitle);
            return response($pdfBytes, Response::HTTP_OK, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="audit-report-' . $submissionId . '.pdf"',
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
