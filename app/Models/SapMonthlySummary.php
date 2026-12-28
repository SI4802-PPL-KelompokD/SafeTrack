<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SapMonthlySummary extends Model
{
    /**
     * Kolom hitungan dan poin pada history_sap yang bertipe integer.
     *
     * @var list<string>
     */
    private const INTEGER_COLUMNS = [
        'hazard_count',
        'inspection_count',
        'resolution_count',
        'safety_talk_count',
        'total_points',
    ];

    /**
     * Kolom penanda status pada history_sap yang bertipe boolean.
     *
     * @var list<string>
     */
    private const BOOLEAN_COLUMNS = [
        'is_hse_snapshot',
        'target_met',
        'reward_eligible',
    ];

    protected $table = 'history_sap';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period' => 'date',
            'calculated_at' => 'datetime',
            ...array_fill_keys(self::INTEGER_COLUMNS, 'integer'),
            ...array_fill_keys(self::BOOLEAN_COLUMNS, 'boolean'),
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function eligibleReward(): BelongsTo
    {
        return $this->belongsTo(Reward::class, 'eligible_reward_id');
    }

    public function conversions(): HasMany
    {
        return $this->hasMany(KonversiPoinSap::class, 'rekap_sap_id')
            ->orderBy('ambang_saat_konversi')
            ->orderBy('id');
    }

    /** @return Collection<int, KonversiPoinSap> */
    public function conversionsForCategory(bool $isHse): Collection
    {
        $category = $isHse ? AturanKonversiPoin::KATEGORI_HSE : AturanKonversiPoin::KATEGORI_NON_HSE;

        return $this->conversions->filter(
            static fn (KonversiPoinSap $record): bool => $record->aturanKonversi?->kategori === $category
        )->values();
    }

    public function scopeHseTargetMet(Builder $query): Builder
    {
        return $this->filterByAchievementOrConversion($query, 'target_met', true);
    }

    public function scopeRewardEligible(Builder $query): Builder
    {
        return $this->filterByAchievementOrConversion($query, 'reward_eligible', false);
    }

    /**
     * Total kontribusi = hazard + inspeksi + safety talk (sesuai FR-26).
     * Resolusi dan poin SAP tidak ikut karena itu hasil perhitungan PBI-23.
     */
    public function getContributionCountAttribute(): int
    {
        return (int) $this->hazard_count
            + (int) $this->inspection_count
            + (int) $this->safety_talk_count;
    }

    private function filterByAchievementOrConversion(Builder $query, string $flagColumn, bool $isHse): Builder
    {
        $category = $isHse ? AturanKonversiPoin::KATEGORI_HSE : AturanKonversiPoin::KATEGORI_NON_HSE;

        return $query->where('is_hse_snapshot', $isHse)
            ->where(function (Builder $query) use ($flagColumn, $category): void {
                $query->where($flagColumn, true)
                    ->orWhereHas('conversions.aturanKonversi', fn (Builder $rule) => $rule->where('kategori', $category));
            });
    }
}
