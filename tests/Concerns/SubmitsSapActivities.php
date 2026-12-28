<?php

namespace Tests\Concerns;

use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\InspectionQuestion;
use App\Models\SafetyTalk;
use App\Models\SapEntry;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Database\Seeders\Pbi21Pbi22SafetyTalkSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Setup teknis ST-27/ST-28 melalui HTTP Laravel, memakai kontrak formulir PBI sumber. */
trait SubmitsSapActivities
{
    private const TALK_TOPIC = 'Penggunaan APD sebelum memasuki area kerja';

    private const TALK_CONTENT = 'Pembahasan prosedur keselamatan kerja, APD wajib, dan jalur evakuasi area kerja.';

    private const ACCEPT_REASON = 'Bukti perbaikan sesuai dengan temuan.';

    private const REJECT_REASON = 'Bukti belum menunjukkan perbaikan yang sesuai.';

    private function sapHazardCategory(): HazardCategory
    {
        return HazardCategory::where('name', 'Kondisi Tidak Aman')->where('is_active', true)->sole();
    }

    private function trackSapUpload(string $path): void
    {
        $disk = Storage::disk('local');
        $this->beforeApplicationDestroyed(static function () use ($disk, $path): void {
            $disk->delete($path);
        });
        $this->assertTrue($disk->exists($path));
    }

