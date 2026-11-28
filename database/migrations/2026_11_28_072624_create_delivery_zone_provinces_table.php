<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zone_provinces', function (Blueprint $table) {
            $table->id();

            // If a zone is deleted, its province links are deleted too
            $table->foreignId('delivery_zone_id')->constrained()->cascadeOnDelete();

            // "unique": each province belongs to exactly one zone
            $table->string('province')->unique();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_zone_provinces');
    }
};
