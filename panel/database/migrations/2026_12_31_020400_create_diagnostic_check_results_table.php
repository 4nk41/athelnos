<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diagnostic_check_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('machine_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('source', 40);
            $table->string('external_id', 120)->nullable();
            $table->string('check_key', 120);
            $table->string('check_name', 160)->nullable();
            $table->string('check_type', 40)->default('custom');
            $table->string('status', 20);
            $table->string('service', 300)->nullable();
            $table->string('summary', 500)->nullable();
            $table->json('details')->nullable();
            $table->timestamp('observed_at');
            $table->timestamp('received_at')->useCurrent();
            $table->timestamps();

            $table->index(['workspace_id', 'observed_at']);
            $table->index(['workspace_id', 'machine_id', 'observed_at'], 'diagnostic_results_workspace_machine_observed_idx');
            $table->index(['workspace_id', 'source', 'external_id']);
            $table->index(['workspace_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diagnostic_check_results');
    }
};
