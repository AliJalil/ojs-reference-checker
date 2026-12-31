<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes;

use APP\plugins\generic\referenceChecker\services\Policy\PolicyTemplateRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-journal versioned Editorial Policy & Audit History Repository.
 *
 * Enforces strict journal `context_id` isolation across every read, write,
 * version lookup, and rollback operation. Supports both OJS 3.5 DB persistence
 * and standalone in-memory mode for unit/integration testing.
 */
class EditorialPolicyRepository
{
    private const POLICY_TABLE = 'reference_checker_policies';
    private const AUDIT_TABLE = 'reference_checker_policy_audit';

    private bool $inMemory;
    private static bool $tablesVerified = false;
    private int $nextPolicyId = 1;
    private int $nextAuditId = 1;

    /** @var array<int, array<int, array<string, mixed>>> Keyed strictly by context_id */
    private array $memoryPolicies = [];

    /** @var array<int, array<int, array<string, mixed>>> Keyed strictly by context_id */
    private array $memoryAuditLogs = [];

    public function __construct(bool $inMemory = false)
    {
        $this->inMemory = $inMemory;
    }

    /**
     * Retrieves the currently active policy for a specific journal context.
     * Falls back to a journal-isolated `standard_peer_review` baseline without leaking across contexts.
     *
     * @return array<string, mixed>
     */
    public function getActivePolicy(int $contextId): array
    {
        $this->assertValidContextId($contextId);

        if ($this->inMemory) {
            $versions = $this->memoryPolicies[$contextId] ?? [];
            for ($i = count($versions) - 1; $i >= 0; $i--) {
                if (!empty($versions[$i]['is_active'])) {
                    return $versions[$i];
                }
            }
            return PolicyTemplateRegistry::sanitizePolicy([
                'context_id' => $contextId,
                'template_id' => 'standard_peer_review',
                'version_number' => 1,
            ], $contextId);
        }

        $this->ensureTablesExist();
        $row = DB::table(self::POLICY_TABLE)
            ->where('context_id', $contextId)
            ->where('is_active', 1)
            ->orderByDesc('version_number')
            ->first();

        if (!$row) {
            return PolicyTemplateRegistry::sanitizePolicy([
                'context_id' => $contextId,
                'template_id' => 'standard_peer_review',
                'version_number' => 1,
            ], $contextId);
        }

        return $this->hydratePolicyRow($row, $contextId);
    }

