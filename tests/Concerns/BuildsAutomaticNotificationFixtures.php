<?php

namespace Tests\Concerns;

use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait BuildsAutomaticNotificationFixtures
{
    protected User $reporter;

    protected User $resolver;

    protected User $administrator;

    protected User $secondAdministrator;

    protected User $unrelated;

    protected function prepareNotificationUsers(): void
    {
        Model::withoutEvents(fn () => $this->seed(DemoSeeder::class));
        User::query()->whereIn('role', ['admin', 'super_admin'])->update(['is_active' => false]);
        $this->reporter = User::factory()->create(['role' => 'employee', 'name' => 'Pelapor PBI26']);
        $this->resolver = User::factory()->create(['role' => 'employee', 'name' => 'Penyelesai PBI26']);
        $this->administrator = User::factory()->create(['role' => 'admin', 'name' => 'Admin PBI26']);
        $this->secondAdministrator = User::where('role', 'super_admin')->sole();
        $this->secondAdministrator->update(['is_active' => true, 'name' => 'Admin Kedua PBI26']);
        $this->unrelated = User::factory()->create(['role' => 'employee', 'name' => 'Karyawan Lain PBI26']);
        DB::table('notifications')->delete();
    }

    protected function notificationReport(): HazardReport
    {
        return HazardReport::withoutEvents(fn () => HazardReport::factory()->open()->create([
            'reporter_id' => $this->reporter->id,
            'title' => 'Laporan PBI26 '.Str::uuid(),
            'location' => 'Area Produksi A',
            'description' => 'Ditemukan kondisi tidak aman pada peralatan kerja di area produksi.',
            'immediate_action' => 'Memasang garis pembatas sementara di sekitar area.',
        ]));
    }

    protected function notificationResolution(HazardReport $report): HazardResolution
    {
        return HazardResolution::withoutEvents(fn () => $report->resolutions()->create([
            'submitted_by' => $this->resolver->id,
            'department_id' => $this->resolver->department_id,
            'status' => HazardResolution::STATUS_PENDING,
            'client_request_id' => (string) Str::uuid(),
            'description' => '',
            'submitted_at' => now(),
        ]));
    }

    /** @return array<string, mixed> */
    protected function notificationReportPayload(): array
    {
        $categoryId = DB::table('kategori_temuan')->value('id');

        return [
            'client_request_id' => (string) Str::uuid(),
            'title' => 'Bahaya PBI26 '.Str::uuid(),
            'location' => 'Area Produksi A',
            'description' => 'Kabel rusak memerlukan perbaikan.',
            'immediate_action' => 'Memasang pembatas.',
            'risk_level' => 'medium',
            'category_id' => $categoryId,
            'reporter_department_id' => $this->reporter->department_id,
            'repair_department_id' => $this->resolver->department_id,
            'photos' => [UploadedFile::fake()->image('temuan.jpg')],
        ];
    }

    protected function failNotificationInsert(): void
    {
        DB::unprepared("CREATE TRIGGER pbi26_fail_notification BEFORE INSERT ON notifications FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PBI26 controlled notification failure'");
    }

    protected function failSourceAudit(): void
    {
        DB::unprepared("CREATE TRIGGER pbi26_fail_source BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PBI26 controlled source rollback'");
    }

    protected function removeNotificationFailureTriggers(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS pbi26_fail_notification');
        DB::unprepared('DROP TRIGGER IF EXISTS pbi26_fail_source');
    }

    /** @param list<int> $recipientIds */
    protected function assertGeneratedNotifications(string $type, int $entityId, array $recipientIds, string $messagePart): void
    {
        $notifications = DB::table('notifications')->where('type', $type)->get()
            ->filter(fn ($row) => json_decode($row->data, true)['related_entity_id'] === $entityId);
        $actual = $notifications->pluck('notifiable_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        sort($recipientIds);
        $this->assertSame($recipientIds, $actual);

        foreach ($notifications as $notification) {
            $data = json_decode($notification->data, true);
            $this->assertSame((new User)->getMorphClass(), $notification->notifiable_type);
            $this->assertSame($type, $data['notification_type']);
            $this->assertNotEmpty($data['title']);
            $this->assertStringContainsString($messagePart, $data['message']);
            $this->assertNotEmpty($data['url']);
            $this->assertNotNull($notification->created_at);
            $this->assertTrue(now()->diffInSeconds($notification->created_at, true) < 60);
            $this->assertNull($notification->read_at);
        }
    }
}
