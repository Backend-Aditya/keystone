<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Notifications\Http\Resources\ActivityEntryResource;
use App\Modules\Notifications\Models\ActivityEntry;
use App\Modules\Tenancy\Contracts\PageFromRequest;
use App\Modules\Tenancy\Contracts\ReportReads;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class ActivityController extends Controller
{
    /**
     * List what happened in the tenant, newest first.
     */
    public function index(Request $request, ReportReads $reports): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ActivityEntry::class);

        return ActivityEntryResource::collection($reports->run(
            fn (string $connection) => PageFromRequest::paginate($request, ActivityEntry::on($connection), 'desc'),
        ));
    }
}
