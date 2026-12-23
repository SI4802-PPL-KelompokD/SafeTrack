<?php

namespace Database\Seeders;

use App\Models\SafetyTalk;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SafetyTalkService;
use App\Support\IdFormat;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Ramsey\Uuid\Uuid;

/**
 * Data demo untuk PBI-20 (Pencatatan Safety Talk) dan PBI-21 (Verifikasi dan Kelola Safety Talk).
 *
 *   php artisan db:seed --class=Pbi21Pbi22SafetyTalkSeeder
 *
 * - Hanya untuk environment local/testing (sama seperti DemoSeeder).
 * - Idempotent: dijalankan ulang tidak membuat catatan ganda (kunci: client_request_id deterministik),
 *   tidak memverifikasi/mengarsipkan dua kali, dan tidak mengirim notifikasi ulang.
 * - Catatan dibuat langsung (keadaan "baru dicatat"), lalu verifikasi dan arsip dijalankan lewat
 *   SafetyTalkService yang sama dengan aplikasi. Hasilnya poin SAP (pencapaian), rekap bulanan (history_sap),
 *   notifikasi pelaksana, dan jejak audit konsisten dengan perilaku aplikasi, termasuk void poin saat arsip.
 * - Akun: admin (super_admin), admin2 (admin kedua, dibuat seeder ini untuk uji verifikasi bersamaan),
 *   karyawan (Karyawan A), hse (Karyawan B, role employee). Password semua akun demo: DemoOnly!2026
 */
class Pbi21Pbi22SafetyTalkSeeder extends Seeder
{
    private User $admin;

    private User $admin2;

    private User $karyawan;

    private User $hse;

    private int $created = 0;

    private int $verified = 0;

