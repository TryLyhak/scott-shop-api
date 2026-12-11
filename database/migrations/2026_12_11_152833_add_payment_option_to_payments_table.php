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
            // The provider's own option this payment was created with, e.g. PayWay's
            // abapay_khqr_deeplink (ABA) or abapay_khqr (KHQR). A check must use the same one.
            $table->string('payment_option', 30)->nullable()->after('gateway');
        });

        // Until now PayWay only made ABA payments, always with abapay_khqr_deeplink
        DB::table('payments')
            ->where('gateway', 'payway')
            ->where('method', 'aba')
            ->update(['payment_option' => 'abapay_khqr_deeplink']);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('payment_option');
        });
    }
};
