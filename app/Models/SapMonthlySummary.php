<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Rekap SAP bulanan per karyawan (tabel history_sap).
 *
 * PBI-10 hanya MEMBACA: user_id, department_id, period, is_hse_snapshot,
 * hazard_count, inspection_count, safety_talk_count.
 *
 * Kolom total_points, target_met, reward_eligible, eligible_reward_id,
 * calculated_at diisi oleh PBI-23/PBI-24 (dibiarkan di casts agar tidak
 * perlu diubah lagi nanti).
 */
class SapMonthlySummary extends Model
{
    protected $table = 'history_sap';

    protected $guarded = ['id'];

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

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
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

    // PBI-24 (nanti): tambahkan kembali relasi eligibleReward() di sini
    // setelah model Reward dan tabelnya dibuat.
}