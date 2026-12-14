<?php

namespace Database\Factories;

use App\Models\SafetyTalk;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<SafetyTalk>
 */
class SafetyTalkFactory extends Factory
{
    protected $model = SafetyTalk::class;

    public function definition(): array
    {
        return [
            'client_request_id' => (string) Str::uuid(),
            'created_by' => User::factory(),
            'department_id' => fn (array $attrs) => User::query()->find($attrs['created_by'])->department_id,
            'topic' => fake()->sentence(4),
            'content' => fake()->paragraph(),
            'participants_count' => fake()->numberBetween(3, 30),
            // Pukul 12:00 WIB dua hari lalu, disimpan sebagai UTC (sama seperti form pencatatan).
            'held_at' => Carbon::now('Asia/Jakarta')->subDays(2)->setTime(12, 0)->utc(),
            'status' => SafetyTalk::STATUS_PENDING,
        ];
    }

    public function byUser(User $user): static
    {
        return $this->state(fn () => [
            'created_by' => $user->id,
            'department_id' => $user->department_id,
        ]);
    }

    public function heldOn(string $date): static
    {
        return $this->state(fn () => [
            'held_at' => Carbon::parse($date, 'Asia/Jakarta')->setTime(12, 0)->utc(),
        ]);
    }

    public function verified(?User $admin = null): static
    {
        return $this->state(fn () => [
            'status' => SafetyTalk::STATUS_VERIFIED,
            'published_at' => now(),
            'verified_at' => now(),
            'verified_by' => $admin?->id ?? User::factory()->state(['role' => 'admin']),
        ]);
    }

    public function archived(?User $admin = null): static
    {
        return $this->state(fn () => [
            'deleted_at' => now(),
            'deleted_by' => $admin?->id ?? User::factory()->state(['role' => 'admin']),
            'deletion_reason' => 'Pencatatan kegiatan duplikat',
        ]);
    }
}
