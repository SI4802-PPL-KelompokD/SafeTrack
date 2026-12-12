<?php

namespace Database\Factories;

use App\Models\AturanKonversiPoin;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AturanKonversiPoin>
 */
class AturanKonversiPoinFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kategori' => AturanKonversiPoin::KATEGORI_NON_HSE,
            'ambang_poin' => 10,
            'nama_reward' => 'Sepeda',
            'aktif' => true,
        ];
    }

    public function hseTarget(int $ambangPoin = 10): static
    {
        return $this->state(fn (array $attributes): array => [
            'kategori' => AturanKonversiPoin::KATEGORI_HSE,
            'ambang_poin' => $ambangPoin,
            'nama_reward' => null,
        ]);
    }

    public function nonHseReward(int $ambangPoin = 10, string $namaReward = 'Sepeda'): static
    {
        return $this->state(fn (array $attributes): array => [
            'kategori' => AturanKonversiPoin::KATEGORI_NON_HSE,
            'ambang_poin' => $ambangPoin,
            'nama_reward' => $namaReward,
        ]);
    }

    public function nonaktif(): static
    {
        return $this->state(fn (array $attributes): array => [
            'aktif' => false,
        ]);
    }
}
