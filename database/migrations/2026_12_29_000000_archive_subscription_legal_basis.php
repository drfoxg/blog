<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fiontech_consent_documents', function (Blueprint $table) {
            $table->json('legal_basis')->nullable();
        });
        Schema::table('fiontech_subscription_events', function (Blueprint $table) {
            $table->string('source', 32)->nullable();
        });
        $catalog = require resource_path('fiontech/subscription-legal-basis.php');
        foreach ($catalog as $purpose => $versions) {
            foreach ($versions as $version => $entry) {
                $query = DB::table('fiontech_consent_documents')->where(compact('purpose', 'version'));
                $text = $query->value('document');
                if (null !== $text && hash('sha256', str_replace("\r\n", "\n", $text)) === $entry['sha256_lf']) {
                    $query->update(['legal_basis' => json_encode($entry['laws'], JSON_THROW_ON_ERROR)]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('fiontech_subscription_events', function (Blueprint $table) {
            $table->dropColumn('source');
        });
        Schema::table('fiontech_consent_documents', function (Blueprint $table) {
            $table->dropColumn('legal_basis');
        });
    }
};
