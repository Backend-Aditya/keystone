<?php

namespace App\Modules\Tenancy\Http\Resources;

use App\Modules\Tenancy\Models\Membership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin Membership
 */
class MemberResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'role' => $this->role,
            'name' => $this->user->name,
            'email' => $this->user->email,
            'created_at' => $this->created_at,
        ];
    }
}
