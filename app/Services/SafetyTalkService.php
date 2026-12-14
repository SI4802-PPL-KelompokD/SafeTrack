<?php

namespace App\Services;

use App\Models\SafetyTalk;
use App\Models\SapEntry;
use App\Models\User;
use App\Notifications\SafeTrackNotification;
use App\Support\IdFormat;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PBI-20 (pencatatan) dan PBI-21 (verifikasi & kelola arsip) Safety Talk.
 *
 * Aturan: semua perubahan data + audit dalam satu transaksi; notifikasi dan sinkronisasi SAP
 * dijalankan SETELAH commit dan kegagalannya hanya dicatat di log (tidak membatalkan data).
 */
class SafetyTalkService
{
    private const VOID_PREFIX = 'Safety Talk diarsipkan: ';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SapCalculationService $sap,
    ) {
    }

    /**
     * Catat Safety Talk baru oleh karyawan. Idempoten berdasarkan client_request_id.
     *
     * @param  array{client_request_id:string, topic:string, held_on:string, participants_count:int, content:string}  $data
     * @return array{0: SafetyTalk, 1: bool} [talk, apakahBaruDibuat]
     */
    public function record(User $user, array $data): array
    {
        if ($existing = $this->findRetry($user, $data['client_request_id'])) {
            return [$existing, false];
        }

        try {
            $talk = DB::transaction(function () use ($user, $data) {
                $talk = SafetyTalk::create([
                    'client_request_id' => $data['client_request_id'],
                    'created_by' => $user->id,
                    'department_id' => $user->department_id,
                    'topic' => $data['topic'],
                    'content' => $data['content'],
                    'participants_count' => $data['participants_count'],
                    'held_at' => IdFormat::noonUtc($data['held_on']),
                    'status' => SafetyTalk::STATUS_PENDING,
                ]);

                $this->audit->log($user, 'safety_talk.record', $talk, null, [
                    'topic' => $talk->topic,
                    'held_at' => $talk->held_at?->toDateString(),
                    'participants_count' => $talk->participants_count,
                    'status' => $talk->status,
                ]);

                return $talk;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Klik ganda / retry paralel: ambil baris yang sudah terbuat.
            if ($existing = $this->findRetry($user, $data['client_request_id'])) {
                return [$existing, false];
            }
            throw $e;
        }

        $this->notifyUsers(
            $this->activeAdmins(),
            'Safety talk menunggu verifikasi',
            "{$user->name}: {$talk->topic}",
            route('safety-talks.show', $talk),
        );

        return [$talk, true];
    }

    /** Verifikasi oleh admin. Return false bila sudah diverifikasi / terarsip (termasuk balapan dua admin). */
    public function verify(SafetyTalk $talk, User $admin, ?string $note): bool
    {
        $now = now();

        $done = DB::transaction(function () use ($talk, $admin, $note, $now) {
            // Update bersyarat = penjaga balapan: hanya satu admin yang berhasil.
            $affected = SafetyTalk::query()
                ->whereKey($talk->id)
                ->pending()
                ->update([
                    'status' => SafetyTalk::STATUS_VERIFIED,
                    'published_at' => $now,
                    'verified_by' => $admin->id,
                    'verified_at' => $now,
                    'verification_note' => $note,
                ]);

            if ($affected === 0) {
                return false;
            }

            $this->audit->log($admin, 'safety_talk.verify', $talk,
                ['status' => SafetyTalk::STATUS_PENDING],
                ['status' => SafetyTalk::STATUS_VERIFIED, 'verified_by' => $admin->id, 'note' => $note],
            );

            return true;
        });

        if (! $done) {
            return false;
        }

        $talk->refresh();
        $this->syncSap($talk);
        $this->notifyUsers(
            $this->usersById($talk->created_by),
            'Safety talk terverifikasi',
            "{$talk->topic} sudah dihitung dalam pencapaian SAP.",
            route('safety-talks.show', $talk),
        );

        return true;
    }

    /** Arsipkan (soft delete) dengan alasan. Status asli dipertahankan; poin SAP di ledger di-void. */
    public function archive(SafetyTalk $talk, User $admin, string $reason): bool
    {
        $done = DB::transaction(function () use ($talk, $admin, $reason) {
            $locked = SafetyTalk::query()->whereKey($talk->id)->lockForUpdate()->first();

            if (! $locked) { // sudah terarsip oleh admin lain
                return false;
            }

            $before = ['status' => $locked->status, 'archived' => false];

            $locked->forceFill(['deleted_by' => $admin->id, 'deletion_reason' => $reason])->save();
            $locked->delete();

            SapEntry::query()
                ->where('activity', SafetyTalk::ACTIVITY_SAP)
                ->where('source_id', $locked->id)
                ->where('is_void', false)
                ->update(['is_void' => true, 'void_reason' => self::VOID_PREFIX.$reason]);

            $this->audit->log($admin, 'safety_talk.archive', $locked, $before, ['archived' => true, 'reason' => $reason]);

            return true;
        });

        if (! $done) {
            return false;
        }

        $talk = SafetyTalk::withTrashed()->findOrFail($talk->id);
        $this->syncSap($talk);
        $this->notifyUsers(
            $this->usersById($talk->created_by),
            'Safety talk diarsipkan',
            "{$talk->topic}: {$reason}",
            route('safety-talks.show', $talk),
        );

        return true;
    }

    /** Pulihkan dari arsip; poin SAP yang di-void karena pengarsipan diaktifkan lagi. */
    public function restore(SafetyTalk $talk, User $admin): bool
    {
        $done = DB::transaction(function () use ($talk, $admin) {
            $locked = SafetyTalk::onlyTrashed()->whereKey($talk->id)->lockForUpdate()->first();

            if (! $locked) { // tidak sedang terarsip
                return false;
            }

            $locked->forceFill(['deleted_by' => null, 'deletion_reason' => null])->restore();

            SapEntry::query()
                ->where('activity', SafetyTalk::ACTIVITY_SAP)
                ->where('source_id', $locked->id)
                ->where('is_void', true)
                ->where('void_reason', 'like', self::VOID_PREFIX.'%')
                ->update(['is_void' => false, 'void_reason' => null]);

            $this->audit->log($admin, 'safety_talk.restore', $locked, ['archived' => true], ['archived' => false, 'status' => $locked->status]);

            return true;
        });

        if (! $done) {
            return false;
        }

        $talk->refresh();
        $this->syncSap($talk);
        $this->notifyUsers(
            $this->usersById($talk->created_by),
            'Safety talk dipulihkan',
            "{$talk->topic} kembali aktif.",
            route('safety-talks.show', $talk),
        );

        return true;
    }

    // ---------------------------------------------------------------- helper

    private function findRetry(User $user, string $clientRequestId): ?SafetyTalk
    {
        $existing = SafetyTalk::withTrashed()->where('client_request_id', $clientRequestId)->first();

        if ($existing && $existing->created_by !== $user->id) {
            throw ValidationException::withMessages([
                'client_request_id' => 'ID permintaan sudah dipakai. Muat ulang halaman lalu coba lagi.',
            ]);
        }

        return $existing;
    }

    /** Hitung ulang rekap SAP pelaksana untuk bulan kegiatan (gagal tidak membatalkan perubahan). */
    private function syncSap(SafetyTalk $talk): void
    {
        try {
            $creator = User::withTrashed()->find($talk->created_by);

            if ($creator && $talk->held_at) {
                $this->sap->calculateForUser($creator, $talk->held_at);
            }
        } catch (Throwable $e) {
            Log::error('Sinkronisasi SAP Safety Talk gagal: '.$e->getMessage(), ['safety_talk_id' => $talk->id]);
        }
    }

    /** @return Collection<int, User> */
    private function activeAdmins(): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->whereIn('role', ['super_admin', 'admin'])
            ->get();
    }

    /** @return Collection<int, User> */
    private function usersById(int $id): Collection
    {
        return User::withTrashed()->whereKey($id)->get();
    }

    /** @param  Collection<int, User>  $users */
    private function notifyUsers(Collection $users, string $title, string $message, string $url): void
    {
        if ($users->isEmpty()) {
            return;
        }

        try {
            Notification::send($users, new SafeTrackNotification($title, $message, $url));
        } catch (Throwable $e) {
            Log::warning('Notifikasi Safety Talk gagal dikirim: '.$e->getMessage());
        }
    }
}
