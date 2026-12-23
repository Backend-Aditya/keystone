<?php

namespace Database\Factories\Modules\Tenancy\Models;

use App\Modules\Tenancy\Models\ApiClient;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ApiClient>
 */
class ApiClientFactory extends Factory
{
    protected $model = ApiClient::class;

    /**
     * Define the model's default state. Create it while its tenant is active.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'oauth_client_id' => (string) Str::uuid7(),
            'name' => fake()->words(2, true),
        ];
    }
}
