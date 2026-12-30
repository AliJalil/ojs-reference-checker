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
            });
        }

        if (!Schema::hasTable('reference_checker_cache')) {
            Schema::create('reference_checker_cache', function (Blueprint $table): void {
                $table->string('cache_key', 64)->primary();
                $table->longText('response_json');
                $table->unsignedBigInteger('expires_at')->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reference_checker_cache');
        Schema::dropIfExists('reference_checker_reports');
    }
}
