<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes;

use APP\plugins\generic\referenceChecker\classes\migration\ReferenceCheckerMigration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Persists editorial review decisions (approved / modified / rejected / pending)
 * for generated author-facing feedback suggestions strictly scoped by journal context
 * and submission ID, preserving an auditable record without auto-sending messages.
 */
class FeedbackDecisionRepository
{
    public const TABLE = 'reference_checker_feedback_decisions';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_MODIFIED = 'modified';
    public const STATUS_REJECTED = 'rejected';

    /** @var string[] */
    public const VALID_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_MODIFIED,
        self::STATUS_REJECTED,
    ];

    private bool $inMemory;
    private static bool $tablesVerified = false;
    private int $nextId = 1;

    /** @var array<string, array<string, mixed>> Keyed by "{contextId}:{submissionId}:{itemKey}" */
    private array $memoryRecords = [];

    /** @var array<int, array<string, mixed>> Append-only decision audit log for in-memory mode */
    private array $memoryAuditLog = [];

    public function __construct(bool $inMemory = false)
    {
        $this->inMemory = $inMemory;
    }

    /**
     * Loads all saved feedback decisions for a submission keyed by `item_key`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getDecisionsForSubmission(int $contextId, int $submissionId): array
    {
        $this->assertValidIds($contextId, $submissionId);

        if ($this->inMemory) {
            $out = [];
            $prefix = "{$contextId}:{$submissionId}:";
            foreach ($this->memoryRecords as $k => $rec) {
                if (str_starts_with($k, $prefix)) {
                    $out[(string) $rec['item_key']] = $rec;
                }
            }
            return $out;
        }

        $this->ensureTableExists();
        $rows = DB::table(self::TABLE)
            ->where('context_id', $contextId)
            ->where('submission_id', $submissionId)
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $hydrated = $this->hydrateRow($row);
            $out[(string) $hydrated['item_key']] = $hydrated;
        }
        return $out;
    }

    /**
     * Records or updates an editorial decision (approve, modify wording, or reject)
     * for a specific generated feedback suggestion.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function saveDecision(
        int $contextId,
        int $submissionId,
        string $itemKey,
        string $decisionStatus,
        array $payload = [],
        ?int $userId = null
    ): array {
        $this->assertValidIds($contextId, $submissionId);
        $cleanKey = trim($itemKey);
        if ($cleanKey === '') {
            throw new \InvalidArgumentException('Feedback item_key cannot be empty.');
        }

        $status = strtolower(trim($decisionStatus));
        if (!in_array($status, self::VALID_STATUSES, true)) {
            $status = self::STATUS_PENDING;
        }

        $edited = isset($payload['edited_comment']) ? trim((string) $payload['edited_comment']) : null;
        if ($status === self::STATUS_MODIFIED && ($edited === null || $edited === '')) {
            throw new \InvalidArgumentException('Edited comment text is required when decision_status is "modified".');
        }

        $now = gmdate('Y-m-d H:i:s');
        $sectionKey = trim((string) ($payload['section_key'] ?? 'full_manuscript')) ?: 'full_manuscript';
        $reqLevel = in_array((string) ($payload['requirement_level'] ?? ''), ['mandatory', 'recommendation'], true)
            ? (string) $payload['requirement_level']
            : 'recommendation';
        $origEn = (string) ($payload['original_comment_en'] ?? '');
        $origAr = (string) ($payload['original_comment_ar'] ?? '');
        $note = isset($payload['editor_note']) ? mb_substr(trim((string) $payload['editor_note']), 0, 500, 'UTF-8') : null;
        $reportId = isset($payload['report_id']) ? (int) $payload['report_id'] : null;

        $record = [
            'context_id' => $contextId,
            'submission_id' => $submissionId,
            'report_id' => $reportId,
            'item_key' => mb_substr($cleanKey, 0, 96, 'UTF-8'),
            'section_key' => mb_substr($sectionKey, 0, 64, 'UTF-8'),
            'requirement_level' => $reqLevel,
            'decision_status' => $status,
            'original_comment_en' => $origEn,
            'original_comment_ar' => $origAr,
            'edited_comment' => $edited,
            'editor_note' => $note,
            'decided_by_user_id' => $userId,
            'decided_at' => $status !== self::STATUS_PENDING ? $now : null,
            'updated_at' => $now,
        ];

        if ($this->inMemory) {
            $compositeKey = "{$contextId}:{$submissionId}:{$record['item_key']}";
            $existing = $this->memoryRecords[$compositeKey] ?? null;
            $record['decision_id'] = $existing ? (int) $existing['decision_id'] : $this->nextId++;
            $record['created_at'] = $existing ? (string) $existing['created_at'] : $now;
            $this->memoryRecords[$compositeKey] = $record;
            $this->memoryAuditLog[] = [
                'context_id' => $contextId,
                'submission_id' => $submissionId,
                'item_key' => $record['item_key'],
                'decision_status' => $status,
                'decided_by_user_id' => $userId,
                'decided_at' => $now,
            ];
            return $record;
        }

        $this->ensureTableExists();
        DB::table(self::TABLE)->updateOrInsert(
            [
                'context_id' => $contextId,
                'submission_id' => $submissionId,
                'item_key' => $record['item_key'],
            ],
            [
                'report_id' => $reportId,
                'section_key' => $record['section_key'],
                'requirement_level' => $reqLevel,
                'decision_status' => $status,
                'original_comment_en' => $origEn,
                'original_comment_ar' => $origAr,
                'edited_comment' => $edited,
                'editor_note' => $note,
                'decided_by_user_id' => $userId,
                'decided_at' => $record['decided_at'],
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );

        $saved = DB::table(self::TABLE)
            ->where('context_id', $contextId)
            ->where('submission_id', $submissionId)
            ->where('item_key', $record['item_key'])
            ->first();

        return $saved ? $this->hydrateRow($saved) : $record;
    }

    /**
     * @param array<int, array<string, mixed>> $batchDecisions
     * @return array<string, array<string, mixed>>
     */
    public function saveBatchDecisions(int $contextId, int $submissionId, array $batchDecisions, ?int $userId = null): array
    {
        $saved = [];
        foreach ($batchDecisions as $d) {
            if (!is_array($d) || empty($d['item_key'])) {
                continue;
            }
            $rec = $this->saveDecision(
                $contextId,
                $submissionId,
                (string) $d['item_key'],
                (string) ($d['decision_status'] ?? self::STATUS_PENDING),
                $d,
                $userId
            );
            $saved[(string) $rec['item_key']] = $rec;
        }
        return $saved;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getDecisionAuditTrail(int $contextId, int $submissionId): array
    {
        if ($this->inMemory) {
            return array_values(array_filter(
                $this->memoryAuditLog,
                static fn(array $e): bool => (int) $e['context_id'] === $contextId && (int) $e['submission_id'] === $submissionId
            ));
        }

        $decisions = array_values($this->getDecisionsForSubmission($contextId, $submissionId));
        return array_values(array_filter(
            $decisions,
            static fn(array $d): bool => ($d['decision_status'] ?? self::STATUS_PENDING) !== self::STATUS_PENDING
        ));
    }

    private function assertValidIds(int $contextId, int $submissionId): void
    {
        if ($contextId <= 0 || $submissionId <= 0) {
            throw new \InvalidArgumentException("Valid positive context_id ({$contextId}) and submission_id ({$submissionId}) are required.");
        }
    }

    private function hydrateRow(object $row): array
    {
        return [
            'decision_id' => (int) $row->decision_id,
            'context_id' => (int) $row->context_id,
            'submission_id' => (int) $row->submission_id,
            'report_id' => $row->report_id !== null ? (int) $row->report_id : null,
            'item_key' => (string) $row->item_key,
            'section_key' => (string) $row->section_key,
            'requirement_level' => (string) $row->requirement_level,
            'decision_status' => (string) $row->decision_status,
            'original_comment_en' => (string) $row->original_comment_en,
            'original_comment_ar' => (string) $row->original_comment_ar,
            'edited_comment' => $row->edited_comment !== null ? (string) $row->edited_comment : null,
            'editor_note' => $row->editor_note !== null ? (string) $row->editor_note : null,
            'decided_by_user_id' => $row->decided_by_user_id !== null ? (int) $row->decided_by_user_id : null,
            'decided_at' => $row->decided_at !== null ? (string) $row->decided_at : null,
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    private function ensureTableExists(): void
    {
        if (self::$tablesVerified) {
            return;
        }
        if (!Schema::hasTable(self::TABLE)) {
            (new ReferenceCheckerMigration())->up();
        }
        self::$tablesVerified = true;
    }
}
