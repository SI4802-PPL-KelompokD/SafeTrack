<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NikCodeService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserRoleController extends Controller
{
    private const ROLES = ['employee' => 'Karyawan', 'admin' => 'Admin'];

    public function index(Request $request): View
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:255']]);
        $search = trim($filters['search'] ?? '');

        return view('admin.pengguna.roles', [
            'users' => User::query()
                ->whereIn('role', [...array_keys(self::ROLES), 'super_admin'])
                ->search($search)
                ->orderByDesc('super_admin_slot')
                ->orderBy('name')
                ->orderBy('id')
                ->paginate(20)
                ->withQueryString(),
            'search' => $search,
            'roles' => self::ROLES,
        ]);
    }

    public function update(Request $request, User $user, AuditLogger $auditLogger, NikCodeService $nikCodes): RedirectResponse
    {
        $validated = $request->validate([
            'role' => ['required', 'string', Rule::in(array_keys(self::ROLES))],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        DB::transaction(function () use ($user, $request, $validated, $auditLogger, $nikCodes): void {
            $account = User::query()->whereIn('role', array_keys(self::ROLES))->lockForUpdate()->findOrFail($user->id);
            $previousRole = $account->role;
            $account->role = $validated['role'];

            if ($account->isDirty('role')) {
                $registry = $account->employeeRegistry()->lockForUpdate()->first();
                $previousNik = $registry?->nik;
                if ($registry) {
                    $registry->nik = $nikCodes->next($account->role === 'admin' ? 'ADMIN' : 'EMP');
                    $registry->save();
                }
                $account->save();
                $auditLogger->log($request->user(), 'update_role', $account, ['role' => $previousRole, 'nik' => $previousNik], ['role' => $account->role, 'nik' => $registry?->nik]);
            }
        });

        return redirect()->route('admin.user-roles.index', array_filter([
            'search' => $validated['search'] ?? null,
            'page' => $validated['page'] ?? null,
        ], static fn (mixed $value): bool => $value !== null))->with('success', 'Role pengguna berhasil disimpan.');
    }
}
