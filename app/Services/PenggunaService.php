<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PenggunaService
{
    /**
     * Memperbarui departemen, status kepegawaian, dan status aktif akun karyawan (FR-06 / UC-33).
     *
     * @param  array{department_id: int, employment_status_id: int, is_active: bool|int|string}  $data
     *
     * @throws ValidationException
     */
    public function update(User $user, array $data, User $actor): User
    {
        // Aturan: Hanya akun karyawan yang dapat dikelola
        if ($user->role !== 'employee') {
            throw ValidationException::withMessages([
                'target' => 'Hanya akun karyawan yang dapat dikelola. Akun Admin bukan merupakan target pengelolaan.',
            ]);
        }

        $isActive = filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN);

        // Aturan keamanan: Pengguna tidak boleh menonaktifkan akunnya sendiri
        if ($actor->id === $user->id && ! $isActive) {
            throw ValidationException::withMessages([
                'is_active' => 'Anda tidak dapat menonaktifkan akun Anda sendiri.',
            ]);
        }

        // Pastikan departemen yang dipilih berstatus aktif (ON)
        $departmentActive = DB::table('departments')
            ->where('id', $data['department_id'])
            ->where('is_active', true)
            ->exists();

        if (! $departmentActive) {
            throw ValidationException::withMessages([
                'department_id' => 'Departemen yang dipilih tidak aktif, tidak valid, atau tidak ditemukan.',
            ]);
        }

        return DB::transaction(function () use ($user, $data, $isActive) {
            // Perbarui data pada tabel users
            $user->department_id = $data['department_id'];
            $user->is_active = $isActive;

            if (Schema::hasColumn('users', 'status_karyawan_id')) {
                $user->status_karyawan_id = $data['employment_status_id'];
            }

            $user->save();

            // Sinkronkan data ke tabel employee_registry / nik jika terkait
            if ($user->employeeRegistry) {
                $registry = $user->employeeRegistry;
                $registry->department_id = $data['department_id'];
                $registry->employment_status_id = $data['employment_status_id'];
                $registry->is_active = $isActive;
                $registry->save();
            }

            // Jika akun dinonaktifkan, akhiri semua sesi aktif yang tersimpan
            if (! $isActive) {
                $this->revokeUserSessions($user);
            }

            return $user->fresh(['department', 'employeeRegistry.employmentStatus']);
        });
    }

    public function setStatus(User $user, bool $isActive): void
    {
        DB::transaction(function () use ($user, $isActive): void {
            $user->is_active = $isActive;
            $user->save();
            if ($user->employeeRegistry) {
                $user->employeeRegistry->is_active = $isActive;
                $user->employeeRegistry->save();
            }
            if (! $isActive) {
                $this->revokeUserSessions($user);
            }
        });
    }

    /**
     * Menghapus sesi aktif pengguna dari database dan mengosongkan remember token.
     */
    public function revokeUserSessions(User $user): void
    {
        $user->forceFill(['remember_token' => null])->saveQuietly();

        if (Schema::hasTable('user_sessions')) {
            DB::table('user_sessions')->where('user_id', $user->id)->delete();
        }

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
    }
}
