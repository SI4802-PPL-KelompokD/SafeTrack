<?php

namespace Tests\Browser;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

class ProfileTest extends DuskTestCase
{
    private const STEP_PAUSE_MS = 800;

    private function makeUser(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Pengguna Profil',
            'email' => 'profil-'.Str::uuid().'@safetrack.test',
            'password' => 'PasswordLama123',
        ], $attributes));
    }

    private function attachPhoto(Browser $browser, UploadedFile $file): Browser
    {
        $disk = Storage::disk('local');
        $path = 'dusk-uploads/'.Str::uuid().'.'.$file->getClientOriginalExtension();
        $disk->put($path, $file->getContent());
        $this->beforeApplicationDestroyed(static function () use ($disk, $path): void {
            $disk->delete($path);
        });

        return $browser->attach('#profile_photo', $disk->path($path));
    }

    private function assertPhotoDisplayed(Browser $browser, string $path): void
    {
        $browser->assertVisible('#avatarImagePreview')
            ->assertAttribute('#avatarImagePreview', 'src', Storage::disk('public')->url($path))
            ->waitUntil("document.querySelector('#avatarImagePreview').naturalWidth > 0");
    }

    /*
    |--------------------------------------------------------------------------
    | TC-01: Lihat Profil
    |--------------------------------------------------------------------------
    */

    public function test_tc01_user_can_view_own_profile(): void
    {
        $user = $this->makeUser([
            'name' => 'Karyawan Demo',
        ]);

        $photoPath = 'profile-photos/'.Str::uuid().'.png';

        Storage::disk('public')->put($photoPath, UploadedFile::fake()->image('avatar.png')->getContent());

        $user->forceFill([
            'profile_photo_path' => $photoPath,
        ])->save();

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->assertInputValue('#name', 'Karyawan Demo')
                ->assertInputValue('#email', $user->email);

            $this->assertPhotoDisplayed($browser, $user->profile_photo_path);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-02: Ubah Nama
    |--------------------------------------------------------------------------
    */

    public function test_tc02_user_can_update_name(): void
    {
        $user = $this->makeUser();

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->clear('#name')
                ->typeSlowly('#name', 'Bedul', 80)
                ->press('Simpan Perubahan')
                ->waitForText('Profil berhasil diperbarui.')
                ->assertInputValue('#name', 'Bedul');
        });

        $this->assertSame('Bedul', $user->fresh()->name);
    }

    /*
    |--------------------------------------------------------------------------
    | TC-03: Ubah Email
    |--------------------------------------------------------------------------
    */

    public function test_tc03_user_can_update_email(): void
    {
        $user = $this->makeUser();

        $newEmail = 'email-'.Str::uuid().'@safetrack.test';

        $this->browse(function (Browser $browser) use ($user, $newEmail): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->clear('#email')
                ->typeSlowly('#email', $newEmail, 60)
                ->press('Simpan Perubahan')
                ->waitForText('Profil berhasil diperbarui.')
                ->assertInputValue('#email', $newEmail);
        });

        $this->assertSame($newEmail, $user->fresh()->email);
    }

    /*
    |--------------------------------------------------------------------------
    | TC-04: Upload Foto PNG
    |--------------------------------------------------------------------------
    */

    public function test_tc04_user_can_upload_png_and_replace_old_photo(): void
    {
        $user = $this->makeUser();

        $oldPath = 'profile-photos/old-'.Str::uuid().'.png';

        Storage::disk('public')->put($oldPath, 'old-photo');

        $user->forceFill([
            'profile_photo_path' => $oldPath,
        ])->save();

        $photo = UploadedFile::fake()->image('profile.png');

        $this->browse(function (Browser $browser) use ($user, $photo): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS);

            $this->attachPhoto($browser, $photo)
                ->pause(self::STEP_PAUSE_MS)
                ->press('Simpan Perubahan')
                ->waitForText('Profil berhasil diperbarui.');

            $this->assertPhotoDisplayed($browser, $user->fresh()->profile_photo_path);
        });

        $newPath = $user->fresh()->profile_photo_path;

        $this->assertNotNull($newPath);
        $this->assertNotSame($oldPath, $newPath);
        $this->assertTrue(Storage::disk('public')->exists($newPath));
        $this->assertFalse(Storage::disk('public')->exists($oldPath));
    }

    /*
    |--------------------------------------------------------------------------
    | TC-05: Format Foto Diizinkan
    |--------------------------------------------------------------------------
    */

    public function test_tc05_user_can_upload_jpg_jpeg_and_webp(): void
    {
        $user = $this->makeUser();

        $formats = ['jpg', 'jpeg', 'webp'];

        $this->browse(function (Browser $browser) use ($user, $formats): void {
            $browser->loginAs($user);

            foreach ($formats as $format) {
                $photo = UploadedFile::fake()->image('profile.'.$format);

                $browser->visit('/profile')
                    ->pause(self::STEP_PAUSE_MS);

                $this->attachPhoto($browser, $photo)
                    ->pause(self::STEP_PAUSE_MS)
                    ->press('Simpan Perubahan')
                    ->waitForText('Profil berhasil diperbarui.')
                    ->pause(self::STEP_PAUSE_MS);

                $path = $user->fresh()->profile_photo_path;

                $this->assertNotNull($path);
                $this->assertNotSame($user->profile_photo_path, $path);
                $user->refresh();
                $this->assertTrue(Storage::disk('public')->exists($path));
            }
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-06: Hapus Foto
    |--------------------------------------------------------------------------
    */

    public function test_tc06_user_can_remove_profile_photo(): void
    {
        $user = $this->makeUser();

        $photoPath = 'profile-photos/remove-'.Str::uuid().'.png';

        Storage::disk('public')->put($photoPath, 'old-photo');

        $user->forceFill([
            'profile_photo_path' => $photoPath,
        ])->save();

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->check('#remove_photo')
                ->pause(self::STEP_PAUSE_MS)
                ->press('Simpan Perubahan')
                ->waitForText('Profil berhasil diperbarui.')
                ->pause(self::STEP_PAUSE_MS)
                ->assertSeeIn('#avatarInitialsText', 'PP')
                ->assertScript(
                    "document.querySelector('#avatarImagePreview').style.display === 'none'",
                    true
                );
        });

        $this->assertNull($user->fresh()->profile_photo_path);
        $this->assertFalse(Storage::disk('public')->exists($photoPath));
    }

    /*
    |--------------------------------------------------------------------------
    | TC-07: Ganti Password
    |--------------------------------------------------------------------------
    */

    public function test_tc07_user_can_change_password(): void
    {
        $user = $this->makeUser();

        $this->browse(function (
            Browser $browser,
            Browser $freshBrowser
        ) use ($user): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->typeSlowly('#current_password', 'PasswordLama123', 60)
                ->typeSlowly('#password', 'Pass1234', 80)
                ->typeSlowly('#password_confirmation', 'Pass1234', 80)
                ->press('Simpan Perubahan')
                ->waitForText('Profil berhasil diperbarui.')
                ->pause(self::STEP_PAUSE_MS);

            // Pastikan password lama tidak dapat digunakan.
            $freshBrowser->visit('/login')
                ->pause(self::STEP_PAUSE_MS)
                ->typeSlowly('login', $user->username, 60)
                ->typeSlowly('password', 'PasswordLama123', 60)
                ->press('button[type="submit"]')
                ->pause(self::STEP_PAUSE_MS)
                ->assertPathIs('/login');

            // Pastikan password baru dapat digunakan.
            $freshBrowser->visit('/login')
                ->pause(self::STEP_PAUSE_MS)
                ->typeSlowly('login', $user->username, 60)
                ->typeSlowly('password', 'Pass1234', 60)
                ->press('button[type="submit"]')
                ->waitForLocation('/dashboard')
                ->pause(self::STEP_PAUSE_MS)
                ->assertPathIs('/dashboard');
        });

        $this->assertTrue(
            Hash::check('Pass1234', $user->fresh()->password)
        );

        $this->assertFalse(
            Hash::check('PasswordLama123', $user->fresh()->password)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | TC-08: Ubah Beberapa Data Sekaligus
    |--------------------------------------------------------------------------
    */

    public function test_tc08_user_can_update_multiple_profile_fields(): void
    {
        $user = $this->makeUser();

        $oldPath = 'profile-photos/multiple-old-'.Str::uuid().'.png';

        Storage::disk('public')->put($oldPath, 'old-photo');

        $user->forceFill([
            'profile_photo_path' => $oldPath,
        ])->save();

        $newEmail = 'multiple-'.Str::uuid().'@safetrack.test';

        $photo = UploadedFile::fake()->image('multiple.png');

        $this->browse(function (Browser $browser) use (
            $user,
            $newEmail,
            $photo
        ): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->clear('#name')
                ->typeSlowly('#name', 'Bedul Baru', 80)
                ->clear('#email')
                ->typeSlowly('#email', $newEmail, 60);

            $this->attachPhoto($browser, $photo)
                ->typeSlowly('#current_password', 'PasswordLama123', 60)
                ->typeSlowly('#password', 'Pass1234', 80)
                ->typeSlowly('#password_confirmation', 'Pass1234', 80)
                ->press('Simpan Perubahan')
                ->waitForText('Profil berhasil diperbarui.')
                ->pause(self::STEP_PAUSE_MS);
        });

        $updatedUser = $user->fresh();

        $this->assertSame('Bedul Baru', $updatedUser->name);
        $this->assertSame($newEmail, $updatedUser->email);
        $this->assertNotNull($updatedUser->profile_photo_path);
        $this->assertTrue(Storage::disk('public')->exists($updatedUser->profile_photo_path));

        $this->assertTrue(
            Hash::check('Pass1234', $updatedUser->password)
        );

        $this->assertFalse(
            Storage::disk('public')->exists($oldPath)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | TC-09: Nama Kosong
    |--------------------------------------------------------------------------
    */

    public function test_tc09_empty_name_is_rejected(): void
    {
        $user = $this->makeUser();

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->clear('#name')
                ->press('Simpan Perubahan')
                ->waitForText('Nama lengkap wajib diisi.');
        });

        $this->assertSame('Pengguna Profil', $user->fresh()->name);
    }

    /*
    |--------------------------------------------------------------------------
    | TC-10: Format Email Salah
    |--------------------------------------------------------------------------
    */

    public function test_tc10_invalid_email_format_is_rejected(): void
    {
        $user = $this->makeUser();

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->clear('#email')
                ->typeSlowly('#email', 'bedul@', 120)
                ->press('Simpan Perubahan')
                ->waitForText('Format alamat email tidak valid.');
        });

        $this->assertSame($user->email, $user->fresh()->email);
    }

    /*
    |--------------------------------------------------------------------------
    | TC-11: Email Sudah Digunakan
    |--------------------------------------------------------------------------
    */

    public function test_tc11_duplicate_email_is_rejected(): void
    {
        $user = $this->makeUser();

        $other = $this->makeUser([
            'email' => 'other-'.Str::uuid().'@safetrack.test',
        ]);

        $this->browse(function (Browser $browser) use (
            $user,
            $other
        ): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->clear('#email')
                ->typeSlowly('#email', $other->email, 60)
                ->press('Simpan Perubahan')
                ->waitForText('Email sudah digunakan.');
        });

        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertSame('Pengguna Profil', $user->fresh()->name);
    }

    /*
    |--------------------------------------------------------------------------
    | TC-12: Format Foto Salah
    |--------------------------------------------------------------------------
    */

    public function test_tc12_invalid_photo_format_is_rejected(): void
    {
        $user = $this->makeUser();

        $oldPath = 'profile-photos/invalid-'.Str::uuid().'.png';

        Storage::disk('public')->put($oldPath, 'old-photo');

        $user->forceFill([
            'profile_photo_path' => $oldPath,
        ])->save();

        $pdf = UploadedFile::fake()->createWithContent('document.pdf', "%PDF-1.4\n%%EOF");

        $this->browse(function (Browser $browser) use (
            $user,
            $pdf
        ): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS);

            $this->attachPhoto($browser, $pdf)
                ->pause(self::STEP_PAUSE_MS)
                ->press('Simpan Perubahan')
                ->waitForText('Foto profil harus berupa gambar.');
        });

        $this->assertSame($oldPath, $user->fresh()->profile_photo_path);
        $this->assertTrue(Storage::disk('public')->exists($oldPath));
    }

    /*
    |--------------------------------------------------------------------------
    | TC-13: Password Baru Terlalu Pendek
    |--------------------------------------------------------------------------
    */

    public function test_tc13_new_password_must_have_at_least_8_characters(): void
    {
        $user = $this->makeUser();

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->typeSlowly('#current_password', 'PasswordLama123', 60)
                ->typeSlowly('#password', 'abc', 120)
                ->typeSlowly('#password_confirmation', 'abc', 120)
                ->press('Simpan Perubahan')
                ->waitForText('Password baru minimal terdiri dari 8 karakter.');
        });

        $this->assertTrue(
            Hash::check('PasswordLama123', $user->fresh()->password)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | TC-14: Konfirmasi Password Tidak Cocok
    |--------------------------------------------------------------------------
    */

    public function test_tc14_password_confirmation_must_match(): void
    {
        $user = $this->makeUser();

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->typeSlowly('#current_password', 'PasswordLama123', 60)
                ->typeSlowly('#password', 'Pass1234', 80)
                ->typeSlowly('#password_confirmation', 'Different1', 80)
                ->press('Simpan Perubahan')
                ->waitForText('Konfirmasi password baru tidak cocok.');
        });

        $this->assertTrue(
            Hash::check('PasswordLama123', $user->fresh()->password)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | TC-15: Sebagian Isian Tidak Valid
    |--------------------------------------------------------------------------
    */

    public function test_tc15_valid_name_and_invalid_email_are_rejected(): void
    {
        $user = $this->makeUser();

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->clear('#name')
                ->typeSlowly('#name', 'Nama Baru', 80)
                ->clear('#email')
                ->typeSlowly('#email', 'bedul@', 120)
                ->press('Simpan Perubahan')
                ->waitForText('Format alamat email tidak valid.');
        });

        // Nama juga tidak boleh berubah karena validasi gagal.
        $this->assertSame('Pengguna Profil', $user->fresh()->name);
        $this->assertSame($user->email, $user->fresh()->email);
    }

    /*
    |--------------------------------------------------------------------------
    | TC-16: Belum Login
    |--------------------------------------------------------------------------
    */

    public function test_tc16_guest_is_redirected_to_login(): void
    {
        $this->browse(function (Browser $browser): void {
            $browser->visit('/profile')
                ->pause(self::STEP_PAUSE_MS)
                ->assertPathIs('/login');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-17: Gangguan Sistem
    |--------------------------------------------------------------------------
    */

    public function test_tc17_system_failure_rolls_back_profile_update(): void
    {
        $user = $this->makeUser();

        $originalName = $user->name;
        $originalEmail = $user->email;

        // Memicu kegagalan ketika AuditLogger mencoba INSERT audit_logs.
        $triggerName = 'profile_audit_fail_'.Str::lower(Str::random(10));

        DB::unprepared("
            CREATE TRIGGER `{$triggerName}`
            BEFORE INSERT ON `audit_logs`
            FOR EACH ROW
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Simulated audit failure'
        ");

        try {
            $this->browse(function (Browser $browser) use ($user): void {
                $browser->loginAs($user)
                    ->visit('/profile')
                    ->pause(self::STEP_PAUSE_MS)
                    ->clear('#name')
                    ->typeSlowly('#name', 'Nama Tidak Tersimpan', 80)
                    ->press('Simpan Perubahan')
                    ->waitForText(
                        'Terjadi kesalahan saat memperbarui profil. Silakan coba lagi.'
                    )
                    ->pause(self::STEP_PAUSE_MS)
                    ->assertDontSee('Simulated audit failure');
            });
        } finally {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$triggerName}`");
        }

        // Perubahan profil harus ikut rollback ketika audit gagal.
        $this->assertSame($originalName, $user->fresh()->name);
        $this->assertSame($originalEmail, $user->fresh()->email);
    }
}
