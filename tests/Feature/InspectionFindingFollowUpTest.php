<?php

namespace Tests\Feature;

use App\Models\DailyInspection;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsInspectionFixtures;
use Tests\TestCase;

class InspectionFindingFollowUpTest extends TestCase
{
    use BuildsInspectionFixtures;
    use RefreshDatabase;

    private const ACTION = 'Material sudah dipindahkan dan jalur evakuasi sudah bebas hambatan.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(DemoSeeder::class);
        Storage::fake('local');
    }

    private function tinyJpeg(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=')
        );
    }

    private function tinyPng(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==')
        );
    }

    /**
     * @param  array{status?: string, findingStatus?: string, withPhotos?: bool}  $options
     * @return array{0: DailyInspection, 1: Collection}
     */
    private function pitInspection(array $options = ['status' => 'reviewed', 'findingStatus' => 'in_progress']): array
    {
        $inspection = $this->createInspection(
            'PIT/Front Loading',
            (int) $this->userByUsername('karyawan')->department_id,
            ['yes', 'no', 'no'],
            $options
        );

        return [$inspection, $this->findingsOf($inspection)];
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(string $photoName = 'bukti_jalur_evakuasi.jpg'): array
    {
        return ['photo' => $this->tinyJpeg($photoName), 'corrective_action' => self::ACTION];
    }

    public function test_pic_sees_only_in_progress_findings_of_own_department(): void
    {
        [, $findings] = $this->pitInspection();
        $this->createInspection('Disposal', $this->maintenanceDepartmentId(), ['yes', 'no', 'yes'], ['status' => 'reviewed', 'findingStatus' => 'in_progress']);

        $response = $this->actingAs($this->userByUsername('karyawan'))
            ->get(route('daily-inspections.index'))
            ->assertOk()
            ->assertSee('Tindak lanjut untuk saya')
            ->assertSee('Apakah jalur evakuasi bebas hambatan?');

        foreach ($findings as $finding) {
            $response->assertSee('data-finding-id="'.$finding->id.'"', false);
        }

        $this->assertCount(2, $response->viewData('assignedFindings'));
    }

    public function test_open_findings_are_not_listed_until_reviewed(): void
    {
        $this->pitInspection(['findingStatus' => 'open']);

        $this->actingAs($this->userByUsername('karyawan'))
            ->get(route('daily-inspections.index'))
            ->assertOk()
            ->assertSee('Tidak ada temuan yang menunggu tindakan Anda.');
    }

    public function test_pic_without_findings_sees_empty_message_and_admin_has_no_panel(): void
    {
        $this->pitInspection();

        $this->actingAs($this->userByUsername('hse'))
            ->get(route('daily-inspections.index'))
            ->assertOk()
            ->assertSee('Tidak ada temuan yang menunggu tindakan Anda.');

        $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index'))
            ->assertOk()
            ->assertDontSee('Tindak lanjut untuk saya');
    }

    public function test_pic_can_follow_up_finding_with_photo_and_description(): void
    {
        [$inspection, $findings] = $this->pitInspection();
        $finding = $findings->first();
        $pic = $this->userByUsername('karyawan');

        $this->actingAs($pic)
            ->post(route('daily-inspections.findings.follow-up', [$inspection, $finding]), $this->validPayload())
            ->assertRedirect(route('daily-inspections.index'))
            ->assertSessionHas('success', 'Tindak lanjut temuan berhasil disimpan. Status temuan menjadi Selesai.');

        $finding = $finding->fresh();
        $this->assertSame('closed', $finding->status);
        $this->assertSame(self::ACTION, $finding->corrective_action);
        $this->assertSame($pic->id, (int) $finding->pic_id);
        $this->assertSame($pic->id, (int) $finding->closed_by);
        $this->assertNotNull($finding->closed_at);
        $this->assertSame('reviewed', $inspection->fresh()->status);

        $photo = DB::table('finding_photos')->where('inspection_finding_id', $finding->id)->first();
        $this->assertNotNull($photo);
        $this->assertSame('bukti_jalur_evakuasi.jpg', $photo->original_name);
        Storage::disk('local')->assertExists($photo->path);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $pic->id,
            'action' => 'ubah',
            'entity_type' => 'inspection_finding',
            'entity_id' => $finding->id,
        ]);
    }

    public function test_last_finding_closes_the_inspection_automatically(): void
    {
        [$inspection, $findings] = $this->pitInspection();
        $pic = $this->userByUsername('karyawan');

        $this->actingAs($pic)->post(route('daily-inspections.findings.follow-up', [$inspection, $findings->first()]), $this->validPayload());
        $this->actingAs($pic)
            ->post(route('daily-inspections.findings.follow-up', [$inspection, $findings->last()]), $this->validPayload('bukti_apd.jpg'))
            ->assertSessionHas('success', 'Tindak lanjut temuan berhasil disimpan. Status temuan menjadi Selesai. Seluruh temuan selesai, status inspeksi menjadi Selesai.');

        $this->assertSame('closed', $inspection->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'daily_inspection', 'entity_id' => $inspection->id]);
    }

    public function test_follow_up_requires_photo(): void
    {
        [$inspection, $findings] = $this->pitInspection();

        $this->actingAs($this->userByUsername('karyawan'))
            ->post(route('daily-inspections.findings.follow-up', [$inspection, $findings->last()]), ['corrective_action' => self::ACTION])
            ->assertSessionHasErrors(['photo' => 'Foto penyelesaian wajib diunggah.']);

        $this->assertSame('in_progress', $findings->last()->fresh()->status);
        $this->assertDatabaseCount('finding_photos', 0);
    }

    public function test_follow_up_rejects_wrong_format_and_oversized_photo(): void
    {
        [$inspection, $findings] = $this->pitInspection();
        $finding = $findings->last();
        $pic = $this->userByUsername('karyawan');

        $this->actingAs($pic)
            ->post(route('daily-inspections.findings.follow-up', [$inspection, $finding]), [
                'photo' => UploadedFile::fake()->create('bukti.pdf', 200, 'application/pdf'),
                'corrective_action' => self::ACTION,
            ])
            ->assertSessionHasErrors(['photo' => 'Foto harus berformat JPG, PNG, atau WebP.']);

        $this->actingAs($pic)
            ->post(route('daily-inspections.findings.follow-up', [$inspection, $finding]), [
                'photo' => $this->tinyPng('besar.png')->size(3072),
                'corrective_action' => self::ACTION,
            ])
            ->assertSessionHasErrors(['photo' => 'Ukuran foto maksimal 2 MB.']);

        $this->assertSame('in_progress', $finding->fresh()->status);
        $this->assertDatabaseCount('finding_photos', 0);
    }

    public function test_follow_up_validates_description(): void
    {
        [$inspection, $findings] = $this->pitInspection();
        $finding = $findings->last();
        $pic = $this->userByUsername('karyawan');

        $this->actingAs($pic)
            ->post(route('daily-inspections.findings.follow-up', [$inspection, $finding]), [
                'photo' => $this->tinyJpeg('bukti.jpg'),
                'corrective_action' => '',
            ])
            ->assertSessionHasErrors(['corrective_action' => 'Keterangan penyelesaian wajib diisi.']);

        $this->actingAs($pic)
            ->post(route('daily-inspections.findings.follow-up', [$inspection, $finding]), [
                'photo' => $this->tinyJpeg('bukti.jpg'),
                'corrective_action' => 'Sudah',
            ])
            ->assertSessionHasErrors(['corrective_action' => 'Keterangan penyelesaian minimal 10 karakter.']);

        $this->assertSame('in_progress', $finding->fresh()->status);
    }

    public function test_other_department_and_admin_cannot_follow_up(): void
    {
        [$inspection, $findings] = $this->pitInspection();
        $finding = $findings->first();

        foreach (['hse', 'admin'] as $username) {
            $this->actingAs($this->userByUsername($username))
                ->post(route('daily-inspections.findings.follow-up', [$inspection, $finding]), $this->validPayload())
                ->assertForbidden();
        }

        $this->assertSame('in_progress', $finding->fresh()->status);
        $this->assertDatabaseCount('finding_photos', 0);
    }

    public function test_finding_must_belong_to_the_inspection_in_the_url(): void
    {
        [, $findings] = $this->pitInspection();
        $other = $this->createInspection('Jalan', (int) $this->userByUsername('karyawan')->department_id, ['yes', 'yes', 'yes']);

        $this->actingAs($this->userByUsername('karyawan'))
            ->post(route('daily-inspections.findings.follow-up', [$other, $findings->first()]), $this->validPayload())
            ->assertForbidden();

        $this->assertSame('in_progress', $findings->first()->fresh()->status);
    }

    public function test_open_finding_cannot_be_followed_up_before_review(): void
    {
        [$inspection, $findings] = $this->pitInspection(['findingStatus' => 'open']);

        $this->actingAs($this->userByUsername('karyawan'))
            ->post(route('daily-inspections.findings.follow-up', [$inspection, $findings->first()]), $this->validPayload())
            ->assertSessionHas('error', 'Temuan ini belum ditugaskan. Silakan tunggu review Admin.');

        $this->assertSame('open', $findings->first()->fresh()->status);
        $this->assertDatabaseCount('finding_photos', 0);
    }

    public function test_closed_finding_cannot_be_followed_up_again(): void
    {
        [$inspection, $findings] = $this->pitInspection();
        $finding = $findings->first();
        $pic = $this->userByUsername('karyawan');

        $this->actingAs($pic)->post(route('daily-inspections.findings.follow-up', [$inspection, $finding]), $this->validPayload());

        $this->actingAs($pic)
            ->post(route('daily-inspections.findings.follow-up', [$inspection, $finding]), [
                'photo' => $this->tinyJpeg('baru.jpg'),
                'corrective_action' => 'Keterangan baru yang tidak boleh menimpa data lama.',
            ])
            ->assertSessionHas('error', 'Temuan ini sudah selesai dan tidak dapat ditindaklanjuti lagi.');

        $this->assertSame(self::ACTION, $finding->fresh()->corrective_action);
        $this->assertDatabaseCount('finding_photos', 1);
    }

    public function test_guest_cannot_follow_up(): void
    {
        [$inspection, $findings] = $this->pitInspection();

        $this->post(route('daily-inspections.findings.follow-up', [$inspection, $findings->first()]), $this->validPayload())
            ->assertRedirect(route('login'));
    }
}
