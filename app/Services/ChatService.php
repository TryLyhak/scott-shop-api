<?php

namespace App\Services;

use App\Events\ChatMessageSent;
use App\Events\ChatMessagesRead;
use App\Events\ConversationUpdated;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Notifications\NewChatMessageForStaff;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Everything about the customer <-> store chat.
//
// The rules:
// - A customer has at most ONE open conversation (the database checks it too: see the migration).
// - A customer's message goes to their open conversation, or starts a new one.
// - Staff reply only to open conversations. The first reply assigns an unassigned chat to the replier.
// - read_at on a message = the OTHER side has read it.
// - Staff hear about a new customer message only for the FIRST unread one (no flood of notifications).
//
// Locks are always taken in the same order (customer row, then conversation row) to avoid deadlocks.
class ChatService
{
    // How many messages one page holds
    public const PAGE_SIZE = 30;

    public function __construct(
        private NotificationService $notifications,
        private AuditLogger $audit,
    ) {}

    // ---- Customer side ----

    // The customer's current conversation: the open one, otherwise the newest closed one.
    // null = they never chatted.
    public function currentFor(User $customer): ?Conversation
    {
        return Conversation::where('customer_id', $customer->id)
            ->orderByRaw("status = 'open' desc")
            ->orderByDesc('id')
            ->first();
    }

    // Staff messages the customer has not read yet (for the widget badge)
    public function unreadForCustomer(User $customer): int
    {
        return Message::query()
            ->whereIn('conversation_id', Conversation::where('customer_id', $customer->id)->select('id'))
            ->where('sender_role', 'staff')
            ->whereNull('read_at')
            ->count();
    }

    // The customer writes. Returns the new message.
    public function sendAsCustomer(User $customer, string $body): Message
    {
        return DB::transaction(function () use ($customer, $body) {
            // Lock the customer's row: two messages sent at the same moment wait for each other,
            // so they can never create two open conversations
            User::whereKey($customer->id)->lockForUpdate()->first();

            $conversation = Conversation::where('customer_id', $customer->id)
                ->where('status', 'open')
                ->first()
                ?? Conversation::create(['customer_id' => $customer->id, 'status' => 'open']);

            $message = $this->addMessage($conversation, $customer, 'customer', $body);

            // NOTIFY staff, but only when this is the first message they have not read yet
            $unread = $conversation->messages()
                ->where('sender_role', 'customer')
                ->whereNull('read_at')
                ->count();

            if ($unread === 1) {
                $this->notifyStaff($conversation, $customer, $message);
            }

            return $message;
        });
    }

    // The customer opened the chat: every staff message to them is now read. Returns how many changed.
    public function markReadByCustomer(User $customer): int
    {
        return DB::transaction(function () use ($customer) {
            $unread = Message::query()
                ->whereIn('conversation_id', Conversation::where('customer_id', $customer->id)->select('id'))
                ->where('sender_role', 'staff')
                ->whereNull('read_at');

            // Which chats this touches, and their newest unread message (for the live "read" ticks)
            $lastIds = (clone $unread)
                ->selectRaw('conversation_id, MAX(id) as last_id')
                ->groupBy('conversation_id')
                ->pluck('last_id', 'conversation_id');

            $marked = $unread->update(['read_at' => now()]);

            // LIVE: the staff see their messages turn "read"
            foreach ($lastIds as $conversationId => $lastId) {
                ChatMessagesRead::dispatch((int) $conversationId, 'customer', (int) $lastId);
            }

            return $marked;
        });
    }

    // ---- Both sides ----

    // One page of a conversation, oldest first (the order a chat is shown in).
    // No cursor: the newest page. before_id: older messages ("Load older").
    // after_id: newer messages (filling a gap after a reconnect, or polling).
    // Returns [messages, hasMore].
    public function messages(Conversation $conversation, ?int $beforeId, ?int $afterId, int $limit = self::PAGE_SIZE): array
    {
        $query = $conversation->messages()->with('sender:id,name');

        if ($afterId) {
            $rows = $query->where('id', '>', $afterId)->orderBy('id')->limit($limit + 1)->get();
            $hasMore = $rows->count() > $limit;

            return [$rows->take($limit)->values(), $hasMore];
        }

        if ($beforeId) {
            $query->where('id', '<', $beforeId);
        }

        // Take the newest ones, then turn them around so the oldest is first
        $rows = $query->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;

        return [$rows->take($limit)->reverse()->values(), $hasMore];
    }

