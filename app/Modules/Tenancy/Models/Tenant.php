<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Tenancy\Contracts\TenantPlan;
use Database\Factories\Modules\Tenancy\Models\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property TenantPlan $plan
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name'])]
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory, HasUuids;

    /** @var array<string, mixed> */
    protected $attributes = ['plan' => TenantPlan::Free->value];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['plan' => TenantPlan::class];
    }
}
