<?php

namespace Tests\Feature;

use App\Events\ChatMessageSent;
use App\Events\ChatMessagesRead;
use App\Events\ConversationUpdated;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\ChatService;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

// Step 34 Part B2: who may listen on the private channels, and which live events the chat sends.
// No Reverb server runs during tests: phpunit.xml sets BROADCAST_CONNECTION=null.
class ChatBroadcastTest extends TestCase
{
    private const ADMIN = '/api/v1/admin/chat/conversations';

    // The channel sign-in needs a real (Pusher-protocol) driver to sign its answer.
    // Signing is pure maths with the secret: nothing connects to a server.
    // Port 1 is closed on purpose, so a real broadcast fails fast (see the "Reverb is down" test).
    private function useReverbDriver(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => '1',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 1,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
        ]);

        // The channel rules were registered on the "null" driver at boot: register them again
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
    }

    // Asks to join a private channel, the way Echo does it (with the bearer token)
    private function joinAs(?User $user, string $channel)
    {
        if ($user) {
            Sanctum::actingAs($user);
        }

        return $this->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-{$channel}",
        ]);
    }

    private function chatOf(User $customer, string $body = 'Hello'): Conversation
    {
        return app(ChatService::class)->sendAsCustomer($customer, $body)->conversation;
    }

    // The channel names an event is sent on, e.g. ['private-chat.staff']
    private function channelsOf(object $event): array
    {
        return collect($event->broadcastOn())->map(fn ($channel) => $channel->name)->all();
    }

    // ---- Channel authorization ----

    public function test_a_customer_may_only_listen_to_their_own_chat(): void
    {
        $this->useReverbDriver();
        $dara = $this->makeCustomer();
        $sokha = $this->makeCustomer();
        $darasChat = $this->chatOf($dara);

        $this->joinAs($dara, "chat.conversation.{$darasChat->id}")
            ->assertOk()
            ->assertJson(fn ($json) => $json->where('auth', fn ($auth) => str_starts_with($auth, 'test-key:')));

        $this->joinAs($sokha, "chat.conversation.{$darasChat->id}")->assertForbidden();
        $this->joinAs($dara, 'chat.conversation.999')->assertForbidden();   // no such chat
        $this->joinAs($dara, 'chat.staff')->assertForbidden();              // customers never get the staff channel
    }

    public function test_only_active_staff_who_can_see_chats_may_listen(): void
    {
        $this->useReverbDriver();
        $chat = $this->chatOf($this->makeCustomer());

        $support = $this->makeStaff('customer_support');
        $this->joinAs($support, 'chat.staff')->assertOk();
        $this->joinAs($support, "chat.conversation.{$chat->id}")->assertOk();

        $productManager = $this->makeStaff('product_manager');
        $this->joinAs($productManager, 'chat.staff')->assertForbidden();
        $this->joinAs($productManager, "chat.conversation.{$chat->id}")->assertForbidden();

        $disabled = $this->makeStaff('customer_support');
        $disabled->update(['is_active' => false]);
        $this->joinAs($disabled, 'chat.staff')->assertForbidden();
    }

    public function test_guests_cannot_join_any_channel(): void
    {
        $this->useReverbDriver();

        $this->joinAs(null, 'chat.staff')->assertUnauthorized();
    }

    // ---- Events ----

    public function test_a_customer_message_is_pushed_to_the_chat_and_the_staff_list(): void
    {
        Event::fake([ChatMessageSent::class, ConversationUpdated::class, ChatMessagesRead::class]);
        $customer = $this->makeCustomer(['name' => 'Dara']);

        Sanctum::actingAs($customer);
        $conversationId = $this->postJson('/api/v1/chat/messages', ['body' => 'Is it in stock?'])->assertCreated()->json('conversation.id');

        Event::assertDispatched(ChatMessageSent::class, function (ChatMessageSent $event) use ($conversationId) {
            return $this->channelsOf($event) === ["private-chat.conversation.{$conversationId}", 'private-chat.staff']
                && $event->broadcastAs() === 'chat.message'
                && $event->broadcastWith()['message']['body'] === 'Is it in stock?'
                && $event->broadcastWith()['message']['sender_role'] === 'customer'
                && $event->broadcastWith()['message']['sender_name'] === 'Dara';
        });

        Event::assertDispatched(ConversationUpdated::class, function (ConversationUpdated $event) use ($conversationId) {
            $row = $event->broadcastWith()['conversation'];

            return in_array('private-chat.staff', $this->channelsOf($event), true)
                && $row['id'] === $conversationId
                && $row['unread_count'] === 1
                && $row['customer']['name'] === 'Dara';
        });

        Event::assertNotDispatched(ChatMessagesRead::class);
    }

    public function test_a_staff_reply_is_pushed_with_the_new_owner(): void
    {
        $support = $this->makeStaff('customer_support');
        $conversation = $this->chatOf($this->makeCustomer());
        Event::fake([ChatMessageSent::class, ConversationUpdated::class]);

        Sanctum::actingAs($support);
        $this->postJson(self::ADMIN."/{$conversation->id}/messages", ['body' => 'Yes, it is.'])->assertCreated();

        Event::assertDispatched(ChatMessageSent::class, fn ($event) => $event->broadcastWith()['message']['sender_role'] === 'staff');
        Event::assertDispatched(ConversationUpdated::class, fn ($event) => $event->broadcastWith()['conversation']['assigned_to']['id'] === $support->id);
    }

    public function test_reading_pushes_the_read_ticks_to_the_other_side(): void
    {
        $support = $this->makeStaff('customer_support');
        $customer = $this->makeCustomer();
        $conversation = $this->chatOf($customer, 'Question');
        $reply = app(ChatService::class)->reply($support, $conversation->id, 'Answer');

        Event::fake([ChatMessagesRead::class, ConversationUpdated::class]);

        // The customer reads the staff reply
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/chat/read')->assertOk();
        Event::assertDispatched(ChatMessagesRead::class, fn ($event) => $event->reader === 'customer'
            && $event->upToId === $reply->id
            && $this->channelsOf($event) === ["private-chat.conversation.{$conversation->id}"]);

        // Reading again changes nothing, so nothing is sent
        $this->postJson('/api/v1/chat/read')->assertOk();
        Event::assertDispatchedTimes(ChatMessagesRead::class, 1);

        // Staff read the customer's question: read ticks + the list's unread count goes to 0
        Sanctum::actingAs($support);
        $this->postJson(self::ADMIN."/{$conversation->id}/read")->assertOk();
        $question = Message::where('sender_role', 'customer')->firstOrFail();
        Event::assertDispatched(ChatMessagesRead::class, fn ($event) => $event->reader === 'staff' && $event->upToId === $question->id);
        Event::assertDispatched(ConversationUpdated::class, fn ($event) => $event->broadcastWith()['conversation']['unread_count'] === 0);
    }

    public function test_assign_close_and_reopen_push_the_new_state(): void
    {
        $manager = $this->makeStaff('store_manager');
        $support = $this->makeStaff('customer_support');
        $conversation = $this->chatOf($this->makeCustomer());

        Event::fake([ConversationUpdated::class]);
        Sanctum::actingAs($manager);

        $this->patchJson(self::ADMIN."/{$conversation->id}/assign", ['staff_id' => $support->id])->assertOk();
        Event::assertDispatched(ConversationUpdated::class, fn ($event) => $event->broadcastWith()['conversation']['assigned_to']['id'] === $support->id);

        $this->postJson(self::ADMIN."/{$conversation->id}/close")->assertOk();
        Event::assertDispatched(ConversationUpdated::class, fn ($event) => $event->broadcastWith()['conversation']['status'] === 'closed'
            && in_array("private-chat.conversation.{$conversation->id}", $this->channelsOf($event), true));

        $this->postJson(self::ADMIN."/{$conversation->id}/reopen")->assertOk();
        Event::assertDispatched(ConversationUpdated::class, fn ($event) => $event->broadcastWith()['conversation']['status'] === 'open');

        Event::assertDispatchedTimes(ConversationUpdated::class, 3);
    }

    public function test_a_message_that_is_rolled_back_is_never_pushed(): void
    {
        Event::fake([ChatMessageSent::class]);
        $customer = $this->makeCustomer();

        try {
            DB::transaction(function () use ($customer) {
                app(ChatService::class)->sendAsCustomer($customer, 'This will be undone');
                throw new RuntimeException('Something failed after the message');
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(0, Message::count());
        Event::assertNotDispatched(ChatMessageSent::class);
    }

    public function test_the_chat_still_works_when_reverb_is_not_running(): void
    {
        // A real Reverb driver pointing at a closed port: every broadcast fails.
        // ShouldRescue logs the error; the message must still be saved and answered with 201.
        $this->useReverbDriver();
        $customer = $this->makeCustomer();

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/chat/messages', ['body' => 'Anyone there?'])->assertCreated();

        $this->assertSame(1, Message::count());
    }
}
