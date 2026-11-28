<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();

            $table->string('order_number', 30)->unique();   // e.g. SS-20261128-K7M2QX

            // A customer who has orders cannot be deleted (deactivate the account instead)
            $table->foreignId('user_id')->constrained()->restrictOnDelete();

            // pending, confirmed, processing, ready_to_ship, shipped, delivered, cancelled, returned
            $table->string('status', 20)->default('pending');

            // cod, khqr, aba, acleda
            $table->string('payment_method', 20);
            // pending, processing, paid, failed, cancelled, refunded
            $table->string('payment_status', 20)->default('pending');

            // Money, in USD
            $table->decimal('subtotal', 10, 2);
            $table->decimal('delivery_fee', 8, 2)->default(0);
            $table->decimal('discount_total', 10, 2)->default(0); // coupons and points come in a later phase
            $table->decimal('total', 10, 2);

            // A copy of the delivery address, so later address edits never change an old order
            $table->string('shipping_name');
            $table->string('shipping_phone', 20);
            $table->string('shipping_province');
            $table->string('shipping_district')->nullable();
            $table->string('shipping_address_line', 500);
            $table->string('delivery_zone')->nullable();

            $table->text('customer_note')->nullable();

            // Sent by the checkout form: a repeated request returns the same order
            $table->string('idempotency_key', 64)->nullable();

            $table->timestamps();

            // The same customer cannot create two orders with the same key
            $table->unique(['user_id', 'idempotency_key']);

            // Speed up the admin order list filters
            $table->index('status');
            $table->index('payment_status');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
