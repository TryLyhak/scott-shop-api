<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // One refund per payment (always the full amount: there are no partial refunds).
    // channel: simulated (the pretend bank), cash (handed back for Cash on Delivery)
    //          or payway_manual (staff refund it by hand in the PayWay portal).
    // status:  completed, or awaiting_manual until staff confirm the PayWay refund was done.
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            // UNIQUE: the same payment can never be refunded twice, even by two staff at once
            $table->foreignId('payment_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('USD');
            $table->string('channel', 20);
            $table->string('status', 20);
            $table->string('reason', 500);
            $table->boolean('restocked')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Filled when the money is really back with the customer
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            // The refund number shown in the PayWay portal, and a short note by staff
            $table->string('portal_reference', 100)->nullable();
            $table->string('completion_note', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
