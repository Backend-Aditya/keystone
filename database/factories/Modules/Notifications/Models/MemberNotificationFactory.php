<?php

namespace Database\Factories\Modules\Notifications\Models;

use App\Models\User;
use App\Modules\Notifications\Models\MemberNotification;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<MemberNotification>
 */
class MemberNotificationFactory extends Factory
{
    protected $model = MemberNotification::class;

    /**
     * Define the model's default state. Create it while its tenant is active.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'event_id' => (string) Str::uuid7(),
            'event' => 'member.added',
            'data' => ['role' => 'member'],
            'occurred_at' => now(),
        ];
    }
}
