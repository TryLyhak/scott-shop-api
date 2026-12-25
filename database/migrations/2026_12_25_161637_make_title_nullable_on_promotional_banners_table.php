<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// A banner title is optional (a banner can be only a picture). Only the column changes: no data is dropped.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotional_banners', function (Blueprint $table) {
            // change() keeps only what is written here, so the length is written again
            $table->string('title', 120)->nullable()->change();
        });
    }

    public function down(): void
    {
        // A banner saved without a title gets "Banner #id", so the column can be required again
        DB::table('promotional_banners')
            ->whereNull('title')
            ->update(['title' => DB::raw("CONCAT('Banner #', id)")]);

        Schema::table('promotional_banners', function (Blueprint $table) {
            $table->string('title', 120)->nullable(false)->change();
        });
    }
};
