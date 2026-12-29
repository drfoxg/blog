<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fiontech_subscriptions', function (Blueprint $table) {
            $table->string('mail_renewal', 64)->nullable();
        });

        Schema::create('fiontech_unsubscribe_links', function (Blueprint $table) {
            $table->string('token_hash', 64)->primary();
            $table->foreignId('subscription_id')->constrained('fiontech_subscriptions')->cascadeOnDelete();
        });

        DB::table('fiontech_subscriptions')->select('id', 'unsubscribe_hash', 'test_unsubscribe_hash')->chunkById(200, function ($subscriptions) {
            $links = [];
            foreach ($subscriptions as $subscription) {
                foreach (array_filter([$subscription->unsubscribe_hash, $subscription->test_unsubscribe_hash]) as $hash) {
                    $links[] = ['token_hash' => $hash, 'subscription_id' => $subscription->id];
                }
            }
            if ($links) {
                DB::table('fiontech_unsubscribe_links')->insertOrIgnore($links);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiontech_unsubscribe_links');
        Schema::table('fiontech_subscriptions', function (Blueprint $table) {
            $table->dropColumn('mail_renewal');
        });
    }
};
