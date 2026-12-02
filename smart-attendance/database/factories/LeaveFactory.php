<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class LeaveFactory extends Factory
{
    public function definition(): array
    {
        $start = fake()->dateTimeBetween('now', '+2 months');

        return [
            'user_id' => User::factory(),
            'type' => 'annual',
            'start_date' => $start->format('Y-m-d'),
            'end_date' => (clone $start)->modify('+2 days')->format('Y-m-d'),
            'status' => 'pending',
        ];
    }
}
