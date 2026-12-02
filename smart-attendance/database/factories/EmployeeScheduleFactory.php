<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

class EmployeeScheduleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'work_schedule_id' => WorkSchedule::factory(),
            'effective_from' => now()->toDateString(),
            'effective_to' => null,
        ];
    }
}
