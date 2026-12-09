<?php

namespace App\Http\Controllers;

use App\Http\Requests\FollowUpInspectionFindingRequest;
use App\Models\DailyInspection;
use App\Models\InspectionFinding;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * PBI-25 UC-21: PIC departemen menindaklanjuti temuan inspeksi dengan foto dan keterangan penyelesaian.
 * Form tindak lanjut berada di menu Inspeksi Harian (panel "Tindak lanjut untuk saya").
 */
class InspectionFindingController extends Controller
{
    public function followUp(
        FollowUpInspectionFindingRequest $request,
        DailyInspection $dailyInspection,
        InspectionFinding $finding,
        AuditLogger $auditLogger
    ): RedirectResponse {
        if ($finding->status === 'closed') {
            return redirect()
                ->route('daily-inspections.index')
                ->with('error', 'Temuan ini sudah selesai dan tidak dapat ditindaklanjuti lagi.');
        }

        if ($finding->status !== 'in_progress') {
            return redirect()
                ->route('daily-inspections.index')
                ->with('error', 'Temuan ini belum ditugaskan. Silakan tunggu review Admin.');
        }

        $validated = $request->validated();
        $photo = $request->file('photo');
        $path = $photo->store('finding-photos', 'local');

        if ($path === false) {
            return redirect()
                ->route('daily-inspections.index')
                ->withInput()
                ->withErrors(['photo' => 'Foto gagal diunggah. Silakan coba lagi.']);
        }

        $inspectionClosed = false;

        try {
            DB::transaction(function () use (
                $request, $dailyInspection, $finding, $validated, $photo, $path, $auditLogger, &$inspectionClosed
            ): void {
                $columns = ['status', 'pic_id', 'corrective_action', 'closed_by', 'closed_at'];
                $before = $finding->only($columns);

                DB::table('detail_daily_inspection')
                    ->where('id', $finding->id)
                    ->update([
                        'pic_id' => $request->user()->id,
                        'status' => 'closed',
                        'corrective_action' => $validated['corrective_action'],
                        'closed_by' => $request->user()->id,
                        'closed_at' => now(),
                        'updated_at' => now(),
                    ]);

                DB::table('finding_photos')->insert([
                    'inspection_finding_id' => $finding->id,
                    'uploaded_by' => $request->user()->id,
                    'disk' => 'local',
                    'path' => $path,
                    'original_name' => $photo->getClientOriginalName(),
                    'mime_type' => $photo->getMimeType(),
                    'size_bytes' => $photo->getSize(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $finding->refresh();
                $auditLogger->log($request->user(), 'ubah', $finding, $before, $finding->only($columns));

                $hasUnfinishedFindings = InspectionFinding::query()
                    ->whereIn('inspection_answer_id', $dailyInspection->answers()->select('id'))
                    ->where('status', '!=', 'closed')
                    ->exists();

                // Seluruh temuan selesai: inspeksi otomatis berstatus selesai.
                if (! $hasUnfinishedFindings && $dailyInspection->status !== 'closed') {
                    $inspectionBefore = $dailyInspection->only(['status']);
                    $dailyInspection->forceFill(['status' => 'closed'])->save();
                    $auditLogger->log($request->user(), 'ubah', $dailyInspection, $inspectionBefore, ['status' => 'closed']);
                    $inspectionClosed = true;
                }
            });
        } catch (Throwable $exception) {
            report($exception);
            Storage::disk('local')->delete($path);

            return redirect()
                ->route('daily-inspections.index')
                ->with('error', 'Perubahan gagal disimpan. Silakan coba lagi.');
        }

        return redirect()
            ->route('daily-inspections.index')
            ->with('success', 'Tindak lanjut temuan berhasil disimpan. Status temuan menjadi Selesai.'
                .($inspectionClosed ? ' Seluruh temuan selesai, status inspeksi menjadi Selesai.' : ''));
    }
}
