<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

class Conversation extends Model
{
    protected $fillable = ['is_group', 'name', 'created_by', 'user_one_id', 'user_two_id'];

    protected function casts(): array
    {
        return ['is_group' => 'boolean'];
    }

    public function userOne(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_one_id');
    }

    public function userTwo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_two_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * A group's members. Direct chats keep their pair in user_one/user_two
     * and have no rows here.
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'conversation_members')
            ->withPivot('last_read_message_id')
            ->withTimestamps();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(ConversationMember::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(Message::class)->latestOfMany();
    }

    /**
     * Find-or-create the single thread between two users. The pair is
     * always stored in canonical (smaller id, larger id) order so the
     * table's unique index guarantees exactly one thread regardless of
     * who initiates it.
     */
    public static function between(User $a, User $b): self
    {
        abort_if($a->id === $b->id, 422, 'Cannot start a conversation with yourself.');

        [$lowId, $highId] = $a->id < $b->id ? [$a->id, $b->id] : [$b->id, $a->id];

        return static::firstOrCreate([
            'user_one_id' => $lowId,
            'user_two_id' => $highId,
        ]);
    }

    /**
     * Every conversation the user is in: their direct chats and the groups
     * they're a member of.
     */
    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where(fn ($q) => $q
            ->where('user_one_id', $userId)
            ->orWhere('user_two_id', $userId)
            ->orWhereHas('memberships', fn ($m) => $m->where('user_id', $userId)));
    }

    public function otherParticipant(User $current): User
    {
        return $this->user_one_id === $current->id ? $this->userTwo : $this->userOne;
    }

    public function hasParticipant(User $user): bool
    {
        if ($this->is_group) {
            return $this->memberships()->where('user_id', $user->id)->exists();
        }

        return $this->user_one_id === $user->id || $this->user_two_id === $user->id;
    }

    /**
     * Everyone in the conversation except the given user — who a new
     * message goes out to.
     *
     * @return Collection<int, int>
     */
    public function recipientIds(User $sender): Collection
    {
        if ($this->is_group) {
            return $this->memberships()->where('user_id', '!=', $sender->id)->pluck('user_id');
        }

        return collect([$this->otherParticipant($sender)->id]);
    }
}
