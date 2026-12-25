<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_source_status', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('machine_id')->constrained()->cascadeOnDelete();
            $table->timestamp('last_receipt_at')->nullable();
            $table->timestamp('last_received_at')->nullable();
            $table->timestamp('last_accepted_at')->nullable();
            $table->string('last_drop_reason', 40)->nullable();
            $table->timestamp('last_dropped_at')->nullable();
            $table->timestamp('last_drop_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'machine_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_source_status');
    }
};
