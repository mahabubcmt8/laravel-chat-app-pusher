<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Participant;
use Illuminate\Http\Request;

class ChatController extends Controller
{
    public function index()
    {
        $user = auth()->user();

        $conversations = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('user_id', $user->id);
        })
            ->with(['latestMessage.user', 'users', 'participants'])
            ->get()
            ->map(function ($conversation) use ($user) {
                // Count unread messages: messages not sent by user and not in message_reads for this user
                $unreadCount = $conversation->messages()
                    ->where('user_id', '!=', $user->id)
                    ->whereDoesntHave('reads', function ($query) use ($user) {
                        $query->where('user_id', $user->id);
                    })
                    ->count();

                // Get other participant for p2p conversations
                $otherParticipant = null;
                if ($conversation->type === 'p2p') {
                    $otherParticipant = $conversation->users->firstWhere('id', '!=', $user->id);
                }

                return [
                    'id' => $conversation->id,
                    'name' => $conversation->name,
                    'type' => $conversation->type,
                    'avatar' => $conversation->avatar,
                    'latest_message' => $conversation->latestMessage,
                    'unread_count' => $unreadCount,
                    'participants' => $conversation->users->map(function ($participant) {
                        return [
                            'id' => $participant->id,
                            'name' => $participant->name,
                            'email' => $participant->email,
                            'avatar' => $participant->avatar,
                            'is_online' => $participant->isOnline(),
                        ];
                    }),
                    'other_participant' => $otherParticipant ? [
                        'id' => $otherParticipant->id,
                        'name' => $otherParticipant->name,
                        'avatar' => $otherParticipant->avatar,
                        'is_online' => $otherParticipant->isOnline(),
                    ] : null,
                ];
            });

        return response()->json($conversations);
    }

    public function store(Request $request)
    {
        $request->validate([
            'type' => 'required|in:p2p,group',
            'name' => 'required_if:type,group|string|max:255',
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'exists:users,id',
        ]);

        // For P2P conversations, check if one already exists
        if ($request->type === 'p2p') {
            $otherUserId = $request->user_ids[0];
            $currentUserId = auth()->id();

            // Find existing P2P conversation between these two users
            $existingConversation = Conversation::where('type', 'p2p')
                ->whereHas('participants', function ($query) use ($currentUserId) {
                    $query->where('user_id', $currentUserId);
                })
                ->whereHas('participants', function ($query) use ($otherUserId) {
                    $query->where('user_id', $otherUserId);
                })
                ->with(['latestMessage.user', 'users', 'participants'])
                ->first();

            if ($existingConversation) {
                return response()->json($this->formatConversation($existingConversation), 200);
            }
        }

        $conversation = Conversation::create([
            'name' => $request->name,
            'type' => $request->type,
            'avatar' => $request->avatar,
        ]);

        // Add participants
        $participants = array_merge($request->user_ids, [auth()->id()]);
        foreach (array_unique($participants) as $userId) {
            Participant::create([
                'conversation_id' => $conversation->id,
                'user_id' => $userId,
            ]);
        }

        // Reload with relationships
        $conversation->load(['latestMessage.user', 'users', 'participants']);

        // Broadcast new conversation to participants
        broadcast(new \App\Events\ConversationCreated($conversation))->toOthers();

        return response()->json($this->formatConversation($conversation), 201);
    }

    public function show($id)
    {
        $conversation = Conversation::with(['messages.user', 'users'])->findOrFail($id);

        // Check if user is participant
        if (! $conversation->users->contains(auth()->id())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        return response()->json($conversation);
    }

    public function getMessages($id)
    {
        $conversation = Conversation::findOrFail($id);

        // Check if user is participant
        if (! $conversation->users->contains(auth()->id())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $messages = $conversation->messages()
            ->with(['user', 'reads.user'])
            ->orderBy('created_at', 'asc')
            ->get()
            ->map(function ($message) {
                return [
                    'id' => $message->id,
                    'conversation_id' => $message->conversation_id,
                    'user_id' => $message->user_id,
                    'message' => $message->message,
                    'attachment_path' => $message->attachment_path,
                    'attachment_name' => $message->attachment_name,
                    'attachment_type' => $message->attachment_type,
                    'attachment_size' => $message->attachment_size,
                    'created_at' => $message->created_at,
                    'updated_at' => $message->updated_at,
                    'user' => $message->user,
                    'read_by' => $message->reads->map(function ($read) {
                        return [
                            'user_id' => $read->user_id,
                            'user_name' => $read->user->name,
                            'read_at' => $read->read_at,
                        ];
                    }),
                ];
            });

        // Mark messages as read
        $participant = Participant::where('conversation_id', $id)
            ->where('user_id', auth()->id())
            ->first();

        if ($participant) {
            $participant->update(['last_read_at' => now()]);
        }

        return response()->json($messages);
    }

    public function sendMessage(Request $request, $id)
    {
        $request->validate([
            'message' => 'nullable|string',
            'attachment' => 'nullable|file|max:10240', // 10MB max
        ]);

        $conversation = Conversation::findOrFail($id);

        // Check if user is participant
        if (! $conversation->users->contains(auth()->id())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $messageData = [
            'conversation_id' => $id,
            'user_id' => auth()->id(),
            'message' => $request->message ?? '',
        ];

        // Handle file attachment
        if ($request->hasFile('attachment')) {
            $file = $request->file('attachment');
            $fileName = time().'_'.$file->getClientOriginalName();
            $filePath = $file->storeAs('attachments', $fileName, 'public');

            $messageData['attachment_path'] = $filePath;
            $messageData['attachment_name'] = $file->getClientOriginalName();
            $messageData['attachment_type'] = $file->getMimeType();
            $messageData['attachment_size'] = $file->getSize();
        }

        $message = Message::create($messageData);

        $message->load('user');

        // Broadcast message
        broadcast(new \App\Events\MessageSent($message))->toOthers();

        return response()->json($message, 201);
    }

    public function typing(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);

        // Check if user is participant
        if (! $conversation->users->contains(auth()->id())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        broadcast(new \App\Events\UserTyping($id, auth()->user()))->toOthers();

        return response()->json(['status' => 'typing event sent']);
    }

    public function markAsRead($id)
    {
        $participant = \App\Models\Participant::where('conversation_id', $id)
            ->where('user_id', auth()->id())
            ->firstOrFail();

        $participant->update(['last_read_at' => now()]);

        return response()->json(['status' => 'marked as read']);
    }

    public function getUsers()
    {
        $users = \App\Models\User::where('id', '!=', auth()->id())
            ->get()
            ->map(function ($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'avatar' => $user->avatar,
                    'is_online' => $user->isOnline(),
                ];
            });

        return response()->json($users);
    }

    public function markMessageAsRead($id)
    {
        $message = Message::findOrFail($id);
        $conversation = $message->conversation;

        // Check if user is participant
        if (! $conversation->users->contains(auth()->id())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Don't mark own messages as read
        if ($message->user_id === auth()->id()) {
            return response()->json(['status' => 'own message'], 200);
        }

        // Mark message as read (will be ignored if already read due to unique constraint)
        try {
            \App\Models\MessageRead::create([
                'message_id' => $id,
                'user_id' => auth()->id(),
                'read_at' => now(),
            ]);

            // Broadcast read receipt to message sender
            broadcast(new \App\Events\MessageRead($id, auth()->id(), $conversation->id))->toOthers();

            // Calculate updated unread count for current user
            $unreadCount = $conversation->messages()
                ->where('user_id', '!=', auth()->id())
                ->whereDoesntHave('reads', function ($query) {
                    $query->where('user_id', auth()->id());
                })
                ->count();

            return response()->json([
                'status' => 'marked as read',
                'unread_count' => $unreadCount,
            ], 200);
        } catch (\Exception $e) {
            // Already marked as read - still return current unread count
            $unreadCount = $conversation->messages()
                ->where('user_id', '!=', auth()->id())
                ->whereDoesntHave('reads', function ($query) {
                    $query->where('user_id', auth()->id());
                })
                ->count();

            return response()->json([
                'status' => 'already read',
                'unread_count' => $unreadCount,
            ], 200);
        }
    }

    public function update(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);

        // Check if user is participant
        if (! $conversation->users->contains(auth()->id())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Only allow updating group chats
        if ($conversation->type !== 'group') {
            return response()->json(['error' => 'Cannot update P2P conversation'], 400);
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'avatar' => 'nullable|image|max:2048',
        ]);

        $data = ['name' => $request->name];

        if ($request->hasFile('avatar')) {
            // Delete old avatar if exists
            if ($conversation->avatar && \Storage::disk('public')->exists($conversation->avatar)) {
                \Storage::disk('public')->delete($conversation->avatar);
            }

            $file = $request->file('avatar');
            $fileName = time().'_group_'.$file->getClientOriginalName();
            $filePath = $file->storeAs('avatars', $fileName, 'public');
            $data['avatar'] = $filePath;
        }

        $conversation->update($data);

        return response()->json($conversation);
    }

    public function addParticipants(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);

        // Check if user is participant
        if (! $conversation->users->contains(auth()->id())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if ($conversation->type !== 'group') {
            return response()->json(['error' => 'Cannot add participants to P2P conversation'], 400);
        }

        $request->validate([
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'exists:users,id',
        ]);

        $addedUsers = [];
        foreach ($request->user_ids as $userId) {
            // Check if already a participant
            if (! $conversation->users->contains($userId)) {
                Participant::create([
                    'conversation_id' => $conversation->id,
                    'user_id' => $userId,
                ]);
                $addedUsers[] = $userId;
            }
        }

        return response()->json(['message' => 'Participants added successfully', 'added_users' => $addedUsers]);
    }

    public function removeParticipant($id, $userId)
    {
        $conversation = Conversation::findOrFail($id);

        // Check if user is participant
        if (! $conversation->users->contains(auth()->id())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if ($conversation->type !== 'group') {
            return response()->json(['error' => 'Cannot remove participants from P2P conversation'], 400);
        }

        // Prevent removing self (use leave endpoint instead)
        if ((int) $userId === auth()->id()) {
            return response()->json(['error' => 'Use leave endpoint to remove yourself'], 400);
        }

        $participant = Participant::where('conversation_id', $id)
            ->where('user_id', $userId)
            ->first();

        if ($participant) {
            $participant->delete();

            return response()->json(['message' => 'Participant removed successfully']);
        }

        return response()->json(['error' => 'Participant not found'], 404);
    }

    public function leave($id)
    {
        $conversation = Conversation::findOrFail($id);

        // Check if user is participant
        if (! $conversation->users->contains(auth()->id())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if ($conversation->type !== 'group') {
            return response()->json(['error' => 'Cannot leave P2P conversation'], 400);
        }

        $participant = Participant::where('conversation_id', $id)
            ->where('user_id', auth()->id())
            ->first();

        if ($participant) {
            $participant->delete();

            // If no participants left, delete conversation?
            // Or maybe keep it archived. For now, let's just leave it.
            // If we want to auto-delete empty groups:
            if ($conversation->participants()->count() === 0) {
                $conversation->delete();
            }

            return response()->json(['message' => 'Left conversation successfully']);
        }

        return response()->json(['error' => 'Not a participant'], 404);
    }

    public function destroy($id)
    {
        $conversation = Conversation::findOrFail($id);

        // Check if user is participant
        if (! $conversation->users->contains(auth()->id())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Delete all attachment files from storage
        $messages = $conversation->messages()->whereNotNull('attachment_path')->get();
        foreach ($messages as $message) {
            if ($message->attachment_path && \Storage::disk('public')->exists($message->attachment_path)) {
                \Storage::disk('public')->delete($message->attachment_path);
            }
        }

        // Delete all messages in the conversation
        $conversation->messages()->delete();

        // Delete all participants
        $conversation->participants()->delete();

        // Delete the conversation itself
        $conversation->delete();

        return response()->json(['message' => 'Conversation deleted successfully'], 200);
    }

    /**
     * Send message to AI Assistant and get response
     */
    public function aiAssistantMessage(Request $request)
    {
        $request->validate([
            'message' => 'required|string',
            'conversation_id' => 'nullable|exists:conversations,id',
        ]);

        $user = auth()->user();
        $aiService = new \App\Services\AIAssistantService;

        // Get or create AI conversation
        if ($request->conversation_id) {
            $conversation = Conversation::findOrFail($request->conversation_id);
        } else {
            // Create new AI conversation
            $conversation = Conversation::create([
                'name' => 'AI Assistant',
                'type' => 'ai_assistant',
            ]);

            // Add user as participant
            Participant::create([
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
            ]);
        }

        // Save user message
        $userMessage = Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'message' => $request->message,
        ]);

        // Get conversation history for context
        $messages = $conversation->messages()
            ->with('user')
            ->orderBy('created_at', 'asc')
            ->get()
            ->map(function ($msg) use ($user) {
                return [
                    'role' => $msg->user_id === $user->id ? 'user' : 'assistant',
                    'content' => $msg->message,
                ];
            })
            ->toArray();

        // Get AI response
        $aiResponse = $aiService->chat($messages);

        if (! $aiResponse['success']) {
            return response()->json([
                'error' => $aiResponse['error'],
                'conversation_id' => $conversation->id,
            ], 500);
        }

        // Save AI response as message (use system user or null)
        $aiMessage = Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => null, // AI messages have no user_id
            'message' => $aiResponse['message'],
        ]);

        return response()->json([
            'success' => true,
            'conversation_id' => $conversation->id,
            'user_message' => $userMessage,
            'ai_message' => $aiMessage,
        ], 200);
    }

    /**
     * Get AI Assistant conversation
     */
    public function getAIConversation()
    {
        $user = auth()->user();

        // Find existing AI conversation for this user
        $conversation = Conversation::where('type', 'ai_assistant')
            ->whereHas('participants', function ($query) use ($user) {
                $query->where('user_id', $user->id);
            })
            ->with(['messages.user'])
            ->first();

        if (! $conversation) {
            return response()->json(['conversation' => null], 200);
        }

        return response()->json(['conversation' => $conversation], 200);
    }

    /**
     * Generate AI summary of conversation
     */
    public function aiSummary(Request $request, $id)
    {
        $user = auth()->user();
        $conversation = Conversation::findOrFail($id);

        // Check if user is participant
        if (! $conversation->participants()->where('user_id', $user->id)->exists()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Get last 50 messages
        $messages = $conversation->messages()
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get()
            ->reverse()
            ->map(function ($msg) {
                return [
                    'sender' => $msg->user ? $msg->user->name : 'AI Assistant',
                    'content' => $msg->message,
                ];
            })
            ->toArray();

        if (empty($messages)) {
            return response()->json(['error' => 'No messages to summarize'], 400);
        }

        $aiService = new \App\Services\AIAssistantService;
        $result = $aiService->summarizeConversation($messages);

        if (! $result['success']) {
            return response()->json(['error' => $result['error']], 500);
        }

        return response()->json([
            'success' => true,
            'summary' => $result['message'],
        ], 200);
    }

    /**
     * Generate AI reply suggestions
     */
    public function aiSuggestions(Request $request, $id)
    {
        $conversation = Conversation::with(['messages.user'])->findOrFail($id);

        // Check if user is participant
        if (! $conversation->participants()->where('user_id', auth()->id())->exists()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Get recent messages for context
        $recentMessages = $conversation->messages()
            ->with('user')
            ->latest()
            ->take(10)
            ->get()
            ->reverse()
            ->map(function ($message) {
                return [
                    'sender' => $message->user ? $message->user->name : 'AI',
                    'content' => $message->message,
                ];
            })
            ->toArray();

        if (empty($recentMessages)) {
            return response()->json(['error' => 'No messages to generate suggestions from'], 400);
        }

        try {
            $aiService = new \App\Services\AIAssistantService;
            $result = $aiService->generateReplySuggestions($recentMessages);

            if (!$result['success']) {
                return response()->json(['error' => $result['error']], 500);
            }

            return response()->json([
                'suggestions' => $result['suggestions'],
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to generate suggestions: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Format conversation data consistently for API responses
     */
    private function formatConversation($conversation)
    {
        $user = auth()->user();

        // Count unread messages: messages not sent by user and not in message_reads for this user
        $unreadCount = $conversation->messages()
            ->where('user_id', '!=', $user->id)
            ->whereDoesntHave('reads', function ($query) use ($user) {
                $query->where('user_id', $user->id);
            })
            ->count();

        // Get other participant for p2p conversations
        $otherParticipant = null;
        if ($conversation->type === 'p2p') {
            $otherParticipant = $conversation->users->firstWhere('id', '!=', $user->id);
        }

        return [
            'id' => $conversation->id,
            'name' => $conversation->name,
            'type' => $conversation->type,
            'avatar' => $conversation->avatar,
            'latest_message' => $conversation->latestMessage,
            'unread_count' => $unreadCount,
            'participants' => $conversation->users->map(function ($participant) {
                return [
                    'id' => $participant->id,
                    'name' => $participant->name,
                    'email' => $participant->email,
                    'avatar' => $participant->avatar,
                    'is_online' => $participant->isOnline(),
                ];
            }),
            'other_participant' => $otherParticipant ? [
                'id' => $otherParticipant->id,
                'name' => $otherParticipant->name,
                'avatar' => $otherParticipant->avatar,
                'is_online' => $otherParticipant->isOnline(),
            ] : null,
        ];
    }
}
