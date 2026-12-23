<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Membership;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreMemberRequest extends FormRequest
{
    use ReadsRole;

    /**
     * An invalid role is left to validation, but the caller must be able to add at least a plain member.
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', [Membership::class, $this->requestedRole() ?? TenantRole::Member]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'email', 'max:255', $this->isUserOutsideTheTenant(...)],
            'role' => ['required', Rule::enum(TenantRole::class)],
        ];
    }

    public function member(): User
    {
        return $this->findUser($this->validated('email')) ?? abort(422);
    }

    private function isUserOutsideTheTenant(string $attribute, string $value, Closure $fail): void
    {
        $user = $this->findUser($value);

        if ($user === null) {
            $fail('No user has this email address.');
        } elseif (Membership::query()->where('user_id', $user->id)->exists()) {
            $fail('This user is already a member.');
        }
    }

    /**
     * Ignore unverified users: anyone can register with an email address they do not own.
     * Emails are stored in lowercase.
     */
    private function findUser(string $email): ?User
    {
        return User::query()->whereNotNull('email_verified_at')->firstWhere('email', Str::lower($email));
    }
}
