<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A chat between one customer and the store
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('users')->cascadeOnDelete();

            // open or closed. A customer's next message after "closed" starts a NEW conversation.
            $table->string('status', 10)->default('open');

            // The staff member looking after it (null = nobody yet)
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // ONE OPEN CONVERSATION PER CUSTOMER, checked by the database itself.
            // This column copies customer_id while the chat is open, and is NULL once it is closed.
            // The unique index refuses two open rows for one customer, but allows any number
            // of closed ones (NULL is never a duplicate). MySQL has no "unique where status = open".
            $table->unsignedBigInteger('open_customer_id')
                ->nullable()
                ->virtualAs("IF(status = 'open', customer_id, NULL)");
            $table->unique('open_customer_id');

            // The support list: newest message first, filtered by status
            $table->index(['status', 'last_message_at']);
        });

        // One message in a conversation
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();

            // customer or staff: who wrote it (clearer and faster than comparing ids)
            $table->string('sender_role', 10);

            $table->text('body'); // at most 2000 characters (checked in the Form Request)

            // When the OTHER side read it (null = not read yet)
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            // Paging through one conversation, and counting its unread messages
            $table->index(['conversation_id', 'id']);
            $table->index(['conversation_id', 'sender_role', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');
    }
};
