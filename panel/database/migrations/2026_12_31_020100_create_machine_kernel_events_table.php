<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machine_kernel_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('machine_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 40);
            $table->string('severity', 16)->default('info');
            $table->string('source', 200);
            $table->unsignedBigInteger('occurred_at');
            $table->string('summary', 500);
            $table->string('detail', 1000)->nullable();
            $table->json('data')->nullable();
            $table->boolean('maintenance')->default(false);
            $table->string('fingerprint', 64);
            $table->timestamps();

            $table->unique(['machine_id', 'fingerprint']);
            $table->index(['workspace_id', 'occurred_at']);
            $table->index(['machine_id', 'occurred_at']);
            $table->index(['workspace_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_kernel_events');
    }
};