    private int $archived = 0;

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Seeder demo PBI-20/21 hanya boleh dijalankan di local/testing.');
        }

        $this->call(MasterDataSeeder::class);

        if (! User::query()->where('username', 'karyawan')->exists()) {
            $this->call(DemoSeeder::class);
        }

        $this->ensureSecondAdmin();

        $this->admin = User::query()->where('username', 'admin')->firstOrFail();
        $this->admin2 = User::query()->where('username', 'admin2')->first() ?? $this->admin;
        $this->karyawan = User::query()->where('username', 'karyawan')->firstOrFail();
        $this->hse = User::query()->where('username', 'hse')->firstOrFail();

        $service = app(SafetyTalkService::class);
        $audit = app(AuditLogger::class);

        foreach ($this->talks() as $data) {
            $this->seedTalk($data, $service, $audit);
        }

        $this->command?->info("Safety Talk demo: {$this->created} dibuat, {$this->verified} diverifikasi, {$this->archived} diarsipkan.");
        $this->command?->line('Login: admin / admin2 / karyawan / hse  (password: DemoOnly!2026)');
    }

    // ------------------------------------------------------------------ akun

    /** Pakai akun verifikator yang sama tanpa menambahkan kegiatan Safety Talk. */
    public function verificationAdmin(): User
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Akun demo hanya boleh disiapkan di local atau testing.');
        }

        $this->ensureSecondAdmin();

        return User::where('username', 'admin2')->where('role', 'admin')->where('is_active', true)->sole();
    }

    /** Admin kedua (role admin) untuk skenario dua admin memverifikasi bersamaan. */
    private function ensureSecondAdmin(): void
    {
        if (User::query()->where('username', 'admin2')->exists()) {
            return;
        }

        $department = DB::table('departments')->where('code', 'HSE')->value('id');
        $employment = DB::table('status_karyawan')->where('code', 'permanent')->value('id');

        if (! $department || ! $employment) {
            $this->command?->warn('Departemen HSE / status karyawan belum ada, akun admin2 dilewati.');

            return;
        }

        $registry = DB::table('nik')->where('nik', 'DEMO004')->value('id')
            ?: DB::table('nik')->insertGetId([
                'nik' => 'DEMO004',
                'full_name' => 'Admin HSE Kedua',
                'department_id' => $department,
                'employment_status_id' => $employment,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('users')->insert([
            'employee_registry_id' => $registry,
            'department_id' => $department,
            'name' => 'Admin HSE Kedua',
            'username' => 'admin2',
            'email' => 'admin2@safetrack.test',
            'password' => Hash::make('DemoOnly!2026'),
            'role' => 'admin',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ------------------------------------------------------------------ data

    /**
     * state: pending (Belum Diverifikasi) | verified (Terverifikasi) | archived (+ verified: true bila sebelumnya terverifikasi)
     *
     * @return array<int, array<string, mixed>>
     */
    private function talks(): array
    {
        $list = [
            // ---------------- milik Karyawan A (username: karyawan)
            ['key' => 'k-pending-1', 'by' => 'karyawan', 'days' => 1, 'participants' => 12, 'state' => 'pending',
                'topic' => 'Penggunaan APD sebelum memasuki area kerja',
                'content' => 'Pengecekan helm, sepatu, rompi, dan kacamata sebelum masuk area kerja. Peserta mempraktikkan cara pemakaian yang benar.'],
            ['key' => 'k-pending-2', 'by' => 'karyawan', 'days' => 4, 'participants' => 20, 'state' => 'pending',
                'topic' => 'Prosedur tanggap darurat kebakaran',
                'content' => 'Pengenalan jalur evakuasi, titik kumpul, dan penggunaan APAR. Dilanjutkan simulasi singkat per kelompok.'],
            ['key' => 'k-verified-1', 'by' => 'karyawan', 'days' => 6, 'participants' => 15, 'state' => 'verified',
                'verifier' => 'admin', 'note' => 'Materi sesuai.',
                'topic' => 'Bahaya kerja di ketinggian',
                'content' => 'Pembahasan penggunaan full body harness, titik jangkar, dan inspeksi perancah sebelum bekerja.'],
            ['key' => 'k-verified-2', 'by' => 'karyawan', 'days' => 9, 'participants' => 8, 'state' => 'verified',
                'verifier' => 'admin2',
                'topic' => 'Housekeeping area kerja',
                'content' => 'Prinsip 5R, kebiasaan merapikan peralatan, dan dampak area kotor terhadap risiko tersandung.'],
            ['key' => 'k-verified-lastmonth', 'by' => 'karyawan', 'days' => 38, 'participants' => 25, 'state' => 'verified',
                'verifier' => 'admin', 'note' => 'Daftar hadir lengkap.',
                'topic' => 'Keselamatan alat berat di jalan hauling',
                'content' => 'Aturan jarak aman, rambu kecepatan, dan komunikasi radio antara operator dan pejalan kaki.'],
            ['key' => 'k-archived-verified', 'by' => 'karyawan', 'days' => 12, 'participants' => 10, 'state' => 'archived', 'verified' => true,
                'verifier' => 'admin', 'archive_reason' => 'Pencatatan kegiatan duplikat',
                'topic' => 'Safety talk duplikat shift malam',
                'content' => 'Catatan ini sama dengan kegiatan shift malam yang sudah dicatat sebelumnya.'],
            ['key' => 'k-archived-pending', 'by' => 'karyawan', 'days' => 7, 'participants' => 5, 'state' => 'archived',
                'archive_reason' => 'Salah input tanggal pelaksanaan.',
                'topic' => 'Pencatatan salah tanggal',
                'content' => 'Kegiatan dicatat dengan tanggal yang keliru dan akan dicatat ulang.'],

            // ---------------- milik Karyawan B (username: hse)
            ['key' => 'h-pending', 'by' => 'hse', 'days' => 2, 'participants' => 10, 'state' => 'pending',
                'topic' => 'Pengelolaan limbah B3',
                'content' => 'Pemilahan limbah B3, pelabelan wadah, dan prosedur penyerahan ke TPS Limbah B3.'],
            ['key' => 'h-verified-1', 'by' => 'hse', 'days' => 3, 'participants' => 18, 'state' => 'verified',
                'verifier' => 'admin', 'note' => 'Sesuai jadwal HSE.',
                'topic' => 'Penanganan tumpahan bahan bakar',
                'content' => 'Langkah pertama saat tumpahan, penggunaan kain serap, dan pelaporan ke HSE.'],
            ['key' => 'h-verified-2', 'by' => 'hse', 'days' => 15, 'participants' => 6, 'state' => 'verified',
                'verifier' => 'admin2',
                'topic' => 'Inspeksi APAR bulanan',
                'content' => 'Cara membaca indikator tekanan, masa kedaluwarsa, dan penandaan hasil inspeksi.'],
            ['key' => 'h-verified-old', 'by' => 'hse', 'days' => 62, 'participants' => 40, 'state' => 'verified',
                'verifier' => 'admin',
                'topic' => 'Simulasi evakuasi',
                'content' => 'Simulasi evakuasi seluruh karyawan ke titik kumpul dan perhitungan waktu evakuasi.'],
            ['key' => 'h-archived-pending', 'by' => 'hse', 'days' => 20, 'participants' => 3, 'state' => 'archived',
                'archive_reason' => 'Catatan percobaan.',
                'topic' => 'Catatan percobaan sistem',
                'content' => 'Catatan yang dibuat saat uji coba sistem.'],
        ];

        // 10 catatan tambahan milik hse: ganjil = menunggu verifikasi, genap = terverifikasi.
        // Total catatan aktif 19 sehingga daftar admin lebih dari satu halaman (uji paginasi).
        for ($i = 1; $i <= 10; $i++) {
            $verified = $i % 2 === 0;

            $list[] = [
                'key' => sprintf('rutin-%02d', $i), 'by' => 'hse', 'days' => $i * 3, 'participants' => 6 + $i,
                'state' => $verified ? 'verified' : 'pending',
                'verifier' => $i % 4 === 0 ? 'admin2' : 'admin',
                'topic' => sprintf('Safety talk rutin nomor %02d', $i),
                'content' => 'Materi keselamatan rutin nomor '.$i.' yang disampaikan sebelum shift dimulai.',
            ];
        }

        return $list;
    }

    /** @param array<string, mixed> $d */
    private function seedTalk(array $d, SafetyTalkService $service, AuditLogger $audit): void
    {
        $uuid = Uuid::uuid5(Uuid::NAMESPACE_DNS, 'safetrack-demo-talk-'.$d['key'])->toString();
        $owner = $d['by'] === 'karyawan' ? $this->karyawan : $this->hse;

        $heldDate = Carbon::now(IdFormat::TZ)->subDays($d['days'])->toDateString();
        $heldAt = IdFormat::noonUtc($heldDate);

        $talk = SafetyTalk::withTrashed()->where('client_request_id', $uuid)->first();

        // 1) keadaan awal: baru dicatat karyawan (Belum Diverifikasi)
        if (! $talk) {
            $recordedAt = $heldAt->copy()->addHours(3);

            $talk = SafetyTalk::create([
                'client_request_id' => $uuid,
                'created_by' => $owner->id,
                'department_id' => $owner->department_id,
                'topic' => $d['topic'],
                'content' => $d['content'],
                'participants_count' => $d['participants'],
                'held_at' => $heldAt,
                'status' => SafetyTalk::STATUS_PENDING,
                'created_at' => $recordedAt,
                'updated_at' => $recordedAt,
            ]);

            $audit->log($owner, 'safety_talk.record', $talk, null, [
                'topic' => $talk->topic,
                'held_at' => $heldAt->toDateString(),
                'participants_count' => $talk->participants_count,
                'status' => $talk->status,
            ]);

            $this->created++;
        }

        // 2) verifikasi lewat service (poin SAP, rekap, notifikasi, audit)
        $wantsVerified = $d['state'] === 'verified' || ($d['state'] === 'archived' && ($d['verified'] ?? false));

        if ($wantsVerified && ! $talk->trashed() && ! $talk->isVerified()) {
            $verifier = ($d['verifier'] ?? 'admin') === 'admin2' ? $this->admin2 : $this->admin;

            if ($service->verify($talk, $verifier, $d['note'] ?? null)) {
                // tanggal verifikasi yang masuk akal: sehari setelah kegiatan, tidak boleh di masa depan
                $verifiedAt = $heldAt->copy()->addDay()->setTime(8, 0);
                $verifiedAt = $verifiedAt->greaterThan(now()) ? now() : $verifiedAt;

                SafetyTalk::query()->whereKey($talk->id)->update([
                    'verified_at' => $verifiedAt,
                    'published_at' => $verifiedAt,
                ]);

                $this->verified++;
            }
        }

        // 3) arsip lewat service (void poin SAP, rekap dihitung ulang, notifikasi, audit)
        $talk = SafetyTalk::withTrashed()->findOrFail($talk->id);

        if ($d['state'] === 'archived' && ! $talk->trashed()) {
            if ($service->archive($talk, $this->admin, $d['archive_reason'])) {
                $this->archived++;
            }
        }
    }
}
