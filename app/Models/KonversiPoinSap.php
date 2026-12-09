<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KonversiPoinSap extends Model
{
    protected $table = 'konversi_poin_sap';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'poin_saat_konversi' => 'integer',
            'ambang_saat_konversi' => 'integer',
            'dikonversi_at' => 'datetime',
        ];
    }

    public function rekapSap(): BelongsTo
    {
        return $this->belongsTo(SapMonthlySummary::class, 'rekap_sap_id');
    }

    public function aturanKonversi(): BelongsTo
    {
        return $this->belongsTo(AturanKonversiPoin::class, 'aturan_konversi_id');
    }
}
