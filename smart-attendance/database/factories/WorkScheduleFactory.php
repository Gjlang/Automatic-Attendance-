<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class WorkScheduleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'start_time' => '09:00',
            'end_time' => '18:00',
            'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5],
            'is_default' => false,
        ];
    }
}
