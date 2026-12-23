<?php

namespace App\Modules\Tenancy\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Fills tenant_id from the active tenant. Row-level security, not this trait, is what isolates tenants.
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    protected static function bootBelongsToTenant(): void
    {
        static::creating(function (Model $model): void {
            $model->setAttribute('tenant_id', app(TenantContext::class)->requireId());
        });
    }
}
