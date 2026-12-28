<?php

namespace App\Services;

use App\Models\Department;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SubmitHazardResolution
{
    public function handle(HazardReport $hazardReport, User $user, int $departmentId, UploadedFile $photo, string $clientRequestId): void
    {
        $directory = 'hazard-resolutions';
        $filename = $photo->hashName();
        $path = $directory.'/'.$filename;
        $writeAttempted = false;

        try {
            DB::transaction(function () use ($hazardReport, $user, $departmentId, $photo, $clientRequestId, $directory, $filename, $path, &$writeAttempted): void {
                $report = HazardReport::query()->lockForUpdate()->findOrFail($hazardReport->id);
                Gate::forUser($user)->authorize('submitResolution', [$report, $clientRequestId]);

                if ($this->alreadySubmitted($report, $user, $clientRequestId)) {
                    return;
                }

                $department = $this->activeDepartment($report, $departmentId);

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

                $this->attachPhoto($resolution, $photo, $path);
            });
        } catch (AuthorizationException|ModelNotFoundException|ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if ($writeAttempted) {
                $this->cleanupUploadedFile($path);
            }

            throw $exception;
        }
    }

    private function activeDepartment(HazardReport $report, int $departmentId): Department
    {
        $department = Department::query()->active()->sharedLock()->find($departmentId);
        if (! $department) {
            throw ValidationException::withMessages(['department_id' => 'Pilih Departemen Penyelesai yang tersedia dan aktif.'])
                ->redirectTo(route('hazards.show', [$report, 'pengajuan' => 1]));
        }

        return $department;
    }

    private function attachPhoto(HazardResolution $resolution, UploadedFile $photo, string $path): void
    {
        $resolution->photos()->create([
            'uploaded_by' => $resolution->submitted_by,
            'disk' => 'local',
            'path' => $path,
            'original_name' => $photo->getClientOriginalName(),
            'mime_type' => $photo->getMimeType(),
            'size_bytes' => $photo->getSize(),
        ]);
    }

    private function alreadySubmitted(HazardReport $report, User $user, string $clientRequestId): bool
    {
        return $report->resolutions()
            ->where('submitted_by', $user->id)
            ->where('client_request_id', $clientRequestId)
            ->exists();
    }

    private function cleanupUploadedFile(string $path): void
    {
        try {
            if (! Storage::disk('local')->delete($path)) {
                report(new RuntimeException('Foto bukti pengajuan gagal dibersihkan: '.$path));
            }
        } catch (Throwable $cleanupException) {
            report($cleanupException);
        }
    }
}