    private function openReportThroughForm(User $employee, User $verifier, int $number = 1): HazardReport
    {
        $id = (string) Str::uuid();
        $category = $this->sapHazardCategory();
        $this->actingAs($employee)->post(route('hazards.store'), [
            'client_request_id' => $id,
            'title' => $number === 1 ? 'Kabel terkelupas di area produksi' : 'Pemeriksaan jalur evakuasi blok '.$number,
            'category_id' => $category->id,
            'risk_level' => 'medium',
            'location' => $number === 1 ? 'Gedung A lantai 1' : 'Area produksi blok '.$number,
            'description' => $number === 1 ? 'Kabel mesin press terkelupas dekat jalur pejalan kaki.' : 'Material menutup akses ke jalur evakuasi.',
            'immediate_action' => $number === 1 ? 'Memasang garis pembatas.' : 'Pasang rambu dan pindahkan material.',
            'photos' => [UploadedFile::fake()->image('rak-rusak.jpg')],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $report = HazardReport::where('client_request_id', $id)->sole();
        $this->assertSame($category->id, $report->category_id);
        $this->trackSapUpload($report->photos()->sole()->path);
        $this->assertSame(HazardReport::STATUS_PENDING, $report->status);
        $this->assertSame($employee->id, $report->reporter_id);
        $this->assertDatabaseMissing('pencapaian', ['activity' => SapCalculationService::ACTIVITY_HAZARD, 'source_id' => $report->id]);
        $this->actingAs($verifier)->patch(route('hazards.status.update', $report), [
            'status' => HazardReport::STATUS_OPEN,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(HazardReport::STATUS_OPEN, $report->refresh()->status);
        $this->assertSame($verifier->id, $report->verified_by);
        $this->assertNotNull($report->verified_at);
        $this->assertSame($verifier->id, $report->histories()->where('to_status', HazardReport::STATUS_OPEN)->sole()->actor_id);

        return $report;
    }

    private function submitRepair(HazardReport $report, User $employee, string $filename): HazardResolution
    {
        $this->assertNotSame($report->reporter_id, $employee->id);
        $id = (string) Str::uuid();
        $this->actingAs($employee)->post(route('hazards.resolutions.store', $report), [
            'department_id' => $employee->department_id,
            'client_request_id' => $id, 'photo' => UploadedFile::fake()->image($filename, 240, 160),
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', 'Pengajuan berhasil dikirim.');
        $submission = $report->resolutions()->where('client_request_id', $id)->sole();
        $this->assertPendingRepair($submission, $employee);

        return $submission;
    }

    private function assertPendingRepair(HazardResolution $submission, User $employee): void
    {
        $photo = $submission->photos()->sole();
        $this->trackSapUpload($photo->path);
        $this->assertSame($employee->id, $photo->uploaded_by);
        $this->assertSame($employee->id, $submission->submitted_by);
        $this->assertSame($employee->department_id, $submission->department_id);
        $this->assertSame(HazardResolution::STATUS_PENDING, $submission->status);
        $this->assertNull($submission->reviewed_at);
        $this->assertFalse($employee->can('submitResolution', $submission->report));
        $this->assertDatabaseMissing('pencapaian', ['source_id' => $submission->id, 'activity' => SapCalculationService::ACTIVITY_RESOLUTION]);
    }

    private function reviewRepair(HazardResolution $submission, User $verifier, bool $valid): void
    {
        $this->actingAs($verifier)->patch(route('hazards.resolutions.verify', [$submission->report, $submission]), [
            'decision' => $valid ? HazardResolution::STATUS_ACCEPTED : HazardResolution::STATUS_REJECTED,
            'review_notes' => $valid ? self::ACCEPT_REASON : self::REJECT_REASON,
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', 'Hasil verifikasi penyelesaian berhasil disimpan.');
        $this->assertRepairDecision($submission, $verifier, $valid);
    }

    private function assertRepairDecision(HazardResolution $submission, User $verifier, bool $valid): void
    {
        $submission->refresh();
        $this->assertSame($valid ? HazardResolution::STATUS_ACCEPTED : HazardResolution::STATUS_REJECTED, $submission->status);
        $this->assertSame($valid ? self::ACCEPT_REASON : self::REJECT_REASON, $submission->review_notes);
        $this->assertSame($verifier->id, $submission->reviewed_by);
        $this->assertNotNull($submission->reviewed_at);
        $this->assertSame(HazardReport::STATUS_OPEN, $submission->report->status);
        $this->assertNotSame($submission->report->reporter_id, $submission->submitted_by);
        $entries = SapEntry::where('activity', SapCalculationService::ACTIVITY_RESOLUTION)->where('source_id', $submission->id);
        if (! $valid) {
            $this->assertFalse($entries->exists());
            $this->assertTrue($submission->submitter->can('submitResolution', $submission->report));

            return;
        }
        $entry = $entries->sole();
        $this->assertSame($submission->submitted_by, $entry->user_id);
        $this->assertSame($submission->submitted_at->copy()->timezone(IdFormat::TZ)->startOfMonth()->toDateString(), $entry->period->toDateString());
        $this->assertFalse($entry->is_void);
        $this->assertSame(1, $entry->points);
        $this->assertDatabaseHas('sap_point_rules', ['id' => $entry->point_rule_id, 'activity' => $entry->activity, 'points' => 1]);
        $this->assertDatabaseHas('sap_log_perhitungan', ['user_id' => $entry->user_id, 'trigger_type' => 'auto_resolution', 'status' => 'success', 'period' => $entry->period->toDateString()]);
        printf("\nST-17 → ST-19 | laporan %d | pelapor %d | pengajuan %d | penyelesai %d | admin %d | rincian %d | aturan %d | %s | +1\n",
            $submission->hazard_report_id, $submission->report->reporter_id, $submission->id, $submission->submitted_by, $verifier->id, $entry->id, $entry->point_rule_id, $entry->period->toDateString());
    }

    /** Laporan terbuka dari bulan sebelumnya. Poin pelapor tetap di bulan laporan. */
    private function resolveEarlierReport(User $reporter, User $employee, User $verifier, int $number): HazardResolution
    {
        $time = now(IdFormat::TZ)->startOfMonth()->subDays($number)->setHour(10)->utc();
        $report = Carbon::withTestNow($time, fn () => $this->openReportThroughForm($reporter, $verifier, $number));
        $submission = $this->submitRepair($report, $employee, 'bukti.jpg');
        $this->reviewRepair($submission, $verifier, true);

        return $submission;
    }

    private function submitSapInspection(User $employee, string $date): DailyInspection
    {
        $area = WorkArea::where('name', 'PIT/Front Loading')->sole();
        $id = (string) Str::uuid();
        $this->actingAs($employee)->post(route('daily-inspections.store'), [
            'client_request_id' => $id,
            'work_area_id' => $area->id, 'shift_id' => Shift::where('code', 'PAGI')->sole()->id,
            'pic_department_id' => Department::where('code', 'HSE')->sole()->id,
            'inspection_date' => $date,
            'answers' => InspectionQuestion::whereBelongsTo($area)->activeOrdered()->get()
                ->map(fn (InspectionQuestion $question): array => ['question_id' => $question->id, 'answer' => 'yes'])->all(),
        ])->assertRedirect(route('daily-inspections.index'))->assertSessionHasNoErrors();
        $inspection = DailyInspection::where('client_request_id', $id)->sole();
        $this->assertSame($employee->id, $inspection->inspector_id);
        $this->assertSame(5, $inspection->answers()->where('answer', 'yes')->count());

        return $inspection;
    }

    private function prepareHseActivityTargets(User $employee, string $period): void
    {
        $admin = User::where('username', 'admin')->sole();
        foreach ([
            SapCalculationService::ACTIVITY_HAZARD => 4,
            SapCalculationService::ACTIVITY_INSPECTION => 3,
            SapCalculationService::ACTIVITY_SAFETY_TALK => 1,
        ] as $activity => $count) {
            SapTarget::create([
                'user_id' => $employee->id,
                'period' => $period,
                'activity' => $activity,
                'target_count' => $count,
                'created_by' => $admin->id,
            ]);
        }
    }

    private function submitPendingSapTalk(User $employee, string $date): SafetyTalk
    {
        $id = (string) Str::uuid();
        $this->actingAs($employee)->post(route('safety-talks.store'), [
            'client_request_id' => $id, 'topic' => self::TALK_TOPIC,
            'held_on' => $date, 'participants_count' => 12, 'content' => self::TALK_CONTENT,
        ])->assertRedirect()->assertSessionHasNoErrors();

        return SafetyTalk::where('client_request_id', $id)->sole();
    }

    private function recordVerifiedTalk(User $employee, User $verifier, string $date): void
    {
        $talk = $this->submitPendingSapTalk($employee, $date);
        $this->verifySapTalk($talk, $verifier);
    }

    private function verifySapTalk(SafetyTalk $talk, User $verifier): void
    {
        $this->actingAs($verifier)->post(route('safety-talks.verify', $talk), ['note' => 'Materi sesuai'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($verifier->id, $talk->refresh()->verified_by);
        $this->assertNotNull($talk->verified_at);
    }

    /** Aktivitas awal masuk melalui formulir HTTP. Perubahan penentu dilakukan di Chrome. */
    private function submitActivities(User $user, int $hazards, int $inspections = 0, int $talks = 0, int $resolutions = 0): SapMonthlySummary
    {
        $verifier = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
        $start = now(IdFormat::TZ)->startOfMonth();
        $period = $start->toDateString();
        for ($i = 1; $i <= $hazards; $i++) {
            $this->openReportThroughForm($user, $verifier, $i);
        }
        for ($i = 0; $i < $inspections; $i++) {
            $date = $start->copy()->addDays($i);
            $this->submitSapInspection($user, $date->toDateString());
        }
        for ($i = 0; $i < $talks; $i++) {
            $this->recordVerifiedTalk($user, $verifier, $start->copy()->addDays($i)->toDateString());
        }
        for ($i = 1; $i <= $resolutions; $i++) {
            $this->resolveEarlierReport(User::where('username', 'hse')->sole(), $user, $verifier, $i);
        }
        $summary = $user->sapMonthlySummaries()->where('period', $period)->sole();
        $this->assertSame([$hazards, $inspections, $talks, $resolutions], [
            $summary->hazard_count, $summary->inspection_count, $summary->safety_talk_count, $summary->resolution_count,
        ]);
        $entries = $user->sapEntries()->where('period', $period)->where('is_void', false);
        $this->assertSame($hazards + $inspections + $talks + $resolutions, $entries->count());
        $this->assertSame($summary->total_points, (int) $entries->sum('points'));
        $this->assertSame($hazards + $inspections + $talks + $resolutions, $summary->total_points);
        $this->actingAsGuest();

        return $summary;
    }
}
