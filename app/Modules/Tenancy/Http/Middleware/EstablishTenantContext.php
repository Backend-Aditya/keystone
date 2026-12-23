<?php

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Identity\Contracts\Principal;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Services\CurrentTenantAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs the request in one transaction limited to the {tenant} in the URL, if the principal belongs to it.
 */
final readonly class EstablishTenantContext
{
    public function __construct(private TenantContext $context, private CurrentTenantAccess $access) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $principal = Principal::fromRequest($request);

        try {
            return $this->context->run((string) $request->route('tenant'), function () use ($request, $next, $principal): Response {
                $this->grantAccess($principal);

                $response = $next($request);

                // The router has already turned any exception into a response, so it would not undo the writes itself.
                if (isset($response->exception)) {
                    throw new FailedTenantRequest($response);
                }

                return $response;
            });
        } catch (FailedTenantRequest $failure) {
            return $failure->response;
        } finally {
            $this->access->clear();
        }
    }

    /**
     * Respond with 404, not 403, when access is missing: a 403 would confirm that the tenant exists.
     */
    private function grantAccess(Principal $principal): void
    {
        if ($principal->isUser()) {
            $membership = Membership::query()->where('user_id', $principal->id)->first() ?? abort(404);
            $this->access->grantToUser($membership->role);

            return;
        }

        ApiClient::query()->where('oauth_client_id', $principal->id)->whereNull('revoked_at')->exists() || abort(404);
        $this->access->grantToMachineClient();
    }
}
