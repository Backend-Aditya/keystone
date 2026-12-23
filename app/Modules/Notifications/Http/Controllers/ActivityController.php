<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Notifications\Http\CursorFromRequest;
use App\Modules\Notifications\Http\Resources\ActivityEntryResource;
use App\Modules\Notifications\Models\ActivityEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class ActivityController extends Controller
{
    /**
     * List what happened in the tenant, newest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ActivityEntry::class);

        return ActivityEntryResource::collection(
            ActivityEntry::query()->latest('id')->cursorPaginate(50, cursor: CursorFromRequest::read($request)),
        );
    }
}
