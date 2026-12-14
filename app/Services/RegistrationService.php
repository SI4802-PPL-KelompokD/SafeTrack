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
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     * @throws \Throwable
     */
    public function register(array $data): User
    {
        try {
            return DB::transaction(function () use ($data) {
                $employee = $this->lockAndValidateRegistry((string) $data['nik']);
                $this->ensureDepartmentActive((int) $employee->department_id);
                $this->ensureNikUnused((int) $employee->id);

                return $this->createEmployeeUser($data, $employee);
            }, 3);
        } catch (QueryException $e) {
            $validationException = $this->translateQueryException($e);
            if ($validationException !== null) {
                throw $validationException;
            }

            throw $e;
        }
    }

    private function lockAndValidateRegistry(string $nik): object
    {
        $registryTable = Schema::hasTable('nik') ? 'nik' : 'employee_registry';

        $employee = DB::table($registryTable)
            ->where('nik', $nik)
            ->lockForUpdate()
            ->first();

        if (! $employee || ! $employee->is_active) {
            throw ValidationException::withMessages([
                'nik' => 'NIK tidak terdaftar pada daftar karyawan. Hubungi Admin/HSE.',
            ]);
        }

        return $employee;
    }

    private function ensureDepartmentActive(int $departmentId): void
    {
        $departmentActive = DB::table('departments')
            ->where('id', $departmentId)
            ->where('is_active', true)
            ->exists();

        if (! $departmentActive) {
            throw ValidationException::withMessages([
                'nik' => 'Departemen pada NIK ini sedang nonaktif. Hubungi Admin/HSE.',
            ]);
        }
    }

    private function ensureNikUnused(int $registryId): void
    {
        $nikUsed = User::withTrashed()
            ->where('employee_registry_id', $registryId)
            ->exists();

        if ($nikUsed) {
            throw ValidationException::withMessages([
                'nik' => 'NIK sudah digunakan. Silakan masuk ke akun Anda.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createEmployeeUser(array $data, object $employee): User
    {
        $user = new User();
        $user->username = $data['username'];
        $user->email = $data['email'];
        $user->password = $data['password'];
        $user->name = $employee->full_name;
        $user->department_id = $employee->department_id;
        $user->employee_registry_id = $employee->id;
        $user->role = 'employee';
        $user->is_active = true;
        $user->save();

        return $user;
    }

    private function translateQueryException(QueryException $e): ?ValidationException
    {
        $message = $e->getMessage();

        $uniqueMap = [
            'users_email_unique' => ['email', 'Email sudah digunakan.'],
            'users.email' => ['email', 'Email sudah digunakan.'],
            'users_employee_registry_id_unique' => ['nik', 'NIK sudah digunakan. Silakan masuk ke akun Anda.'],
            'employee_registry_id' => ['nik', 'NIK sudah digunakan. Silakan masuk ke akun Anda.'],
            'users_username_unique' => ['username', 'Username sudah digunakan.'],
            'users.username' => ['username', 'Username sudah digunakan.'],
        ];

        foreach ($uniqueMap as $needle => [$field, $errorText]) {
            if (str_contains($message, $needle)) {
                return ValidationException::withMessages([$field => $errorText]);
            }
        }

        return null;
    }
}
