<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes;

use APP\plugins\generic\referenceChecker\classes\migration\ReferenceCheckerMigration;
use APP\plugins\generic\referenceChecker\services\DashboardAnalyticsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ReportRepository
{
    private const REPORTS_TABLE = 'reference_checker_reports';
    private const CACHE_TABLE = 'reference_checker_cache';
    private static bool $tablesVerified = false;

    public function ensureTablesExist(): void
    {
        if (self::$tablesVerified) {
            return;
        }
        if (!Schema::hasTable(self::REPORTS_TABLE) || !Schema::hasTable(self::CACHE_TABLE)) {
            $migration = new ReferenceCheckerMigration();
            $migration->up();
        }
        self::$tablesVerified = true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLatestReport(int $submissionId, ?int $submissionFileId = null): ?array
    {
        $this->ensureTablesExist();

        $query = DB::table(self::REPORTS_TABLE)
            ->where('submission_id', $submissionId);

        if ($submissionFileId !== null && $submissionFileId > 0) {
            $query->where('submission_file_id', $submissionFileId);
        }

        $row = $query
            ->orderByDesc('report_id')
            ->first();

        if (!$row) {
            return null;
        }

        $report = json_decode((string) $row->report_json, true);
        if (!is_array($report)) {
            return null;
        }

        $report['meta'] = array_merge($report['meta'] ?? [], [
            'report_id' => (int) $row->report_id,
            'context_id' => (int) $row->context_id,
            'submission_id' => (int) $row->submission_id,
            'submission_file_id' => (int) $row->submission_file_id,
            'file_name' => (string) $row->file_name,
            'file_checksum' => $row->file_checksum !== null ? (string) $row->file_checksum : null,
            'checked_by_user_id' => $row->checked_by_user_id !== null ? (int) $row->checked_by_user_id : null,
            'status' => (string) $row->status,
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ]);

        return $report;
    }

    /**
     * Lists chronological revision audit history for a submission, linking every report
     * to its OJS submission_file_id, file name, and SHA-256 checksum.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getReportsBySubmission(int $submissionId, int $limit = 50): array
    {
        $this->ensureTablesExist();

        $rows = DB::table(self::REPORTS_TABLE)
            ->where('submission_id', $submissionId)
            ->where('status', 'completed')
            ->orderByDesc('report_id')
            ->limit($limit)
            ->get();

        $total = count($rows);
        $history = [];
        $idx = 0;
        foreach ($rows as $row) {
            $summary = json_decode((string) ($row->summary_json ?? '{}'), true);
            $history[] = [
                'report_id' => (int) $row->report_id,
                'revision_number' => $total - $idx,
                'context_id' => (int) $row->context_id,
                'submission_id' => (int) $row->submission_id,
                'submission_file_id' => (int) $row->submission_file_id,
                'file_name' => (string) $row->file_name,
                'file_checksum' => $row->file_checksum !== null ? (string) $row->file_checksum : null,
                'checked_by_user_id' => $row->checked_by_user_id !== null ? (int) $row->checked_by_user_id : null,
                'status' => (string) $row->status,
                'summary' => is_array($summary) ? $summary : [],
                'created_at' => (string) ($row->created_at ?? ''),
            ];
            $idx++;
        }

        return $history;
    }

    /**
     * Fetches a specific report by report_id strictly scoped to `$submissionId`.
     *
     * @return array<string, mixed>|null
     */
    public function getReportById(int $submissionId, int $reportId): ?array
    {
        $this->ensureTablesExist();

        $row = DB::table(self::REPORTS_TABLE)
            ->where('submission_id', $submissionId)
            ->where('report_id', $reportId)
            ->first();

        if (!$row) {
            return null;
        }

        $report = json_decode((string) $row->report_json, true);
        if (!is_array($report)) {
            return null;
        }

        $report['meta'] = array_merge($report['meta'] ?? [], [
            'report_id' => (int) $row->report_id,
            'context_id' => (int) $row->context_id,
            'submission_id' => (int) $row->submission_id,
            'submission_file_id' => (int) $row->submission_file_id,
            'file_name' => (string) $row->file_name,
            'file_checksum' => $row->file_checksum !== null ? (string) $row->file_checksum : null,
            'checked_by_user_id' => $row->checked_by_user_id !== null ? (int) $row->checked_by_user_id : null,
            'status' => (string) $row->status,
            'created_at' => (string) ($row->created_at ?? ''),
        ]);

        return $report;
    }

    /**
     * Finds the most recent prior completed report for a submission (preferring a different
     * submission_file_id or an earlier report), for automatic revision tracking links.
     *
     * @return array<string, mixed>|null
     */
    public function getPreviousReportForRevision(int $submissionId, int $currentSubmissionFileId, ?string $currentChecksum = null): ?array
    {
        $this->ensureTablesExist();

        $diffFile = DB::table(self::REPORTS_TABLE)
            ->where('submission_id', $submissionId)
            ->where('status', 'completed')
            ->where('submission_file_id', '!=', $currentSubmissionFileId)
            ->orderByDesc('report_id')
            ->first();

        if ($diffFile) {
            return $this->getReportById($submissionId, (int) $diffFile->report_id);
        }

        if ($currentChecksum !== null && $currentChecksum !== '') {
            $diffHash = DB::table(self::REPORTS_TABLE)
                ->where('submission_id', $submissionId)
                ->where('status', 'completed')
                ->where('file_checksum', '!=', $currentChecksum)
                ->orderByDesc('report_id')
                ->first();
            if ($diffHash) {
                return $this->getReportById($submissionId, (int) $diffHash->report_id);
            }
        }

        return null;
    }

    /**
     * Aggregates journal-level analytics solely from real persisted reports and batch queues
     * strictly isolated by `$contextId`.
     *
     * @param array<string, mixed> $activePolicy
     * @return array<string, mixed>
     */
    public function getJournalAnalytics(int $contextId, int $limit = 500, array $activePolicy = []): array
    {
        $this->ensureTablesExist();

        $rows = DB::table(self::REPORTS_TABLE)
            ->select(['report_id', 'submission_id', 'submission_file_id', 'file_name', 'file_checksum', 'summary_json', 'created_at'])
            ->where('context_id', $contextId)
            ->where('status', 'completed')
            ->orderByDesc('report_id')
            ->limit($limit)
            ->get();

        $stored = [];
        foreach ($rows as $row) {
            $sum = json_decode((string) ($row->summary_json ?? '{}'), true);
            $stored[] = [
                'report_id' => (int) $row->report_id,
                'submission_id' => (int) $row->submission_id,
                'submission_file_id' => (int) $row->submission_file_id,
                'file_name' => (string) $row->file_name,
                'file_checksum' => $row->file_checksum !== null ? (string) $row->file_checksum : null,
                'summary' => is_array($sum) ? $sum : [],
                'created_at' => (string) ($row->created_at ?? ''),
            ];
        }

        $batches = (new BatchJobRepository())->getBatchesByContext($contextId, 100);
        return (new DashboardAnalyticsService())->computeJournalAnalytics($contextId, $stored, $batches, $activePolicy);
    }

    /**
     * Returns an existing report immediately if the exact file SHA-256 was already audited.
     *
     * @return array<string, mixed>|null
     */
    public function getReportByChecksum(int $submissionId, int $submissionFileId, string $checksum): ?array
    {
        $this->ensureTablesExist();

        $row = DB::table(self::REPORTS_TABLE)
            ->where('submission_id', $submissionId)
            ->where('submission_file_id', $submissionFileId)
            ->where('file_checksum', $checksum)
            ->where('status', 'completed')
            ->orderByDesc('report_id')
            ->first();

        if (!$row) {
            return null;
        }

        $report = json_decode((string) $row->report_json, true);
        if (!is_array($report)) {
            return null;
        }

        $report['meta'] = array_merge($report['meta'] ?? [], [
            'report_id' => (int) $row->report_id,
            'context_id' => (int) $row->context_id,
            'submission_id' => (int) $row->submission_id,
            'submission_file_id' => (int) $row->submission_file_id,
            'file_name' => (string) $row->file_name,
            'file_checksum' => $row->file_checksum !== null ? (string) $row->file_checksum : null,
            'checked_by_user_id' => $row->checked_by_user_id !== null ? (int) $row->checked_by_user_id : null,
            'status' => (string) $row->status,
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
            'served_from_checksum' => true,
        ]);

        return $report;
    }

    /**
     * @param array<string, mixed> $report
     */
    public function saveReport(
        int $contextId,
        int $submissionId,
        int $submissionFileId,
        string $fileName,
        ?string $fileChecksum,
        ?int $checkedByUserId,
        array $report
    ): int {
        $this->ensureTablesExist();

        $now = date('Y-m-d H:i:s');
        $summaryJson = json_encode($report['summary'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $reportJson = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return (int) DB::table(self::REPORTS_TABLE)->insertGetId([
            'context_id' => $contextId,
            'submission_id' => $submissionId,
            'submission_file_id' => $submissionFileId,
            'file_name' => mb_substr($fileName, 0, 512),
            'file_checksum' => $fileChecksum,
            'checked_by_user_id' => $checkedByUserId,
            'status' => 'completed',
            'summary_json' => $summaryJson,
            'report_json' => $reportJson,
            'created_at' => $now,
            'updated_at' => $now,
        ], 'report_id');
    }

    /**
     * Creates a placeholder report row with status="queued" for asynchronous background execution.
     *
     * @param string[] $crossRefTypes
     */
    public function createPendingReport(
        int $contextId,
        int $submissionId,
        int $submissionFileId,
        string $fileName,
        ?string $fileChecksum,
        ?int $checkedByUserId,
        array $crossRefTypes = []
    ): int {
        $this->ensureTablesExist();

        $now = date('Y-m-d H:i:s');
        $placeholder = [
            'meta' => [
                'file_name' => $fileName,
                'submission_id' => $submissionId,
                'submission_file_id' => $submissionFileId,
                'status' => 'queued',
                'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ],
            'warnings' => [],
            'summary' => [],
            'references' => [],
            'orphan_citations' => [],
            'cross_references' => [
                'enabled' => $crossRefTypes !== [],
                'enabled_types' => $crossRefTypes,
                'summary' => [],
                'elements' => [],
                'missing_targets' => [],
                'positional_warnings' => [],
                'structural_issues' => [],
            ],
            'forensics' => [],
        ];

        return (int) DB::table(self::REPORTS_TABLE)->insertGetId([
            'context_id' => $contextId,
            'submission_id' => $submissionId,
            'submission_file_id' => $submissionFileId,
            'file_name' => mb_substr($fileName, 0, 512),
            'file_checksum' => $fileChecksum,
            'checked_by_user_id' => $checkedByUserId,
            'status' => 'queued',
            'summary_json' => '{}',
            'report_json' => json_encode($placeholder, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'report_id');
    }

    public function markReportProcessing(int $reportId): void
    {
        $this->ensureTablesExist();
        DB::table(self::REPORTS_TABLE)
            ->where('report_id', $reportId)
            ->update([
                'status' => 'processing',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }

    /**
     * @param array<string, mixed> $report
     */
    public function updateCompletedReport(int $reportId, array $report): void
    {
        $this->ensureTablesExist();
        $summaryJson = json_encode($report['summary'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $reportJson = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        DB::table(self::REPORTS_TABLE)
            ->where('report_id', $reportId)
            ->update([
                'status' => 'completed',
                'summary_json' => $summaryJson,
                'report_json' => $reportJson,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }

    public function markReportFailed(int $reportId, string $errorMessage): void
    {
        try {
            $this->ensureTablesExist();
            $payload = [
                'meta' => [
                    'report_id' => $reportId,
                    'status' => 'failed',
                    'error' => mb_substr($errorMessage, 0, 500, 'UTF-8'),
                    'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ],
                'warnings' => [$errorMessage],
                'summary' => [],
                'references' => [],
                'orphan_citations' => [],
            ];
            DB::table(self::REPORTS_TABLE)
                ->where('report_id', $reportId)
                ->update([
                    'status' => 'failed',
                    'report_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
        } catch (Throwable) {
            // Avoid throwing inside failure handler
        }
    }

    /**
     * Removes expired API cache entries and marks stalled queued/processing jobs as failed.
     *
     * @return array{purged_cache: int, stalled_jobs: int}
     */
    public function cleanupExpiredData(int $staleJobSeconds = 1800): array
    {
        $this->ensureTablesExist();
        $purgedCache = (int) DB::table(self::CACHE_TABLE)
            ->where('expires_at', '<', time())
            ->delete();

        $cutoff = date('Y-m-d H:i:s', time() - max(300, $staleJobSeconds));
        $stalled = (int) DB::table(self::REPORTS_TABLE)
            ->whereIn('status', ['queued', 'processing'])
            ->where('updated_at', '<', $cutoff)
            ->update([
                'status' => 'failed',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        return [
            'purged_cache' => $purgedCache,
            'stalled_jobs' => $stalled,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCache(string $key): ?array
    {
        try {
            $this->ensureTablesExist();
            $hashedKey = substr(hash('sha256', $key), 0, 64);
            $row = DB::table(self::CACHE_TABLE)
                ->where('cache_key', $hashedKey)
                ->where('expires_at', '>', time())
                ->first();

            if (!$row) {
                return null;
            }

            $decoded = json_decode((string) $row->response_json, true);
            return is_array($decoded) ? $decoded : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function setCache(string $key, array $data, int $ttlSeconds = 604800): void
    {
        try {
            $this->ensureTablesExist();
            $hashedKey = substr(hash('sha256', $key), 0, 64);
            $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                return;
            }

            DB::table(self::CACHE_TABLE)->updateOrInsert(
                ['cache_key' => $hashedKey],
                [
                    'response_json' => $encoded,
                    'expires_at' => time() + max(60, $ttlSeconds),
                ]
            );

            // Opportunistic light cleanup of expired cache entries (1% chance)
            if (random_int(1, 100) === 1) {
                DB::table(self::CACHE_TABLE)->where('expires_at', '<', time())->delete();
            }
        } catch (Throwable) {
            // Silently ignore cache write issues so verification never fails
        }
    }
}
