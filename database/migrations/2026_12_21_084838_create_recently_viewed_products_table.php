<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The products a signed-in customer looked at (newest first, at most 20 kept).
     * Guests keep their list in the browser instead.
     */
    public function up(): void
    {
        Schema::create('recently_viewed_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            // With milliseconds, so two quick views keep their order
            $table->timestamp('viewed_at', 3);

            // One row per customer and product: a second view only moves it to the top.
            // The database refuses a duplicate, even when two views arrive at the same moment.
            $table->unique(['user_id', 'product_id']);
            $table->index(['user_id', 'viewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recently_viewed_products');
    }
};
