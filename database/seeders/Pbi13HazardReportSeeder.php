<?php

namespace Database\Seeders;

use App\Models\HazardPhoto;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\HazardStatusHistory;
use App\Models\ResolutionPhoto;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;

/**
 * Data demo untuk PBI-13 (Laporan Saya, Daftar Pelaporan, Detail Laporan).
 *
 *   php artisan db:seed --class=Pbi13HazardReportSeeder
 *
 * - Hanya untuk environment local/testing (sama seperti DemoSeeder).
 * - Idempotent: dijalankan ulang tidak membuat laporan ganda (kunci: client_request_id deterministik).
 *   Laporan yang sudah ada hanya diperbarui kolom utamanya; foto, riwayat, dan bukti tidak digandakan.
 * - Memakai akun DemoSeeder: admin (Admin), karyawan (Operasional), hse (Petugas HSE, role employee).
 *   Password semua akun demo: DemoOnly!2026
 * - Foto contoh ditulis ke disk privat `local` (storage/app/private/hazards/demo, resolutions/demo).
 */
class Pbi13HazardReportSeeder extends Seeder
{
    private const DISK = 'local';

    /** PNG 480x300 "FOTO TEMUAN" (placeholder). */
    private const IMG_TEMUAN = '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';

    /** PNG 480x300 "BUKTI PERBAIKAN" (placeholder). */
    private const IMG_PERBAIKAN = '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';

    private User $admin;
    private User $karyawan;
    private User $hse;

    /** @var array<string, int> code => id */
    private array $categories = [];

    /** @var array<string, int> nama area => id */
    private array $areas = [];

