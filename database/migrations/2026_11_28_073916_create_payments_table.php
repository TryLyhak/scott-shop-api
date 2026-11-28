<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();

            $table->string('method', 20);                    // cod, khqr, aba, acleda
            $table->string('status', 20)->default('pending'); // pending, processing, paid, failed, cancelled, refunded
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('USD');

            // The bank or provider's own transaction number (empty for cash on delivery)
            $table->string('provider_reference')->nullable();

            $table->timestamp('paid_at')->nullable();

            // Staff member who recorded the payment (cash collected on delivery)
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();

            $table->timestamps();

            // The same provider transaction can never be recorded twice (stops duplicate processing)
            $table->unique(['method', 'provider_reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
