<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->json('filesystem_snapshot')->nullable()->after('disk_percent');
            $table->timestamp('filesystem_snapshot_at')->nullable()->after('filesystem_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn(['filesystem_snapshot', 'filesystem_snapshot_at']);
        });
    }
};
