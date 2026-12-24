<?php

namespace App\Modules\Notifications\Http\Resources;

use App\Modules\Notifications\Models\TenantUsage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin TenantUsage
 */
class TenantUsageResource extends JsonApiResource
{
    public function __construct(TenantUsage $usage, private readonly int $requestsToday, private readonly int $requestsThisMonth)
    {
        parent::__construct($usage);
    }

    /**
     * A count goes below zero when something older than the event log is removed.
     *
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'members' => max(0, $this->members),
            'workspaces' => max(0, $this->workspaces),
            'api_clients' => max(0, $this->api_clients),
            'api_requests' => ['today' => $this->requestsToday, 'this_month' => $this->requestsThisMonth],
        ];
    }
}
