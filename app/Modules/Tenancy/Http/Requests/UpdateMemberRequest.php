<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Contracts\TenantRole;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMemberRequest extends FormRequest
{
    use ReadsRole;

    /**
     * An invalid role is left to validation, but the caller must be able to change this member at all.
     */
    public function authorize(): bool
    {
        return $this->user()->can('update', [$this->route('member'), $this->requestedRole() ?? TenantRole::Member]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'role' => ['required', Rule::enum(TenantRole::class)],
        ];
    }
}
