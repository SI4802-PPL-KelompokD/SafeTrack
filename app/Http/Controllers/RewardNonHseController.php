<?php

namespace App\Http\Controllers;

use App\Http\Requests\KonfirmasiHapusAturanKonversiRequest;
use App\Http\Requests\SimpanRewardNonHseRequest;
use App\Models\AturanKonversiPoin;
use App\Models\Reward;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class RewardNonHseController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(): JsonResponse
    {
        $rewards = Reward::query()->orderBy('required_points')->orderBy('id')->get();

        return response()->json(['data' => $rewards]);
    }

    public function show(string $reward): JsonResponse
    {
        return response()->json(['data' => Reward::query()->findOrFail($reward)]);
    }

    public function store(SimpanRewardNonHseRequest $request): JsonResponse
    {
        $reward = DB::transaction(function () use ($request): Reward {
            $reward = Reward::query()->create($request->validated())->refresh();
            $this->simpanAturanKonversi($reward);
            $this->auditLogger->log($request->user(), 'reward.created', $reward, null, $reward->toArray());

            return $reward;
        });

        return response()->json(['data' => $reward], Response::HTTP_CREATED);
    }

    public function update(SimpanRewardNonHseRequest $request, string $reward): JsonResponse
    {
        $updatedReward = DB::transaction(function () use ($request, $reward): Reward {
            $reward = Reward::query()->lockForUpdate()->findOrFail($reward);
            $before = $reward->toArray();
            $reward->update($request->validated());
            $this->simpanAturanKonversi($reward);
            $this->auditLogger->log($request->user(), 'reward.updated', $reward, $before, $reward->toArray());

            return $reward;
        });

        return response()->json(['data' => $updatedReward]);
    }

    public function destroy(KonfirmasiHapusAturanKonversiRequest $request, string $reward): Response
    {
        DB::transaction(function () use ($request, $reward): void {
            $reward = Reward::query()->lockForUpdate()->findOrFail($reward);
            $aturan = $reward->aturanKonversi()->lockForUpdate()->first();
            $hasRedemptions = DB::table('reward_redemptions')->where('reward_id', $reward->id)->exists();

            abort_if(
                $hasRedemptions || $reward->monthlySummaries()->exists() || $aturan?->konversiPoinSap()->exists(),
                Response::HTTP_CONFLICT,
                'Reward tidak dapat dihapus karena sudah digunakan dalam penukaran, histori SAP, atau hasil konversi.',
            );

            $before = $reward->toArray();
            $aturan?->delete();
            $reward->delete();
            $this->auditLogger->log($request->user(), 'reward.deleted', $reward, $before);
        });

        return response()->noContent();
    }

    private function simpanAturanKonversi(Reward $reward): void
    {
        $reward->aturanKonversi()->updateOrCreate([], [
            'kategori' => AturanKonversiPoin::KATEGORI_NON_HSE,
            'nama_reward' => $reward->name,
            'ambang_poin' => $reward->required_points,
            'aktif' => $reward->is_active,
        ]);
    }
}
