<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A diary of every conversation with the payment provider for one payment:
    // purchase, check, callback, close, and anything we refused. Secrets are never stored.
    public function up(): void
    {
        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);                         // purchase, check, callback, close, refused
            $table->string('result', 50)->nullable();           // e.g. paid, pending, unknown, ok, failed
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->json('data')->nullable();                   // what was sent / answered, cleaned
            $table->timestamps();

            $table->index(['payment_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_events');
    }
};
