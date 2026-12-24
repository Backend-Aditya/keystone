<?php

namespace App\Modules\Notifications\Http\Resources;

use App\Modules\Notifications\Models\AuditEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin AuditEntry
 */
class AuditEntryResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'sequence' => $this->sequence,
            'event_id' => $this->event_id,
            'event' => $this->event,
            'actor' => ['type' => $this->actor_type, 'id' => $this->actor_id],
            'subject_id' => $this->subject_id,
            'data' => $this->data,
            'occurred_at' => $this->occurred_at,
            'previous_hash' => $this->previous_hash,
            'hash' => $this->hash,
        ];
    }
}
