<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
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

    public function update(Request $request, User $user, AuditLogger $auditLogger): RedirectResponse
    {
        $validated = $request->validate([
            'role' => ['required', 'string', Rule::in(array_keys(self::ROLES))],
        ]);

        DB::transaction(function () use ($user, $request, $validated, $auditLogger): void {
            $account = User::query()->whereIn('role', array_keys(self::ROLES))->lockForUpdate()->findOrFail($user->id);
            $previousRole = $account->role;
            $account->role = $validated['role'];

            if ($account->isDirty('role')) {
                $account->save();
                $auditLogger->log($request->user(), 'update_role', $account, ['role' => $previousRole], ['role' => $account->role]);
            }
        });

        return redirect()->route('admin.user-roles.index')->with('success', 'Role pengguna berhasil disimpan.');
    }
}