    private int $created = 0;
    private int $updated = 0;

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Seeder demo PBI-13 hanya boleh dijalankan di local/testing.');
        }

        $this->call(MasterDataSeeder::class);

        if (! User::query()->where('username', 'karyawan')->exists()) {
            $this->call(DemoSeeder::class);
        }

        $this->call(WorkAreaSeeder::class); // idempotent

        $this->admin = User::query()->where('username', 'admin')->firstOrFail();
        $this->karyawan = User::query()->where('username', 'karyawan')->firstOrFail();
        $this->hse = User::query()->where('username', 'hse')->firstOrFail();

        $this->categories = DB::table('kategori_temuan')->pluck('id', 'code')->all();
        $this->areas = DB::table('area_kerja')->whereNull('deleted_at')->pluck('id', 'name')->all();

        Storage::disk(self::DISK)->put('hazards/demo/temuan.png', base64_decode(self::IMG_TEMUAN));
        Storage::disk(self::DISK)->put('resolutions/demo/perbaikan.png', base64_decode(self::IMG_PERBAIKAN));

        DB::transaction(function () {
            foreach ($this->reports() as $data) {
                $this->seedReport($data);
            }
        });

        $this->command?->info("Laporan demo PBI-13: {$this->created} dibuat, {$this->updated} diperbarui.");
        $this->command?->line('Login: admin / karyawan / hse  (password: DemoOnly!2026)');
    }

    // ------------------------------------------------------------------ data

    /** @return array<int, array<string, mixed>> */
    private function reports(): array
    {
        $k = $this->karyawan;
        $h = $this->hse;
        $a = $this->admin;

        $detailed = [
            // ---- milik karyawan (semua status) ----
            ['key' => 'k-pending', 'reporter' => $k, 'title' => 'Kabel panel terkelupas di workshop', 'location' => 'Workshop, dekat panel listrik 2',
                'area' => 'Workshop', 'category' => 'unsafe_condition', 'risk' => 'high', 'status' => 'pending_verification', 'days' => 0, 'hours' => 3,
                'description' => 'Isolasi kabel pada panel listrik 2 terkelupas dan konduktor terlihat. Berisiko sengatan listrik bagi operator.',
                'action' => 'Area diberi pembatas sementara dan operator diingatkan.'],
            ['key' => 'k-rejected', 'reporter' => $k, 'title' => 'Foto buram area gudang', 'location' => 'Warehouse, rak C',
                'area' => 'Warehouse', 'category' => 'unsafe_condition', 'risk' => 'low', 'status' => 'rejected', 'days' => 2, 'hours' => 1,
                'rejection' => 'Foto kurang jelas, mohon unggah ulang dengan pencahayaan yang cukup.',
                'description' => 'Tumpukan material pada rak C melebihi batas ketinggian.', 'action' => null],
            ['key' => 'k-open', 'reporter' => $k, 'title' => 'APD tidak tersedia di stasiun pengisian', 'location' => 'Fuel Storage, stasiun pengisian',
                'area' => 'Fuel Storage', 'category' => 'unsafe_condition', 'risk' => 'medium', 'status' => 'open', 'days' => 4, 'hours' => 2,
                'description' => 'Sarung tangan dan kacamata pelindung habis di stasiun pengisian bahan bakar.',
                'action' => 'Dipinjamkan dari workshop untuk sementara.', 'pic' => null],
            ['key' => 'k-progress', 'reporter' => $k, 'title' => 'Genangan oli di area mesin', 'location' => 'Workshop, area mesin bubut',
                'area' => 'Workshop', 'category' => 'unsafe_condition', 'risk' => 'medium', 'status' => 'in_progress', 'days' => 6, 'hours' => 4, 'pic' => $h,
                'description' => 'Genangan oli di sekitar mesin bubut membuat lantai licin dan berisiko menyebabkan terpeleset.',
                'action' => 'Area ditandai dengan cone dan dibersihkan sementara.',
                'resolutions' => [
                    ['status' => 'rejected', 'description' => 'Oli sudah dilap.', 'notes' => 'Foto belum menunjukkan perbaikan permanen (sumber kebocoran).', 'offset_hours' => 20],
                    ['status' => 'pending', 'description' => 'Sumber kebocoran seal sudah diganti dan lantai dibersihkan dengan absorben.', 'notes' => null, 'offset_hours' => 40],
                ]],
            ['key' => 'k-closed', 'reporter' => $k, 'title' => 'Lantai licin di area pantry', 'location' => 'Perkantoran, pantry lantai 1',
                'area' => 'Perkantoran', 'category' => 'unsafe_condition', 'risk' => 'low', 'status' => 'closed', 'days' => 12, 'hours' => 3, 'pic' => $k,
                'description' => 'Lantai pantry licin setelah dipel dan belum ada tanda peringatan.', 'action' => 'Dipasang papan "lantai licin".'],
            ['key' => 'k-archived', 'reporter' => $k, 'title' => 'Laporan duplikat: lampu jalan mati', 'location' => 'Jalan, tikungan menuju disposal',
                'area' => 'Jalan', 'category' => 'unsafe_condition', 'risk' => 'medium', 'status' => 'open', 'days' => 9, 'hours' => 0,
                'description' => 'Lampu jalan mati sehingga visibilitas malam hari rendah.', 'action' => null,
                'archived' => 'Laporan duplikat dengan laporan lain.'],

            // ---- milik petugas HSE (terlihat karyawan hanya yang terverifikasi) ----
            ['key' => 'h-open', 'reporter' => $h, 'title' => 'Pagar pengaman kolam pengendapan rusak', 'location' => 'Kolam Pengendapan Lumpur, sisi barat',
                'area' => 'Kolam Pengendapan Lumpur', 'category' => 'unsafe_condition', 'risk' => 'high', 'status' => 'open', 'days' => 3, 'hours' => 5,
                'description' => 'Sebagian pagar pengaman patah sehingga orang dapat jatuh ke kolam.', 'action' => 'Dipasang garis pembatas sementara.', 'photos' => 2],
            ['key' => 'h-progress', 'reporter' => $h, 'title' => 'Kebocoran pipa di TPS limbah B3', 'location' => 'TPS Limbah B3, sambungan pipa utama',
                'area' => 'TPS Limbah B3', 'category' => 'unsafe_condition', 'risk' => 'high', 'status' => 'in_progress', 'days' => 5, 'hours' => 1, 'pic' => $h,
                'description' => 'Sambungan pipa menetes dan berpotensi mencemari lantai TPS.', 'action' => 'Wadah penampung dipasang di bawah sambungan.'],
            ['key' => 'h-closed', 'reporter' => $h, 'title' => 'Rambu keselamatan pudar di timbangan', 'location' => 'Timbangan, pintu masuk',
                'area' => 'Timbangan', 'category' => 'unsafe_condition', 'risk' => 'low', 'status' => 'closed', 'days' => 15, 'hours' => 2, 'pic' => $h,
                'description' => 'Rambu batas kecepatan di pintu masuk timbangan sudah pudar dan sulit dibaca.', 'action' => null],
            ['key' => 'h-pending', 'reporter' => $h, 'title' => 'Tangga menuju ruang genset licin', 'location' => 'Rumah Genset, tangga masuk',
                'area' => 'Rumah Genset', 'category' => 'unsafe_condition', 'risk' => 'medium', 'status' => 'pending_verification', 'days' => 1, 'hours' => 2,
                'description' => 'Anak tangga berlumut dan licin saat hujan.', 'action' => null],
            ['key' => 'h-rejected', 'reporter' => $h, 'title' => 'Laporan tidak lengkap: debu berlebih', 'location' => 'ROM/Stockpile',
                'area' => 'ROM/Stockpile', 'category' => 'unsafe_act', 'risk' => 'low', 'status' => 'rejected', 'days' => 7, 'hours' => 6,
                'rejection' => 'Lokasi dan tindakan awal belum jelas.', 'description' => 'Debu tebal di area stockpile.', 'action' => null],
            ['key' => 'h-archived', 'reporter' => $h, 'title' => 'Temuan lama: tabung APAR kedaluwarsa', 'location' => 'Perkantoran, koridor utama',
                'area' => 'Perkantoran', 'category' => 'unsafe_condition', 'risk' => 'medium', 'status' => 'closed', 'days' => 40, 'hours' => 0, 'pic' => $h,
                'description' => 'Tabung APAR melewati tanggal kedaluwarsa.', 'action' => null, 'archived' => 'Data lama, dipindahkan ke arsip.'],

            // ---- milik admin ----
            ['key' => 'a-open', 'reporter' => $a, 'title' => 'Jalur evakuasi terhalang palet', 'location' => 'Warehouse, jalur evakuasi pintu B',
                'area' => 'Warehouse', 'category' => 'unsafe_condition', 'risk' => 'medium', 'status' => 'open', 'days' => 2, 'hours' => 8,
                'description' => 'Palet diletakkan di depan pintu darurat B sehingga jalur evakuasi terhalang.', 'action' => 'Palet dipindahkan sementara.'],
        ];

        // ---- data tambahan agar paginasi (15/halaman) dan filter dapat dicoba ----
        $titles = [
            'Helm rusak di pos jaga', 'Kabel ekstensi menyilang jalur jalan', 'Alat pemadam tidak ditandai', 'Genangan air di jalan angkut',
            'Pintu darurat sulit dibuka', 'Lampu penerangan redup di workshop', 'Tumpukan material tidak stabil', 'Rambu K3 hilang di disposal',
            'Pagar area nursery roboh', 'Kebisingan genset tanpa pelindung telinga', 'Tangki bahan bakar kurang label', 'Ventilasi ruang PPGD tersumbat',
            'Debu berlebih di ROM', 'Kotak P3K kosong',
        ];
        $areaNames = ['Workshop', 'Warehouse', 'Jalan', 'Disposal', 'Fuel Storage', 'Timbangan', 'Nursery'];
        $statuses = ['open', 'in_progress', 'closed'];
        $risks = ['low', 'medium', 'high'];

        foreach ($titles as $i => $title) {
            $reporter = $i % 2 === 0 ? $h : $k;
            $risk = $risks[$i % 3];
            $detailed[] = [
                'key' => 'f-'.($i + 1), 'reporter' => $reporter, 'title' => $title,
                'location' => $areaNames[$i % count($areaNames)].', titik '.($i + 1),
                'area' => $areaNames[$i % count($areaNames)], 'category' => $i % 4 === 3 ? 'unsafe_act' : 'unsafe_condition',
                'risk' => $risk, 'status' => $statuses[$i % 3], 'days' => 1 + ($i * 2), 'hours' => ($i * 3) % 20,
                'description' => 'Temuan rutin: '.$title.'. Perlu ditindaklanjuti sesuai prosedur K3.', 'action' => null,
                'pic' => $risk === 'low' ? $reporter : $this->hse,
            ];
        }

        return $detailed;
    }

    // ------------------------------------------------------------- penulisan

    /** @param  array<string, mixed>  $d */
    private function seedReport(array $d): void
    {
        /** @var User $reporter */
        $reporter = $d['reporter'];
        $status = $d['status'];
        $verified = $status !== 'pending_verification';
        $pic = $d['pic'] ?? null;
        $reportedAt = now()->subDays($d['days'])->subHours($d['hours'] ?? 0);
        $uuid = Uuid::uuid5(Uuid::NAMESPACE_URL, 'safetrack-demo-pbi13-'.$d['key'])->toString();

        $report = HazardReport::withTrashed()->where('client_request_id', $uuid)->first();
        $isNew = $report === null;
        $report ??= new HazardReport();

        $archivedReason = $d['archived'] ?? null;

        $report->forceFill([
            'client_request_id' => $uuid,
            'reporter_id' => $reporter->id,
            'reporter_department_id' => $reporter->department_id,
            'repair_department_id' => in_array($status, ['open', 'in_progress', 'closed'], true)
                ? ($pic?->department_id ?? $this->hse->department_id)
                : null,
            'category_id' => $this->categories[$d['category']] ?? array_values($this->categories)[0],
            'work_area_id' => $this->areas[$d['area'] ?? ''] ?? null,
            'title' => $d['title'],
            'location' => $d['location'],
            'description' => $d['description'],
            'immediate_action' => $d['action'] ?? null,
            'risk_level' => $d['risk'],
            'status' => $status,
            'assigned_admin_id' => $verified ? $this->admin->id : null,
            'repair_pic_id' => in_array($status, ['in_progress', 'closed'], true) ? ($pic ?? $this->hse)->id : null,
            'verified_by' => $verified ? $this->admin->id : null,
            'verified_at' => $verified ? $reportedAt->copy()->addHours(2) : null,
            'verification_notes' => $status === 'rejected' ? ($d['rejection'] ?? 'Laporan ditolak.') : null,
            'reported_at' => $reportedAt,
            'closed_at' => $status === 'closed' ? $reportedAt->copy()->addDays(3) : null,
            'deleted_by' => $archivedReason ? $this->admin->id : null,
            'deletion_reason' => $archivedReason,
            'deleted_at' => $archivedReason ? now() : null,
        ]);

        if ($isNew) {
            $report->created_at = $reportedAt;
            $report->updated_at = $reportedAt;
        }
        $report->save();

        if (! $isNew) {
            $this->updated++;

            return; // foto, riwayat, dan bukti tidak digandakan saat seeder dijalankan ulang
        }

        $this->created++;
        $this->seedPhotos($report, $reporter, $reportedAt, $d['photos'] ?? 1);
        $this->seedHistories($report, $reporter, $pic ?? $this->hse, $reportedAt, $status, $d['rejection'] ?? null);
        $this->seedResolutions($report, $d, $pic ?? $this->hse, $reportedAt, $status);
    }

    private function seedPhotos(HazardReport $report, User $uploader, Carbon $at, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            HazardPhoto::query()->create([
                'hazard_report_id' => $report->id,
                'uploaded_by' => $uploader->id,
                'disk' => self::DISK,
                'path' => 'hazards/demo/temuan.png',
                'original_name' => "temuan-{$i}.png",
                'mime_type' => 'image/png',
                'size_bytes' => strlen(base64_decode(self::IMG_TEMUAN)),
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }
    }

    private function seedHistories(HazardReport $report, User $reporter, User $pic, Carbon $t0, string $status, ?string $rejection): void
    {
        $steps = [[null, 'pending_verification', $reporter, 'Laporan dikirim', $t0->copy()]];

        if ($status === 'rejected') {
            $steps[] = ['pending_verification', 'rejected', $this->admin, $rejection ?? 'Laporan ditolak.', $t0->copy()->addHours(2)];
        }
        if (in_array($status, ['open', 'in_progress', 'closed'], true)) {
            $steps[] = ['pending_verification', 'open', $this->admin, 'Laporan diverifikasi HSE', $t0->copy()->addHours(2)];
        }
        if (in_array($status, ['in_progress', 'closed'], true)) {
            $steps[] = ['open', 'in_progress', $pic, 'Bukti perbaikan dikirim', $t0->copy()->addDay()];
        }
        if ($status === 'closed') {
            $steps[] = ['in_progress', 'closed', $this->admin, 'Bukti perbaikan diterima', $t0->copy()->addDays(3)];
        }

        foreach ($steps as [$from, $to, $actor, $reason, $at]) {
            HazardStatusHistory::query()->create([
                'hazard_report_id' => $report->id,
                'from_status' => $from,
                'to_status' => $to,
                'actor_id' => $actor->id,
                'reason' => $reason,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }
    }

    /** @param  array<string, mixed>  $d */
    private function seedResolutions(HazardReport $report, array $d, User $pic, Carbon $t0, string $status): void
    {
        $items = $d['resolutions'] ?? match ($status) {
            'in_progress' => [['status' => 'pending', 'description' => 'Perbaikan sudah dilakukan sesuai temuan dan area telah dirapikan.', 'notes' => null, 'offset_hours' => 24]],
            'closed' => [['status' => 'accepted', 'description' => 'Perbaikan selesai dan area sudah aman digunakan kembali.', 'notes' => 'Bukti perbaikan sesuai.', 'offset_hours' => 24]],
            default => [],
        };

        foreach ($items as $i => $item) {
            $submittedAt = $t0->copy()->addHours($item['offset_hours']);
            $reviewed = $item['status'] !== 'pending';

            $resolution = HazardResolution::query()->create([
                'hazard_report_id' => $report->id,
                'submitted_by' => $pic->id,
                'department_id' => $pic->department_id,
                'client_request_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'safetrack-demo-pbi13-'.$d['key'].'-res-'.$i)->toString(),
                'description' => $item['description'],
                'status' => $item['status'],
                'reviewed_by' => $reviewed ? $this->admin->id : null,
                'reviewed_at' => $reviewed ? $submittedAt->copy()->addHours(3) : null,
                'review_notes' => $item['notes'],
                'submitted_at' => $submittedAt,
                'created_at' => $submittedAt,
                'updated_at' => $submittedAt,
            ]);

            ResolutionPhoto::query()->create([
                'hazard_resolution_id' => $resolution->id,
                'uploaded_by' => $pic->id,
                'disk' => self::DISK,
                'path' => 'resolutions/demo/perbaikan.png',
                'original_name' => 'perbaikan.png',
                'mime_type' => 'image/png',
                'size_bytes' => strlen(base64_decode(self::IMG_PERBAIKAN)),
                'created_at' => $submittedAt,
                'updated_at' => $submittedAt,
            ]);
        }
    }
}