    // ---- Staff side ----

    // Staff who may be given a chat (active, with chat.reply), for the assign dropdown
    public function agents(): Collection
    {
        return User::staff()
            ->where('is_active', true)
            ->whereHas('roles.permissions', fn ($query) => $query->where('name', 'chat.reply'))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    // All customer messages staff have not read yet, in open chats (the admin menu badge)
    public function unreadTotalForStaff(): int
    {
        return Message::query()
            ->where('sender_role', 'customer')
            ->whereNull('read_at')
            ->whereIn('conversation_id', Conversation::where('status', 'open')->select('id'))
            ->count();
    }

    // The support list, newest message first.
    // filters: status (open/closed), assigned (me/unassigned/all), search (customer name or email)
    public function listForStaff(User $staff, array $filters, int $perPage): LengthAwarePaginator
    {
        $assigned = $filters['assigned'] ?? 'all';
        $search = trim((string) ($filters['search'] ?? ''));
        $like = '%'.addcslashes($search, '%_\\').'%'; // % and _ typed by the user are plain text, not wildcards

        return Conversation::query()
            ->with(['customer:id,name,email', 'assignee:id,name', 'latestMessage'])
            ->withCount(['messages as unread_count' => fn ($query) => $query
                ->where('sender_role', 'customer')
                ->whereNull('read_at')])
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($assigned === 'me', fn ($query) => $query->where('assigned_to', $staff->id))
            ->when($assigned === 'unassigned', fn ($query) => $query->whereNull('assigned_to'))
            ->when($search !== '', fn ($query) => $query->whereHas('customer', fn ($customer) => $customer
                ->where('name', 'like', $like)
                ->orWhere('email', 'like', $like)))
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    // Customer messages that staff have not read yet, in one conversation
    public function unreadForStaff(Conversation $conversation): int
    {
        return $conversation->messages()
            ->where('sender_role', 'customer')
            ->whereNull('read_at')
            ->count();
    }

    // A staff member replies. An unassigned chat becomes theirs.
    public function reply(User $staff, int $conversationId, string $body): Message
    {
        return DB::transaction(function () use ($staff, $conversationId, $body) {
            $conversation = Conversation::lockForUpdate()->findOrFail($conversationId);

            if (! $conversation->isOpen()) {
                throw ValidationException::withMessages([
                    'body' => ['This chat is closed. Reopen it before replying.'],
                ]);
            }

            if ($conversation->assigned_to === null) {
                $conversation->assigned_to = $staff->id;
            }

            return $this->addMessage($conversation, $staff, 'staff', $body);
        });
    }

    // Staff opened the chat: every customer message in it is now read. Returns how many changed.
    public function markReadByStaff(Conversation $conversation): int
    {
        return DB::transaction(function () use ($conversation) {
            $unread = $conversation->messages()
                ->where('sender_role', 'customer')
                ->whereNull('read_at');

            $lastId = (clone $unread)->max('id');
            $marked = $unread->update(['read_at' => now()]);

            if ($marked > 0) {
                // LIVE: the customer sees "read"; other staff see the unread count drop to 0
                ChatMessagesRead::dispatch($conversation->id, 'staff', (int) $lastId);
                ConversationUpdated::dispatch($conversation);
            }

            return $marked;
        });
    }

    // Gives the chat to a staff member (null = nobody). Audited.
    public function assign(User $staff, int $conversationId, ?int $staffId): Conversation
    {
        if ($staffId !== null) {
            $target = User::staff()->where('is_active', true)->find($staffId);

            // Only someone who can answer may be given a chat
            if (! $target || ! $target->hasPermission('chat.reply')) {
                throw ValidationException::withMessages([
                    'staff_id' => ['This person cannot answer chats.'],
                ]);
            }
        }

        return DB::transaction(function () use ($staff, $conversationId, $staffId) {
            $conversation = Conversation::with('customer:id,email')->lockForUpdate()->findOrFail($conversationId);
            $from = $conversation->assigned_to;

            $conversation->update(['assigned_to' => $staffId]);

            $this->audit->record(
                $staff,
                'chat.assigned',
                $staffId
                    ? "Assigned the chat with {$conversation->customer->email} to ".User::whereKey($staffId)->value('name').'.'
                    : "Unassigned the chat with {$conversation->customer->email}.",
                $conversation,
                ['from' => $from, 'to' => $staffId],
            );

            ConversationUpdated::dispatch($conversation); // LIVE: the support list shows the new owner

            return $conversation;
        });
    }

    // Closes an open chat. The customer's next message starts a new one. Audited.
    public function close(User $staff, int $conversationId): Conversation
    {
        return DB::transaction(function () use ($staff, $conversationId) {
            $conversation = Conversation::with('customer:id,email')->lockForUpdate()->findOrFail($conversationId);

            if (! $conversation->isOpen()) {
                throw ValidationException::withMessages(['status' => ['This chat is already closed.']]);
            }

            $conversation->update([
                'status' => 'closed',
                'closed_at' => now(),
                'closed_by' => $staff->id,
            ]);

            $this->audit->record($staff, 'chat.closed', "Closed the chat with {$conversation->customer->email}.", $conversation);

            ConversationUpdated::dispatch($conversation); // LIVE: the customer and the support list see it

            return $conversation;
        });
    }

    // Opens a closed chat again. Not possible when the customer already started a new one. Audited.
    public function reopen(User $staff, int $conversationId): Conversation
    {
        $customerId = Conversation::whereKey($conversationId)->value('customer_id');

        if (! $customerId) {
            abort(404);
        }

        return DB::transaction(function () use ($staff, $conversationId, $customerId) {
            // Same lock order as sendAsCustomer(): the customer first, then the conversation
            User::whereKey($customerId)->lockForUpdate()->first();
            $conversation = Conversation::with('customer:id,email')->lockForUpdate()->findOrFail($conversationId);

            if ($conversation->isOpen()) {
                throw ValidationException::withMessages(['status' => ['This chat is already open.']]);
            }

            $hasOtherOpen = Conversation::where('customer_id', $customerId)->where('status', 'open')->exists();
            if ($hasOtherOpen) {
                throw ValidationException::withMessages([
                    'status' => ['This customer has already started a new chat. Answer them there.'],
                ]);
            }

            $conversation->update(['status' => 'open', 'closed_at' => null, 'closed_by' => null]);

            $this->audit->record($staff, 'chat.reopened', "Reopened the chat with {$conversation->customer->email}.", $conversation);

            ConversationUpdated::dispatch($conversation); // LIVE: the customer and the support list see it

            return $conversation;
        });
    }

    // ---- Private helpers ----

    // Saves a message and moves the conversation to the top of the support list
    private function addMessage(Conversation $conversation, User $sender, string $role, string $body): Message
    {
        $message = $conversation->messages()->create([
            'sender_id' => $sender->id,
            'sender_role' => $role,
            'body' => $body,
        ]);

        $conversation->last_message_at = $message->created_at;
        $conversation->save();

        $message->setRelation('sender', $sender);

        // LIVE: the message appears in the chat, and the chat moves up in the support list.
        // Both are sent only after the transaction commits.
        ChatMessageSent::dispatch($message);
        ConversationUpdated::dispatch($conversation);

        return $message;
    }

    // The assigned staff member if they can still see chats, otherwise everyone who can
    private function notifyStaff(Conversation $conversation, User $customer, Message $message): void
    {
        $notification = new NewChatMessageForStaff($conversation, $customer->name, $message);
        $assignee = $conversation->assigned_to ? User::find($conversation->assigned_to) : null;

        if ($assignee && $assignee->is_active && $assignee->hasPermission('chat.view')) {
            $assignee->notify($notification);

            return;
        }

        $this->notifications->toStaffWith('chat.view', $notification);
    }
}
