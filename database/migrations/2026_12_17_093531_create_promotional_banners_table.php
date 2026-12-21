<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The banners of the home page carousel, managed by staff with promotions.manage.
     * Times are stored in UTC (staff type them in Phnom Penh time; the API converts them).
     */
    public function up(): void
    {
        Schema::create('promotional_banners', function (Blueprint $table) {
            $table->id();
            $table->string('title', 120);
            $table->string('title_km', 120)->nullable();
            $table->string('subtitle', 255)->nullable();
            $table->string('subtitle_km', 255)->nullable();
            $table->string('button_text', 40)->nullable();
            $table->string('button_text_km', 40)->nullable();
            // Only a page of the shop, e.g. /product-page?category=phones (never another site)
            $table->string('link_url', 255)->nullable();
            // The picture, on the "public" disk (banners/{id}/...)
            $table->string('image_path');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            // Empty = no limit (shown from now on / until switched off)
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // The shop asks "active banners, in order" on every home page visit
            $table->index(['is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotional_banners');
    }
};
