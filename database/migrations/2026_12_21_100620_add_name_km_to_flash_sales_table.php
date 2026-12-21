<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The Khmer name of a flash sale, for the admin screens (the shop keeps showing the English name)
    public function up(): void
    {
        Schema::table('flash_sales', function (Blueprint $table) {
            $table->string('name_km', 120)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('flash_sales', function (Blueprint $table) {
            $table->dropColumn('name_km');
        });
    }
};
