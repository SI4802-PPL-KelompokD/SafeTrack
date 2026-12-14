<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordsMasterDataAudit;
use App\Models\InspectionQuestion;
use App\Models\WorkArea;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InspectionQuestionController extends Controller
{
    use RecordsMasterDataAudit;

    public function index(WorkArea $workArea): JsonResponse
    {
        abort_unless($workArea->is_active, 404);

        return response()->json([
            'data' => $workArea->questions()->activeOrdered()->get(['id', 'question', 'sort_order']),
        ]);
    }

    public function store(Request $request, WorkArea $workArea): RedirectResponse
    {
        $validated = $this->validateQuestion($request, $workArea);
        $validated['is_active'] = $request->boolean('is_active', true);
        $question = $workArea->questions()->create($validated);
        $this->audit('inspection_question.created', $question);

        return back()->with('success', 'Pertanyaan inspeksi berhasil ditambahkan.');
    }

    public function update(Request $request, WorkArea $workArea, InspectionQuestion $question): RedirectResponse
    {
        $this->ensureOwner($workArea, $question);
        $before = $question->toArray();
        $validated = $this->validateQuestion($request, $workArea, $question);
        $question->update($validated);
        $action = $before['sort_order'] !== $question->sort_order
            ? 'inspection_question.order_changed'
            : 'inspection_question.updated';
        $this->audit($action, $question, $before);

        return back()->with('success', 'Pertanyaan inspeksi berhasil diperbarui.');
    }

    public function toggleStatus(Request $request, WorkArea $workArea, InspectionQuestion $question): RedirectResponse
    {
        $this->ensureOwner($workArea, $question);
        $request->validate(['is_active' => ['required', 'boolean']]);
        $before = $question->toArray();
        $question->update(['is_active' => $request->boolean('is_active')]);
        $this->audit('inspection_question.status_changed', $question, $before);

        return back()->with('success', 'Status pertanyaan berhasil diperbarui.');
    }

    private function validateQuestion(Request $request, WorkArea $workArea, ?InspectionQuestion $question = null): array
    {
        return $request->validate([
            'question' => [
                'required',
                'string',
                'max:2000',
                Rule::unique('inspection_questions', 'question')->where('work_area_id', $workArea->id)->ignore($question),
            ],
            'sort_order' => ['required', 'integer', 'min:1'],
        ], [
            'question.required' => 'Teks pertanyaan wajib diisi.',
            'question.unique' => 'Pertanyaan yang sama sudah tersedia pada area ini.',
            'sort_order.required' => 'Urutan tampil wajib diisi.',
            'sort_order.integer' => 'Urutan tampil harus berupa angka.',
            'sort_order.min' => 'Urutan tampil minimal 1.',
        ]);
    }

    private function ensureOwner(WorkArea $workArea, InspectionQuestion $question): void
    {
        abort_unless($question->work_area_id === $workArea->id, 404);
    }
}
