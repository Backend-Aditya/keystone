<?php

namespace App\Modules\Tenancy\Http\Middleware;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Carries an error response out of the tenant transaction so that the transaction rolls back.
 *
 * @internal
 */
final class FailedTenantRequest extends RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('The tenant request failed.');
    }
}
