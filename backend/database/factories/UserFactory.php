<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'public_id' => 'usr_'.Str::random(32),
            'name' => 'Factory User',
            'email' => 'factory-'.Str::uuid().'@example.test',
            'password' => 'a long password with unicode é',
            'email_verified_at' => now(),
            'disabled_at' => null,
        ];
    }
}
