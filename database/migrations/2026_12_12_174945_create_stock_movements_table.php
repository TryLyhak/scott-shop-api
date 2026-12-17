<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The stock history: one row for every change of a product's or an option's stock,
     * with the quantity before and after, why it changed, and the order or staff member.
     * Rows are only ever added, never changed.
     */
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            // The option (e.g. "M / Black"), or null for a product without options
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            // The option's name at that moment, so the history stays readable if the option is deleted
            $table->string('variant_label')->nullable();
            $table->integer('change');                       // + added, - taken
            $table->unsignedInteger('quantity_before');
            $table->unsignedInteger('quantity_after');
            // order_placed, order_cancelled, order_expired, refund_restock, manual_adjust,
            // product_created, variant_created
            $table->string('reason', 30);
            $table->string('note', 500)->nullable();         // the staff member's reason for a manual change
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // staff, when a person did it
            $table->timestamp('created_at')->nullable();

            $table->index(['product_id', 'created_at']);
            $table->index(['reason', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
