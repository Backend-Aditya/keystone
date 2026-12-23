<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Identity\Contracts\MachineScopes;
use App\Modules\Tenancy\Models\ApiClient;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreApiClientRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', ApiClient::class);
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
            'scopes' => ['required', 'list'],
            'scopes.*' => ['string', 'distinct', Rule::in(MachineScopes::ALL)],
        ];
    }
}
