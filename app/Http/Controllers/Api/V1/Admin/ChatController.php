<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AssignConversationRequest;
use App\Http\Requests\Admin\ChatConversationIndexRequest;
use App\Http\Requests\ChatMessageRequest;
use App\Http\Requests\ChatMessagesIndexRequest;
use App\Http\Resources\Admin\AdminConversationResource;
use App\Http\Resources\ChatMessageResource;
use App\Models\Conversation;
use App\Services\ChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

// The staff side of the chat. Reading needs chat.view; answering and managing need chat.reply.
class ChatController extends Controller
{
    public function __construct(private ChatService $chat) {}

    // GET /api/v1/admin/chat/conversations?status=&assigned=&search=
    public function index(ChatConversationIndexRequest $request): AnonymousResourceCollection
    {
        $page = $this->chat->listForStaff(
            $request->user(),
            $request->validated(),
            $request->integer('per_page', 20),
        );

        // unread_total: every unread customer message in open chats (the admin menu badge)
        return AdminConversationResource::collection($page)
            ->additional(['meta' => ['unread_total' => $this->chat->unreadTotalForStaff()]]);
    }

    // GET /api/v1/admin/chat/agents: who a chat can be given to (active staff with chat.reply)
    public function agents(): JsonResponse
    {
        return response()->json(['data' => $this->chat->agents()]);
    }

    // GET /api/v1/admin/chat/conversations/{conversation}
    public function show(int $conversation): JsonResponse
    {
        return response()->json(['data' => $this->details($conversation)]);
    }

    // GET /api/v1/admin/chat/conversations/{conversation}/messages?before_id=&after_id=
    public function messages(ChatMessagesIndexRequest $request, int $conversation): JsonResponse
    {
        $record = Conversation::findOrFail($conversation);

        [$messages, $hasMore] = $this->chat->messages(
            $record,
            $request->integer('before_id') ?: null,
            $request->has('after_id') ? $request->integer('after_id') : null,
            $request->integer('limit', ChatService::PAGE_SIZE),
        );

        return response()->json([
            'data' => ChatMessageResource::collection($messages),
            'meta' => ['conversation_id' => $record->id, 'has_more' => $hasMore],
        ]);
    }

    // POST /api/v1/admin/chat/conversations/{conversation}/read
    public function read(int $conversation): JsonResponse
    {
        $marked = $this->chat->markReadByStaff(Conversation::findOrFail($conversation));

        return response()->json(['data' => ['marked' => $marked], 'meta' => ['unread_count' => 0]]);
    }

    // POST /api/v1/admin/chat/conversations/{conversation}/messages {body}
    public function reply(ChatMessageRequest $request, int $conversation): JsonResponse
    {
        $message = $this->chat->reply($request->user(), $conversation, $request->validated('body'));

        return response()->json([
            'data' => new ChatMessageResource($message),
            'conversation' => $this->details($conversation),
        ], 201);
    }

    // PATCH /api/v1/admin/chat/conversations/{conversation}/assign {staff_id|null}
    public function assign(AssignConversationRequest $request, int $conversation): JsonResponse
    {
        $staffId = $request->input('staff_id');
        $this->chat->assign($request->user(), $conversation, $staffId === null ? null : (int) $staffId);

        return response()->json(['data' => $this->details($conversation)]);
    }

    // POST /api/v1/admin/chat/conversations/{conversation}/close
    public function close(Request $request, int $conversation): JsonResponse
    {
        $this->chat->close($request->user(), $conversation);

        return response()->json(['data' => $this->details($conversation)]);
    }

    // POST /api/v1/admin/chat/conversations/{conversation}/reopen
    public function reopen(Request $request, int $conversation): JsonResponse
    {
        $this->chat->reopen($request->user(), $conversation);

        return response()->json(['data' => $this->details($conversation)]);
    }

    // One conversation with everything the staff screen shows
    private function details(int $conversationId): AdminConversationResource
    {
        $conversation = Conversation::with(['customer:id,name,email', 'assignee:id,name', 'latestMessage'])
            ->findOrFail($conversationId);
        $conversation->unread_count = $this->chat->unreadForStaff($conversation);

        return new AdminConversationResource($conversation);
    }
}
