<?php

namespace App\Modules\Notifications\Policies;

use App\Models\User;
use App\Modules\Notifications\Models\MemberNotification;
use Illuminate\Auth\Access\Response;

/**
 * Notifications belong to one user. Machine clients have no user, so they are always refused.
 */
final class MemberNotificationPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function update(User $user, MemberNotification $notification): Response
    {
        return $notification->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
