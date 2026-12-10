<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Message extends Model
{
    protected $fillable = [
        'conversation_id', 'sender_id', 'reply_to_message_id', 'body', 'delivered_at', 'edited_at',
        'attachment_path', 'attachment_name', 'attachment_mime', 'attachment_size',
        'unsent_at', 'pinned_at', 'pinned_by',
    ];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime', 'delivered_at' => 'datetime', 'edited_at' => 'datetime',
            'unsent_at' => 'datetime', 'pinned_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(MessageReaction::class);
    }

    public function pinnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pinned_by');
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'reply_to_message_id');
    }

    public function attachmentUrl(): ?string
    {
        return $this->attachment_path
            ? Storage::disk('public')->url($this->attachment_path)
            : null;
    }

    /**
     * Groups this message's reactions by emoji — the one place that shape
     * gets built, reused by both formatMessage() and the broadcast event
     * so the two can never drift apart.
     *
     * @return array<int, array{emoji: string, count: int, user_ids: array<int, int>, reacted_by_me: bool}>
     */
    public function reactionSummary(int $viewerId): array
    {
        return $this->reactions
            ->groupBy('emoji')
            ->map(fn ($group, $emoji) => [
                'emoji' => $emoji,
                'count' => $group->count(),
                'user_ids' => $group->pluck('user_id')->all(),
                'reacted_by_me' => $group->contains('user_id', $viewerId),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    /**
     * Direct chats count what read_at hasn't been set on; groups count past
     * each member's own last_read_message_id. An unsent message never counts.
     */
    public static function unreadCountForUser(int $userId): int
    {
        $direct = static::query()
            ->whereNull('read_at')
            ->whereNull('unsent_at')
            ->where('sender_id', '!=', $userId)
            ->whereHas('conversation', fn ($q) => $q
                ->where('user_one_id', $userId)
                ->orWhere('user_two_id', $userId))
            ->count();

        $group = static::query()
            ->join('conversation_members as cm', 'cm.conversation_id', '=', 'messages.conversation_id')
            ->where('cm.user_id', $userId)
            ->where('messages.sender_id', '!=', $userId)
            ->whereNull('messages.unsent_at')
            ->whereRaw('messages.id > COALESCE(cm.last_read_message_id, 0)')
            ->count();

        return $direct + $group;
    }

    public static function unreadCountForConversation(int $conversationId, int $userId): int
    {
        $membership = ConversationMember::where('conversation_id', $conversationId)->where('user_id', $userId)->first();

        $query = static::query()
            ->where('conversation_id', $conversationId)
            ->whereNull('unsent_at')
            ->where('sender_id', '!=', $userId);

        return $membership
            ? $query->where('id', '>', $membership->last_read_message_id ?? 0)->count()
            : $query->whereNull('read_at')->count();
    }
}
