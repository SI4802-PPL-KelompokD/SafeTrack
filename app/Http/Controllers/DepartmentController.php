<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Shift;
use App\Models\WorkArea;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DepartmentController extends Controller
{
    public function index(Request $request): View
    {
        return view('departments.index', [
            'departments' => $this->fetchDepartments($request),
            'counts' => $this->buildMasterCounts(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateDepartment($request);

        DB::transaction(function () use ($request, $validated) {
            $department = Department::create([
                'code' => $this->generateUniqueCode($validated['name']),
                'name' => $validated['name'],
                'is_hse' => false,
                'is_active' => true,
            ]);

            $this->recordAudit($request, 'department.created', $department);
        });

        return redirect()->route('admin.departments.index')->with('success', 'Data master berhasil disimpan.');
    }

    public function update(Request $request, Department $department): RedirectResponse
    {
        $validated = $this->validateDepartment($request, $department);

        if ($department->isReferenced() && Str::lower(trim($validated['name'])) !== Str::lower(trim($department->name))) {
            return back()
                ->withErrors(['name' => 'Nama tidak dapat diubah karena sudah digunakan.'])
                ->with('error', 'Nama tidak dapat diubah karena sudah digunakan.');
        }

        DB::transaction(function () use ($request, $department, $validated) {
            $before = $department->toArray();
            $department->update(['name' => $validated['name']]);
            $this->recordAudit($request, 'department.updated', $department, $before);
        });

        return redirect()->route('admin.departments.index')->with('success', 'Data master berhasil disimpan.');
    }

    public function toggleStatus(Request $request, Department $department): RedirectResponse
    {
        $request->validate(['is_active' => ['required', 'boolean']]);

        if (! $request->boolean('is_active') && $department->isReferenced()) {
            return back()
                ->withErrors(['status' => 'Departemen tidak dapat dinonaktifkan karena sedang digunakan oleh data lain.'])
                ->with('error', 'Departemen tidak dapat dinonaktifkan karena sedang digunakan oleh data lain.');
        }

        DB::transaction(function () use ($request, $department) {
            $before = $department->toArray();
            $department->update(['is_active' => $request->boolean('is_active')]);
            $this->recordAudit($request, 'department.status_changed', $department, $before);
        });

        return back()->with('success', 'Status departemen berhasil diperbarui.');
    }

    private function fetchDepartments(Request $request): LengthAwarePaginator
    {
        $query = Department::query()->withIsReferenced();

        if ($request->filled('search')) {
            $term = '%' . $request->string('search')->trim() . '%';
            $query->where(function ($sub) use ($term) {
                $sub->where('name', 'like', $term)->orWhere('code', 'like', $term);
            });
        }

        $query->orderByDesc('is_active')->orderBy('name')->orderBy('id');

        return $query->paginate(10)->withQueryString();
    }

    /**
     * @return array{departments: int, shifts: int, categories: int, areas: int}
     */
    private function buildMasterCounts(): array
    {
        $categoriesTable = Schema::hasTable('kategori_temuan') ? 'kategori_temuan' : 'hazard_categories';

        return [
            'departments' => Department::count(),
            'shifts' => $this->safeModelCount(Shift::class, 'shift', 'shifts'),
            'categories' => Schema::hasTable($categoriesTable) ? DB::table($categoriesTable)->count() : 0,
            'areas' => $this->safeModelCount(WorkArea::class, 'area_kerja', 'work_areas'),
        ];
    }

    private function safeModelCount(string $modelClass, string $primaryTable, string $fallbackTable): int
    {
        try {
            return $modelClass::count();
        } catch (\Throwable) {
            $table = Schema::hasTable($primaryTable) ? $primaryTable : $fallbackTable;

            return Schema::hasTable($table) ? DB::table($table)->count() : 0;
        }
    }

    /**
     * @return array{name: string}
     */
    private function validateDepartment(Request $request, ?Department $department = null): array
    {
        $name = trim((string) $request->input('name'));
        $duplicateMsg = 'Nama wajib diisi dan tidak boleh sama dengan data yang ada.';

        $request->validate(
            ['name' => ['required', 'string', 'max:90']],
            ['name.required' => $duplicateMsg, 'name.string' => $duplicateMsg, 'name.max' => $duplicateMsg]
        );

        $query = Department::whereRaw('LOWER(name) = ?', [Str::lower($name)]);
        if ($department) {
            $query->where('id', '!=', $department->id);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages(['name' => [$duplicateMsg]]);
        }

        return ['name' => $name];
    }

    private function generateUniqueCode(string $name): string
    {
        $base = Str::upper(Str::limit(Str::slug($name, ''), 26, '')) ?: 'DEPT';
        $code = $base;
        $counter = 1;

        while (Department::where('code', $code)->exists()) {
            $suffix = (string) $counter;
            $code = Str::limit($base, 30 - strlen($suffix), '') . $suffix;
            $counter++;
        }

        return $code;
    }

    /**
     * @param  array<string, mixed>|null  $before
     */
    private function recordAudit(Request $request, string $action, Department $department, ?array $before = null): void
    {
        $after = $department->fresh()?->toArray() ?? $department->toArray();

        DB::table('audit_logs')->insert([
            'actor_id' => $request->user()?->id,
            'action' => $action,
            'entity_type' => Department::class,
            'entity_id' => $department->id,
            'before_values' => $before ? json_encode($before) : null,
            'after_values' => json_encode([...$after, 'admin_name' => $request->user()?->name]),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 1000),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
