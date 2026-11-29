<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // When an unpaid online order is cancelled automatically (empty for cash on delivery)
            $table->timestamp('payment_expires_at')->nullable()->after('payment_status');
            $table->index('payment_expires_at');
        });

        Schema::table('payments', function (Blueprint $table) {
            // Our own unique number for this payment request. A bank confirmation names it.
            $table->string('merchant_reference', 64)->nullable()->unique()->after('currency');

            // True for fake payments made in sandbox mode
            $table->boolean('is_sandbox')->default(false)->after('merchant_reference');

            // The text inside the QR code shown to the customer
            $table->text('qr_payload')->nullable()->after('is_sandbox');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['merchant_reference']);
            $table->dropColumn(['merchant_reference', 'is_sandbox', 'qr_payload']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['payment_expires_at']);
            $table->dropColumn('payment_expires_at');
        });
    }
};
