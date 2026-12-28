<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fiontech_news_cursor', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedInteger('position');
        });
        DB::table('fiontech_news_cursor')->insert(['id' => 1, 'position' => 0]);
        Schema::table('fiontech_subscriptions', function (Blueprint $table) {
            $table->string('test_unsubscribe_hash', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('fiontech_subscriptions', function (Blueprint $table) {
            $table->dropUnique(['test_unsubscribe_hash']);
            $table->dropColumn('test_unsubscribe_hash');
        });
        Schema::dropIfExists('fiontech_news_cursor');
    }
};
