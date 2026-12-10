<?php

use App\Enums\Department;
use App\Enums\UserRole;
use App\Models\Conversation;
use Illuminate\Support\Facades\Broadcast;

// One per POS ("kitchen.minibar"): only that POS's own accounts listen.
Broadcast::channel('kitchen.{department}', function ($user, string $department) {
    $department = Department::tryFrom($department);

    return $department && in_array($user->role, [UserRole::Superadmin, UserRole::Admin, UserRole::Staff], true)
        && $user->worksIn($department);
});

// Order Management's live channel — the cashier side's counterpart to
// 'kitchen', same operational audience.
// One per POS ("orders.minibar"): only that POS's own accounts listen.
Broadcast::channel('orders.{department}', function ($user, string $department) {
    $department = Department::tryFrom($department);

    return $department && in_array($user->role, [UserRole::Superadmin, UserRole::Admin, UserRole::Staff], true)
        && $user->worksIn($department);
});

Broadcast::channel('audit-logs', function ($user) {
    return $user->role === UserRole::Superadmin;
});

// Was Superadmin-only (only Manage Users listened to it). Chat's online
// dot needs it too, and the event carries no payload — just a "something
// changed, go refetch" ping — so widening this to the same operational
// tier as kitchen/spaces/staff-alerts/dashboard-stats is safe.
Broadcast::channel('user-presence', function ($user) {
    return in_array($user->role, [UserRole::Superadmin, UserRole::Admin, UserRole::Staff], true);
});

// One per POS ("spaces.minibar"): only that POS's own accounts listen.
Broadcast::channel('spaces.{department}', function ($user, string $department) {
    $department = Department::tryFrom($department);

    return $department && in_array($user->role, [UserRole::Superadmin, UserRole::Admin, UserRole::Staff], true)
        && $user->worksIn($department);
});

// One per POS ("staff-alerts.minibar"): only that POS's own accounts listen.
Broadcast::channel('staff-alerts.{department}', function ($user, string $department) {
    $department = Department::tryFrom($department);

    return $department && in_array($user->role, [UserRole::Superadmin, UserRole::Admin, UserRole::Staff], true)
        && $user->worksIn($department);
});

// One per POS ("dashboard-stats.minibar"): only that POS's own accounts listen.
Broadcast::channel('dashboard-stats.{department}', function ($user, string $department) {
    $department = Department::tryFrom($department);

    return $department && in_array($user->role, [UserRole::Superadmin, UserRole::Admin, UserRole::Staff], true)
        && $user->worksIn($department);
});

Broadcast::channel('chat.conversation.{conversation}', function ($user, Conversation $conversation) {
    return $conversation->hasParticipant($user);
});

Broadcast::channel('chat-inbox.{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
});
