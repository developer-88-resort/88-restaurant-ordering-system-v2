<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Events\ChatInboxUpdated;
use App\Events\GroupReadUpdated;
use App\Events\GroupUpdated;
use App\Events\MessageEdited;
use App\Events\MessagePinsUpdated;
use App\Events\MessageReactionUpdated;
use App\Events\MessageSent;
use App\Events\MessageStatusUpdated;
use App\Events\MessageUnsent;
use App\Models\Conversation;
use App\Models\ConversationMember;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ChatController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Chat/Index', [
            'conversations' => $this->conversationsFor($request->user()),
            'directory' => $this->directoryFor($request->user()),
            'onlineUserIds' => $this->onlineUserIds(),
            'canCreateGroups' => $this->canCreateGroups($request->user()),
            'activeConversation' => null,
        ]);
    }

    public function show(Request $request, Conversation $conversation): Response
    {
        $this->authorizeParticipant($request->user(), $conversation);

        if ($this->shouldMarkRead($request)) {
            $this->markThreadRead($conversation, $request->user());
        }

        $latest = $conversation->messages()->with(['sender', 'reactions', 'replyTo.sender'])->latest('id')->limit(30)->get()->reverse()->values();
        $conversation->load(['userOne', 'userTwo', 'members']);

        return Inertia::render('Chat/Index', [
            'conversations' => $this->conversationsFor($request->user()),
            'directory' => $this->directoryFor($request->user()),
            'onlineUserIds' => $this->onlineUserIds(),
            'canCreateGroups' => $this->canCreateGroups($request->user()),
            'activeConversation' => [
                ...$this->conversationSummary($conversation, $request->user()),
                'members' => $conversation->is_group
                    ? $conversation->members
                        ->sortBy('name')
                        ->map(fn (User $u) => [
                            ...$this->userSummary($u),
                            'last_read_message_id' => $u->pivot->last_read_message_id,
                        ])
                        ->values()
                        ->all()
                    : [],
                'can_manage' => $this->canManageGroup($request->user(), $conversation),
                'pins' => $this->pinsFor($conversation),
                'messages' => $latest->map(fn ($m) => $this->formatMessage($m, $request->user()))->all(),
                'has_more' => $conversation->messages()->where('id', '<', $latest->first()->id ?? 0)->exists(),
            ],
        ]);
    }

    public function start(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $target = User::where('is_active', true)->findOrFail($data['user_id']);
        $conversation = Conversation::between($request->user(), $target);

        return redirect()->route('chat.show', $conversation);
    }

    public function messages(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeParticipant($request->user(), $conversation);

        $query = $conversation->messages()->with(['sender', 'reactions', 'replyTo.sender'])->orderByDesc('id')->limit(30);

        if ($before = $request->integer('before')) {
            $query->where('id', '<', $before);
        }

        $page = $query->get()->reverse()->values();

        return response()->json([
            'messages' => $page->map(fn ($m) => $this->formatMessage($m, $request->user())),
            'has_more' => $conversation->messages()->where('id', '<', $page->first()->id ?? 0)->exists(),
        ]);
    }

    public function sendMessage(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeParticipant($request->user(), $conversation);

        $data = $request->validate([
            'body' => ['required_without:attachment', 'nullable', 'string', 'max:4000'],
            'reply_to_message_id' => ['nullable', 'integer', 'exists:messages,id'],
            // Allowlist covers photos and common office/business documents
            // while excluding executables/scripts (.exe, .js, .html, .svg)
            // and anything else not on the list — closes off the obvious
            // file-upload security risk without needing extra checks.
            'attachment' => [
                'required_without:body', 'nullable', 'file', 'max:10240',
                'mimes:jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv,zip',
            ],
        ]);

        if (! empty($data['reply_to_message_id'])) {
            // Prevents quoting a message from a conversation the sender
            // isn't even part of — same shape as react()'s existing check.
            abort_unless(
                Message::where('id', $data['reply_to_message_id'])->where('conversation_id', $conversation->id)->exists(),
                404,
            );
        }

        $recipientIds = $conversation->recipientIds($request->user());

        $attachment = $request->file('attachment');
        $attachmentPath = $attachment?->store('chat-attachments', 'public');

        $message = $conversation->messages()->create([
            'sender_id' => $request->user()->id,
            'reply_to_message_id' => $data['reply_to_message_id'] ?? null,
            'body' => $data['body'] ?? null,
            'attachment_path' => $attachmentPath,
            'attachment_name' => $attachment?->getClientOriginalName(),
            // Server-detected mime, not the client-supplied one — used to
            // decide image-thumbnail vs file-card rendering on the frontend.
            'attachment_mime' => $attachment?->getMimeType(),
            'attachment_size' => $attachment?->getSize(),
            // If the recipient is already online, count it delivered right
            // away; otherwise this stays null until they open the thread,
            // where markThreadRead() fills it in alongside read_at. A group
            // tracks reading per member instead (conversation_members).
            'delivered_at' => ! $conversation->is_group && $this->isUserOnline($recipientIds->first()) ? now() : null,
        ]);
        $message->load(['sender', 'reactions', 'replyTo.sender']);
        $conversation->touch();

        if ($conversation->is_group) {
            // Your own message is read by you.
            $conversation->memberships()->where('user_id', $request->user()->id)->update(['last_read_message_id' => $message->id]);
        }

        broadcast(new MessageSent($message));

        $preview = ($data['body'] ?? null) ? Str::limit($data['body'], 80) : '📎 '.$message->attachment_name;

        foreach ($recipientIds as $recipientId) {
            broadcast(new ChatInboxUpdated(
                recipientId: $recipientId,
                conversationId: $conversation->id,
                senderName: $conversation->is_group ? $conversation->name : $request->user()->name,
                preview: $conversation->is_group ? $request->user()->name.': '.$preview : $preview,
            ));
        }

        return response()->json(['message' => $this->formatMessage($message, $request->user())], 201);
    }

    public function markRead(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeParticipant($request->user(), $conversation);
        $this->markThreadRead($conversation, $request->user());

        return response()->json(['unread_count' => Message::unreadCountForUser($request->user()->id)]);
    }

    public function updateMessage(Request $request, Conversation $conversation, Message $message): JsonResponse
    {
        $this->authorizeParticipant($request->user(), $conversation);
        abort_unless($message->conversation_id === $conversation->id, 404);
        // Only the original sender may edit their own message.
        abort_unless($message->sender_id === $request->user()->id, 403);
        abort_if($message->unsent_at !== null, 422, 'This message was unsent.');

        // An attachment-only message may be edited down to no caption, but
        // a text-only message can't be edited into nothing.
        $data = $request->validate([
            'body' => [$message->attachment_path ? 'nullable' : 'required', 'string', 'max:4000'],
        ]);

        $message->update(['body' => $data['body'] ?? null, 'edited_at' => now()]);
        $message->load(['sender', 'reactions', 'replyTo.sender']);

        broadcast(new MessageEdited($conversation->id, $message->id, $message->body, $message->edited_at->toIso8601String()));

        return response()->json(['message' => $this->formatMessage($message, $request->user())]);
    }

    public function react(Request $request, Conversation $conversation, Message $message): JsonResponse
    {
        $this->authorizeParticipant($request->user(), $conversation);
        abort_unless($message->conversation_id === $conversation->id, 404);
        abort_if($message->unsent_at !== null, 422, 'This message was unsent.');

        $data = $request->validate([
            'emoji' => ['required', 'string', 'max:8'],
        ]);

        $existing = MessageReaction::where('message_id', $message->id)
            ->where('user_id', $request->user()->id)
            ->first();

        if ($existing && $existing->emoji === $data['emoji']) {
            // Tapping the same emoji again removes it — a toggle, not just
            // an upsert.
            $existing->delete();
        } else {
            MessageReaction::updateOrCreate(
                ['message_id' => $message->id, 'user_id' => $request->user()->id],
                ['emoji' => $data['emoji']],
            );
        }

        $message->load('reactions');

        // The broadcast payload is viewer-agnostic (no reacted_by_me — that
        // flag only makes sense from one specific person's perspective, and
        // this goes to everyone viewing the thread) — each receiving client
        // computes its own by checking whether its id is in user_ids.
        $reactions = array_map(
            fn (array $group) => array_diff_key($group, ['reacted_by_me' => null]),
            $message->reactionSummary($request->user()->id),
        );

        broadcast(new MessageReactionUpdated($conversation->id, $message->id, $reactions));

        return response()->json(['reactions' => $message->reactionSummary($request->user()->id)]);
    }

    /**
     * Unsend — for everyone, by the sender only. The text and the file are
     * wiped for good (the file is deleted from storage, so its link stops
     * working); the row stays so the conversation shows where it was.
     */
    public function unsend(Request $request, Conversation $conversation, Message $message): JsonResponse
    {
        $this->authorizeParticipant($request->user(), $conversation);
        abort_unless($message->conversation_id === $conversation->id, 404);
        abort_unless($message->sender_id === $request->user()->id, 403);

        if ($message->unsent_at === null) {
            $wasPinned = $message->pinned_at !== null;

            if ($message->attachment_path) {
                Storage::disk('public')->delete($message->attachment_path);
            }

            $message->reactions()->delete();
            $message->update([
                'body' => null,
                'attachment_path' => null,
                'attachment_name' => null,
                'attachment_mime' => null,
                'attachment_size' => null,
                'unsent_at' => now(),
                'pinned_at' => null,
                'pinned_by' => null,
            ]);

            broadcast(new MessageUnsent($conversation->id, $message->id, $message->unsent_at->toIso8601String()));

            if ($wasPinned) {
                broadcast(new MessagePinsUpdated($conversation->id, $this->pinsFor($conversation)));
            }

            // An unsent message stops counting as unread: a count-only
            // refresh (read: true) for everyone else's badges.
            foreach ($conversation->recipientIds($request->user()) as $recipientId) {
                broadcast(new ChatInboxUpdated(
                    recipientId: $recipientId,
                    conversationId: $conversation->id,
                    senderName: '',
                    preview: '',
                    read: true,
                ));
            }
        }

        $message->load(['sender', 'reactions', 'replyTo.sender']);

        return response()->json(['message' => $this->formatMessage($message, $request->user())]);
    }

    /**
     * Pin or unpin a message — anyone in the conversation may, so the
     * pinned bar holds whatever the conversation needs kept in view.
     */
    public function togglePin(Request $request, Conversation $conversation, Message $message): JsonResponse
    {
        $this->authorizeParticipant($request->user(), $conversation);
        abort_unless($message->conversation_id === $conversation->id, 404);
        abort_if($message->unsent_at !== null, 422, 'This message was unsent.');

        $message->update($message->pinned_at
            ? ['pinned_at' => null, 'pinned_by' => null]
            : ['pinned_at' => now(), 'pinned_by' => $request->user()->id]);

        $pins = $this->pinsFor($conversation);
        broadcast(new MessagePinsUpdated($conversation->id, $pins));

        return response()->json(['pins' => $pins]);
    }

    public function storeGroup(Request $request): RedirectResponse
    {
        abort_unless($this->canCreateGroups($request->user()), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'member_ids' => ['required', 'array', 'min:1'],
            'member_ids.*' => ['integer', 'distinct', 'exists:users,id'],
        ]);

        $memberIds = $this->activeUserIds($data['member_ids'])->push($request->user()->id)->unique();

        $conversation = DB::transaction(function () use ($data, $request, $memberIds) {
            $conversation = Conversation::create([
                'is_group' => true,
                'name' => trim($data['name']),
                'created_by' => $request->user()->id,
            ]);
            $conversation->members()->attach($memberIds->all());

            return $conversation;
        });

        $this->announceAdded($conversation, $memberIds->reject(fn ($id) => $id === $request->user()->id), $request->user());

        return redirect()->route('chat.show', $conversation);
    }

    public function renameGroup(Request $request, Conversation $conversation): JsonResponse
    {
        abort_unless($this->canManageGroup($request->user(), $conversation), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ]);

        $conversation->update(['name' => trim($data['name'])]);
        $this->broadcastGroupUpdated($conversation);

        return response()->json(['name' => $conversation->name]);
    }

    public function addMembers(Request $request, Conversation $conversation): JsonResponse
    {
        abort_unless($this->canManageGroup($request->user(), $conversation), 403);

        $data = $request->validate([
            'member_ids' => ['required', 'array', 'min:1'],
            'member_ids.*' => ['integer', 'distinct', 'exists:users,id'],
        ]);

        $newIds = $this->activeUserIds($data['member_ids'])
            ->diff($conversation->memberships()->pluck('user_id'))
            ->values();

        // A new member starts caught up: what was said before they joined
        // doesn't land on them as a pile of unread messages.
        $lastId = $conversation->messages()->max('id');
        foreach ($newIds as $userId) {
            $conversation->memberships()->create(['user_id' => $userId, 'last_read_message_id' => $lastId]);
        }

        $this->broadcastGroupUpdated($conversation);
        $this->announceAdded($conversation, $newIds, $request->user());

        return response()->json(['added' => $newIds->count()]);
    }

    /**
     * Remove a member — or, when it's your own id, leave the group.
     */
    public function removeMember(Request $request, Conversation $conversation, User $user): JsonResponse
    {
        abort_unless($conversation->is_group, 404);
        $isLeaving = $user->id === $request->user()->id;
        abort_unless($isLeaving ? $conversation->hasParticipant($user) : $this->canManageGroup($request->user(), $conversation), 403);

        $conversation->memberships()->where('user_id', $user->id)->delete();
        $this->broadcastGroupUpdated($conversation);

        // Their badges drop whatever this group still had unread.
        broadcast(new ChatInboxUpdated(
            recipientId: $user->id,
            conversationId: $conversation->id,
            senderName: '',
            preview: '',
            read: true,
        ));

        return response()->json(['left' => $isLeaving]);
    }

    private function authorizeParticipant(User $user, Conversation $conversation): void
    {
        abort_unless($conversation->hasParticipant($user), 403);
    }

    /**
     * Superadmins and admins set up groups; staff are added to them.
     */
    private function canCreateGroups(User $user): bool
    {
        return in_array($user->role, [UserRole::Superadmin, UserRole::Admin], true);
    }

    /**
     * Renaming a group and choosing its members: whoever created it, or a
     * superadmin/admin inside it.
     */
    private function canManageGroup(User $user, Conversation $conversation): bool
    {
        return $conversation->is_group
            && $conversation->hasParticipant($user)
            && ($conversation->created_by === $user->id || $this->canCreateGroups($user));
    }

    /**
     * @param  array<int, int>  $ids
     * @return Collection<int, int>
     */
    private function activeUserIds(array $ids): Collection
    {
        return User::whereIn('id', $ids)->where('is_active', true)->pluck('id');
    }

    private function broadcastGroupUpdated(Conversation $conversation): void
    {
        broadcast(new GroupUpdated($conversation->id, $conversation->memberships()->pluck('user_id')->all()));
    }

    /**
     * Puts the group in each new member's conversation list right away.
     *
     * @param  Collection<int, int>  $userIds
     */
    private function announceAdded(Conversation $conversation, Collection $userIds, User $by): void
    {
        foreach ($userIds as $userId) {
            broadcast(new ChatInboxUpdated(
                recipientId: $userId,
                conversationId: $conversation->id,
                senderName: $conversation->name,
                preview: $by->name.' added you to the group',
            ));
        }
    }

    /**
     * The conversation's pinned messages, most recently pinned first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function pinsFor(Conversation $conversation): array
    {
        return $conversation->messages()
            ->whereNotNull('pinned_at')
            ->with(['sender', 'pinnedBy'])
            ->orderByDesc('pinned_at')
            ->get()
            ->map(fn (Message $m) => [
                'id' => $m->id,
                'body' => $m->body ? Str::limit($m->body, 120) : ($m->attachment_name ? '📎 '.$m->attachment_name : ''),
                'sender_name' => $m->sender->name,
                'pinned_by_name' => $m->pinnedBy?->name,
                'created_at' => $m->created_at->toIso8601String(),
            ])
            ->all();
    }

    /**
     * A full page load always means the user is genuinely opening this
     * thread. But this same route also answers Inertia PARTIAL reloads
     * fired by background pings the Chat page listens for — e.g. the
     * online-status effect's `router.reload({ only: ['onlineUserIds'] })`
     * whenever ANYONE anywhere logs in/out — and Laravel runs the full
     * controller body for those too, only trimming the response payload
     * afterward. Without this guard, those pings were silently marking
     * every message "read" within seconds of being sent, regardless of
     * whether the recipient had actually looked at the thread. Only mark
     * read on a full load, or a partial reload that explicitly asks for
     * activeConversation again.
     *
     * Real root cause of the premature-"Seen" bug: Turbo Drive (loaded
     * globally, see resources/js/app.jsx) prefetches any <a href> on hover
     * by default — including the conversation-list links, which are plain
     * <a> tags under Inertia's <Link> — sending a genuine GET to this exact
     * route just from a mouse hovering over a row, no click required. Fixed
     * at the source with data-turbo-prefetch="false" on those links (see
     * SidebarLink.jsx, sidebar-link.blade.php, Chat/Index.jsx), but this
     * header check is kept as defense-in-depth against any future link
     * that forgets that attribute, or any other speculative-prefetch
     * mechanism (Turbo sends X-Sec-Purpose; the emerging web standard is
     * the unprefixed Sec-Purpose).
     */
    private function shouldMarkRead(Request $request): bool
    {
        if ($request->header('X-Sec-Purpose') === 'prefetch' || $request->header('Sec-Purpose') === 'prefetch') {
            return false;
        }

        $partialKeys = $request->header('X-Inertia-Partial-Data');

        return ! $partialKeys || in_array('activeConversation', explode(',', $partialKeys), true);
    }

    private function markThreadRead(Conversation $conversation, User $user): void
    {
        if ($conversation->is_group) {
            $this->markGroupRead($conversation, $user);

            return;
        }

        $unreadIds = $conversation->messages()
            ->whereNull('read_at')
            ->where('sender_id', '!=', $user->id)
            ->pluck('id');

        if ($unreadIds->isEmpty()) {
            return;
        }

        $now = now();
        // A message can't be "seen" without having been "delivered" first —
        // this backfills delivered_at for the (rarer) case the recipient
        // was offline when it was sent and only just opened the thread.
        $conversation->messages()->whereIn('id', $unreadIds)->whereNull('delivered_at')->update(['delivered_at' => $now]);
        $conversation->messages()->whereIn('id', $unreadIds)->update(['read_at' => $now]);

        broadcast(new MessageStatusUpdated($conversation->id, $unreadIds->all(), $now->toIso8601String()));

        // The reader's own badges (sidebar, conversation list, browser tab)
        // drop at once — on every tab and device — instead of waiting for
        // the next message or reload.
        broadcast(new ChatInboxUpdated(
            recipientId: $user->id,
            conversationId: $conversation->id,
            senderName: '',
            preview: '',
            read: true,
        ));
    }

    /**
     * A group member's read position jumps to the newest message.
     */
    private function markGroupRead(Conversation $conversation, User $user): void
    {
        $lastId = $conversation->messages()->max('id');
        if (! $lastId) {
            return;
        }

        $updated = $conversation->memberships()
            ->where('user_id', $user->id)
            ->where(fn ($q) => $q->whereNull('last_read_message_id')->orWhere('last_read_message_id', '<', $lastId))
            ->update(['last_read_message_id' => $lastId]);

        if (! $updated) {
            return;
        }

        broadcast(new GroupReadUpdated($conversation->id, $user->id, $lastId));
        broadcast(new ChatInboxUpdated(
            recipientId: $user->id,
            conversationId: $conversation->id,
            senderName: '',
            preview: '',
            read: true,
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function conversationsFor(User $user): array
    {
        $groupUnread = ConversationMember::query()
            ->where('conversation_members.user_id', $user->id)
            ->join('messages', 'messages.conversation_id', '=', 'conversation_members.conversation_id')
            ->where('messages.sender_id', '!=', $user->id)
            ->whereNull('messages.unsent_at')
            ->whereRaw('messages.id > COALESCE(conversation_members.last_read_message_id, 0)')
            ->groupBy('conversation_members.conversation_id')
            ->selectRaw('conversation_members.conversation_id, COUNT(*) as unread')
            ->pluck('unread', 'conversation_id');

        return Conversation::query()
            ->forUser($user->id)
            ->with(['userOne', 'userTwo', 'latestMessage.sender'])
            ->withCount('memberships')
            ->withCount(['messages as unread_count' => fn ($q) => $q
                ->whereNull('read_at')
                ->whereNull('unsent_at')
                ->where('sender_id', '!=', $user->id)])
            ->get()
            ->sortByDesc(fn (Conversation $c) => $c->latestMessage?->created_at ?? $c->created_at)
            ->values()
            ->map(fn (Conversation $c) => [
                ...$this->conversationSummary($c, $user),
                'last_message' => $c->latestMessage ? [
                    'unsent' => $c->latestMessage->unsent_at !== null,
                    'body' => $c->latestMessage->unsent_at
                        ? ''
                        : ($c->latestMessage->body
                            ? Str::limit($c->latestMessage->body, 80)
                            : ($c->latestMessage->attachment_name ? '📎 '.$c->latestMessage->attachment_name : '')),
                    'sender_id' => $c->latestMessage->sender_id,
                    // Only a group's list row says who sent the last message.
                    'sender_name' => $c->is_group ? Str::before($c->latestMessage->sender->name, ' ') : null,
                    'created_at' => $c->latestMessage->created_at->toIso8601String(),
                ] : null,
                'unread_count' => $c->is_group ? (int) ($groupUnread[$c->id] ?? 0) : $c->unread_count,
            ])
            ->all();
    }

    /**
     * What the list row and the thread header show: the other person for a
     * direct chat; the group's name and an initials badge for a group.
     *
     * @return array<string, mixed>
     */
    private function conversationSummary(Conversation $conversation, User $viewer): array
    {
        if ($conversation->is_group) {
            $initials = collect(preg_split('/\s+/', trim($conversation->name)))
                ->filter()
                ->take(2)
                ->map(fn ($word) => Str::upper(Str::substr($word, 0, 1)))
                ->join('');

            return [
                'id' => $conversation->id,
                'is_group' => true,
                'name' => $conversation->name,
                'avatar' => ['name' => $conversation->name, 'initials' => $initials ?: '#', 'avatar_url' => null],
                'member_count' => $conversation->memberships_count ?? $conversation->memberships()->count(),
                'other_user' => null,
            ];
        }

        $other = $this->userSummary($conversation->otherParticipant($viewer));

        return [
            'id' => $conversation->id,
            'is_group' => false,
            'name' => $other['name'],
            'avatar' => $other,
            'member_count' => 2,
            'other_user' => $other,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function directoryFor(User $user): array
    {
        return User::where('is_active', true)
            ->where('id', '!=', $user->id)
            ->orderByRaw("CASE role WHEN 'superadmin' THEN 0 WHEN 'admin' THEN 1 WHEN 'staff' THEN 2 ELSE 3 END")
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => $this->userSummary($u))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function userSummary(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'role' => $user->role->value,
            'role_label' => $user->role->label(),
            'avatar_url' => $user->avatarUrl(),
            'initials' => $user->initials(),
        ];
    }

    /**
     * @return array<int, int>
     */
    private function onlineUserIds(): array
    {
        return DB::table('sessions')
            ->whereNotNull('user_id')
            ->where('last_activity', '>=', now()->subMinutes(5)->timestamp)
            ->pluck('user_id')
            ->unique()
            ->values()
            ->all();
    }

    private function isUserOnline(int $userId): bool
    {
        return DB::table('sessions')
            ->where('user_id', $userId)
            ->where('last_activity', '>=', now()->subMinutes(5)->timestamp)
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function formatMessage(Message $message, User $viewer): array
    {
        return [
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'body' => $message->body,
            'created_at' => $message->created_at->toIso8601String(),
            'delivered_at' => $message->delivered_at?->toIso8601String(),
            'read_at' => $message->read_at?->toIso8601String(),
            'edited_at' => $message->edited_at?->toIso8601String(),
            'unsent_at' => $message->unsent_at?->toIso8601String(),
            'pinned_at' => $message->pinned_at?->toIso8601String(),
            'reactions' => $message->reactionSummary($viewer->id),
            'reply_to' => $message->replyTo ? [
                'id' => $message->replyTo->id,
                'body' => Str::limit($message->replyTo->body, 80),
                'unsent' => $message->replyTo->unsent_at !== null,
                'sender_name' => $message->replyTo->sender->name,
            ] : null,
            'attachment' => $message->attachment_path ? [
                'url' => $message->attachmentUrl(),
                'name' => $message->attachment_name,
                'mime' => $message->attachment_mime,
                'size' => $message->attachment_size,
            ] : null,
            'sender' => [
                'id' => $message->sender->id,
                'name' => $message->sender->name,
                'avatar_url' => $message->sender->avatarUrl(),
                'initials' => $message->sender->initials(),
            ],
        ];
    }
}
