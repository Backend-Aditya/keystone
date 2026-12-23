<?php

namespace App\Modules\Workspaces\Http\Requests;

use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreWorkspaceRequest extends FormRequest
{
    /**
     * Determine if the principal is authorized to make this request.
     */
    public function authorize(): bool
    {
        return Gate::allows('create', Workspace::class);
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
            // Row-level security limits the unique check to the current tenant.
            'slug' => ['bail', 'required', 'string', 'max:63', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', Rule::unique(Workspace::class)],
        ];
    }
}
