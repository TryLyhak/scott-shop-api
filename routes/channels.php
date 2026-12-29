<?php

use App\Models\Conversation;
use App\Models\User;
use App\Services\AdminAttentionService;
use Illuminate\Support\Facades\Broadcast;

// Who may LISTEN on each private channel.
// The app asks POST /api/v1/broadcasting/auth (with its bearer token) before it joins one;
// these functions answer yes (true) or no (false). "private-" is added in front by Echo.

// One chat: its own customer, or staff who can see chats
Broadcast::channel('chat.conversation.{conversationId}', function (User $user, int $conversationId) {
    $customerId = Conversation::whereKey($conversationId)->value('customer_id');

    if ($customerId === null) {
        return false;
    }

    return $user->id === $customerId || $user->hasPermission('chat.view');
});

// The support list: every chat's news, for staff who can see chats
Broadcast::channel('chat.staff', function (User $user) {
    return $user->hasPermission('chat.view');
});

// "The menu counts changed" (an empty signal): staff who can see at least one of the counts
Broadcast::channel('staff.attention', function (User $user) {
    return $user->isStaff() && app(AdminAttentionService::class)->hasAnyCount($user);
});
