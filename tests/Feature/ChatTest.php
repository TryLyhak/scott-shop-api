<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ChatService;
use Illuminate\Database\UniqueConstraintViolationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Step 34 Part B1: the customer <-> store chat API (no real-time yet)
class ChatTest extends TestCase
{
    private const ADMIN = '/api/v1/admin/chat/conversations';

    // A customer sends a message through the API
    private function customerSays(User $customer, string $body = 'Hello, is the blue shirt in stock?'): array
    {
        Sanctum::actingAs($customer);

        return $this->postJson('/api/v1/chat/messages', ['body' => $body])->assertCreated()->json();
    }

    // A staff member replies through the API
    private function staffSays(User $staff, int $conversationId, string $body = 'Yes, we have it.'): array
    {
        Sanctum::actingAs($staff);

        return $this->postJson(self::ADMIN."/{$conversationId}/messages", ['body' => $body])->assertCreated()->json();
    }

    // A staff account whose only role can READ chats but not answer them
    private function makeChatViewer(): User
    {
        $role = Role::create(['name' => 'chat_viewer', 'display_name' => 'Chat viewer']);
        $role->permissions()->attach(Permission::where('name', 'chat.view')->value('id'));

        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    // ---- Sending (customer) ----

    public function test_the_first_message_opens_a_conversation_and_the_next_one_reuses_it(): void
    {
        $customer = $this->makeCustomer();

        $first = $this->customerSays($customer, '  Hello!  ');
        $second = $this->customerSays($customer, 'Are you open on Sunday?');

        $this->assertSame('Hello!', $first['data']['body']); // trimmed
        $this->assertSame('customer', $first['data']['sender_role']);
        $this->assertSame($first['conversation']['id'], $second['conversation']['id']);
        $this->assertSame('open', $second['conversation']['status']);
        $this->assertSame(1, Conversation::count());
        $this->assertSame(2, Message::count());

        $this->getJson('/api/v1/chat')
            ->assertOk()
            ->assertJsonPath('data.conversation.id', $first['conversation']['id'])
            ->assertJsonPath('data.unread_count', 0);
    }

    public function test_the_message_text_is_checked(): void
    {
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/chat/messages', [])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->postJson('/api/v1/chat/messages', ['body' => '    '])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->postJson('/api/v1/chat/messages', ['body' => str_repeat('a', 2001)])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->postJson('/api/v1/chat/messages', ['body' => ['not', 'text']])->assertUnprocessable()->assertJsonValidationErrors(['body']);

        $this->postJson('/api/v1/chat/messages', ['body' => str_repeat('a', 2000)])->assertCreated();
    }

    public function test_sending_is_limited_to_20_messages_a_minute(): void
    {
        Sanctum::actingAs($this->makeCustomer());

        for ($i = 1; $i <= 20; $i++) {
            $this->postJson('/api/v1/chat/messages', ['body' => "Message {$i}"])->assertCreated();
        }

        $this->postJson('/api/v1/chat/messages', ['body' => 'One too many'])->assertTooManyRequests();
    }

    public function test_guests_and_staff_cannot_use_the_customer_chat(): void
    {
        $this->getJson('/api/v1/chat')->assertUnauthorized();
        $this->postJson('/api/v1/chat/messages', ['body' => 'Hi'])->assertUnauthorized();

        Sanctum::actingAs($this->makeStaff('customer_support'));
        $this->getJson('/api/v1/chat')->assertForbidden();
        $this->postJson('/api/v1/chat/messages', ['body' => 'Hi'])->assertForbidden();
    }

    // ---- Customers only ever see their own chat ----

    public function test_a_customer_only_ever_sees_their_own_conversation(): void
    {
        $dara = $this->makeCustomer();
        $sokha = $this->makeCustomer();

        $this->customerSays($dara, 'Dara private question');
        $this->customerSays($sokha, 'Sokha question');

        Sanctum::actingAs($sokha);
        $response = $this->getJson('/api/v1/chat/messages')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame('Sokha question', $response->json('data.0.body'));

        // A customer can never reach the staff routes, where conversation ids are used
        $darasChat = Conversation::where('customer_id', $dara->id)->value('id');
        $this->getJson(self::ADMIN."/{$darasChat}/messages")->assertForbidden();
        $this->getJson(self::ADMIN)->assertForbidden();
    }

    public function test_a_customer_without_a_chat_gets_an_empty_answer(): void
    {
        Sanctum::actingAs($this->makeCustomer());

        $this->getJson('/api/v1/chat')->assertOk()->assertJsonPath('data.conversation', null);
        $this->getJson('/api/v1/chat/messages')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.has_more', false);
    }

    public function test_messages_are_paged_oldest_first_with_before_and_after(): void
    {
        $customer = $this->makeCustomer();
        $chat = app(ChatService::class);
        for ($i = 1; $i <= 35; $i++) {
            $chat->sendAsCustomer($customer, "Message {$i}");
        }
        $ids = Message::orderBy('id')->pluck('id');

        Sanctum::actingAs($customer);

        // The newest page: messages 6..35, oldest first, and there are older ones
        $page = $this->getJson('/api/v1/chat/messages')->assertOk()->assertJsonCount(30, 'data');
        $this->assertSame('Message 6', $page->json('data.0.body'));
        $this->assertSame('Message 35', $page->json('data.29.body'));
        $this->assertTrue($page->json('meta.has_more'));

        // "Load older"
        $older = $this->getJson('/api/v1/chat/messages?before_id='.$ids[5])->assertOk()->assertJsonCount(5, 'data');
        $this->assertSame('Message 1', $older->json('data.0.body'));
        $this->assertFalse($older->json('meta.has_more'));

        // After a reconnect: only what came after the last message I have
        $newer = $this->getJson('/api/v1/chat/messages?after_id='.$ids[32])->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame('Message 34', $newer->json('data.0.body'));

        // Not both at once
        $this->getJson("/api/v1/chat/messages?before_id={$ids[5]}&after_id={$ids[1]}")->assertUnprocessable();
    }

    // ---- Staff permissions ----

    public function test_only_staff_with_the_chat_permissions_can_read_and_answer(): void
    {
        $conversationId = $this->customerSays($this->makeCustomer())['conversation']['id'];

        // No chat permission at all
        Sanctum::actingAs($this->makeStaff('product_manager'));
        $this->getJson(self::ADMIN)->assertForbidden();
        $this->getJson(self::ADMIN."/{$conversationId}")->assertForbidden();

        // chat.view only: may read, may not answer or manage
        Sanctum::actingAs($this->makeChatViewer());
        $this->getJson(self::ADMIN)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::ADMIN."/{$conversationId}/messages")->assertOk()->assertJsonCount(1, 'data');
        $this->postJson(self::ADMIN."/{$conversationId}/messages", ['body' => 'Hi'])->assertForbidden();
        $this->patchJson(self::ADMIN."/{$conversationId}/assign", ['staff_id' => null])->assertForbidden();
        $this->postJson(self::ADMIN."/{$conversationId}/close")->assertForbidden();

        // A disabled support account
        $disabled = $this->makeStaff('customer_support');
        $disabled->update(['is_active' => false]);
        Sanctum::actingAs($disabled);
        $this->getJson(self::ADMIN)->assertForbidden();

        // Customer support: everything
        $this->staffSays($this->makeStaff('customer_support'), $conversationId);
    }

