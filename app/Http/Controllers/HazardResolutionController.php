<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreHazardResolutionRequest;
use App\Http\Requests\VerifyHazardResolutionRequest;
use App\Models\Department;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Services\VerifyHazardResolution;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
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
            $request->validated('decision'),
            $request->validated('review_notes'),
        );

        return redirect()->route('hazards.show', $hazardReport)
            ->with('success', 'Hasil verifikasi penyelesaian berhasil disimpan.');
    }

    public function create(HazardReport $hazardReport): RedirectResponse
    {
        Gate::authorize('submitResolution', $hazardReport);

        return redirect()->route('hazards.show', [$hazardReport, 'pengajuan' => 1]);
    }

    public function store(StoreHazardResolutionRequest $request, HazardReport $hazardReport): RedirectResponse
    {
        $validated = $request->validated();
        $user = $request->user();
        $photo = $request->file('photo');
        $clientRequestId = $validated['client_request_id'] ?? (string) Str::uuid();
        $directory = 'hazard-resolutions';
        $filename = $photo->hashName();
        $path = $directory.'/'.$filename;
        $writeAttempted = false;

        try {
            DB::transaction(function () use ($hazardReport, $user, $photo, $clientRequestId, $directory, $filename, $path, &$writeAttempted): void {
                $report = HazardReport::query()->lockForUpdate()->findOrFail($hazardReport->id);
                Gate::authorize('submitResolution', [$report, $clientRequestId]);

                $alreadySubmitted = $report->resolutions()
                    ->where('submitted_by', $user->id)
                    ->where('client_request_id', $clientRequestId)
                    ->exists();

                if ($alreadySubmitted) {
                    return;
                }

                $department = Department::query()->where('is_active', true)->sharedLock()->find($user->department_id);

                if (! $department) {
                    throw ValidationException::withMessages(['department_id' => 'Departemen pada akun Anda tidak tersedia atau tidak aktif.'])
                        ->redirectTo(route('hazards.show', [$report, 'pengajuan' => 1]));
                }

                $writeAttempted = true;
                if (Storage::disk('local')->putFileAs($directory, $photo, $filename) === false) {
                    throw new RuntimeException('Foto bukti gagal disimpan.');
                }

                $resolution = $report->resolutions()->create([
                    'submitted_by' => $user->id,
                    'department_id' => $department->id,
                    'client_request_id' => $clientRequestId,
                    'description' => '',
                    'status' => HazardResolution::STATUS_PENDING,
                    'submitted_at' => now(),
                ]);

                $resolution->photos()->create([
                    'uploaded_by' => $user->id,
                    'disk' => 'local',
                    'path' => $path,
                    'original_name' => $photo->getClientOriginalName(),
                    'mime_type' => $photo->getMimeType(),
                    'size_bytes' => $photo->getSize(),
                ]);
            });
        } catch (AuthorizationException|ModelNotFoundException|ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if ($writeAttempted) {
                try {
                    if (! Storage::disk('local')->delete($path)) {
                        report(new RuntimeException('Foto bukti pengajuan gagal dibersihkan: '.$path));
                    }
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

            report($exception);

            return redirect()->route('hazards.show', [$hazardReport, 'pengajuan' => 1])
                ->withInput($request->only('client_request_id'))
                ->with('error', 'Pengajuan gagal disimpan. Pilih kembali foto bukti dan coba lagi.');
        }

        return redirect()->route('hazards.show', $hazardReport)
            ->with('success', 'Pengajuan berhasil dikirim.');
    }
}
