<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_usage_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('admitted_rows')->default(0);
            $table->unsignedBigInteger('admitted_bytes')->default(0);
            $table->unsignedBigInteger('dropped_rows')->default(0);
            $table->unsignedBigInteger('dropped_bytes')->default(0);
            $table->timestamp('full_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_usage_days');
    }
};