    public function test_an_unknown_conversation_gives_404(): void
    {
        Sanctum::actingAs($this->makeStaff('customer_support'));

        $this->getJson(self::ADMIN.'/999')->assertNotFound();
        $this->postJson(self::ADMIN.'/999/messages', ['body' => 'Hi'])->assertNotFound();
        $this->postJson(self::ADMIN.'/999/reopen')->assertNotFound();
    }

    // ---- Replies, assignment, close and reopen ----

    public function test_a_reply_assigns_an_unassigned_chat_to_the_replier(): void
    {
        $support = $this->makeStaff('customer_support');
        $other = $this->makeStaff('customer_support');
        $conversationId = $this->customerSays($this->makeCustomer())['conversation']['id'];

        $reply = $this->staffSays($support, $conversationId);
        $this->assertSame('staff', $reply['data']['sender_role']);
        $this->assertSame($support->name, $reply['data']['sender_name']);
        $this->assertSame($support->id, $reply['conversation']['assigned_to']['id']);

        // A second staff member replying does not take the chat away
        $this->staffSays($other, $conversationId);
        $this->assertSame($support->id, Conversation::find($conversationId)->assigned_to);
    }

    public function test_assigning_needs_active_staff_who_can_answer_and_is_audited(): void
    {
        $manager = $this->makeStaff('store_manager');
        $support = $this->makeStaff('customer_support');
        $customer = $this->makeCustomer();
        $conversationId = $this->customerSays($customer)['conversation']['id'];

        Sanctum::actingAs($manager);
        $url = self::ADMIN."/{$conversationId}/assign";

        $this->patchJson($url, [])->assertUnprocessable()->assertJsonValidationErrors(['staff_id']);
        $this->patchJson($url, ['staff_id' => $customer->id])->assertUnprocessable()->assertJsonValidationErrors(['staff_id']);
        $this->patchJson($url, ['staff_id' => $this->makeStaff('product_manager')->id])->assertUnprocessable();
        $this->patchJson($url, ['staff_id' => 999])->assertUnprocessable();

        $this->patchJson($url, ['staff_id' => $support->id])
            ->assertOk()
            ->assertJsonPath('data.assigned_to.id', $support->id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'chat.assigned', 'user_id' => $manager->id, 'subject_id' => $conversationId]);

