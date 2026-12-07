<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One campaign, e.g. "12.12 Flash Sale". It is "live" while it is active
        // and the current time is between starts_at and ends_at (no cron needed).
        Schema::create('flash_sales', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('description')->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            // Finding the live sales is a search on these columns
            $table->index(['is_active', 'starts_at', 'ends_at']);
        });

        // The products in a campaign, each with its own discount
        Schema::create('flash_sale_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flash_sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();

            // percent: value 20 = 20% off.   fixed: value 5 = $5 off each unit.
            $table->string('discount_type', 10);
            $table->decimal('discount_value', 10, 2);
            $table->timestamps();

            // A product appears only once in the same campaign
            $table->unique(['flash_sale_id', 'product_id']);
        });

        // Which campaign gave the price of an order line (null = normal price).
        // A campaign that was used by an order cannot be deleted (deactivate it instead).
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('flash_sale_id')->nullable()->after('variant_options')
                ->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('flash_sale_id');
        });

        Schema::dropIfExists('flash_sale_products');
        Schema::dropIfExists('flash_sales');
    }
};
