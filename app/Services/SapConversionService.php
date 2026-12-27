<?php

namespace App\Services;

use App\Models\AturanKonversiPoin;
use App\Models\KonversiPoinSap;
use App\Models\SapMonthlySummary;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class SapConversionService
{
    /**
     * @param  Collection<int, SapMonthlySummary>  $summaries
     * @return array<int, string>
     */
    public function nonHseStatuses(Collection $summaries): array
    {
        if ($summaries->isEmpty()) {
            return [];
        }

        $rules = AturanKonversiPoin::query()->get(['kategori', 'aktif', 'ambang_poin']);
        $rewards = $rules->where('kategori', AturanKonversiPoin::KATEGORI_NON_HSE);
        $threshold = $rewards->where('aktif', true)->min('ambang_poin');

        return $summaries->mapWithKeys(static function (SapMonthlySummary $summary) use ($rules, $rewards, $threshold): array {
            $status = match (true) {
                $rules->isEmpty() => 'Belum ada aturan aktif',
                $rewards->isEmpty() => 'Belum ada aturan Non-HSE',
                $threshold === null => 'Reward Non-HSE nonaktif',
                $summary->total_points < $threshold => 'Belum Mencapai Ambang · Kurang '.($threshold - $summary->total_points).' poin',
                default => 'Konversi belum tercatat',
            };

            return [$summary->id => $status];
        })->all();
    }

    /**
     * UC-26 memakai transaksi tersendiri agar kegagalan konversi tidak membatalkan poin UC-25.
     *
     * @return Collection<int, KonversiPoinSap>
     */
    public function convert(SapMonthlySummary $summary): Collection
    {
        $previous = collect();

        try {
            $current = DB::transaction(function () use ($summary, &$previous): SapMonthlySummary {
                $current = SapMonthlySummary::query()->lockForUpdate()
                    ->with(['user.department', 'department', 'conversions.aturanKonversi'])
                    ->findOrFail($summary->id);

                $previous = $current->conversions;
                $isHse = (bool) ($current->user?->department?->is_hse
                    ?? $current->department?->is_hse ?? $current->is_hse_snapshot);
                $category = $isHse ? AturanKonversiPoin::KATEGORI_HSE : AturanKonversiPoin::KATEGORI_NON_HSE;
                $rules = AturanKonversiPoin::query()->aktif()->kategori($category)
                    ->orderBy('ambang_poin')->orderBy('id')->get();

                if ($rules->isEmpty()) {
                    Log::error('Konversi poin SAP gagal (UC-26). Tidak ada aturan aktif untuk kategori karyawan.', [
                        'reason' => 'no_active_rule',
                        'kategori' => $category,
                        'rekap_sap_id' => $current->id,
                        'user_id' => $current->user_id,
                        'period' => $current->period->format('Y-m-01'),
                        'total_points' => $current->total_points,
                    ]);

                    return $current;
                }

                $this->revokeInvalidConversions($current, $category);
                $this->recordEarnedConversions($current, $rules, $isHse);
                $current->load('conversions.aturanKonversi');
                $hasConversion = $current->conversions->isNotEmpty();

                if (! $current->update([
                    'target_met' => $isHse ? $hasConversion : null,
                    'reward_eligible' => ! $isHse && $hasConversion,
                    'eligible_reward_id' => null,
                ])) {
                    throw new RuntimeException('Status konversi pada rekap SAP gagal disimpan.');
                }

                return $current;
            });

            $summary->setRawAttributes($current->getAttributes(), true);
            $summary->setRelation('conversions', $current->conversions);

            return $current->conversions;
        } catch (Throwable $exception) {
            Log::error("Kegagalan konversi poin SAP (UC-26) untuk rekap SAP ID {$summary->id}: ".$exception->getMessage(), [
                'rekap_sap_id' => $summary->id,
                'user_id' => $summary->user_id,
                'period' => $summary->period?->format('Y-m-01'),
                'total_points' => $summary->total_points,
                'exception' => $exception,
            ]);

            return $previous;
        }
    }

    private function revokeInvalidConversions(SapMonthlySummary $summary, string $category): void
    {
        $invalid = $summary->conversions->filter(function (KonversiPoinSap $conversion) use ($summary, $category): bool {
            $rule = $conversion->aturanKonversi;
            $threshold = $rule?->aktif ? $rule->ambang_poin : $conversion->ambang_saat_konversi;

            return ($rule && $rule->kategori !== $category) || $summary->total_points < $threshold;
        });

        if ($invalid->isNotEmpty()) {
            $summary->conversions()->reorder()->whereKey($invalid->modelKeys())->delete();
        }
    }

    /** @param Collection<int, AturanKonversiPoin> $rules */
    private function recordEarnedConversions(SapMonthlySummary $summary, Collection $rules, bool $isHse): void
    {
        $convertedAt = now();
        foreach ($rules as $rule) {
            if ($summary->total_points < $rule->ambang_poin) {
                continue;
            }

            $record = KonversiPoinSap::firstOrCreate([
                'rekap_sap_id' => $summary->id,
                'aturan_konversi_id' => $rule->id,
            ], [
                'poin_saat_konversi' => $summary->total_points,
                'ambang_saat_konversi' => $rule->ambang_poin,
                'keterangan' => $isHse ? 'Target bulanan terpenuhi' : ($rule->nama_reward ?: 'Reward'),
                'dikonversi_at' => $convertedAt,
            ]);

            if (! $record->exists) {
                throw new RuntimeException('Rincian konversi poin SAP gagal disimpan.');
            }
        }
    }
}
