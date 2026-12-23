<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Tenancy\Contracts\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One entry of a tenant's audit log. Entries are only ever added, and remain after the tenant is deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property int $sequence
 * @property string $event_id
 * @property string $event
 * @property string $actor_type
 * @property string $actor_id
 * @property string $subject_id
 * @property array<string, mixed> $data
 * @property CarbonImmutable $occurred_at
 * @property string $previous_hash
 * @property string $hash
 */
#[Fillable(['sequence', 'event_id', 'event', 'actor_type', 'actor_id', 'subject_id', 'data', 'occurred_at', 'previous_hash'])]
class AuditEntry extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    /** The hash covers the exact time, so keep the microseconds and the offset. */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }
}
