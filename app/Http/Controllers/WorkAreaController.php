<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordsMasterDataAudit;
use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\Shift;
use App\Models\WorkArea;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WorkAreaController extends Controller
{
    use RecordsMasterDataAudit;

    public function index(Request $request): View
    {
        $workAreas = WorkArea::query()
            ->withCount('questions')
            ->when($request->filled('search'), fn ($query) => $query->where('name', 'like', '%'.$request->string('search')->trim().'%'))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(10)
            ->withQueryString();

        return view('work-areas.index', [
            'workAreas' => $workAreas,
            'tabCounts' => [
                'departments' => Department::count(),
                'shifts' => Shift::count(),
                'hazard_categories' => HazardCategory::count(),
                'work_areas' => WorkArea::count(),
            ],
            'filters' => $request->only(['search']),
            'endpoints' => [
                'index' => route('admin.work-areas.index'),
                'store' => route('admin.work-areas.store'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateWorkArea($request, withQuestions: true);
        $workArea = DB::transaction(function () use ($validated): WorkArea {
            $workArea = WorkArea::create([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'is_active' => true,
            ]);

            foreach ($validated['questions'] as $index => $question) {
                $workArea->questions()->create([
                    'question' => $question,
                    'sort_order' => $index + 1,
                    'is_active' => true,
                ]);
            }

            return $workArea;
        });
        $this->audit('work_area.created', $workArea);

        return redirect()->route('admin.work-areas.index')->with('success', 'Area kerja berhasil ditambahkan.');
    }

    public function show(WorkArea $workArea): View
    {
        $questions = $workArea->questions()->orderByDesc('is_active')->orderBy('sort_order')->orderBy('id')->paginate(15);

        return view('work-areas.show', [
            'workArea' => $workArea,
            'questions' => $questions,
            'endpoints' => [
                'index' => route('admin.work-areas.index'),
                'update' => route('admin.work-areas.update', $workArea),
                'questionsStore' => route('admin.work-areas.questions.store', $workArea),
            ],
        ]);
    }

    public function update(Request $request, WorkArea $workArea): RedirectResponse
    {
        $before = $workArea->toArray();
        $validated = $this->validateWorkArea($request, $workArea);
        $workArea->update($validated);
        $this->audit('work_area.updated', $workArea, $before);

        return back()->with('success', 'Area kerja berhasil diperbarui.');
    }

    public function toggleStatus(Request $request, WorkArea $workArea): RedirectResponse
    {
        $request->validate(['is_active' => ['required', 'boolean']]);
        $before = $workArea->toArray();
        $workArea->update(['is_active' => $request->boolean('is_active')]);
        $this->audit('work_area.status_changed', $workArea, $before);

        return back()->with('success', 'Status area kerja berhasil diperbarui.');
    }

    private function validateWorkArea(Request $request, ?WorkArea $workArea = null, bool $withQuestions = false): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255', Rule::unique('area_kerja', 'name')->ignore($workArea)],
            'description' => ['nullable', 'string', 'max:2000'],
        ];

        if ($withQuestions) {
            $rules['questions'] = ['required', 'array', 'size:3'];
            $rules['questions.*'] = ['required', 'string', 'max:2000', 'distinct:ignore_case'];
        }

        return $request->validate($rules, [
            'name.required' => 'Nama area kerja wajib diisi.',
            'name.unique' => 'Nama area kerja sudah digunakan.',
            'questions.size' => 'Tiga pertanyaan awal wajib diisi.',
            'questions.*.required' => 'Semua pertanyaan awal wajib diisi.',
            'questions.*.distinct' => 'Pertanyaan awal tidak boleh sama.',
        ]);
    }
}
