<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();

            // Parent category (null = top-level category).
            // restrictOnDelete: a category that still has children cannot be deleted
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('categories')
                ->restrictOnDelete();

            $table->string('name');                  // English name
            $table->string('name_km')->nullable();   // Khmer name
            $table->string('slug')->unique();        // used in URLs, e.g. "mens-clothing"
            $table->text('description')->nullable();
            $table->string('image')->nullable();     // category image path
            $table->unsignedInteger('sort_order')->default(0); // display order
            $table->boolean('is_active')->default(true);       // false = hidden from the shop

            $table->timestamps();

            // Speeds up queries like "show active categories in order"
            $table->index(['is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};