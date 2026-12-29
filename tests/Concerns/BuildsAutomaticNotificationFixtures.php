<?php

namespace Tests\Concerns;

use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

trait BuildsAutomaticNotificationFixtures
{
    protected const NOTIFICATION_TEST_PASSWORD = 'TestingOnly!2026';

    protected User $reporter;

    protected User $resolver;

    protected User $administrator;

    protected User $secondAdministrator;

    protected User $unrelated;

    protected function prepareNotificationUsers(): void
    {
        Model::withoutEvents(fn () => $this->seed(DemoSeeder::class));
        User::query()->whereIn('role', ['admin', 'super_admin'])->update(['is_active' => false]);
        $this->reporter = User::factory()->create(['role' => 'employee', 'name' => 'Budi Santoso', 'username' => 'budi.santoso', 'password' => self::NOTIFICATION_TEST_PASSWORD]);
        $this->resolver = User::factory()->create(['role' => 'employee', 'name' => 'Rina Wijaya', 'username' => 'rina.wijaya', 'password' => self::NOTIFICATION_TEST_PASSWORD]);
        $this->administrator = User::factory()->create(['role' => 'admin', 'name' => 'Dewi Lestari', 'username' => 'dewi.lestari', 'password' => self::NOTIFICATION_TEST_PASSWORD]);
        $this->secondAdministrator = User::where('role', 'super_admin')->sole();
        $this->secondAdministrator->update(['is_active' => true, 'name' => 'Arif Pratama', 'username' => 'arif.pratama', 'password' => Hash::make(self::NOTIFICATION_TEST_PASSWORD)]);
        $this->unrelated = User::factory()->create(['role' => 'employee', 'name' => 'Tono Saputra', 'username' => 'tono.saputra', 'password' => self::NOTIFICATION_TEST_PASSWORD]);
        foreach ([$this->reporter, $this->resolver, $this->administrator, $this->secondAdministrator, $this->unrelated] as $user) {
            $user->employeeRegistry->forceFill(['full_name' => $user->name])->save();
        }
        DB::table('notifications')->delete();
    }

    protected function notificationReport(): HazardReport
    {
        return HazardReport::withoutEvents(fn () => HazardReport::factory()->open()->create([
            'reporter_id' => $this->reporter->id,
            'title' => 'Pelindung mesin pemotong terlepas',
            'location' => 'Bengkel Fabrikasi, meja pemotongan baja',
            'description' => 'Pelindung pisau mesin pemotong terlepas sehingga operator berisiko terkena serpihan baja.',
            'immediate_action' => 'Menghentikan penggunaan mesin dan memasang tanda larangan operasi.',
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
            'title' => 'Kabel listrik terkelupas di jalur produksi',
            'location' => 'Gedung Produksi A, dekat panel konveyor',
            'description' => 'Lapisan kabel listrik terkelupas di jalur operator dan berisiko menyebabkan sengatan listrik.',
            'immediate_action' => 'Mengisolasi sumber listrik dan memasang pembatas di sekitar kabel.',
            'risk_level' => 'medium',
            'category_id' => $categoryId,
            'reporter_department_id' => $this->reporter->department_id,
            'repair_department_id' => $this->resolver->department_id,
            'photos' => [UploadedFile::fake()->image('temuan.jpg')],
        ];
    }

    protected function failNotificationInsert(): void
    {
        $table = DB::connection()->getQueryGrammar()->wrapTable('notifications');
        DB::unprepared("CREATE TRIGGER pbi26_fail_notification BEFORE INSERT ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PBI26 controlled notification failure'");
    }

    protected function failSourceAudit(): void
    {
        $table = DB::connection()->getQueryGrammar()->wrapTable('audit_logs');
        DB::unprepared("CREATE TRIGGER pbi26_fail_source BEFORE INSERT ON {$table} FOR EACH ROW BEGIN IF NEW.entity_type = 'hazard_report' AND NEW.action = 'hazard.create' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PBI26 controlled source rollback'; END IF; END");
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
