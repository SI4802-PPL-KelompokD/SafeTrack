<?php

namespace Tests\Browser;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

class Pbi27NotificationBrowserTest extends DuskTestCase
{
    use DatabaseTruncation;

    private User $admin;

    private User $karyawan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\DemoSeeder::class);

        $this->admin = User::where('username', 'admin')->firstOrFail();
        $this->karyawan = User::where('username', 'karyawan')->firstOrFail();
    }

    /**
     * Membuat notifikasi untuk user.
     */
    private function createNotification(
        User $user,
        string $title,
        string $message,
        ?string $createdAt = null
    ): DatabaseNotification {
        $createdAt = $createdAt ?? now()->toDateTimeString();

        return $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\Contoh',
            'data' => [
                'title' => $title,
                'message' => $message,
            ],
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    /**
     * Memberikan jeda antaraksi browser.
     */
    private function slow(Browser $browser): Browser
    {
        return $browser->pause((int) env('DUSK_SLOWMO', 700));
    }

    /**
     * Login melalui halaman login aplikasi.
     */
    private function loginAs(Browser $browser, string $username): void
    {
        $browser->visit('/login')
            ->waitFor('input[name="login"]')
            ->type('login', $username)
            ->type('password', 'DemoOnly!2026')
            ->click('#btnSubmitLogin')
            ->waitForLocation('/dashboard');
    }

    /**
     * Mengirim request menggunakan form HTML melalui JavaScript.
     *
     * Form menggunakan POST dengan method spoofing Laravel.
     * Token CSRF diambil dari meta tag atau input halaman.
     */
    private function submitRequestWithForm(
        Browser $browser,
        string $method,
        string $action,
        array $fields = []
    ): void {
        $browser->driver->executeScript(
            <<<'JS'
                const method = arguments[0];
                const action = arguments[1];
                const fields = arguments[2];

                const token =
                    document.querySelector('meta[name="csrf-token"]')?.content
                    || document.querySelector('input[name="_token"]')?.value;

                const form = document.createElement('form');
                form.method = 'POST';
                form.action = action;

                const addInput = (name, value) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = value;
                    form.appendChild(input);
                };

                if (token) {
                    addInput('_token', token);
                }

                addInput('_method', method);

                Object.entries(fields).forEach(([name, value]) => {
                    addInput(name, value);
                });

                document.body.appendChild(form);
                form.submit();
            JS,
            [$method, $action, (object) $fields]
        );
    }

    /**
     * TC-01: Karyawan dapat melihat tiga notifikasi
     * dengan urutan dari yang terbaru.
     */
    public function test_tc01_employee_can_see_notifications_ordered_by_latest(): void
    {
        $first = $this->createNotification(
            $this->karyawan,
            'Notifikasi Pertama',
            'Pesan notifikasi pertama.',
            now()->subDays(3)->toDateTimeString()
        );

        $second = $this->createNotification(
            $this->karyawan,
            'Notifikasi Kedua',
            'Pesan notifikasi kedua.',
            now()->subDays(2)->toDateTimeString()
        );

        $third = $this->createNotification(
            $this->karyawan,
            'Notifikasi Ketiga',
            'Pesan notifikasi ketiga.',
            now()->subDay()->toDateTimeString()
        );

        $this->browse(function (Browser $browser) use ($first, $second, $third) {
            $this->loginAs($browser, 'karyawan');

            $browser->visit('/notifikasi')
                ->waitFor('@notification-'.$third->id)
                ->assertSeeIn('@notification-'.$first->id, 'Notifikasi Pertama')
                ->assertSeeIn('@notification-'.$second->id, 'Notifikasi Kedua')
                ->assertSeeIn('@notification-'.$third->id, 'Notifikasi Ketiga');

            $titles = $browser->driver->executeScript(
                <<<'JS'
                    return Array.from(
                        document.querySelectorAll(
                            '[dusk^="notification-"]:not([dusk="notification-count"])'
                        )
                    ).map(element => {
                        const title = element.querySelector('a, strong');

                        return title ? title.textContent.trim() : null;
                    }).filter(Boolean);
                JS
            );

            $this->assertSame([
                'Notifikasi Ketiga',
                'Notifikasi Kedua',
                'Notifikasi Pertama',
            ], $titles);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-02: Admin dapat melihat notifikasi miliknya sendiri.
     */
    public function test_tc02_admin_can_see_own_notifications(): void
    {
        $first = $this->createNotification(
            $this->admin,
            'Notifikasi Admin Pertama',
            'Pesan notifikasi admin pertama.'
        );

        $second = $this->createNotification(
            $this->admin,
            'Notifikasi Admin Kedua',
            'Pesan notifikasi admin kedua.',
            now()->addSecond()->toDateTimeString()
        );

        $this->browse(function (Browser $browser) use ($first, $second) {
            $this->loginAs($browser, 'admin');

            $browser->visit('/notifikasi')
                ->waitFor('@notification-'.$second->id)
                ->assertSeeIn('@notification-'.$first->id, 'Notifikasi Admin Pertama')
                ->assertSeeIn('@notification-'.$second->id, 'Notifikasi Admin Kedua');

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-03: Jumlah notifikasi belum dibaca tampil di sidebar.
     */
    public function test_tc03_employee_can_see_unread_notification_count_on_dashboard(): void
    {
        $this->createNotification(
            $this->karyawan,
            'Notifikasi Satu',
            'Pesan satu.'
        );

        $this->createNotification(
            $this->karyawan,
            'Notifikasi Dua',
            'Pesan dua.'
        );

        $this->createNotification(
            $this->karyawan,
            'Notifikasi Tiga',
            'Pesan tiga.'
        );

        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'karyawan');

            $browser->waitFor('@notification-count')
                ->assertVisible('@notification-count')
                ->assertSeeIn('@notification-count', '3');

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-04: Karyawan dapat menandai satu notifikasi sebagai dibaca.
     */
    public function test_tc04_employee_can_mark_one_notification_as_read(): void
    {
        $notification = $this->createNotification(
            $this->karyawan,
            'Notifikasi Satu',
            'Pesan satu.'
        );

        $this->createNotification(
            $this->karyawan,
            'Notifikasi Dua',
            'Pesan dua.'
        );

        $this->createNotification(
            $this->karyawan,
            'Notifikasi Tiga',
            'Pesan tiga.'
        );

        $this->browse(function (Browser $browser) use ($notification) {
            $this->loginAs($browser, 'karyawan');

            $browser->visit('/notifikasi')
                ->waitFor('@mark-read-'.$notification->id)
                ->click('@mark-read-'.$notification->id)
                ->waitForText('Notifikasi ditandai sudah dibaca.')
                ->assertSee('Notifikasi ditandai sudah dibaca.')
                ->assertMissing('@mark-read-'.$notification->id)
                ->assertSeeIn('@notification-count', '2');

            $this->assertNotNull($notification->fresh()->read_at);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-05: Karyawan dapat menandai semua notifikasinya sebagai dibaca.
     */
    public function test_tc05_employee_can_mark_all_notifications_as_read(): void
    {
        $this->createNotification(
            $this->karyawan,
            'Notifikasi Karyawan Satu',
            'Pesan satu.'
        );

        $this->createNotification(
            $this->karyawan,
            'Notifikasi Karyawan Dua',
            'Pesan dua.'
        );

        $this->createNotification(
            $this->karyawan,
            'Notifikasi Karyawan Tiga',
            'Pesan tiga.'
        );

        $adminNotification = $this->createNotification(
            $this->admin,
            'Notifikasi Admin',
            'Pesan khusus admin.'
        );

        $this->browse(function (Browser $browser) use ($adminNotification) {
            $this->loginAs($browser, 'karyawan');

            $browser->visit('/notifikasi')
                ->waitFor('@mark-all-read')
                ->click('@mark-all-read')
                ->waitForText('Semua notifikasi ditandai sudah dibaca.')
                ->assertSee('Semua notifikasi ditandai sudah dibaca.')
                ->assertMissing('@notification-count');

            $this->assertEquals(
                0,
                $this->karyawan->unreadNotifications()->count()
            );

            $this->assertNull($adminNotification->fresh()->read_at);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-06: Halaman menampilkan kondisi kosong jika tidak ada notifikasi.
     */
    public function test_tc06_employee_without_notifications_sees_empty_state(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'karyawan');

            $browser->visit('/notifikasi')
                ->waitForText('Belum ada notifikasi.')
                ->assertSee('Belum ada notifikasi.')
                ->assertDisabled('@mark-all-read');

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-07: Karyawan tidak dapat melihat notifikasi milik admin.
     */
    public function test_tc07_employee_cannot_see_admin_notifications(): void
    {
        $this->createNotification(
            $this->admin,
            'Notifikasi Rahasia Admin',
            'Pesan khusus admin.'
        );

        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'karyawan');

            $browser->visit('/notifikasi')
                ->assertDontSee('Notifikasi Rahasia Admin')
                ->assertDontSee('Pesan khusus admin.');

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-08: Karyawan tidak dapat menandai notifikasi milik admin.
     */
    public function test_tc08_employee_cannot_mark_admin_notification_as_read(): void
    {
        $notification = $this->createNotification(
            $this->admin,
            'Notifikasi Admin',
            'Pesan khusus admin.'
        );

        $this->browse(function (Browser $browser) use ($notification) {
            $this->loginAs($browser, 'karyawan');

            $browser->visit('/notifikasi');

            $this->submitRequestWithForm(
                $browser,
                'PATCH',
                '/notifikasi/'.$notification->id.'/baca'
            );

            $browser->waitForText('403')
                ->assertSee('403');

            $this->assertNull($notification->fresh()->read_at);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-09: UUID notifikasi yang tidak ditemukan menghasilkan 404.
     */
    public function test_tc09_marking_nonexistent_notification_returns_404(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'karyawan');

            $browser->visit('/notifikasi');

            $this->submitRequestWithForm(
                $browser,
                'PATCH',
                '/notifikasi/'.Str::uuid().'/baca'
            );

            $browser->waitForText('404')
                ->assertSee('404');

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-10: Guest diarahkan ke halaman login saat membuka notifikasi.
     */
    public function test_tc10_guest_is_redirected_to_login(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->visit('/notifikasi')
                ->waitForLocation('/login')
                ->assertPathIs('/login');

            $this->evidence($this->slow($browser));
        });
    }
}
