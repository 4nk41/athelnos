<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_archives', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('from_id');
            $table->unsignedBigInteger('through_id');
            $table->string('disk', 64);
            $table->string('path', 500);
            $table->unsignedInteger('entries');
            $table->unsignedBigInteger('bytes');
            $table->timestamps();

            $table->index('through_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_archives');
    }
};
