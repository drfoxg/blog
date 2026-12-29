<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fiontech_erasure_cases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('subject_hash', 64)->nullable()->unique();
            $table->timestamp('received_at');
            $table->timestamp('database_erased_at')->nullable();
            $table->timestamp('exports_erased_at')->nullable();
            $table->timestamp('closed_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiontech_erasure_cases');
    }
};
