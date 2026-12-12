<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SapMonthlySummary extends Model
{
    protected $table = 'history_sap';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period' => 'date',
            'is_hse_snapshot' => 'boolean',
            'hazard_count' => 'integer',
            'inspection_count' => 'integer',
            'resolution_count' => 'integer',
            'safety_talk_count' => 'integer',
            'total_points' => 'integer',
            'target_met' => 'boolean',
            'reward_eligible' => 'boolean',
            'calculated_at' => 'datetime',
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
}