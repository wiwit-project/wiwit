<?php

namespace Database\Factories;

use App\Models\Currency;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Currency>
 */
class CurrencyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'iso_code' => fake()->unique()->currencyCode(),
            'iso_numeric' => fake()->numerify('###'),
            'name' => fake()->words(2, true),
            'symbol' => null,
            'type' => 'currency',
            'start_date' => '1999-01-04',
            'end_date' => today(),
        ];
    }
}
