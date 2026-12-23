<?php

namespace App\Modules\Notifications\Http\Resources;

use App\Modules\Notifications\Models\ActivityEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin ActivityEntry
 */
class ActivityEntryResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'event' => $this->event,
            'actor' => ['type' => $this->actor_type, 'id' => $this->actor_id],
            'subject_id' => $this->subject_id,
            'data' => $this->data,
            'occurred_at' => $this->occurred_at,
        ];
    }
}
