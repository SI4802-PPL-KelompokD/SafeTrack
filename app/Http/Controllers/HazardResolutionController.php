<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreHazardResolutionRequest;
use App\Http\Requests\VerifyHazardResolutionRequest;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Services\SubmitHazardResolution;
use App\Services\VerifyHazardResolution;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class HazardResolutionController extends Controller
{
    public function verify(
        VerifyHazardResolutionRequest $request,
        HazardReport $hazardReport,
        HazardResolution $resolution,
        VerifyHazardResolution $verifyHazardResolution,
    ): RedirectResponse {
        $verifyHazardResolution->handle(
            $hazardReport,
            $resolution,
            $request->user(),
            [
                'decision' => $request->validated('decision'),
                'review_notes' => $request->validated('review_notes'),
            ],
        );

        return redirect()->route('hazards.show', $hazardReport)
            ->with('success', 'Hasil verifikasi penyelesaian berhasil disimpan.');
    }

    public function create(HazardReport $hazardReport): RedirectResponse
    {
        Gate::authorize('submitResolution', $hazardReport);

        return redirect()->route('hazards.show', [$hazardReport, 'pengajuan' => 1]);
    }

    public function store(
        StoreHazardResolutionRequest $request,
        HazardReport $hazardReport,
        SubmitHazardResolution $submitHazardResolution,
    ): RedirectResponse {
        $clientRequestId = $request->validated('client_request_id') ?? (string) Str::uuid();

        try {
            $submitHazardResolution->handle(
                $hazardReport,
                $request->user(),
                (int) $request->validated('department_id'),
                $request->file('photo'),
                $clientRequestId,
            );
        } catch (AuthorizationException|ModelNotFoundException|ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('hazards.show', [$hazardReport, 'pengajuan' => 1])
                ->withInput($request->only('client_request_id', 'department_id'))
                ->with('error', 'Pengajuan gagal disimpan. Pilih kembali foto bukti dan coba lagi.');
        }

        return redirect()->route('hazards.show', $hazardReport)
            ->with('success', 'Pengajuan berhasil dikirim.');
    }
}
