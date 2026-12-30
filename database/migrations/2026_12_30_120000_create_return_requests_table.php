<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A customer ASKS to send a delivered order back. Staff approve or refuse it.
    // The money itself is a refund (the refunds table): a request never moves money.
    public function up(): void
    {
        Schema::create('return_requests', function (Blueprint $table) {
            $table->id();
            // UNIQUE: one request per order, even when the button is pressed twice
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('reason', 30);
            $table->string('note', 1000)->nullable();
            // requested, approved or refused
            $table->string('status', 20)->default('requested');
            // Filled when staff decide. The message is shown to the customer.
            $table->string('staff_message', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('return_requests');
    }
};
