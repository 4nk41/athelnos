<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->json('alert_routing')->nullable();
            $table->json('alert_thresholds')->nullable();
            $table->json('alert_escalation')->nullable();
        });

        Schema::table('machines', function (Blueprint $table) {
            $table->json('filesystem_metrics')->nullable();
        });

        Schema::table('alert_deliveries', function (Blueprint $table) {
            $table->string('severity', 16)->nullable()->after('event');
            $table->string('target_type', 20)->nullable()->after('target');
            $table->string('target_key', 200)->nullable()->after('target_type');
            $table->timestamp('acknowledged_at')->nullable()->after('accepted_at');
            $table->foreignId('acknowledged_by')->nullable()->after('acknowledged_at')->constrained('users')->nullOnDelete();
            $table->timestamp('escalate_at')->nullable()->after('acknowledged_by');
            $table->timestamp('escalated_at')->nullable()->after('escalate_at');
            $table->unsignedTinyInteger('escalation_level')->default(0)->after('escalated_at');

            $table->index(['workspace_id', 'state', 'escalate_at']);
            $table->index('acknowledged_at');
        });
    }

    public function down(): void
    {
        Schema::table('alert_deliveries', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'state', 'escalate_at']);
            $table->dropIndex(['acknowledged_at']);
            $table->dropConstrainedForeignId('acknowledged_by');
            $table->dropColumn([
                'severity',
                'target_type',
                'target_key',
                'acknowledged_at',
                'escalate_at',
                'escalated_at',
                'escalation_level',
            ]);
        });

        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn('filesystem_metrics');
        });

        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn(['alert_routing', 'alert_thresholds', 'alert_escalation']);
        });
    }
};
