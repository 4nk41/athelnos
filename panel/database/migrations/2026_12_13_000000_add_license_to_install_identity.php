<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('install_identity', function (Blueprint $table) {
            // The encrypted offline license token. Never exposed to callers.
            $table->text('license_token')->nullable();
            $table->timestamp('license_updated_at')->nullable();
        });
        Schema::table('daemon_enrolments', function (Blueprint $table) {
            // Treat pre-upgrade commands conservatively until they expire.
            $table->boolean('replaceable')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('daemon_enrolments', function (Blueprint $table) {
            $table->dropColumn('replaceable');
        });
        Schema::table('install_identity', function (Blueprint $table) {
            $table->dropColumn(['license_token', 'license_updated_at']);
        });
    }
};
