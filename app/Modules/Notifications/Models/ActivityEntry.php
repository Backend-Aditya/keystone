<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Tenancy\Contracts\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Read model: one line of a tenant's activity feed. Ids increase over time, so they also order the feed.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $event_id
 * @property string $event
 * @property string $actor_type
 * @property string $actor_id
 * @property string $subject_id
 * @property array<string, mixed> $data
 * @property Carbon $occurred_at
 */
#[Fillable(['event_id', 'event', 'actor_type', 'actor_id', 'subject_id', 'data', 'occurred_at'])]
class ActivityEntry extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'occurred_at' => 'datetime',
        ];
    }
}
