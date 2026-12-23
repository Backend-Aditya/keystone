<?php

namespace App\Modules\Notifications\Http\Resources;

use App\Modules\Notifications\Models\MemberNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin MemberNotification
 */
class MemberNotificationResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'event' => $this->event,
            'data' => $this->data,
            'read_at' => $this->read_at,
            'occurred_at' => $this->occurred_at,
        ];
    }
}
