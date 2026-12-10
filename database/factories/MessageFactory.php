<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Message>
 */
class MessageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'sender_id' => User::factory(),
            'recipient_id' => User::factory(),
            'body' => fake()->paragraph(),
            'read_at' => null,
        ];
    }
}
