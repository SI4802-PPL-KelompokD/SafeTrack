<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReviewDailyInspectionRequest;
use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\InspectionFinding;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;

/**
 * PBI-25 UC-20: Admin mereview inspeksi harian dan menugaskan departemen PIC.
 * Halaman detail berada di menu Inspeksi Harian dan dapat dibuka Admin atau pelaksana inspeksi.
 */
class InspectionReviewController extends Controller
{
    public function show(Request $request, DailyInspection $dailyInspection): View
    {
        $user = $request->user();

        abort_unless(
            $user->can('manage-administration') || (int) $dailyInspection->inspector_id === (int) $user->id,
            403,
            'Akses ditolak.'
        );

        $dailyInspection->load([
            'inspector:id,name',
            'workArea:id,name',
            'shift:id,name',
            'department:id,name',
            'reviewer:id,name',
            'answers' => fn ($query) => $query->orderBy('id'),
            'answers.findings',
        ]);

        $answerIds = $dailyInspection->answers->pluck('id');
        $findingIds = $dailyInspection->answers->flatMap->findings->pluck('id');

        return view('daily-inspections.show', [
            'inspection' => $dailyInspection,
            'isAdmin' => (bool) $user->can('manage-administration'),
            'photosByAnswer' => DB::table('inspection_photos')
                ->whereIn('inspection_answer_id', $answerIds)
                ->orderBy('id')
                ->get(['id', 'inspection_answer_id', 'original_name'])
                ->groupBy('inspection_answer_id'),
            'resolutionPhotosByFinding' => DB::table('finding_photos')
                ->whereIn('inspection_finding_id', $findingIds)
                ->orderBy('id')
                ->get(['id', 'inspection_finding_id', 'original_name'])
                ->groupBy('inspection_finding_id'),
            'departments' => Department::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function update(
        ReviewDailyInspectionRequest $request,
        DailyInspection $dailyInspection,
        AuditLogger $auditLogger
    ): RedirectResponse {
        if ($dailyInspection->status === 'closed') {
            return redirect()
                ->route('daily-inspections.show', $dailyInspection)
                ->with('error', 'Inspeksi yang sudah selesai tidak dapat direview lagi.');
        }

        $validated = $request->validated();

        try {
            DB::transaction(function () use ($request, $dailyInspection, $validated, $auditLogger): void {
                $columns = ['status', 'department_id', 'review_notes', 'reviewed_by', 'reviewed_at'];
                $before = $dailyInspection->only($columns);
                $hasUnfinishedFindings = $this->unfinishedFindingsQuery($dailyInspection)->exists();

                $dailyInspection->forceFill([
                    'department_id' => $validated['department_id'],
                    'review_notes' => $validated['review_notes'],
                    'reviewed_by' => $request->user()->id,
                    'reviewed_at' => now(),
                    'status' => $hasUnfinishedFindings ? 'reviewed' : 'closed',
                ])->save();

                $this->unfinishedFindingsQuery($dailyInspection)
                    ->where('status', 'open')
                    ->update(['status' => 'in_progress', 'updated_at' => now()]);

                $auditLogger->log($request->user(), 'ubah', $dailyInspection, $before, $dailyInspection->only($columns));
            });
        } catch (Throwable $exception) {
            report($exception);

            return back()
                ->withInput()
                ->with('error', 'Perubahan gagal disimpan. Silakan coba lagi.');
        }

        return redirect()
            ->route('daily-inspections.show', $dailyInspection)
            ->with('success', 'Review inspeksi berhasil disimpan. Status inspeksi menjadi '.$dailyInspection->fresh()->statusLabel().'.');
    }

    /**
     * Temuan pada inspeksi ini yang belum berstatus selesai.
     *
     * @return Builder<InspectionFinding>
     */
    private function unfinishedFindingsQuery(DailyInspection $dailyInspection)
    {
        return InspectionFinding::query()
            ->whereIn('inspection_answer_id', $dailyInspection->answers()->select('id'))
            ->where('status', '!=', 'closed');
    }
}
