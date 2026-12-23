<?php

namespace App\Modules\Tenancy\Services;

use App\Modules\Identity\Contracts\Principal;
use App\Modules\Identity\Contracts\PrincipalType;
use App\Modules\Tenancy\Contracts\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Passes the active tenant to PostgreSQL as transaction-local settings, which the row-level security policies read.
 */
final class PostgresTenantContext implements TenantContext
{
    private const array NO_SETTINGS = ['app.tenant_id' => '', 'app.user_id' => '', 'app.client_id' => ''];

    private ?string $tenantId = null;

    private bool $principalIsActive = false;

    public function run(string $tenantId, Closure $callback): mixed
    {
        if ($this->tenantId === $tenantId) {
            return $callback();
        }

        $this->ensureNothingIsActive();
        $this->tenantId = $tenantId;

        try {
            return $this->transaction(['app.tenant_id' => $tenantId], $callback);
        } finally {
            $this->tenantId = null;
        }
    }

    public function asPrincipal(Principal $principal, Closure $callback): mixed
    {
        $this->ensureNothingIsActive();
        $this->principalIsActive = true;

        $setting = match ($principal->type) {
            PrincipalType::User => 'app.user_id',
            PrincipalType::Client => 'app.client_id',
            PrincipalType::System => throw new LogicException('The system belongs to no tenant.'),
        };

        try {
            return $this->transaction([$setting => $principal->id], $callback);
        } finally {
            $this->principalIsActive = false;
        }
    }

    public function id(): ?string
    {
        return $this->tenantId;
    }

    public function requireId(): string
    {
        return $this->tenantId ?? throw new LogicException('No tenant is active.');
    }

    private function ensureNothingIsActive(): void
    {
        if ($this->tenantId !== null || $this->principalIsActive) {
            throw new LogicException('Cannot switch context while a tenant or principal is active.');
        }
    }

    /**
     * @template TResult
     *
     * @param  array<string, string>  $settings
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function transaction(array $settings, Closure $callback): mixed
    {
        return DB::transaction(function () use ($settings, $callback): mixed {
            $this->apply([...self::NO_SETTINGS, ...$settings]);

            $result = $callback();

            // Matters when this is nested in another transaction. After a failure, the rollback restores the settings.
            $this->apply(self::NO_SETTINGS);

            return $result;
        });
    }

    /**
     * @param  array<string, string>  $settings
     */
    private function apply(array $settings): void
    {
        foreach ($settings as $name => $value) {
            DB::select('select set_config(?, ?, true)', [$name, $value]);
        }
    }
}
