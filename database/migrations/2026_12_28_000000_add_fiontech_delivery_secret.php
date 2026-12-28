<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fiontech_deliveries', function (Blueprint $table) {
            $table->text('secret')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fiontech_deliveries', function (Blueprint $table) {
            $table->dropColumn('secret');
        });
    }
};
