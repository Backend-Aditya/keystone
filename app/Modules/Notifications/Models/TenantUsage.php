<?php

namespace App\Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Read model: how much a tenant has of each thing.
 *
 * @property string $tenant_id
 * @property int $members
 * @property int $workspaces
 * @property int $api_clients
 */
class TenantUsage extends Model
{
    protected $table = 'tenant_usage';

    protected $primaryKey = 'tenant_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /** @var array<string, int> */
    protected $attributes = ['members' => 0, 'workspaces' => 0, 'api_clients' => 0];
}
