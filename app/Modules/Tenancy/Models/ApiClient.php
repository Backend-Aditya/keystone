<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Tenancy\Contracts\BelongsToTenant;
use Database\Factories\Modules\Tenancy\Models\ApiClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A tenant's machine client. Its secret and tokens live in Passport's tables.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $oauth_client_id
 * @property string $name
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['oauth_client_id', 'name', 'revoked_at'])]
class ApiClient extends Model
{
    /** @use HasFactory<ApiClientFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'revoked_at' => 'datetime',
        ];
    }
}
