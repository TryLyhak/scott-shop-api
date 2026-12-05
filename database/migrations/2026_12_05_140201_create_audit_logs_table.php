<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();

            // Who did it. If that account is ever deleted, the entry stays (with no name).
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('action', 60);                    // e.g. "customer.deactivated"
            $table->string('subject_type', 40)->nullable();  // e.g. "user", "delivery_zone"
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('description', 500);              // a sentence a person can read
            $table->json('metadata')->nullable();            // details, e.g. old and new values (never passwords)
            $table->string('ip_address', 45)->nullable();

            // Filled in by the database itself. There is no updated_at: entries never change.
            $table->timestamp('created_at')->useCurrent();

            $table->index('action');
            $table->index(['subject_type', 'subject_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
