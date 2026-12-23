<?php

namespace App\Modules\Tenancy\Http\Resources;

use App\Modules\Tenancy\Models\ApiClient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin ApiClient
 */
class ApiClientResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'name' => $this->name,
            'client_id' => $this->oauth_client_id,
            'created_at' => $this->created_at,
        ];
    }
}
