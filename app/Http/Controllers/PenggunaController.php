<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreEmployeeRegistryRequest;
use App\Http\Requests\UpdatePenggunaRequest;
use App\Models\Department;
use App\Models\EmploymentStatus;
use App\Models\User;
use App\Services\EmployeeImportPreview;
use App\Services\EmployeeRegistryExporter;
use App\Services\EmployeeRegistryService;
use App\Services\PenggunaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PenggunaController extends Controller
{
    public function __construct(
        protected PenggunaService $penggunaService
    ) {}

    public function store(StoreEmployeeRegistryRequest $request, EmployeeRegistryService $registry): JsonResponse
    {
        try {
            $result = $registry->store([$request->validated()]);

            return response()->json(['message' => 'data berhasil ditambahkan!', 'nik' => $result['nik']], 201);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Terjadi kesalahan sistem saat menyimpan data NIK.'], 500);
        }
    }

    public function previewImport(Request $request, EmployeeImportPreview $preview): JsonResponse
    {
        $this->authorizeAdmin();
        $request->session()->forget('employee_import');
        $request->validate(['file' => ['required', 'file', 'max:5120', 'extensions:csv,xlsx']]);
        $result = $preview->build($request->file('file'));
        $token = Str::random(40);
        $request->session()->put('employee_import', ['rows' => $result['rows'], 'token' => $token]);

        return response()->json(['rows' => $result['preview'], 'count' => count($result['rows']), 'created' => $result['created'], 'updated' => $result['updated'], 'token' => $token]);
    }

    public function confirmImport(Request $request, EmployeeRegistryService $registry): JsonResponse
    {
        $this->authorizeAdmin();
        $validated = $request->validate(['token' => ['required', 'string']]);
        $batch = $request->session()->get('employee_import');
        if (! is_array($batch) || ! hash_equals($batch['token'], $validated['token'])) {
            throw ValidationException::withMessages(['file' => 'Klik Test dan pastikan file lolos validasi sebelum Import.']);
        }
        try {
            $counts = $registry->store($batch['rows'], true);
            $request->session()->forget('employee_import');

            return response()->json(['message' => $counts['updated'] > 0 ? 'perubahan data berhasil!' : 'data berhasil ditambahkan!', ...$counts]);
        } catch (ValidationException $exception) {
            $request->session()->forget('employee_import');
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Terjadi kesalahan sistem saat mengimpor data NIK. Seluruh batch dibatalkan.'], 500);
        }
    }

    public function cancelImport(Request $request): JsonResponse
    {
        $this->authorizeAdmin();
        $request->session()->forget('employee_import');

        return response()->json(['message' => 'Impor dibatalkan.']);
    }

    public function exportAll(EmployeeRegistryExporter $exporter): BinaryFileResponse|RedirectResponse
    {
        $this->authorizeAdmin();
        try {
            $path = $exporter->export(null, array_keys(EmployeeRegistryExporter::COLUMNS));

            return response()->download($path, 'seluruh-karyawan-'.now()->format('Ymd-His').'.xlsx')->deleteFileAfterSend(true);
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()->route('admin.pengguna.index')->with('error', 'File Excel gagal dibuat. Silakan coba kembali.');
        }
    }

    public function exportSelected(Request $request, EmployeeRegistryExporter $exporter): BinaryFileResponse|JsonResponse
    {
        $this->authorizeAdmin();
        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:5000'],
            'user_ids.*' => ['required', 'integer', 'distinct'],
            'columns' => ['present', 'array', 'max:5'],
            'columns.*' => ['required', 'string', 'distinct', Rule::in(array_keys(EmployeeRegistryExporter::COLUMNS))],
        ]);
        try {
            $path = $exporter->export($validated['user_ids'], $validated['columns']);

            return response()->download($path, 'karyawan-terpilih-'.now()->format('Ymd-His').'.xlsx')->deleteFileAfterSend(true);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'File Excel gagal dibuat. Silakan coba kembali.'], 500);
        }
    }

    public function status(Request $request, User $pengguna): JsonResponse
    {
        $this->authorizeAdmin();
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        if ($pengguna->role !== 'employee') {
            throw ValidationException::withMessages(['target' => 'Hanya akun karyawan yang dapat dikelola.']);
        }
        try {
            $this->penggunaService->setStatus($pengguna, $request->boolean('is_active'));

            return response()->json(['message' => 'Status akun berhasil diperbarui.', 'is_active' => (bool) $data['is_active']]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Terjadi kesalahan sistem saat mengubah status akun.'], 500);
        }
    }

    /**
     * Tampilkan daftar karyawan dengan pencarian, filter, dan pagination (FR-06 / UC-33).
     */
    public function index(Request $request): View
    {
        $this->authorizeAdmin();

        $search = $request->query('search');
        $departmentId = $request->query('department_id');
        $status = $request->query('status');

        $users = User::query()
            ->where('role', 'employee')
            ->with(['department', 'employeeRegistry.employmentStatus'])
            ->search($search)
            ->filterDepartemen($departmentId)
            ->filterStatus($status)
            ->orderBy('name')
            ->paginate(10)
            ->withQueryString();

        $totalUsers = User::where('role', 'employee')->count();
        $activeUsers = User::where('role', 'employee')->where('is_active', true)->count();
        $totalDepartments = Department::where('is_active', true)->count();

        $departments = Department::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $employmentStatuses = EmploymentStatus::orderBy('name')
            ->get(['id', 'code', 'name']);

        return view('admin.pengguna.index', [
            'users' => $users,
            'departments' => $departments,
            'employmentStatuses' => $employmentStatuses,
            'totalUsers' => $totalUsers,
            'activeUsers' => $activeUsers,
            'totalDepartments' => $totalDepartments,
            'filters' => [
                'search' => $search,
                'department_id' => $departmentId,
                'status' => $status,
            ],
        ]);
    }

    /**
     * Perbarui departemen, status kepegawaian, dan status akun karyawan (FR-06 / UC-33).
     */
    public function update(UpdatePenggunaRequest $request, User $pengguna): JsonResponse|RedirectResponse
    {
        $this->authorizeAdmin();

        if ($pengguna->role !== 'employee') {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Hanya akun karyawan yang dapat dikelola. Akun Admin bukan merupakan target pengelolaan.',
                ], 422);
            }

            return redirect()->back()->with('error', 'Hanya akun karyawan yang dapat dikelola.');
        }

        try {
            /** @var User $actor */
            $actor = Auth::user();
            $updatedUser = $this->penggunaService->update($pengguna, $request->validated(), $actor);

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Data akun karyawan berhasil diperbarui.',
                    'user' => [
                        'id' => $updatedUser->id,
                        'name' => $updatedUser->name,
                        'email' => $updatedUser->email,
                        'nik' => $updatedUser->employeeRegistry?->nik ?? '-',
                        'department_id' => $updatedUser->department_id,
                        'department_name' => $updatedUser->department?->name ?? '-',
                        'employment_status_id' => $updatedUser->employeeRegistry?->employment_status_id ?? null,
                        'employment_status_name' => $updatedUser->employeeRegistry?->employmentStatus?->name ?? 'Tetap',
                        'is_active' => (bool) $updatedUser->is_active,
                        'role' => $updatedUser->role,
                    ],
                    'stats' => [
                        'totalUsers' => User::where('role', 'employee')->count(),
                        'activeUsers' => User::where('role', 'employee')->where('is_active', true)->count(),
                        'totalDepartments' => Department::where('is_active', true)->count(),
                    ],
                ]);
            }

            return redirect()->back()->with('success', 'Data akun karyawan berhasil diperbarui.');
        } catch (ValidationException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => $e->errors(),
                ], 422);
            }

            return redirect()->back()
                ->withErrors($e->errors())
                ->withInput();
        } catch (\Throwable $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Terjadi kesalahan sistem saat memperbarui data: '.$e->getMessage(),
                ], 500);
            }

            return redirect()->back()
                ->with('error', 'Terjadi kesalahan sistem saat memperbarui data: '.$e->getMessage())
                ->withInput();
        }
    }

    /**
     * Helper otorisasi internal untuk peran admin / super_admin.
     */
    private function authorizeAdmin(): void
    {
        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['super_admin', 'admin'], true)) {
            abort(403, 'Akses ditolak. Fitur ini hanya dapat diakses oleh Admin/HSE.');
        }
    }
}
