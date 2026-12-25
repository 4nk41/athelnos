<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discovered_systemd_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('machine_id')->constrained()->cascadeOnDelete();
            $table->string('service_key', 255);
            $table->string('state', 16)->default('observed');
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_removed_at')->nullable();
            $table->timestamp('last_report_at')->nullable();
            $table->unsignedBigInteger('source_scanned_at')->nullable();
            $table->timestamps();

            $table->unique(['machine_id', 'service_key']);
            $table->index(['machine_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discovered_systemd_services');
    }
};
