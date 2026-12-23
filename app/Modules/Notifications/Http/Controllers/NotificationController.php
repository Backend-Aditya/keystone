<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Notifications\Http\CursorFromRequest;
use App\Modules\Notifications\Http\Requests\UpdateNotificationRequest;
use App\Modules\Notifications\Http\Resources\MemberNotificationResource;
use App\Modules\Notifications\Models\MemberNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class NotificationController extends Controller
{
    /**
     * List the current user's notifications in the tenant, newest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', MemberNotification::class);

        return MemberNotificationResource::collection(
            MemberNotification::query()
                ->where('user_id', Principal::fromRequest($request)->id)
                ->latest('id')
                ->cursorPaginate(50, cursor: CursorFromRequest::read($request)),
        );
    }

    /**
     * Mark one of the current user's notifications as read or unread.
     */
    public function update(
        UpdateNotificationRequest $request,
        string $tenant,
        MemberNotification $notification,
    ): MemberNotificationResource {
        $notification->update([
            'read_at' => $request->boolean('read') ? $notification->read_at ?? now() : null,
        ]);

        return new MemberNotificationResource($notification);
    }
}
