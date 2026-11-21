<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Runs when we execute "php artisan migrate"
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->after('email');   // customer phone number
            $table->string('avatar')->nullable()->after('phone');      // profile image path
            $table->string('language', 2)->default('en')->after('avatar'); // 'en' or 'km'
            $table->boolean('is_active')->default(true)->after('language'); // false = account disabled
        });
    }

    // Runs when we undo the migration (php artisan migrate:rollback)
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['phone', 'avatar', 'language', 'is_active']);
        });
    }
};
