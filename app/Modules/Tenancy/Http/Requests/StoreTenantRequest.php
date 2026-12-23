<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Identity\Contracts\Principal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreTenantRequest extends FormRequest
{
    /**
     * Only a user can own a tenant.
     */
    public function authorize(): bool
    {
        return Principal::fromRequest($this)->isUser();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
        ];
    }
}
