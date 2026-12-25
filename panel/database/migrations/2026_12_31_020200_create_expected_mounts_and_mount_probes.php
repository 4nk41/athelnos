<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expected_mounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('machine_id')->nullable()->constrained('machines')->cascadeOnDelete();
            $table->string('mount_path', 200);
            $table->string('fs_type', 16)->default('local');
            $table->string('source', 255)->nullable();
            $table->boolean('enabled')->default(true);
            $table->unsignedTinyInteger('warning_percent')->nullable();
            $table->unsignedTinyInteger('critical_percent')->nullable();
            $table->unsignedTinyInteger('clear_percent')->nullable();
            $table->unsignedTinyInteger('inode_warning_percent')->nullable();
            $table->unsignedTinyInteger('inode_critical_percent')->nullable();
            $table->unsignedTinyInteger('inode_clear_percent')->nullable();
            $table->unsignedSmallInteger('probe_timeout_seconds')->nullable();
            $table->unsignedSmallInteger('stale_after_seconds')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'machine_id'], 'expected_mounts_scope_index');
            $table->index(['workspace_id', 'mount_path'], 'expected_mounts_path_index');
        });

        Schema::table('machines', function (Blueprint $table) {
            $table->json('mount_snapshot')->nullable();
            $table->timestamp('mount_snapshot_at')->nullable();
            $table->json('mount_probe_snapshot')->nullable();
            $table->timestamp('mount_probe_snapshot_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn(['mount_snapshot', 'mount_snapshot_at', 'mount_probe_snapshot', 'mount_probe_snapshot_at']);
        });

        Schema::dropIfExists('expected_mounts');
    }
};
