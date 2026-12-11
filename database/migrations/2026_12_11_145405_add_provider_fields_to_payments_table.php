<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Which gateway created this payment: simulated (the pretend bank) or payway
            $table->string('gateway', 20)->nullable()->after('is_sandbox');

            // The link that opens the ABA Mobile app on a phone, with this payment ready to pay
            $table->text('deeplink')->nullable()->after('qr_payload');

            // The last status the provider told us (e.g. PENDING, APPROVED, CANCELLED) and when we asked
            $table->string('provider_status', 50)->nullable()->after('deeplink');
            $table->timestamp('checked_at')->nullable()->after('provider_status');
        });

        // The online payments created so far were all made by the pretend bank
        DB::table('payments')->whereNotNull('merchant_reference')->update(['gateway' => 'simulated']);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['gateway', 'deeplink', 'provider_status', 'checked_at']);
        });
    }
};
