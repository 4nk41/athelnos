<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            $table->uuid('drill_job_id')->nullable()->index()->after('restored_at');
            $table->string('drill_state', 16)->nullable()->after('drill_job_id');
            $table->string('drill_error', 1000)->nullable()->after('drill_state');
            $table->json('drill_report')->nullable()->after('drill_error');
            $table->timestamp('drilled_at')->nullable()->after('drill_report');
            $table->foreignId('drilled_by')->nullable()->after('drilled_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            // SQLite will not drop a column referenced by an index.
            $table->dropIndex(['drill_job_id']);
            $table->dropConstrainedForeignId('drilled_by');
            $table->dropColumn(['drill_job_id', 'drill_state', 'drill_error', 'drill_report', 'drilled_at']);
        });
    }
};
