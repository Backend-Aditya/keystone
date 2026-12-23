<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Notifications\Http\Requests\UpdateNotificationRequest;
use App\Modules\Notifications\Http\Resources\MemberNotificationResource;
use App\Modules\Notifications\Models\MemberNotification;
use App\Modules\Tenancy\Contracts\PageFromRequest;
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
            PageFromRequest::paginate($request, MemberNotification::query()->where('user_id', Principal::fromRequest($request)->id), 'desc'),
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
