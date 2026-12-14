<?php

namespace Database\Factories;

use App\Models\Bundle;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Bundle>
 */
class BundleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'Bundle-'.$this->faker->unique()->bothify('????-####'),
            'name' => $this->faker->sentence,
            'version' => $this->faker->numerify('#.#.#'),
            'description' => $this->faker->paragraph,
            'authority' => $this->faker->name,
            'source_url' => $this->faker->url,
            'image' => $this->faker->slug.'.jpg',
            'repo_url' => 'https://example.com/bundles/'.$this->faker->slug.'.json',
            'type' => 'Standard',
        ];
    }
}
