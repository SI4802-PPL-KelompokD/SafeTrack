<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDailyInspectionRequest;
use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\InspectionFinding;
use App\Models\InspectionQuestion;
use App\Models\Shift;
use App\Models\WorkArea;
use App\Services\AuditLogger;
use App\Services\DailyInspectionService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class DailyInspectionController extends Controller
{
    public function __construct(private DailyInspectionService $inspectionService) {}

    public function index(Request $request): View
    {
        $filters = array_filter(
            $request->only(['work_area_id', 'shift_id', 'status', 'date_from', 'date_to']),
            fn ($value) => $value !== null && $value !== ''
        );

        $validator = Validator::make($filters, [
            'work_area_id' => ['nullable', 'integer'],
            'shift_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['submitted', 'reviewed', 'closed'])],
            'date_from' => ['nullable', 'date'],
            'date_to' => array_filter([
                'nullable',
                'date',
                isset($filters['date_from']) ? 'after_or_equal:date_from' : null,
            ]),
        ], [
            'date_to.after_or_equal' => 'Tanggal akhir tidak boleh lebih awal dari tanggal awal.',
        ]);

        $filterError = null;
        if ($validator->fails()) {
            $filterError = $validator->errors()->first();
            $filters = []; // A3: daftar tampil tanpa filter, disertai pesan kesalahan
        }

        $user = $request->user();
        $inspections = $this->inspectionService->paginate($user, $filters);

        return $this->inspectionView($request, $inspections, false)->with([
            'summary' => $this->inspectionService->summary($user), // tanpa filter (KP-07)
            'filters' => $filters,
            'filterError' => $filterError,
            'filterAreas' => WorkArea::query()->orderBy('name')->get(['id', 'name']),
            'filterShifts' => Shift::query()->orderBy('code')->get(['id', 'name']),
        ]);
    }

    public function create(Request $request): View
    {
        $inspections = DailyInspection::query()
            ->with(['inspector:id,name', 'workArea:id,name', 'shift:id,name'])
            ->where('inspector_id', $request->user()->id)
            ->latest('inspection_date')
            ->latest('id')
            ->paginate(10);

        return $this->inspectionView($request, $inspections, true)->with([
            'summary' => $this->inspectionService->summary($request->user()),
            'filters' => [],
            'filterError' => null,
            'filterAreas' => WorkArea::query()->orderBy('name')->get(['id', 'name']),
            'filterShifts' => Shift::query()->orderBy('code')->get(['id', 'name']),
        ]);
    }

    public function store(
        StoreDailyInspectionRequest $request,
        AuditLogger $auditLogger
    ): RedirectResponse {
        $validated = $request->validated();

        $questions = $this->getValidatedQuestions($validated);

        $this->ensurePicDepartmentIsActive(
            (int) $validated['pic_department_id']
        );

        $storedPhotoPaths = [];

        try {
            DB::transaction(function () use (
                $request,
                $validated,
                $questions,
                $auditLogger,
                &$storedPhotoPaths
            ): void {
                $inspection = $this->createInspection($request, $validated);

                // Jika permintaan sudah pernah diproses, jangan membuat jawaban lagi.
                if (! $inspection->wasRecentlyCreated) {
                    return;
                }

                foreach ($validated['answers'] as $index => $answerData) {
                    $question = $questions->get((int) $answerData['question_id']);

                    $path = $this->saveAnswer(
                        $inspection,
                        $question,
                        $answerData,
                        $request->file("answers.$index.photo")
                    );

                    if ($path !== null) {
                        $storedPhotoPaths[] = $path;
                    }
                }

                $auditLogger->log(
                    $request->user(),
                    'tambah',
                    $inspection,
                    null,
                    $inspection->fresh()->toArray()
                );
            });
        } catch (Throwable $exception) {
            // Hapus foto yang sempat tersimpan jika transaksi gagal.
            $this->deleteStoredPhotos($storedPhotoPaths);

            throw $exception;
        }

        return redirect()
            ->route('daily-inspections.index')
            ->with('success', 'Inspeksi harian berhasil disimpan.');
    }

    /**
     * Mengambil pertanyaan aktif dan memastikan jawaban sesuai
     * dengan daftar pertanyaan pada area kerja yang dipilih.
     */
    private function getValidatedQuestions(array $validated)
    {
        $questions = InspectionQuestion::query()
            ->where('work_area_id', $validated['work_area_id'])
            ->activeOrdered()
            ->get()
            ->keyBy('id');

        $submittedIds = collect($validated['answers'])
            ->pluck('question_id')
            ->map(fn ($id) => (int) $id);

        if (
            $questions->isEmpty()
            || $submittedIds->duplicates()->isNotEmpty()
            || $submittedIds->sort()->values()->all()
                !== $questions->keys()->sort()->values()->all()
        ) {
            throw ValidationException::withMessages([
                'answers' => 'Daftar pertanyaan tidak sesuai dengan area kerja yang dipilih.',
            ]);
        }

        return $questions;
    }

    /**
     * Memastikan departemen PIC masih aktif.
     */
    private function ensurePicDepartmentIsActive(int $departmentId): void
    {
        $departmentActive = DB::table('departments')
            ->where('id', $departmentId)
            ->where('is_active', true)
            ->exists();

        if (! $departmentActive) {
            throw ValidationException::withMessages([
                'pic_department_id' => 'Departemen yang dipilih sedang nonaktif sehingga tidak dapat digunakan untuk inspeksi baru.',
            ]);
        }
    }

    /**
     * Membuat inspeksi baru atau mengambil inspeksi
     * yang sudah dibuat berdasarkan client_request_id.
     */
    private function createInspection(
        Request $request,
        array $validated
    ): DailyInspection {
        return DailyInspection::firstOrCreate(
            [
                'client_request_id' => $validated['client_request_id']
                    ?? (string) Str::uuid(),
            ],
            [
                'inspector_id' => $request->user()->id,
                'department_id' => $validated['pic_department_id'],
                'work_area_id' => $validated['work_area_id'],
                'shift_id' => $validated['shift_id'],
                'inspection_date' => $validated['inspection_date'],
                'status' => 'submitted',
                'notes' => $validated['notes'] ?? null,
            ]
        );
    }

    /**
     * Menyimpan satu jawaban inspeksi beserta temuan dan fotonya jika ada.
     *
     * Mengembalikan path foto jika foto tersedia, atau null jika tidak ada.
     */
    private function saveAnswer(
        DailyInspection $inspection,
        $question,
        array $answerData,
        ?UploadedFile $photo
    ): ?string {
        $answer = $inspection->answers()->create([
            'inspection_question_id' => $question->id,
            'question_snapshot' => $question->question,
            'answer' => $answerData['answer'],
            'notes' => $answerData['description'] ?? null,
        ]);

        if ($answerData['answer'] === 'no') {
            $this->storeFinding(
                $answer,
                $answerData['description']
            );
        }

        if ($photo !== null) {
            return $this->storeAnswerPhoto(
                $answer,
                $photo,
                $inspection->inspector_id
            );
        }

        return null;
    }

    /**
     * Menyimpan temuan inspeksi ke tabel detail_daily_inspection.
     */
    private function storeFinding($answer, string $description): void
    {
        DB::table('detail_daily_inspection')->insert([
            'inspection_answer_id' => $answer->id,
            'pic_id' => null,
            'description' => $description,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Menyimpan foto jawaban ke disk local dan mencatat
     * informasinya ke tabel inspection_photos.
     */
    private function storeAnswerPhoto(
        $answer,
        UploadedFile $photo,
        int $uploadedBy
    ): string {
        $path = $photo->store('inspection-photos', 'local');

        if ($path === false) {
            throw new \RuntimeException(
                'Gagal menyimpan foto inspeksi.'
            );
        }

        try {
            DB::table('inspection_photos')->insert([
                'inspection_answer_id' => $answer->id,
                'uploaded_by' => $uploadedBy,
                'disk' => 'local',
                'path' => $path,
                'original_name' => $photo->getClientOriginalName(),
                'mime_type' => $photo->getMimeType(),
                'size_bytes' => $photo->getSize(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            // Bersihkan foto jika pencatatan database gagal.
            Storage::disk('local')->delete($path);

            throw $exception;
        }

        return $path;
    }

    /**
     * Menghapus seluruh foto yang sudah tersimpan
     * ketika transaksi inspeksi mengalami kegagalan.
     */
    private function deleteStoredPhotos(array $paths): void
    {
        foreach ($paths as $path) {
            Storage::disk('local')->delete($path);
        }
    }

    private function inspectionView(
        Request $request,
        LengthAwarePaginator $inspections,
        bool $openCreateModal
    ): View {
        $user = $request->user();

        return view('daily-inspections.index', [
            'inspections' => $inspections,
            // PBI-25: temuan yang ditugaskan ke departemen PIC karyawan (tidak berlaku untuk Admin).
            'assignedFindings' => $user->can('manage-administration') || $user->department_id === null
                ? null
                : InspectionFinding::query()
                    ->where('status', 'in_progress')
                    ->whereHas('answer.dailyInspection', fn ($query) => $query->where('department_id', $user->department_id))
                    ->with('answer.dailyInspection.workArea:id,name')
                    ->orderBy('id')
                    ->get(),
            'isAdmin' => (bool) $request->user()->can('manage-administration'),
            // Error dari form tindak lanjut temuan (PBI-25) tidak boleh membuka modal Buat inspeksi.
            'openCreateModal' => $openCreateModal
                || ($request->session()->has('errors') && $request->old('_finding') === null),
            'workAreas' => WorkArea::query()
                ->active()
                ->orderBy('name')
                ->get(['id', 'name']),
            'shifts' => Shift::query()
                ->where('is_active', true)
                ->orderBy('code')
                ->get(['id', 'name']),
            'departments' => Department::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }
}
