<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\ChatInboxUpdated;
use App\Events\GroupReadUpdated;
use App\Events\GroupUpdated;
use App\Events\MessagePinsUpdated;
use App\Events\MessageUnsent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ChatGroupsPinsUnsendTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role = UserRole::Staff): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true]);
    }

    private function group(User $creator, array $members, string $name = 'Kitchen'): Conversation
    {
        $this->actingAs($creator)->post(route('chat.groups.store'), [
            'name' => $name,
            'member_ids' => collect($members)->pluck('id')->all(),
        ]);

        return Conversation::where('is_group', true)->latest('id')->firstOrFail();
    }

    // ── Unsend ──────────────────────────────────────────────────────────

    public function test_the_sender_can_unsend_and_the_text_and_file_are_wiped(): void
    {
        Storage::fake('public');
        Event::fake([MessageUnsent::class, ChatInboxUpdated::class]);
        $a = $this->user();
        $b = $this->user(UserRole::Admin);
        $conversation = Conversation::between($a, $b);

        $this->actingAs($a)->post(route('chat.messages.store', $conversation), [
            'body' => 'wrong table',
            'attachment' => UploadedFile::fake()->image('slip.jpg'),
        ]);
        $message = Message::firstOrFail();
        Storage::disk('public')->assertExists($message->attachment_path);
        $path = $message->attachment_path;

        $this->actingAs($a)->deleteJson(route('chat.messages.unsend', [$conversation, $message]))
            ->assertOk()
            ->assertJsonPath('message.body', null)
            ->assertJsonPath('message.attachment', null);

        $message->refresh();
        $this->assertNotNull($message->unsent_at);
        $this->assertNull($message->body);
        Storage::disk('public')->assertMissing($path);
        Event::assertDispatched(MessageUnsent::class, fn ($e) => $e->messageId === $message->id);
        // It stops counting as unread for the other person.
        $this->assertSame(0, Message::unreadCountForUser($b->id));
    }

    public function test_only_the_sender_can_unsend(): void
    {
        $a = $this->user();
        $b = $this->user();
        $conversation = Conversation::between($a, $b);
        $this->actingAs($a)->postJson(route('chat.messages.store', $conversation), ['body' => 'hi']);
        $message = Message::firstOrFail();

        $this->actingAs($b)->deleteJson(route('chat.messages.unsend', [$conversation, $message]))->assertForbidden();
        $this->assertNull($message->fresh()->unsent_at);
    }

    public function test_an_unsent_message_cannot_be_edited_reacted_to_or_pinned(): void
    {
        $a = $this->user();
        $b = $this->user();
        $conversation = Conversation::between($a, $b);
        $this->actingAs($a)->postJson(route('chat.messages.store', $conversation), ['body' => 'hi']);
        $message = Message::firstOrFail();
        $this->actingAs($a)->deleteJson(route('chat.messages.unsend', [$conversation, $message]));

        $this->actingAs($a)->patchJson(route('chat.messages.update', [$conversation, $message]), ['body' => 'x'])->assertStatus(422);
        $this->actingAs($b)->postJson(route('chat.messages.react', [$conversation, $message]), ['emoji' => '👍'])->assertStatus(422);
        $this->actingAs($b)->postJson(route('chat.messages.pin', [$conversation, $message]))->assertStatus(422);
    }

    // ── Pin ─────────────────────────────────────────────────────────────

    public function test_either_participant_can_pin_and_unpin(): void
    {
        Event::fake([MessagePinsUpdated::class]);
        $a = $this->user();
        $b = $this->user();
        $conversation = Conversation::between($a, $b);
        $this->actingAs($a)->postJson(route('chat.messages.store', $conversation), ['body' => 'Thermal paper is in the cabinet']);
        $message = Message::firstOrFail();

        $this->actingAs($b)->postJson(route('chat.messages.pin', [$conversation, $message]))
            ->assertOk()
            ->assertJsonPath('pins.0.id', $message->id)
            ->assertJsonPath('pins.0.pinned_by_name', $b->name);
        Event::assertDispatched(MessagePinsUpdated::class, fn ($e) => count($e->pins) === 1);

        $this->actingAs($a)->postJson(route('chat.messages.pin', [$conversation, $message]))
            ->assertOk()
            ->assertJsonCount(0, 'pins');
        $this->assertNull($message->fresh()->pinned_at);
    }

    public function test_unsending_a_pinned_message_unpins_it(): void
    {
        $a = $this->user();
        $b = $this->user();
        $conversation = Conversation::between($a, $b);
        $this->actingAs($a)->postJson(route('chat.messages.store', $conversation), ['body' => 'pin me']);
        $message = Message::firstOrFail();
        $this->actingAs($b)->postJson(route('chat.messages.pin', [$conversation, $message]));

        $this->actingAs($a)->deleteJson(route('chat.messages.unsend', [$conversation, $message]));

        $this->assertNull($message->fresh()->pinned_at);
    }

    public function test_an_outsider_cannot_pin(): void
    {
        $a = $this->user();
        $b = $this->user();
        $outsider = $this->user();
        $conversation = Conversation::between($a, $b);
        $this->actingAs($a)->postJson(route('chat.messages.store', $conversation), ['body' => 'hi']);

        $this->actingAs($outsider)->postJson(route('chat.messages.pin', [$conversation, Message::firstOrFail()]))->assertForbidden();
    }

    // ── Groups ──────────────────────────────────────────────────────────

    public function test_an_admin_creates_a_group_with_themselves_in_it(): void
    {
        $admin = $this->user(UserRole::Admin);
        $cook = $this->user();
        $waiter = $this->user();

        $group = $this->group($admin, [$cook, $waiter]);

        $this->assertTrue($group->is_group);
        $this->assertSame('Kitchen', $group->name);
        $this->assertEqualsCanonicalizing([$admin->id, $cook->id, $waiter->id], $group->memberships()->pluck('user_id')->all());
    }

    public function test_staff_cannot_create_a_group(): void
    {
        $staff = $this->user();
        $other = $this->user();

        $this->actingAs($staff)->post(route('chat.groups.store'), ['name' => 'Mine', 'member_ids' => [$other->id]])->assertForbidden();
        $this->assertSame(0, Conversation::where('is_group', true)->count());
    }

    public function test_a_group_message_is_unread_for_every_other_member_until_each_opens_it(): void
    {
        Event::fake([ChatInboxUpdated::class, GroupReadUpdated::class]);
        $admin = $this->user(UserRole::Admin);
        $cook = $this->user();
        $waiter = $this->user();
        $group = $this->group($admin, [$cook, $waiter]);

        $this->actingAs($admin)->postJson(route('chat.messages.store', $group), ['body' => 'Ubos na ang sinigang'])->assertCreated();

        $this->assertSame(0, Message::unreadCountForUser($admin->id));
        $this->assertSame(1, Message::unreadCountForUser($cook->id));
        $this->assertSame(1, Message::unreadCountForUser($waiter->id));
        Event::assertDispatched(ChatInboxUpdated::class, fn ($e) => $e->recipientId === $cook->id && ! $e->read);
        Event::assertDispatched(ChatInboxUpdated::class, fn ($e) => $e->recipientId === $waiter->id && ! $e->read);

        $this->actingAs($cook)->get(route('chat.show', $group))->assertOk();

        $this->assertSame(0, Message::unreadCountForUser($cook->id));
        $this->assertSame(1, Message::unreadCountForUser($waiter->id));
        Event::assertDispatched(GroupReadUpdated::class, fn ($e) => $e->userId === $cook->id);
    }

    public function test_a_non_member_cannot_open_or_post_in_a_group(): void
    {
        $admin = $this->user(UserRole::Admin);
        $cook = $this->user();
        $outsider = $this->user();
        $group = $this->group($admin, [$cook]);

        $this->actingAs($outsider)->get(route('chat.show', $group))->assertForbidden();
        $this->actingAs($outsider)->postJson(route('chat.messages.store', $group), ['body' => 'hi'])->assertForbidden();
    }

    public function test_a_member_added_later_starts_caught_up(): void
    {
        Event::fake([GroupUpdated::class, ChatInboxUpdated::class]);
        $admin = $this->user(UserRole::Admin);
        $cook = $this->user();
        $late = $this->user();
        $group = $this->group($admin, [$cook]);
        $this->actingAs($admin)->postJson(route('chat.messages.store', $group), ['body' => 'old news']);

        $this->actingAs($admin)->postJson(route('chat.groups.members.store', $group), ['member_ids' => [$late->id]])
            ->assertOk()
            ->assertJsonPath('added', 1);

        $this->assertTrue($group->hasParticipant($late));
        $this->assertSame(0, Message::unreadCountForUser($late->id));
        Event::assertDispatched(GroupUpdated::class, fn ($e) => in_array($late->id, $e->memberIds, true));
    }

    public function test_only_a_manager_renames_or_removes_but_anyone_can_leave(): void
    {
        $admin = $this->user(UserRole::Admin);
        $cook = $this->user();
        $waiter = $this->user();
        $group = $this->group($admin, [$cook, $waiter]);

        $this->actingAs($cook)->patchJson(route('chat.groups.rename', $group), ['name' => 'Nope'])->assertForbidden();
        $this->actingAs($cook)->deleteJson(route('chat.groups.members.destroy', [$group, $waiter]))->assertForbidden();

        $this->actingAs($admin)->patchJson(route('chat.groups.rename', $group), ['name' => 'Kitchen Team'])->assertOk();
        $this->assertSame('Kitchen Team', $group->fresh()->name);

        $this->actingAs($admin)->deleteJson(route('chat.groups.members.destroy', [$group, $waiter]))->assertOk();
        $this->assertFalse($group->hasParticipant($waiter));

        $this->actingAs($cook)->deleteJson(route('chat.groups.members.destroy', [$group, $cook]))
            ->assertOk()
            ->assertJsonPath('left', true);
        $this->assertFalse($group->hasParticipant($cook));
    }

    public function test_the_conversation_list_shows_groups_with_their_own_unread_count(): void
    {
        $admin = $this->user(UserRole::Admin);
        $cook = $this->user();
        $group = $this->group($admin, [$cook], 'Cashiers');
        $this->actingAs($admin)->postJson(route('chat.messages.store', $group), ['body' => 'one']);
        $this->actingAs($admin)->postJson(route('chat.messages.store', $group), ['body' => 'two']);

        $this->actingAs($cook)->get(route('chat.index'))
            ->assertInertia(fn ($page) => $page
                ->where('conversations.0.is_group', true)
                ->where('conversations.0.name', 'Cashiers')
                ->where('conversations.0.unread_count', 2)
                ->where('conversations.0.member_count', 2));
    }
}
