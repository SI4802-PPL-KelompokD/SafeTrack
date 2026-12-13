<?php

namespace App\Services;

use App\Models\HazardPhoto;
use App\Models\HazardReport;
use App\Models\HazardStatusHistory;
use App\Models\User;
use App\Notifications\SafeTrackNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Pembuatan laporan bahaya oleh pengguna login.
 *
 * Data + foto (metadata) + riwayat status + audit ditulis dalam SATU transaksi.
 * File foto ada di storage (di luar transaksi MySQL), jadi dibersihkan manual bila transaksi gagal.
 * Notifikasi dikirim setelah commit dan kegagalannya hanya dicatat di log.
 */
class HazardReportService
{
    public const DISK = 'local'; // privat; tidak ada storage:link

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /**
     * @param  array<string, mixed>  $data  hasil validasi tanpa 'photos'
     * @param  array<int, UploadedFile>  $photos
     * @return array{0: HazardReport, 1: bool} [laporan, apakahBaruDibuat]
     */
    public function submit(User $user, array $data, array $photos): array
    {
        if ($existing = $this->findRetry($user, $data['client_request_id'])) {
            return [$existing, false];
        }

        $storedPaths = [];

        try {
            $report = DB::transaction(function () use ($user, $data, $photos, &$storedPaths) {
                $report = HazardReport::create([
                    'client_request_id' => $data['client_request_id'],
                    'reporter_id' => $user->id,
                    'reporter_department_id' => $user->department_id,
                    'category_id' => $data['category_id'],
                    'work_area_id' => $data['work_area_id'] ?? null,
                    'title' => $data['title'],
                    'location' => $data['location'],
                    'description' => $data['description'],
                    'immediate_action' => $data['immediate_action'] ?? null,
                    'risk_level' => $data['risk_level'],
                    'status' => HazardReport::STATUS_PENDING,
                    'reported_at' => now(),
                ]);

                foreach ($photos as $file) {
                    $meta = $this->storePhoto($file);
                    $storedPaths[] = $meta['path'];

                    HazardPhoto::create($meta + [
                        'hazard_report_id' => $report->id,
                        'uploaded_by' => $user->id,
                    ]);
                }

                HazardStatusHistory::create([
                    'hazard_report_id' => $report->id,
                    'from_status' => null,
                    'to_status' => HazardReport::STATUS_PENDING,
                    'actor_id' => $user->id,
                    'reason' => 'Laporan dikirim',
                ]);

                $this->audit->log($user, 'hazard.create', $report, null, [
                    'title' => $report->title,
                    'risk_level' => $report->risk_level,
                    'status' => $report->status,
                    'photos' => count($photos),
                ]);

                return $report;
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->deleteFiles($storedPaths);

            // Klik ganda / retry paralel: ambil laporan yang sudah terbuat.
            if ($existing = $this->findRetry($user, $data['client_request_id'])) {
                return [$existing, false];
            }

            throw $e;
        } catch (Throwable $e) {
            $this->deleteFiles($storedPaths); // DB rollback => file ikut dibersihkan

            throw $e;
        }

        $this->notifyAdmins($user, $report);

        return [$report, true];
    }

    /** Simpan satu foto dengan nama buatan server; kembalikan metadata (tanpa path absolut). */
    private function storePhoto(UploadedFile $file): array
    {
        $ext = strtolower((string) ($file->guessExtension() ?: $file->getClientOriginalExtension()));
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        $ext = in_array($ext, ['jpg', 'png'], true) ? $ext : 'jpg';

        $dir = 'hazards/'.now()->format('Y/m');
        $name = Str::uuid()->toString().'.'.$ext;
        $mime = (string) $file->getMimeType();
        $size = (int) $file->getSize();

        $path = Storage::disk(self::DISK)->putFileAs($dir, $file, $name);

        if ($path === false) {
            throw new \RuntimeException('Gagal menyimpan foto temuan.');
        }

        return [
            'disk' => self::DISK,
            'path' => $path,
            'original_name' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
            'mime_type' => $mime,
            'size_bytes' => $size,
        ];
    }

    /** @param  array<int, string>  $paths */
    private function deleteFiles(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                Storage::disk(self::DISK)->delete($path);
            } catch (Throwable $e) {
                Log::warning('Gagal membersihkan file foto: '.$e->getMessage(), ['path' => $path]);
            }
        }
    }

    private function findRetry(User $user, string $clientRequestId): ?HazardReport
    {
        $existing = HazardReport::withTrashed()->where('client_request_id', $clientRequestId)->first();

        if ($existing && $existing->reporter_id !== $user->id) {
            throw ValidationException::withMessages([
                'client_request_id' => 'ID permintaan sudah dipakai. Muat ulang halaman lalu coba lagi.',
            ]);
        }

        return $existing;
    }

    private function notifyAdmins(User $reporter, HazardReport $report): void
    {
        try {
            /** @var Collection<int, User> $admins */
            $admins = User::query()
                ->where('is_active', true)
                ->whereIn('role', ['super_admin', 'admin'])
                ->where('id', '!=', $reporter->id)
                ->get();

            if ($admins->isNotEmpty()) {
                Notification::send($admins, new SafeTrackNotification(
                    'Laporan bahaya menunggu verifikasi',
                    "{$reporter->name}: {$report->title}",
                    route('hazards.show', $report),
                ));
            }
        } catch (Throwable $e) {
            Log::warning('Notifikasi laporan bahaya gagal dikirim: '.$e->getMessage());
        }
    }
}
