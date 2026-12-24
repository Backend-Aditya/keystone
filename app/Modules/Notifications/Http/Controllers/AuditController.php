<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Notifications\Http\Resources\AuditEntryResource;
use App\Modules\Notifications\Models\AuditEntry;
use App\Modules\Tenancy\Contracts\PageFromRequest;
use App\Modules\Tenancy\Contracts\ReportReads;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class AuditController extends Controller
{
    /**
     * List the tenant's audit log, newest first.
     */
    public function index(Request $request, ReportReads $reports): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', AuditEntry::class);

        return AuditEntryResource::collection($reports->run(
            fn (string $connection) => PageFromRequest::paginate($request, AuditEntry::on($connection), 'desc'),
        ));
    }
}
