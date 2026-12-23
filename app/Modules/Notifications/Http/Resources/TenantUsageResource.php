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
    /**
     * A count goes below zero when something older than the event log is removed.
     *
     * @return array<string, int>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'members' => max(0, $this->members),
            'workspaces' => max(0, $this->workspaces),
            'api_clients' => max(0, $this->api_clients),
        ];
    }
}
