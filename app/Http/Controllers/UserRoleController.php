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

    public function index(): View
    {
        return view('admin.pengguna.roles', [
            'users' => User::query()->whereIn('role', array_keys(self::ROLES))->orderBy('name')->orderBy('id')->paginate(20),
            'roles' => self::ROLES,
        ]);
    }

    public function update(Request $request, User $user, AuditLogger $auditLogger, NikCodeService $nikCodes): RedirectResponse
    {
        $validated = $request->validate([
            'role' => ['required', 'string', Rule::in(array_keys(self::ROLES))],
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

        return redirect()->route('admin.user-roles.index')->with('success', 'Role pengguna berhasil disimpan.');
    }
}
