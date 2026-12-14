<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $karyawan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(\Database\Seeders\DemoSeeder::class);

        $this->admin = User::where('username', 'admin')->firstOrFail();
        $this->karyawan = User::where('username', 'karyawan')->firstOrFail();
    }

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

    public function test_tc01_employee_can_see_notifications_ordered_by_latest(): void
    {
        $this->createNotification(
            $this->karyawan,
            'Notifikasi Pertama',
            'Pesan notifikasi pertama.',
            now()->subDays(3)->toDateTimeString()
        );

        $this->createNotification(
            $this->karyawan,
            'Notifikasi Kedua',
            'Pesan notifikasi kedua.',
            now()->subDays(2)->toDateTimeString()
        );

        $this->createNotification(
            $this->karyawan,
            'Notifikasi Ketiga',
            'Pesan notifikasi ketiga.',
            now()->subDay()->toDateTimeString()
        );

        $this->actingAs($this->karyawan)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Notifikasi Pertama')
            ->assertSee('Notifikasi Kedua')
            ->assertSee('Notifikasi Ketiga')
            ->assertSeeInOrder([
                'Notifikasi Ketiga',
                'Notifikasi Kedua',
                'Notifikasi Pertama',
            ]);
    }

    public function test_tc02_admin_can_see_own_notifications(): void
    {
        $this->createNotification(
            $this->admin,
            'Notifikasi Admin Pertama',
            'Pesan notifikasi admin pertama.'
        );

        $this->createNotification(
            $this->admin,
            'Notifikasi Admin Kedua',
            'Pesan notifikasi admin kedua.',
            now()->addSecond()->toDateTimeString()
        );

        $this->actingAs($this->admin)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Notifikasi Admin Pertama')
            ->assertSee('Notifikasi Admin Kedua');
    }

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

        $this->actingAs($this->karyawan)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSeeInOrder([
                'dusk="notification-count"',
                '3',
                '</span>',
            ], false);
    }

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

        $this->actingAs($this->karyawan)
            ->patch(route('notifications.read', $notification->id))
            ->assertRedirect()
            ->assertSessionHas(
                'success',
                'Notifikasi ditandai sudah dibaca.'
            );

        $notification->refresh();

        $this->assertNotNull($notification->read_at);
        $this->assertEquals(
            2,
            $this->karyawan->unreadNotifications()->count()
        );
    }

    public function test_tc05_employee_can_mark_all_own_notifications_as_read(): void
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
            'Pesan admin.'
        );

        $this->actingAs($this->karyawan)
            ->patch(route('notifications.read-all'))
            ->assertRedirect()
            ->assertSessionHas(
                'success',
                'Semua notifikasi ditandai sudah dibaca.'
            );

        $this->assertEquals(
            0,
            $this->karyawan->unreadNotifications()->count()
        );

        $this->assertNull($adminNotification->fresh()->read_at);
    }

    public function test_tc06_employee_without_notifications_sees_empty_state(): void
    {
        $this->actingAs($this->karyawan)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Belum ada notifikasi.')
            ->assertSee('dusk="mark-all-read"', false)
            ->assertSee('disabled', false);
    }

    public function test_tc07_employee_cannot_see_admin_notifications(): void
    {
        $this->createNotification(
            $this->admin,
            'Notifikasi Rahasia Admin',
            'Pesan khusus admin.'
        );

        $this->actingAs($this->karyawan)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertDontSee('Notifikasi Rahasia Admin')
            ->assertDontSee('Pesan khusus admin.');
    }

    public function test_tc08_employee_cannot_mark_admin_notification_as_read(): void
    {
        $notification = $this->createNotification(
            $this->admin,
            'Notifikasi Admin',
            'Pesan khusus admin.'
        );

        $this->actingAs($this->karyawan)
            ->patch(route('notifications.read', $notification->id))
            ->assertForbidden();

        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_tc09_marking_nonexistent_notification_returns_404(): void
    {
        $this->actingAs($this->karyawan)
            ->patch(route('notifications.read', (string) Str::uuid()))
            ->assertNotFound();
    }

    public function test_tc10_guest_is_redirected_to_login(): void
    {
        $this->get(route('notifications.index'))
            ->assertRedirect(route('login'));
    }
}