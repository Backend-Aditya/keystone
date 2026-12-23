<?php

namespace App\Modules\Notifications\Models;

use App\Models\User;
use App\Modules\Tenancy\Contracts\BelongsToTenant;
use Database\Factories\Modules\Notifications\Models\MemberNotificationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Tells one member about a change to their own access. Ids increase over time, so they also order the inbox.
 *
 * @property string $id
 * @property string $tenant_id
 * @property int $user_id
 * @property string $event_id
 * @property string $event
 * @property array<string, mixed> $data
 * @property Carbon|null $read_at
 * @property Carbon $occurred_at
 */
#[Fillable(['user_id', 'event_id', 'event', 'data', 'read_at', 'occurred_at'])]
class MemberNotification extends Model
{
    /** @use HasFactory<MemberNotificationFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    public $timestamps = false;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
            'occurred_at' => 'datetime',
        ];
    }
}
