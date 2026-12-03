<?php

namespace App\Services;

use App\Models\AturanKonversiPoin;
use App\Models\KonversiPoinSap;
use App\Models\SapMonthlySummary;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * UC-26: Mengonversi Poin SAP menjadi hak reward (Non-HSE) atau pemenuhan target bulanan (HSE).
 */
class SapConversionService
{
    /**
     * Jalankan proses konversi otomatis untuk sebuah rekap SAP bulanan.
     *
     * Alur:
     * - Menentukan kategori karyawan melalui penanda departemen (is_hse), bukan pencocokan nama.
     * - Membaca aturan aktif dari aturan_konversi_poin untuk kategori terkait.
     * - Jika tidak ada aturan aktif, sistem tidak melakukan konversi, tidak melempar error, dan data tidak berubah (A1).
     * - Mencatat satu baris konversi_poin_sap per aturan yang ambangnya tercapai (>= ambang_poin), idempoten (A3),
     *   serta mencabut catatan yang ambangnya tidak lagi terpenuhi ketika poin turun (A5).
     * - Jika terjadi kegagalan pemrosesan, transaksi konversi dibatalkan, error dicatat ke log aplikasi,
     *   status sebelumnya tidak berubah, dan perhitungan poin pada rekap SAP tetap tersimpan (A4).
     *
     * @return Collection<int, KonversiPoinSap>
     */
    public function convert(SapMonthlySummary $summary): Collection
    {
        try {
            $summary->load(['user.department', 'department']);

            $isHse = $this->resolveIsHse($summary);
            $kategori = $isHse
                ? AturanKonversiPoin::KATEGORI_HSE
                : AturanKonversiPoin::KATEGORI_NON_HSE;

            $activeRules = AturanKonversiPoin::query()
                ->where('kategori', $kategori)
                ->where('aktif', true)
                ->orderBy('ambang_poin')
                ->orderBy('id')
                ->get();

            // A1: Belum ada aturan aktif untuk kategori karyawan -> tidak melakukan konversi, data tidak berubah.
            if ($activeRules->isEmpty()) {
                return $summary->conversions()->with('aturanKonversi')->get();
            }

            $totalPoints = (int) $summary->total_points;
            $metRules = $activeRules->filter(
                fn (AturanKonversiPoin $rule): bool => $totalPoints >= (int) $rule->ambang_poin
            );

            DB::transaction(function () use ($summary, $isHse, $kategori, $totalPoints, $metRules): void {
                // A5: Cabut catatan konversi yang ambangnya tidak lagi terpenuhi atau kategorinya tidak sesuai.
                $existingConversions = KonversiPoinSap::query()
                    ->with('aturanKonversi')
                    ->where('rekap_sap_id', $summary->id)
                    ->get();

                $idsToRevoke = [];
                foreach ($existingConversions as $existing) {
                    $aturan = $existing->aturanKonversi;
                    $wrongCategory = $aturan !== null && $aturan->kategori !== $kategori;
                    $requiredThreshold = ($aturan !== null && $aturan->aktif)
                        ? (int) $aturan->ambang_poin
                        : (int) $existing->ambang_saat_konversi;

                    if ($wrongCategory || $totalPoints < $requiredThreshold) {
                        $idsToRevoke[] = $existing->id;
                    }
                }

                if ($idsToRevoke !== []) {
                    KonversiPoinSap::query()->whereIn('id', $idsToRevoke)->delete();
                }

                // Probis Langkah 4-6 & A3: Catat setiap aturan yang terpenuhi secara idempoten.
                $now = Carbon::now();
                foreach ($metRules as $rule) {
                    $keterangan = $isHse
                        ? 'Target bulanan terpenuhi'
                        : mb_substr((string) ($rule->nama_reward ?: 'Reward'), 0, 100);

                    KonversiPoinSap::query()->firstOrCreate(
                        [
                            'rekap_sap_id' => $summary->id,
                            'aturan_konversi_id' => $rule->id,
                        ],
                        [
                            'poin_saat_konversi' => $totalPoints,
                            'ambang_saat_konversi' => (int) $rule->ambang_poin,
                            'keterangan' => $keterangan,
                            'dikonversi_at' => $now,
                        ]
                    );
                }

                $hasAnyConversion = KonversiPoinSap::query()
                    ->where('rekap_sap_id', $summary->id)
                    ->exists();

                $summary->update([
                    'target_met' => $isHse ? $hasAnyConversion : null,
                    'reward_eligible' => ! $isHse && $hasAnyConversion,
                    'eligible_reward_id' => null,
                ]);
            });

            $summary->refresh();

            return $summary->conversions()->with('aturanKonversi')->get();
        } catch (Throwable $e) {
            // A4 / UC-26 Error Situation: Catat kegagalan pada log aplikasi tanpa membatalkan rekap poin.
            Log::error("Kegagalan konversi poin SAP (UC-26) untuk rekap SAP ID {$summary->id}: ".$e->getMessage(), [
                'rekap_sap_id' => $summary->id,
                'user_id' => $summary->user_id,
                'period' => $summary->period?->format('Y-m-01'),
                'total_points' => $summary->total_points,
                'exception' => $e,
            ]);

            return $summary->conversions()->with('aturanKonversi')->get();
        }
    }

    private function resolveIsHse(SapMonthlySummary $summary): bool
    {
        if ($summary->user?->department !== null) {
            return (bool) $summary->user->department->is_hse;
        }

        if ($summary->department !== null) {
            return (bool) $summary->department->is_hse;
        }

        return (bool) $summary->is_hse_snapshot;
    }
}
