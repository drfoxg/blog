<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fiontech_consent_documents', function (Blueprint $table) {
            $table->id();
            $table->string('purpose', 24);
            $table->string('version', 80);
            $table->string('sha256', 64);
            $table->longText('document');
            $table->unique(['purpose', 'version']);
        });
        Schema::create('fiontech_contacts', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_key')->unique();
            $table->string('fingerprint', 64);
            $table->longText('payload');
            $table->string('consent_version', 80);
            $table->timestamp('consented_at');
            $table->timestamp('last_contact_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('fiontech_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->string('email_hash', 64)->unique();
            $table->text('email');
            $table->string('status', 16);
            $table->string('mail_version', 80);
            $table->timestamp('mail_consented_at');
            $table->string('advertising_version', 80)->nullable();
            $table->timestamp('advertising_consented_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('confirm_hash', 64)->nullable()->unique();
            $table->text('confirm_secret')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('unsubscribe_hash', 64)->nullable()->unique();
            $table->timestamps();
        });
        Schema::create('fiontech_subscription_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('fiontech_subscriptions')->cascadeOnDelete();
            $table->string('purpose', 24);
            $table->string('version', 80)->nullable();
            $table->string('action', 16);
            $table->timestamp('occurred_at');
        });
        Schema::create('fiontech_deliveries', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 24);
            $table->foreignId('contact_id')->nullable()->constrained('fiontech_contacts')->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('fiontech_subscriptions')->cascadeOnDelete();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('locked_until')->nullable();
            $table->string('claim', 64)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->index(['status', 'available_at']);
        });
        Schema::create('fiontech_analytics_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('key_hash', 64)->unique();
            $table->string('version', 80);
            $table->timestamp('accepted_at');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiontech_deliveries');
        Schema::dropIfExists('fiontech_analytics_receipts');
        Schema::dropIfExists('fiontech_subscription_events');
        Schema::dropIfExists('fiontech_subscriptions');
        Schema::dropIfExists('fiontech_contacts');
        Schema::dropIfExists('fiontech_consent_documents');
    }
};
