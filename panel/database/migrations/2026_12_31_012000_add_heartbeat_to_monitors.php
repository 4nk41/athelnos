<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->unsignedInteger('cadence_seconds')->nullable()->after('interval_seconds');
            $table->unsignedInteger('grace_seconds')->nullable()->after('cadence_seconds');
            $table->string('heartbeat_token_hash', 64)->nullable()->after('grace_seconds');
            $table->timestamp('last_heartbeat_at')->nullable()->after('heartbeat_token_hash');
            $table->string('last_heartbeat_result', 10)->nullable()->after('last_heartbeat_at');
            $table->string('last_heartbeat_source', 80)->nullable()->after('last_heartbeat_result');
            $table->string('last_heartbeat_message', 200)->nullable()->after('last_heartbeat_source');
        });
    }

    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->dropColumn([
                'cadence_seconds',
                'grace_seconds',
                'heartbeat_token_hash',
                'last_heartbeat_at',
                'last_heartbeat_result',
                'last_heartbeat_source',
                'last_heartbeat_message',
            ]);
        });
    }
};
