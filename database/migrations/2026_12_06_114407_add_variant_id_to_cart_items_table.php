<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            // Which variant of the product (empty for products without variants).
            // If the variant is deleted, the cart line goes with it.
            $table->foreignId('variant_id')
                ->nullable()
                ->after('product_id')
                ->constrained('product_variants')
                ->cascadeOnDelete();

            // The same product + variant can appear only once per cart.
            // This index goes first: MySQL needs an index that starts with cart_id for its foreign key.
            $table->unique(['cart_id', 'product_id', 'variant_id'], 'cart_items_cart_product_variant_unique');
        });

        // Now the old rule ("one line per product") can go, so two variants can sit side by side
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropUnique(['cart_id', 'product_id']);
        });
    }

    public function down(): void
    {
        // Variant lines cannot exist in the old shape, so remove them first
        DB::table('cart_items')->whereNotNull('variant_id')->delete();

        Schema::table('cart_items', function (Blueprint $table) {
            $table->unique(['cart_id', 'product_id']);
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropUnique('cart_items_cart_product_variant_unique');
            $table->dropConstrainedForeignId('variant_id');
        });
    }
};
