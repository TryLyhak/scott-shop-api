<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One points account per customer
        Schema::create('loyalty_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();

            // Signed: it can go below 0 only when a returned order takes back points already spent
            $table->integer('balance')->default(0);
            $table->timestamps();
        });

        // Every change to a balance, one row each. The balance never changes without a row here.
        Schema::create('loyalty_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('loyalty_accounts')->cascadeOnDelete();

            // earned, redeemed, refunded, reversed, expired or adjusted
            $table->string('type', 20);

            // + adds points, - removes points
            $table->integer('points');
            $table->integer('balance_after');

            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note')->nullable();

            // The staff member who made a manual adjustment (null for automatic rows)
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            // Only set on "earned" rows when expiry is switched on
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('created_at')->nullable();

            // One order can be earned, redeemed, refunded and reversed only ONCE each.
            // Manual adjustments have no order (null), so they are not limited.
            $table->unique(['order_id', 'type']);
            $table->index(['account_id', 'id']);
        });

        // What the order paid with points (kept apart from the coupon discount)
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('loyalty_points_used')->default(0)->after('coupon_code');
            $table->decimal('loyalty_discount', 10, 2)->default(0)->after('loyalty_points_used');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['loyalty_points_used', 'loyalty_discount']);
        });

        Schema::dropIfExists('loyalty_transactions');
        Schema::dropIfExists('loyalty_accounts');
    }
};
