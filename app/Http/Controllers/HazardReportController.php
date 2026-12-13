<?php

namespace App\Http\Controllers;

use App\Http\Requests\HazardReportFilterRequest;
use App\Http\Requests\StoreHazardReportRequest;
use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\HazardReport;
use App\Models\WorkArea;
use App\Services\HazardReportService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * PBI-13 — Laporan Saya, Daftar Pelaporan, Detail Laporan, dan Buat Laporan.
 */
class HazardReportController extends Controller
{
    /** Daftar Pelaporan: admin = semua; karyawan = miliknya + laporan terverifikasi. */
    public function index(HazardReportFilterRequest $request): View
    {
        Gate::authorize('viewAny', HazardReport::class);

        $user = $request->user();
        $archive = $user->isAdmin() && $request->boolean('archive');

        $reports = $this->baseQuery()
            ->visibleTo($user)
            ->when($archive, fn ($q) => $q->onlyTrashed())
            ->filter($request->validated())
            ->latest('reported_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return view('hazards.index', $this->viewData($request, $reports, 'all', $archive));
    }

    /** Laporan Saya: semua laporan milik pengguna login, semua status. */
    public function mine(HazardReportFilterRequest $request): View
    {
        Gate::authorize('viewAny', HazardReport::class);

        $reports = $this->baseQuery()
            ->where('reporter_id', $request->user()->id)
            ->filter($request->validated())
            ->latest('reported_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return view('hazards.index', $this->viewData($request, $reports, 'mine', false));
    }

    /** Form buat laporan bahaya. */
    public function create(Request $request): View
    {
        Gate::authorize('create', HazardReport::class);

        return view('hazards.create', [
            'user' => $request->user()->loadMissing('department:id,name'),
            'clientRequestId' => (string) Str::uuid(),
            'categories' => HazardCategory::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'areas' => WorkArea::query()->active()->orderBy('name')->get(['id', 'name']),
            'risks' => HazardReport::RISK_LABELS,
        ]);
    }

    /** Simpan laporan baru: status awal selalu "Menunggu Verifikasi". */
    public function store(StoreHazardReportRequest $request, HazardReportService $service): RedirectResponse
    {
        [$report, $created] = $service->submit(
            $request->user(),
            Arr::except($request->validated(), ['photos']),
            $request->file('photos', []),
        );

        return redirect()
            ->route('hazards.show', $report)
            ->with('success', $created
                ? 'Laporan terkirim dan menunggu verifikasi HSE.'
                : 'Laporan ini sudah terkirim sebelumnya.');
    }

    /** Detail Laporan. Policy mengembalikan 404 untuk laporan yang tidak boleh dilihat. */
    public function show(Request $request, HazardReport $hazardReport): View
    {
        Gate::authorize('view', $hazardReport);

        $hazardReport->load([
            'reporter:id,name,department_id',
            'reporterDepartment:id,name',
            'repairDepartment:id,name',
            'category:id,name',
            'workArea:id,name',
            'repairPic:id,name',
            'assignedAdmin:id,name',
            'verifier:id,name',
            'photos',
            'histories.actor:id,name',
            'resolutions' => fn ($q) => $q->latest('submitted_at')->latest('id'),
            'resolutions.photos',
            'resolutions.submitter:id,name',
            'resolutions.reviewer:id,name',
        ]);

        return view('hazards.show', [
            'report' => $hazardReport,
            'isAdmin' => $request->user()->isAdmin(),
            'isOwner' => $hazardReport->reporter_id === $request->user()->id,
        ]);
    }

    private function baseQuery()
    {
        return HazardReport::query()->with([
            'reporter:id,name',
            'reporterDepartment:id,name',
            'repairPic:id,name',
        ]);
    }

    private function viewData(Request $request, $reports, string $mode, bool $archive): array
    {
        return [
            'reports' => $reports,
            'mode' => $mode,
            'archive' => $archive,
            'isAdmin' => $request->user()->isAdmin(),
            'filters' => $request->validated(),
            'statuses' => HazardReport::STATUS_LABELS,
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ];
    }
}
