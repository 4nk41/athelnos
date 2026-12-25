<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->string('expected_header_name', 100)->nullable();
            $table->string('expected_header_value', 200)->nullable();
            $table->boolean('follow_redirects')->default(false);
            $table->string('expected_redirect_location', 2048)->nullable();
            $table->string('expected_final_url', 2048)->nullable();
            $table->string('expected_final_origin', 255)->nullable();
            $table->string('dns_record_type', 10)->nullable();
            $table->string('expected_dns_value', 500)->nullable();
        });

        Schema::table('monitor_checks', function (Blueprint $table) {
            $table->json('details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('monitor_checks', function (Blueprint $table) {
            $table->dropColumn('details');
        });

        Schema::table('monitors', function (Blueprint $table) {
            $table->dropColumn([
                'expected_header_name',
                'expected_header_value',
                'follow_redirects',
                'expected_redirect_location',
                'expected_final_url',
                'expected_final_origin',
                'dns_record_type',
                'expected_dns_value',
            ]);
        });
    }
};
