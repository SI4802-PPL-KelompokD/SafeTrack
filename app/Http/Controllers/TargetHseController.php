<?php

namespace App\Http\Controllers;

use App\Http\Requests\KonfirmasiHapusAturanKonversiRequest;
use App\Http\Requests\SimpanTargetHseRequest;
use App\Models\AturanKonversiPoin;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TargetHseController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(): JsonResponse
    {
        $targets = AturanKonversiPoin::kategori(AturanKonversiPoin::KATEGORI_HSE)
            ->orderBy('ambang_poin')
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $targets]);
    }

    public function show(string $targetHse): JsonResponse
    {
        $target = AturanKonversiPoin::kategori(AturanKonversiPoin::KATEGORI_HSE)->findOrFail($targetHse);

        return response()->json(['data' => $target]);
    }

    public function store(SimpanTargetHseRequest $request): JsonResponse
    {
        $target = DB::transaction(function () use ($request): AturanKonversiPoin {
            $target = AturanKonversiPoin::query()->create([
                'kategori' => AturanKonversiPoin::KATEGORI_HSE,
                'ambang_poin' => $request->validated('ambang_poin'),
            ])->refresh();
            $this->auditLogger->log($request->user(), 'target_hse.created', $target, null, $target->toArray());

            return $target;
        });

        return response()->json(['data' => $target], Response::HTTP_CREATED);
    }

    public function update(SimpanTargetHseRequest $request, string $targetHse): JsonResponse
    {
        $target = DB::transaction(function () use ($request, $targetHse): AturanKonversiPoin {
            $target = AturanKonversiPoin::kategori(AturanKonversiPoin::KATEGORI_HSE)->lockForUpdate()->findOrFail($targetHse);
            $before = $target->toArray();
            $target->update($request->validated());
            $this->auditLogger->log($request->user(), 'target_hse.updated', $target, $before, $target->toArray());

            return $target;
        });

        return response()->json(['data' => $target]);
    }

    public function destroy(KonfirmasiHapusAturanKonversiRequest $request, string $targetHse): Response
    {
        DB::transaction(function () use ($request, $targetHse): void {
            $target = AturanKonversiPoin::kategori(AturanKonversiPoin::KATEGORI_HSE)->lockForUpdate()->findOrFail($targetHse);
            abort_if(
                $target->konversiPoinSap()->exists(),
                Response::HTTP_CONFLICT,
                'Ambang target HSE tidak dapat dihapus karena sudah digunakan dalam hasil konversi.',
            );

            $before = $target->toArray();
            $target->delete();
            $this->auditLogger->log($request->user(), 'target_hse.deleted', $target, $before);
        });

        return response()->noContent();
    }
}
