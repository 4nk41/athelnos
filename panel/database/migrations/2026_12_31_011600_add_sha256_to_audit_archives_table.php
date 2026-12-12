<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_archives', function (Blueprint $table) {
            $table->string('sha256', 64)->nullable()->after('path');
            $table->string('format', 16)->default('jsonl-v1')->after('sha256');
        });
    }

    public function down(): void
    {
        Schema::table('audit_archives', function (Blueprint $table) {
            $table->dropColumn(['format', 'sha256']);
        });
    }
};
