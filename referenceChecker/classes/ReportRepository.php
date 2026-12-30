<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes;

use APP\plugins\generic\referenceChecker\classes\migration\ReferenceCheckerMigration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ReportRepository
{
    private const REPORTS_TABLE = 'reference_checker_reports';
    private const CACHE_TABLE = 'reference_checker_cache';

    public function ensureTablesExist(): void
    {
        if (!Schema::hasTable(self::REPORTS_TABLE) || !Schema::hasTable(self::CACHE_TABLE)) {
            $migration = new ReferenceCheckerMigration();
            $migration->up();
        }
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
