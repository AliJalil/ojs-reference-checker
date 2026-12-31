<?php

declare(strict_types=1);

namespace APP\plugins\generic\referenceChecker\classes\migration;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class ReferenceCheckerMigration extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('reference_checker_reports')) {
            Schema::create('reference_checker_reports', function (Blueprint $table): void {
                $table->bigIncrements('report_id');
                $table->unsignedBigInteger('context_id')->index();
                $table->unsignedBigInteger('submission_id')->index();
                $table->unsignedBigInteger('submission_file_id')->index();
                $table->string('file_name', 512);
                $table->string('file_checksum', 64)->nullable();
                $table->unsignedBigInteger('checked_by_user_id')->nullable();
                $table->string('status', 32)->default('completed');
                $table->mediumText('summary_json');
                $table->longText('report_json');
                $table->timestamps();
                $table->index(['submission_id', 'submission_file_id', 'file_checksum', 'status'], 'rc_rep_sub_file_chk');
                $table->index(['context_id', 'status', 'report_id'], 'rc_rep_ctx_status_id');
            });
        }

        if (!Schema::hasTable('reference_checker_cache')) {
            Schema::create('reference_checker_cache', function (Blueprint $table): void {
                $table->string('cache_key', 64)->primary();
                $table->longText('response_json');
                $table->unsignedBigInteger('expires_at')->index();
            });
        }

        if (!Schema::hasTable('reference_checker_policies')) {
            Schema::create('reference_checker_policies', function (Blueprint $table): void {
                $table->bigIncrements('policy_id');
                $table->unsignedBigInteger('context_id')->index();
                $table->unsignedInteger('version_number');
                $table->string('template_id', 64);
                $table->string('policy_name', 190);
                $table->longText('policy_json');
                $table->string('policy_hash', 64)->index();
                $table->tinyInteger('is_active')->default(1);
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->string('change_note', 255)->nullable();
                $table->dateTime('created_at');
                $table->index(['context_id', 'is_active'], 'rc_policy_ctx_active');
                $table->unique(['context_id', 'version_number'], 'rc_policy_ctx_ver_uq');
            });
        }

        if (!Schema::hasTable('reference_checker_policy_audit')) {
            Schema::create('reference_checker_policy_audit', function (Blueprint $table): void {
                $table->bigIncrements('audit_id');
                $table->unsignedBigInteger('context_id')->index();
                $table->unsignedBigInteger('policy_id')->index();
                $table->unsignedInteger('version_number');
                $table->string('action', 32);
                $table->unsignedBigInteger('actor_user_id')->nullable();
                $table->string('change_note', 255)->nullable();
                $table->longText('diff_summary_json');
                $table->longText('snapshot_json');
                $table->dateTime('created_at');
                $table->index(['context_id', 'created_at'], 'rc_policy_audit_ctx_time');
            });
        }

        if (!Schema::hasTable('reference_checker_batches')) {
            Schema::create('reference_checker_batches', function (Blueprint $table): void {
                $table->bigIncrements('batch_id');
                $table->unsignedBigInteger('context_id')->index();
                $table->string('batch_name', 190);
                $table->string('status', 32)->default('queued')->index();
                $table->unsignedSmallInteger('priority')->default(50);
                $table->unsignedSmallInteger('max_concurrency')->default(2);
                $table->unsignedSmallInteger('max_retries')->default(2);
                $table->unsignedInteger('retry_backoff_seconds')->default(30);
                $table->unsignedInteger('total_items')->default(0);
                $table->unsignedInteger('completed_items')->default(0);
                $table->unsignedInteger('failed_items')->default(0);
                $table->unsignedInteger('cancelled_items')->default(0);
                $table->unsignedInteger('skipped_duplicates')->default(0);
                $table->tinyInteger('cancel_requested')->default(0);
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->longText('options_json')->nullable();
                $table->dateTime('started_at')->nullable();
                $table->dateTime('finished_at')->nullable();
                $table->timestamps();
                $table->index(['context_id', 'status'], 'rc_batch_ctx_status');
            });
        }

        if (!Schema::hasTable('reference_checker_batch_items')) {
            Schema::create('reference_checker_batch_items', function (Blueprint $table): void {
                $table->bigIncrements('item_id');
                $table->unsignedBigInteger('batch_id')->nullable()->index();
                $table->unsignedBigInteger('context_id')->index();
                $table->unsignedBigInteger('submission_id')->index();
                $table->unsignedBigInteger('submission_file_id')->default(0);
                $table->string('file_name', 512)->default('');
                $table->string('file_checksum', 64)->nullable();
                $table->string('dedup_key', 64)->index();
                $table->unsignedBigInteger('report_id')->nullable();
                $table->string('status', 32)->default('queued')->index();
                $table->unsignedSmallInteger('priority')->default(50);
                $table->unsignedTinyInteger('progress_pct')->default(0);
                $table->string('current_stage', 64)->default('queued');
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->unsignedSmallInteger('max_attempts')->default(3);
                $table->dateTime('next_retry_at')->nullable()->index();
                $table->string('worker_token', 64)->nullable()->index();
                $table->dateTime('heartbeat_at')->nullable()->index();
                $table->tinyInteger('cancel_requested')->default(0);
                $table->string('last_error', 500)->nullable();
                $table->longText('failure_diagnostics_json')->nullable();
                $table->dateTime('started_at')->nullable();
                $table->dateTime('finished_at')->nullable();
                $table->timestamps();
                $table->index(['context_id', 'status', 'priority', 'item_id'], 'rc_bitem_sched');
                $table->index(['context_id', 'dedup_key', 'status'], 'rc_bitem_ctx_dedup_st');
            });
        }

        if (!Schema::hasTable('reference_checker_feedback_decisions')) {
            Schema::create('reference_checker_feedback_decisions', function (Blueprint $table): void {
                $table->bigIncrements('decision_id');
                $table->unsignedBigInteger('context_id')->index();
                $table->unsignedBigInteger('submission_id')->index();
                $table->unsignedBigInteger('report_id')->nullable()->index();
                $table->string('item_key', 96);
                $table->string('section_key', 64)->default('full_manuscript');
                $table->string('requirement_level', 32)->default('recommendation');
                $table->string('decision_status', 32)->default('pending');
                $table->text('original_comment_en');
                $table->text('original_comment_ar');
                $table->text('edited_comment')->nullable();
                $table->string('editor_note', 500)->nullable();
                $table->unsignedBigInteger('decided_by_user_id')->nullable();
                $table->dateTime('decided_at')->nullable();
                $table->timestamps();
                $table->unique(['context_id', 'submission_id', 'item_key'], 'rc_fb_ctx_sub_key_uq');
            });
        }

        $this->ensureCompositeIndexes();
    }

    /**
     * Safely adds composite indexes to pre-existing installations upgraded from earlier plugin versions.
     */
    private function ensureCompositeIndexes(): void
    {
        $targets = [
            'reference_checker_reports' => [
                ['cols' => ['submission_id', 'submission_file_id', 'file_checksum', 'status'], 'name' => 'rc_rep_sub_file_chk'],
                ['cols' => ['context_id', 'status', 'report_id'], 'name' => 'rc_rep_ctx_status_id'],
            ],
            'reference_checker_batch_items' => [
                ['cols' => ['context_id', 'dedup_key', 'status'], 'name' => 'rc_bitem_ctx_dedup_st'],
            ],
        ];
        foreach ($targets as $tableName => $indexes) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }
            foreach ($indexes as $idx) {
                try {
                    Schema::table($tableName, static function (Blueprint $table) use ($idx): void {
                        $table->index($idx['cols'], $idx['name']);
                    });
                } catch (\Throwable) {
                    // Index already exists on this installation
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reference_checker_feedback_decisions');
        Schema::dropIfExists('reference_checker_batch_items');
        Schema::dropIfExists('reference_checker_batches');
        Schema::dropIfExists('reference_checker_policy_audit');
        Schema::dropIfExists('reference_checker_policies');
        Schema::dropIfExists('reference_checker_cache');
        Schema::dropIfExists('reference_checker_reports');
    }
}
