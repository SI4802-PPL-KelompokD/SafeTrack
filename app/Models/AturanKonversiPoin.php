<?php

namespace App\Models;

use Database\Factories\AturanKonversiPoinFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AturanKonversiPoin extends Model
{
    /** @use HasFactory<AturanKonversiPoinFactory> */
    use HasFactory;

    public const KATEGORI_NON_HSE = 'NON_HSE';

    public const KATEGORI_HSE = 'HSE';

    protected $table = 'aturan_konversi_poin';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ambang_poin' => 'integer',
            'aktif' => 'boolean',
        ];
    }

    public function konversiPoinSap(): HasMany
    {
        return $this->hasMany(KonversiPoinSap::class, 'aturan_konversi_id');
    }

    public function scopeAktif(Builder $query): Builder
    {
        return $query->where('aktif', true);
    }

    public function scopeKategori(Builder $query, string $kategori): Builder
    {
        return $query->where('kategori', $kategori);
    }
}
