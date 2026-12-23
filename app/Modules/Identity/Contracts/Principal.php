<?php

namespace App\Modules\Identity\Contracts;

use Illuminate\Http\Request;
use LogicException;

/**
 * Who is making an API request: a user, or a machine client.
 */
final readonly class Principal
{
    public function __construct(public PrincipalType $type, public string $id) {}

    /**
     * Get the principal recorded by the "principal" middleware.
     */
    public static function fromRequest(Request $request): self
    {
        $principal = $request->attributes->get('principal');

        return $principal instanceof self
            ? $principal
            : throw new LogicException('The route is missing the "principal" middleware.');
    }

    public function isUser(): bool
    {
        return $this->type === PrincipalType::User;
    }
}
