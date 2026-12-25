<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Queued monitor alerts, one row per workspace, alert, channel and target.
        Schema::create('alert_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('monitor_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event', 60);
            $table->string('channel', 20);
            $table->text('target');
            $table->string('dedupe_key', 64)->unique();
            $table->longText('payload');
            $table->string('state', 20)->default('queued');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->string('reason_code', 60)->nullable();
            $table->string('reason', 200)->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'monitor_id', 'created_at']);
            $table->index(['state', 'next_attempt_at']);
            $table->index(['state', 'lease_expires_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_deliveries');
    }
};
