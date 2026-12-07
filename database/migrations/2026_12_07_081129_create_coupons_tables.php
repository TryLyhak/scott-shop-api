<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();

            // Always stored in uppercase, e.g. WELCOME10
            $table->string('code', 40)->unique();
            $table->string('description')->nullable();

            // percent: value 10 = 10% off.   fixed: value 5 = $5 off.
            $table->string('type', 10);
            $table->decimal('value', 10, 2);

            $table->decimal('min_subtotal', 10, 2)->nullable(); // the cart must be worth at least this
            $table->decimal('max_discount', 10, 2)->nullable(); // upper limit of a percent discount

            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();

            $table->unsignedInteger('usage_limit')->nullable();          // in total
            $table->unsignedSmallInteger('per_customer_limit')->nullable(); // for one customer

            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // One row for each order that used a coupon
        Schema::create('coupon_usages', function (Blueprint $table) {
            $table->id();

            // A coupon that was used cannot be deleted (deactivate it instead)
            $table->foreignId('coupon_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();

            $table->decimal('discount_amount', 10, 2);

            // Set when the order is cancelled: a released use no longer counts towards the limits
            $table->timestamp('released_at')->nullable();

            $table->timestamps();

            $table->unique('order_id');
            $table->index(['coupon_id', 'user_id']);
        });

        // The order keeps a copy of the code, so the history stays readable
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('coupon_id')->nullable()->after('discount_total')->constrained()->nullOnDelete();
            $table->string('coupon_code', 40)->nullable()->after('coupon_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
            $table->dropColumn('coupon_code');
        });

        Schema::dropIfExists('coupon_usages');
        Schema::dropIfExists('coupons');
    }
};