    /**
     * Saves a new immutable policy version strictly within `$contextId`,
     * deactivates prior versions for `$contextId`, and records an audit log entry.
     *
     * @param array<string, mixed> $policyInput
     * @return array<string, mixed>
     */
    public function savePolicyVersion(
        int $contextId,
        array $policyInput,
        ?int $userId = null,
        string $changeNote = '',
        string $action = 'update'
    ): array {
        $this->assertValidContextId($contextId);

        if (isset($policyInput['context_id']) && (int) $policyInput['context_id'] > 0 && (int) $policyInput['context_id'] !== $contextId) {
            throw new \InvalidArgumentException(
                "Journal context isolation violation: payload context_id ({$policyInput['context_id']}) does not match target context_id ({$contextId})."
            );
        }

        $previous = $this->hasStoredVersions($contextId) ? $this->getActivePolicy($contextId) : null;
        $nextVersion = $this->getNextVersionNumber($contextId);

        $sanitized = PolicyTemplateRegistry::sanitizePolicy(array_merge($policyInput, [
            'context_id' => $contextId,
            'version_number' => $nextVersion,
        ]), $contextId);

        $now = gmdate('Y-m-d H:i:s');
        $diff = $previous !== null ? $this->diffPolicies($previous, $sanitized) : ['initial_version' => true];
        $diffSummary = json_encode($diff, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $record = array_merge($sanitized, [
            'is_active' => true,
            'created_by_user_id' => $userId,
            'change_note' => trim($changeNote),
            'created_at' => $now,
        ]);

        if ($this->inMemory) {
            $versions = $this->memoryPolicies[$contextId] ?? [];
            foreach ($versions as &$v) {
                $v['is_active'] = false;
            }
            unset($v);

            $record['policy_id'] = $this->nextPolicyId++;
            $versions[] = $record;
            $this->memoryPolicies[$contextId] = $versions;

            $this->memoryAuditLogs[$contextId][] = [
                'audit_id' => $this->nextAuditId++,
                'context_id' => $contextId,
                'policy_id' => $record['policy_id'],
                'version_number' => $nextVersion,
                'action' => $action,
                'actor_user_id' => $userId,
                'change_note' => trim($changeNote),
                'diff_summary' => $diff,
                'snapshot' => $record,
                'created_at' => $now,
            ];

            return $record;
        }

        $this->ensureTablesExist();
        $policyJson = json_encode([
            'policy_name' => $sanitized['policy_name'],
            'template_id' => $sanitized['template_id'],
            'rules' => $sanitized['rules'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $policyId = DB::transaction(static function () use ($contextId, $nextVersion, $sanitized, $policyJson, $userId, $changeNote, $action, $diffSummary, $record, $now): int {
            DB::table(self::POLICY_TABLE)
                ->where('context_id', $contextId)
                ->update(['is_active' => 0]);

            $id = (int) DB::table(self::POLICY_TABLE)->insertGetId([
                'context_id' => $contextId,
                'version_number' => $nextVersion,
                'template_id' => (string) $sanitized['template_id'],
                'policy_name' => (string) $sanitized['policy_name'],
                'policy_json' => $policyJson,
                'policy_hash' => (string) $sanitized['policy_hash'],
                'is_active' => 1,
                'created_by_user_id' => $userId,
                'change_note' => trim($changeNote),
                'created_at' => $now,
            ], 'policy_id');

            $snapshotRecord = $record;
            $snapshotRecord['policy_id'] = $id;

            DB::table(self::AUDIT_TABLE)->insert([
                'context_id' => $contextId,
                'policy_id' => $id,
                'version_number' => $nextVersion,
                'action' => $action,
                'actor_user_id' => $userId,
                'change_note' => trim($changeNote),
                'diff_summary_json' => $diffSummary,
                'snapshot_json' => json_encode($snapshotRecord, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                'created_at' => $now,
            ]);

            return $id;
        });

        $record['policy_id'] = $policyId;

        return $record;
    }

    /**
     * Fetches a specific historical version strictly scoped to `$contextId`.
     *
     * @return array<string, mixed>|null
     */
    public function getPolicyVersion(int $contextId, int $versionNumber): ?array
    {
        $this->assertValidContextId($contextId);

        if ($this->inMemory) {
            foreach ($this->memoryPolicies[$contextId] ?? [] as $v) {
                if ((int) $v['version_number'] === $versionNumber && (int) $v['context_id'] === $contextId) {
                    return $v;
                }
            }
            return null;
        }

        $this->ensureTablesExist();
        $row = DB::table(self::POLICY_TABLE)
            ->where('context_id', $contextId)
            ->where('version_number', $versionNumber)
            ->first();

        return $row ? $this->hydratePolicyRow($row, $contextId) : null;
    }

    /**
     * Restores an older version within the SAME journal `$contextId` by cloning it
     * as a new active version, keeping history append-only and auditable.
     *
     * @return array<string, mixed>
     */
    public function restorePolicyVersion(
        int $contextId,
        int $targetVersionNumber,
        ?int $userId = null,
        string $changeNote = ''
    ): array {
        $this->assertValidContextId($contextId);

        $target = $this->getPolicyVersion($contextId, $targetVersionNumber);
        if ($target === null || (int) $target['context_id'] !== $contextId) {
            throw new \RuntimeException("Policy version v{$targetVersionNumber} not found in journal context {$contextId}.");
        }

        $note = trim($changeNote) !== ''
            ? trim($changeNote)
            : "Restored from policy v{$targetVersionNumber}";

        return $this->savePolicyVersion(
            $contextId,
            [
                'context_id' => $contextId,
                'template_id' => $target['template_id'],
                'policy_name' => $target['policy_name'],
                'rules' => $target['rules'],
            ],
            $userId,
            $note,
            'restore'
        );
    }

    /**
     * Returns version & audit history strictly isolated to `$contextId`.
     *
     * @return array<string, mixed>
     */
    public function getPolicyHistory(int $contextId, int $limit = 30): array
    {
        $this->assertValidContextId($contextId);

        if ($this->inMemory) {
            $versions = array_reverse($this->memoryPolicies[$contextId] ?? []);
            $audits = array_reverse($this->memoryAuditLogs[$contextId] ?? []);
            return [
                'context_id' => $contextId,
                'versions' => array_slice($versions, 0, $limit),
                'audit_log' => array_slice($audits, 0, $limit),
            ];
        }

        $this->ensureTablesExist();
        $rows = DB::table(self::POLICY_TABLE)
            ->where('context_id', $contextId)
            ->orderByDesc('version_number')
            ->limit($limit)
            ->get();

        $versions = [];
        foreach ($rows as $r) {
            $versions[] = $this->hydratePolicyRow($r, $contextId);
        }

        $auditRows = DB::table(self::AUDIT_TABLE)
            ->where('context_id', $contextId)
            ->orderByDesc('audit_id')
            ->limit($limit)
            ->get();

        $audits = [];
        foreach ($auditRows as $a) {
            $audits[] = [
                'audit_id' => (int) $a->audit_id,
                'context_id' => (int) $a->context_id,
                'policy_id' => (int) $a->policy_id,
                'version_number' => (int) $a->version_number,
                'action' => (string) $a->action,
                'actor_user_id' => $a->actor_user_id !== null ? (int) $a->actor_user_id : null,
                'change_note' => (string) ($a->change_note ?? ''),
                'diff_summary' => json_decode((string) ($a->diff_summary_json ?? '{}'), true) ?: [],
                'created_at' => (string) $a->created_at,
            ];
        }

        return [
            'context_id' => $contextId,
            'versions' => $versions,
            'audit_log' => $audits,
        ];
    }

    /**
     * Computes field-level diff between two sanitized policies for audit trail inspection.
     *
     * @param array<string, mixed> $oldPolicy
     * @param array<string, mixed> $newPolicy
     * @return array<string, mixed>
     */
    public function diffPolicies(array $oldPolicy, array $newPolicy): array
    {
        $changes = [];
        if (($oldPolicy['template_id'] ?? '') !== ($newPolicy['template_id'] ?? '')) {
            $changes['template_id'] = [
                'from' => $oldPolicy['template_id'] ?? null,
                'to' => $newPolicy['template_id'] ?? null,
            ];
        }
        if (($oldPolicy['policy_name'] ?? '') !== ($newPolicy['policy_name'] ?? '')) {
            $changes['policy_name'] = [
                'from' => $oldPolicy['policy_name'] ?? null,
                'to' => $newPolicy['policy_name'] ?? null,
            ];
        }

        $oldRules = is_array($oldPolicy['rules'] ?? null) ? $oldPolicy['rules'] : [];
        $newRules = is_array($newPolicy['rules'] ?? null) ? $newPolicy['rules'] : [];
        foreach (PolicyTemplateRegistry::RULE_KEYS as $key) {
            if (($oldRules[$key] ?? null) !== ($newRules[$key] ?? null)) {
                $changes["rules.{$key}"] = [
                    'from' => $oldRules[$key] ?? null,
                    'to' => $newRules[$key] ?? null,
                ];
            }
        }

        return $changes;
    }

    private function hasStoredVersions(int $contextId): bool
    {
        if ($this->inMemory) {
            return !empty($this->memoryPolicies[$contextId]);
        }
        $this->ensureTablesExist();
        return DB::table(self::POLICY_TABLE)->where('context_id', $contextId)->exists();
    }

    private function getNextVersionNumber(int $contextId): int
    {
        if ($this->inMemory) {
            $max = 0;
            foreach ($this->memoryPolicies[$contextId] ?? [] as $v) {
                $max = max($max, (int) $v['version_number']);
            }
            return $max + 1;
        }
        $this->ensureTablesExist();
        $max = DB::table(self::POLICY_TABLE)->where('context_id', $contextId)->max('version_number');
        return ((int) $max) + 1;
    }

    private function hydratePolicyRow(object $row, int $expectedContextId): array
    {
        $rowContextId = (int) $row->context_id;
        if ($rowContextId !== $expectedContextId) {
            throw new \RuntimeException("Context isolation mismatch: expected {$expectedContextId}, got {$rowContextId}.");
        }
        $decoded = json_decode((string) $row->policy_json, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $sanitized = PolicyTemplateRegistry::sanitizePolicy([
            'context_id' => $rowContextId,
            'policy_id' => (int) $row->policy_id,
            'version_number' => (int) $row->version_number,
            'template_id' => (string) $row->template_id,
            'policy_name' => (string) $row->policy_name,
            'rules' => $decoded['rules'] ?? [],
        ], $expectedContextId);

        $sanitized['is_active'] = (bool) $row->is_active;
        $sanitized['created_by_user_id'] = $row->created_by_user_id !== null ? (int) $row->created_by_user_id : null;
        $sanitized['change_note'] = (string) ($row->change_note ?? '');
        $sanitized['created_at'] = (string) $row->created_at;

        return $sanitized;
    }

    private function assertValidContextId(int $contextId): void
    {
        if ($contextId <= 0) {
            throw new \InvalidArgumentException("Journal context_id must be a positive integer (got {$contextId}).");
        }
    }

    private function ensureTablesExist(): void
    {
        if (self::$tablesVerified) {
            return;
        }
        if (!Schema::hasTable(self::POLICY_TABLE) || !Schema::hasTable(self::AUDIT_TABLE)) {
            (new migration\ReferenceCheckerMigration())->up();
        }
        self::$tablesVerified = true;
    }
}
