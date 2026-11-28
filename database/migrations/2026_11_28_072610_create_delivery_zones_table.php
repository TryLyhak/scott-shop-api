<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();                       // e.g. "Phnom Penh"
            $table->string('name_km')->nullable();                  // Khmer name
            $table->decimal('fee', 8, 2);                           // delivery fee in USD
            $table->decimal('free_delivery_min', 10, 2)->nullable(); // order total for free delivery (empty = never free)
            $table->boolean('is_active')->default(true);            // false = we do not deliver here for now
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_zones');
    }
};
