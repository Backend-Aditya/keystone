<?php

namespace Database\Factories\Modules\Tenancy\Models;

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Membership;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Membership>
 */
class MembershipFactory extends Factory
{
    protected $model = Membership::class;

    /**
     * Define the model's default state. Create it while its tenant is active.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'role' => TenantRole::Member,
        ];
    }
}
