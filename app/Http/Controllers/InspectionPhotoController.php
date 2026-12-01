<?php

namespace App\Http\Controllers;

use App\Models\DailyInspection;
use App\Models\InspectionFinding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Foto inspeksi disimpan privat (tanpa storage:link); akses mengikuti hak melihat inspeksi atau temuannya.
 */
class InspectionPhotoController extends Controller
{
    /**
     * Foto kondisi temuan dari inspektur (tabel inspection_photos).
     */
    public function finding(Request $request, DailyInspection $dailyInspection, int $photoId): Response
    {
        $photo = DB::table('inspection_photos')
            ->join('inspection_answer', 'inspection_answer.id', '=', 'inspection_photos.inspection_answer_id')
            ->where('inspection_photos.id', $photoId)
            ->where('inspection_answer.daily_inspection_id', $dailyInspection->id)
            ->first(['inspection_photos.*']);

        abort_if($photo === null, 404);
        abort_unless($this->canSeeInspection($request, $dailyInspection), 403, 'Akses ditolak.');

        return $this->stream($photo->disk, $photo->path, $photo->mime_type, $photo->original_name);
    }

    /**
     * Foto penyelesaian dari PIC (tabel finding_photos).
     */
    public function resolution(Request $request, DailyInspection $dailyInspection, InspectionFinding $finding, int $photoId): Response
    {
        $photo = DB::table('finding_photos')
            ->where('id', $photoId)
            ->where('inspection_finding_id', $finding->id)
            ->first();

        abort_if($photo === null || (int) $finding->answer?->daily_inspection_id !== (int) $dailyInspection->id, 404);
        abort_unless(
            $this->canSeeInspection($request, $dailyInspection) || $finding->isAssignedToDepartmentOf($request->user()),
            403,
            'Akses ditolak.'
        );

        return $this->stream($photo->disk, $photo->path, $photo->mime_type, $photo->original_name);
    }

    /**
     * Admin dan pelaksana inspeksi boleh melihat; PIC departemen yang ditugaskan juga boleh.
     */
    private function canSeeInspection(Request $request, DailyInspection $dailyInspection): bool
    {
        $user = $request->user();

        return $user->can('manage-administration')
            || (int) $dailyInspection->inspector_id === (int) $user->id
            || ($user->department_id !== null && (int) $user->department_id === (int) $dailyInspection->department_id);
    }

    private function stream(string $disk, string $path, string $mime, string $name): Response
    {
        $storage = Storage::disk($disk);
        abort_unless($storage->exists($path), 404);

        return $storage->response($path, $name, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
