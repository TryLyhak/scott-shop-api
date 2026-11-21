<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('addresses', function (Blueprint $table) {
            $table->id();

            // The customer who owns this address (deleted together with the user)
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('label', 50);            // e.g. "Home", "Office"
            $table->string('recipient_name');       // who receives the delivery
            $table->string('phone', 20);            // contact number for the courier
            $table->string('province');             // e.g. "Phnom Penh" (used later for delivery fees)
            $table->string('district')->nullable(); // district / khan
            $table->string('address_line');         // street, house number, landmarks
            $table->boolean('is_default')->default(false); // the address pre-selected at checkout

            $table->timestamps();

            // Speeds up "get all addresses of this user"
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('addresses');
    }
};
