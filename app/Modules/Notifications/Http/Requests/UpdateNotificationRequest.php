<?php

namespace App\Modules\Notifications\Http\Requests;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateNotificationRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('update', $this->route('notification'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'read' => ['required', 'boolean'],
        ];
    }
}
