<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_sync_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('integration_id');
            $table->string('provider', 40);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('failure_reason', 64)->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'provider', 'integration_id'], 'integration_sync_states_scope_unique');
            $table->index('integration_id', 'integration_sync_states_integration_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_sync_states');
    }
};