        $this->patchJson($url, ['staff_id' => null])->assertOk()->assertJsonPath('data.assigned_to', null);
    }

    public function test_close_and_reopen_follow_the_one_open_chat_rule(): void
    {
        $support = $this->makeStaff('customer_support');
        $customer = $this->makeCustomer();
        $firstId = $this->customerSays($customer)['conversation']['id'];

        // Close: audited, and no more replies
        Sanctum::actingAs($support);
        $this->postJson(self::ADMIN."/{$firstId}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->postJson(self::ADMIN."/{$firstId}/close")->assertUnprocessable();
        $this->postJson(self::ADMIN."/{$firstId}/messages", ['body' => 'Hi'])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'chat.closed', 'subject_id' => $firstId]);

        // The customer still sees the closed chat, and their next message starts a new one
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/chat')->assertJsonPath('data.conversation.status', 'closed');
        $secondId = $this->customerSays($customer, 'New question')['conversation']['id'];
        $this->assertNotSame($firstId, $secondId);
        $this->getJson('/api/v1/chat')->assertJsonPath('data.conversation.id', $secondId);

        // The old chat cannot be reopened while the new one is open
        Sanctum::actingAs($support);
        $this->postJson(self::ADMIN."/{$firstId}/reopen")->assertUnprocessable()->assertJsonValidationErrors(['status']);

        // After closing the new one, the old one can be reopened
        $this->postJson(self::ADMIN."/{$secondId}/close")->assertOk();
        $this->postJson(self::ADMIN."/{$firstId}/reopen")->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.closed_at', null);
        $this->postJson(self::ADMIN."/{$firstId}/reopen")->assertUnprocessable();
        $this->assertDatabaseHas('audit_logs', ['action' => 'chat.reopened', 'subject_id' => $firstId]);
    }

    public function test_the_database_itself_refuses_a_second_open_chat_for_one_customer(): void
    {
        $customer = $this->makeCustomer();
        Conversation::create(['customer_id' => $customer->id, 'status' => 'open']);
        Conversation::create(['customer_id' => $customer->id, 'status' => 'closed']); // closed ones are fine

        $this->expectException(UniqueConstraintViolationException::class);
        Conversation::create(['customer_id' => $customer->id, 'status' => 'open']);
    }

    // ---- Read marks ----

    public function test_each_side_only_marks_the_other_sides_messages_as_read(): void
    {
        $support = $this->makeStaff('customer_support');
        $customer = $this->makeCustomer();
        $this->customerSays($customer, 'Question 1');
        $conversationId = $this->customerSays($customer, 'Question 2')['conversation']['id'];
        $this->staffSays($support, $conversationId, 'Answer');

        // Staff see 2 unread, the customer sees 1 unread
        Sanctum::actingAs($support);
        $this->getJson(self::ADMIN)->assertJsonPath('data.0.unread_count', 2);
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/chat')->assertJsonPath('data.unread_count', 1);

        // The customer reads: only the staff message is marked
        $this->postJson('/api/v1/chat/read')->assertOk()->assertJsonPath('data.marked', 1);
        $this->assertSame(0, Message::where('sender_role', 'staff')->whereNull('read_at')->count());
        $this->assertSame(2, Message::where('sender_role', 'customer')->whereNull('read_at')->count());
        $this->getJson('/api/v1/chat/messages')->assertJsonPath('data.2.read', true)->assertJsonPath('data.0.read', false);

        // Staff read: now the customer's messages are marked
        Sanctum::actingAs($support);
        $this->postJson(self::ADMIN."/{$conversationId}/read")->assertOk()->assertJsonPath('data.marked', 2);
        $this->getJson(self::ADMIN)->assertJsonPath('data.0.unread_count', 0);
        $this->getJson(self::ADMIN."/{$conversationId}/messages")->assertJsonPath('data.0.read', true);
    }

    // ---- The support list ----

    public function test_the_support_list_filters_and_sorts_by_the_newest_message(): void
    {
        $support = $this->makeStaff('customer_support');
        $dara = $this->makeCustomer(['name' => 'Dara Kim', 'email' => 'dara@example.com']);
        $sokha = $this->makeCustomer(['name' => 'Sokha Chan', 'email' => 'sokha@example.com']);
        $vanna = $this->makeCustomer(['name' => 'Vanna Lee', 'email' => 'vanna@example.com']);

        $daraChat = $this->customerSays($dara)['conversation']['id'];
        $sokhaChat = $this->customerSays($sokha)['conversation']['id'];
        $vannaChat = $this->customerSays($vanna)['conversation']['id'];

        // Make the order of the newest messages certain: Vanna, Dara, Sokha
        Conversation::whereKey($sokhaChat)->update(['last_message_at' => now()->subMinutes(3)]);
        Conversation::whereKey($daraChat)->update(['last_message_at' => now()->subMinutes(2)]);
        Conversation::whereKey($vannaChat)->update(['last_message_at' => now()->subMinute()]);

        $this->staffSays($support, $daraChat); // assigns Dara's chat to $support
        Conversation::whereKey($daraChat)->update(['last_message_at' => now()->subMinutes(2)]);
        Sanctum::actingAs($support);
        $this->postJson(self::ADMIN."/{$sokhaChat}/close")->assertOk();

        $ids = fn (string $query) => collect($this->getJson(self::ADMIN.$query)->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$vannaChat, $daraChat, $sokhaChat], $ids(''));
        $this->assertSame([$vannaChat, $daraChat], $ids('?status=open'));
        $this->assertSame([$sokhaChat], $ids('?status=closed'));
        $this->assertSame([$daraChat], $ids('?assigned=me'));
        $this->assertSame([$vannaChat, $sokhaChat], $ids('?assigned=unassigned'));
        $this->assertSame([$sokhaChat], $ids('?search=sokha@'));
        $this->assertSame([$daraChat], $ids('?search=Dara'));

        $row = $this->getJson(self::ADMIN.'?search=Dara')->json('data.0');
        $this->assertSame('Dara Kim', $row['customer']['name']);
        $this->assertSame('staff', $row['last_message']['sender_role']);
        $this->assertSame($support->name, $row['assigned_to']['name']);

        $this->getJson(self::ADMIN.'?status=deleted')->assertUnprocessable();
    }

    public function test_the_list_gives_the_unread_total_of_open_chats_for_the_menu_badge(): void
    {
        $support = $this->makeStaff('customer_support');
        $this->customerSays($dara = $this->makeCustomer(), 'One');
        $this->customerSays($dara, 'Two');
        $closedId = $this->customerSays($this->makeCustomer(), 'Three')['conversation']['id'];

        Sanctum::actingAs($support);
        $this->getJson(self::ADMIN)->assertOk()->assertJsonPath('meta.unread_total', 3);

        // A closed chat no longer counts
        $this->postJson(self::ADMIN."/{$closedId}/close")->assertOk();
        $this->getJson(self::ADMIN)->assertJsonPath('meta.unread_total', 2);
    }

    public function test_the_agent_list_has_only_active_staff_who_can_answer(): void
    {
        $support = $this->makeStaff('customer_support');
        $manager = $this->makeStaff('store_manager');
        $viewer = $this->makeChatViewer();                  // chat.view only
        $productManager = $this->makeStaff('product_manager');
        $disabled = $this->makeStaff('customer_support');
        $disabled->update(['is_active' => false]);
        $customer = $this->makeCustomer();

        Sanctum::actingAs($viewer);
        $ids = collect($this->getJson('/api/v1/admin/chat/agents')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$support->id, $manager->id], $ids);
        $this->assertNotContains($viewer->id, $ids);
        $this->assertNotContains($productManager->id, $ids);
        $this->assertNotContains($disabled->id, $ids);
        $this->assertNotContains($customer->id, $ids);

        Sanctum::actingAs($productManager);
        $this->getJson('/api/v1/admin/chat/agents')->assertForbidden();
    }

    // ---- Notifications for staff (Part A) ----

    public function test_only_the_first_unread_customer_message_notifies_staff_who_can_see_chats(): void
    {
        $support = $this->makeStaff('customer_support');
        $superAdmin = $this->makeStaff('super_admin');
        $productManager = $this->makeStaff('product_manager');
        $customer = $this->makeCustomer(['name' => 'Dara']);

        $conversationId = $this->customerSays($customer, 'Hello, I need help with my order')['conversation']['id'];
        $this->customerSays($customer, 'Are you there?'); // still unread: no second notification

        foreach ([$support, $superAdmin] as $staff) {
            $this->assertSame(1, $staff->notifications()->where('type', 'staff.chat.message')->count());
        }
        $this->assertSame(0, $productManager->notifications()->count());

        $params = $support->notifications()->firstOrFail()->data['params'];
        $this->assertSame($conversationId, $params['conversation_id']);
        $this->assertSame('Dara', $params['customer_name']);
        $this->assertSame('Hello, I need help with my order', $params['preview']);

        // Staff read the chat; the next customer message notifies again
        Sanctum::actingAs($support);
        $this->postJson(self::ADMIN."/{$conversationId}/read")->assertOk();
        $this->customerSays($customer, 'One more thing');
        $this->assertSame(2, $support->notifications()->where('type', 'staff.chat.message')->count());
    }

    public function test_an_assigned_chat_only_notifies_the_assigned_staff_member(): void
    {
        $support = $this->makeStaff('customer_support');
        $manager = $this->makeStaff('store_manager');
        $customer = $this->makeCustomer();

        $conversationId = $this->customerSays($customer)['conversation']['id'];
        $this->staffSays($support, $conversationId); // assigns it to $support
        Sanctum::actingAs($support);
        $this->postJson(self::ADMIN."/{$conversationId}/read")->assertOk();

        $support->notifications()->delete();
        $manager->notifications()->delete();

        $this->customerSays($customer, 'Thanks! And the size?');

        $this->assertSame(1, $support->notifications()->where('type', 'staff.chat.message')->count());
        $this->assertSame(0, $manager->notifications()->count());
    }
}
