<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class RegistrationService
{
    /**
     * Daftarkan akun karyawan baru berdasarkan data registrasi dan data employee registry.
     *
     *
     * @throws ValidationException
     * @throws \Throwable
     */
    public function register(array $data): User
    {
        try {
            return DB::transaction(function () use ($data) {
                // Tentukan nama tabel registry secara dinamis ('nik' jika sudah migrasi ERD, atau 'employee_registry')
                $registryTable = Schema::hasTable('nik') ? 'nik' : 'employee_registry';

                // Kunci baris registry untuk mencegah race condition (pendaftaran bersamaan)
                $employee = DB::table($registryTable)
                    ->where('nik', $data['nik'])
                    ->lockForUpdate()
                    ->first();

                // Validasi keberadaan NIK dan status aktif registry
                if (! $employee || ! $employee->is_active) {
                    throw ValidationException::withMessages([
                        'nik' => 'NIK tidak terdaftar pada daftar karyawan. Hubungi Admin/HSE.',
                    ]);
                }

                // Pastikan departemen pada NIK berstatus aktif (ON) sebelum digunakan oleh tabel child users
                $departmentActive = DB::table('departments')
                    ->where('id', $employee->department_id)
                    ->where('is_active', true)
                    ->exists();

                if ($employee->department_id !== null && ! $departmentActive) {
                    throw ValidationException::withMessages([
                        'nik' => 'Departemen pada NIK ini sedang nonaktif. Hubungi Admin/HSE.',
                    ]);
                }

                // Cek apakah NIK sudah digunakan (termasuk user soft-deleted withTrashed)
                $nikUsed = User::withTrashed()
                    ->where('employee_registry_id', $employee->id)
                    ->exists();

                if ($nikUsed) {
                    throw ValidationException::withMessages([
                        'nik' => 'NIK sudah digunakan. Silakan masuk ke akun Anda.',
                    ]);
                }

                // Identitas resmi mengikuti data NIK yang disiapkan Admin.
                $user = new User;
                $user->username = $data['username'];
                $user->email = $data['email'];
                $user->password = $data['password']; // Model User memiliki cast 'password' => 'hashed'
                $user->name = $employee->full_name; // DIAMBIL dari employee_registry
                $user->department_id = $employee->department_id; // DIAMBIL dari employee_registry
                if (Schema::hasColumn('users', 'status_karyawan_id')) {
                    $user->status_karyawan_id = $employee->employment_status_id;
                }
                $user->employee_registry_id = $employee->id;
                $user->role = 'employee'; // Hardcode role employee
                $user->is_active = true;
                $user->save();

                return $user;
            }, 3);
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
            $message = $e->getMessage();
            if (str_contains($message, 'users_email_unique') || str_contains($message, 'users.email')) {
                throw ValidationException::withMessages([
                    'email' => 'Email sudah digunakan.',
                ]);
            }
            if (str_contains($message, 'users_employee_registry_id_unique') || str_contains($message, 'users.employee_registry_id')) {
                throw ValidationException::withMessages([
                    'nik' => 'NIK sudah digunakan. Silakan masuk ke akun Anda.',
                ]);
            }
            if (str_contains($message, 'users_username_unique') || str_contains($message, 'users.username')) {
                throw ValidationException::withMessages([
                    'username' => 'Username sudah digunakan.',
                ]);
            }

            throw $e;
        }
    }
}
