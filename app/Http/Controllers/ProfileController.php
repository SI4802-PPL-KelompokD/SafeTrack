<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        $user = $request->user()->load([
            'department',
            'employeeRegistry',
        ]);

        return view('profile.edit', compact('user'));
    }

    public function update(
        Request $request,
        AuditLogger $auditLogger
    ): RedirectResponse {
        $user = $request->user();

        // Normalisasi input sebelum validasi.
        $request->merge([
            'name' => is_string($request->input('name'))
                ? trim($request->input('name'))
                : $request->input('name'),

            'email' => is_string($request->input('email'))
                ? trim($request->input('email'))
                : $request->input('email'),
        ]);

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'profile_photo' => [
                'nullable',
                'file',
                'image',
                'mimes:jpeg,jpg,png,webp',
                'max:2048',
            ],
            'remove_photo' => ['nullable', 'boolean'],
        ];

        $messages = [
            'name.required' => 'Nama lengkap wajib diisi.',
            'name.max' => 'Nama lengkap maksimal 255 karakter.',

            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'email.unique' => 'Email sudah digunakan.',

            'profile_photo.file' => 'Foto profil harus berupa file yang valid.',
            'profile_photo.image' => 'Foto profil harus berupa gambar.',
            'profile_photo.mimes' => 'Format foto profil harus JPG, JPEG, PNG, atau WebP.',
            'profile_photo.max' => 'Ukuran foto profil maksimal 2 MB.',

            'current_password.required' => 'Password saat ini wajib diisi.',
            'password.required' => 'Password baru wajib diisi.',
            'password.min' => 'Password baru minimal terdiri dari 8 karakter.',
            'password.confirmed' => 'Konfirmasi password baru tidak cocok.',
            'password_confirmation.required' => 'Konfirmasi password baru wajib diisi.',
        ];

        $isChangingPassword = $request->filled('current_password')
            || $request->filled('password')
            || $request->filled('password_confirmation');

        if ($isChangingPassword) {
            $rules['current_password'] = ['required', 'string'];
            $rules['password'] = ['required', 'string', 'min:8', 'confirmed'];
            $rules['password_confirmation'] = ['required', 'string'];
        }

        // Semua validasi dilakukan sebelum perubahan data.
        $validated = $request->validate($rules, $messages);

        if ($isChangingPassword && ! Hash::check(
            $validated['current_password'],
            $user->password
        )) {
            throw ValidationException::withMessages([
                'current_password' => ['Password saat ini tidak sesuai.'],
            ]);
        }

        $oldPhotoPath = $user->profile_photo_path;
        $newPhotoPath = null;

        $before = [
            'name' => $user->name,
            'email' => $user->email,
            'profile_photo_path' => $oldPhotoPath,
        ];

        try {
            // Simpan foto baru terlebih dahulu agar foto lama tetap aman.
            if ($request->hasFile('profile_photo')) {
                $newPhotoPath = $request->file('profile_photo')
                    ->store('profile-photos', 'public');

                if (! $newPhotoPath) {
                    throw new RuntimeException('Gagal menyimpan foto profil.');
                }
            }

            DB::transaction(function () use (
                $user,
                $validated,
                $isChangingPassword,
                $request,
                $newPhotoPath,
                $oldPhotoPath,
                $auditLogger,
                $before
            ) {
                $user->name = $validated['name'];
                $user->email = $validated['email'];

                if ($isChangingPassword) {
                    $user->password = Hash::make($validated['password']);
                }

                if ($newPhotoPath) {
                    $user->profile_photo_path = $newPhotoPath;
                } elseif ($request->boolean('remove_photo')) {
                    $user->profile_photo_path = null;
                }

                $user->save();

                $after = [
                    'name' => $user->name,
                    'email' => $user->email,
                    'profile_photo_path' => $user->profile_photo_path,
                    'password_changed' => $isChangingPassword,
                ];

                // Tidak pernah mencatat password atau hash password.
                $auditLogger->log(
                    $user,
                    'profile_updated',
                    $user,
                    $before,
                    $after
                );
            });
        } catch (Throwable $exception) {
            // Jika transaksi gagal, hapus foto baru yang telanjur disimpan.
            if ($newPhotoPath) {
                try {
                    Storage::disk('public')->delete($newPhotoPath);
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

            report($exception);

            return back()
                ->withInput($request->except([
                    'current_password',
                    'password',
                    'password_confirmation',
                ]))
                ->with('error', 'Terjadi kesalahan saat memperbarui profil. Silakan coba lagi.');
        }

        // Foto lama dihapus setelah transaksi berhasil.
        $photoWasReplacedOrRemoved = $newPhotoPath
            || ($request->boolean('remove_photo') && ! $newPhotoPath);

        if ($oldPhotoPath && $photoWasReplacedOrRemoved) {
            try {
                Storage::disk('public')->delete($oldPhotoPath);
            } catch (Throwable $exception) {
                // Kegagalan menghapus file lama dicatat untuk ditangani,
                // tetapi tidak membatalkan perubahan yang sudah berhasil.
                report($exception);
            }
        }

        return redirect()
            ->route('profile.edit')
            ->with('success', 'Profil berhasil diperbarui.');
    }
}
