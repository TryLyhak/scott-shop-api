<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ChatMessageRequest;
use App\Http\Requests\ChatMessagesIndexRequest;
use App\Http\Resources\ChatMessageResource;
use App\Http\Resources\ConversationResource;
use App\Models\User;
use App\Services\ChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// The customer's side of the chat. No route takes a conversation id:
// everything here means "MY conversation", so nobody can ask for someone else's.
class ChatController extends Controller
{
    public function __construct(private ChatService $chat) {}

    // GET /api/v1/chat: my current conversation (or null) and the unread count for the badge
    public function show(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $conversation = $this->chat->currentFor($customer);

        return response()->json([
            'data' => [
                'conversation' => $conversation ? new ConversationResource($conversation) : null,
                'unread_count' => $this->chat->unreadForCustomer($customer),
            ],
        ]);
    }

    // GET /api/v1/chat/messages?before_id=&after_id=&limit=  (oldest first)
    public function messages(ChatMessagesIndexRequest $request): JsonResponse
    {
        $conversation = $this->chat->currentFor($this->customer($request));

        if (! $conversation) {
            return response()->json(['data' => [], 'meta' => ['conversation_id' => null, 'has_more' => false]]);
        }

        [$messages, $hasMore] = $this->chat->messages(
            $conversation,
            $request->integer('before_id') ?: null,
            $request->has('after_id') ? $request->integer('after_id') : null,
            $request->integer('limit', ChatService::PAGE_SIZE),
        );

        return response()->json([
            'data' => ChatMessageResource::collection($messages),
            'meta' => ['conversation_id' => $conversation->id, 'has_more' => $hasMore],
        ]);
    }

    // POST /api/v1/chat/messages {body}: send. Starts a new conversation when none is open.
    public function send(ChatMessageRequest $request): JsonResponse
    {
        $message = $this->chat->sendAsCustomer($this->customer($request), $request->validated('body'));

        return response()->json([
            'message' => __('shop.chat.sent'),
            'data' => new ChatMessageResource($message),
            'conversation' => new ConversationResource($message->conversation),
        ], 201);
    }

    // POST /api/v1/chat/read: I have read the staff's messages
    public function read(Request $request): JsonResponse
    {
        $marked = $this->chat->markReadByCustomer($this->customer($request));

        return response()->json(['data' => ['marked' => $marked], 'meta' => ['unread_count' => 0]]);
    }

    // Only customer accounts use this chat. Staff answer in the admin area.
    private function customer(Request $request): User
    {
        $user = $request->user();

        abort_unless(
            User::customers()->whereKey($user->id)->exists(),
            403,
            __('shop.chat.customers_only'),
        );

        return $user;
    }
}
