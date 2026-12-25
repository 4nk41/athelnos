<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->timestamp('updates_validated_at', 6)->nullable();
            $table->timestamp('updates_invalidated_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn(['updates_validated_at', 'updates_invalidated_at']);
        });
    }
};
