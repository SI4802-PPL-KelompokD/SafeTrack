<?php

namespace App\Policies;

use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class HazardReportPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_active;
    }

    /** Semua pengguna aktif (karyawan maupun admin) boleh membuat laporan bahaya. */
    public function create(User $user): bool
    {
        return (bool) $user->is_active;
    }

    public function updateStatus(User $user, HazardReport $report): Response
    {
        if ($report->trashed()) {
            return Response::denyAsNotFound();
        }

        if ($user->trashed() || ! $user->is_active || ! $user->isAdmin()) {
            return Response::deny('Akses ditolak. Hanya Admin dan Super Admin yang dapat mengubah status laporan.');
        }

        if ($user->role === 'admin' && $report->assigned_admin_id !== null && $report->assigned_admin_id !== $user->id) {
            return Response::deny('Laporan sudah ditangani admin lain.');
        }

        return Response::allow();
    }

    public function verifyResolution(User $user, HazardReport $report): Response
    {
        if ($user->role === 'super_admin') {
            return Response::deny('Hanya Admin yang dapat memverifikasi pengajuan penyelesaian.');
        }

        return $this->updateStatus($user, $report);
    }

    public function submitResolution(User $user, HazardReport $report, ?string $clientRequestId = null): Response
    {
        $visibility = $this->view($user, $report);

        if ($visibility->denied()) {
            return $visibility;
        }

        if ($report->reporter_id === $user->id) {
            return Response::deny('Pelapor tidak dapat menyelesaikan laporannya sendiri.');
        }

        if (! $user->is_active || $user->role !== 'employee' || ! $report->isOpenForResolution()) {
            return Response::deny('Laporan ini tidak dapat diajukan untuk penyelesaian.');
        }

        if (! $user->loadMissing('department')->department?->is_active) {
            return Response::deny('Departemen pada akun Anda tidak tersedia atau tidak aktif.');
        }

        $hasBlockingSubmission = $report->resolutions()
            ->where('submitted_by', $user->id)
            ->where('status', '!=', HazardResolution::STATUS_REJECTED)
            ->when($clientRequestId !== null, fn ($submissions) => $submissions->where('client_request_id', '!=', $clientRequestId))
            ->exists();

        return $hasBlockingSubmission
            ? Response::deny('Anda sudah mengajukan penyelesaian. Pengajuan ulang hanya tersedia setelah pengajuan Anda ditolak.')
            : Response::allow();
    }

    /**
     * Admin: semua (termasuk arsip).
     * Karyawan: laporan miliknya, atau laporan orang lain yang sudah terverifikasi (open/in_progress/closed).
     * Selain itu 404 agar keberadaan laporan tidak bocor.
     */
    public function view(User $user, HazardReport $report): Response
    {
        if ($user->isAdmin()) {
            return Response::allow();
        }

        if ($report->trashed()) {
            return Response::denyAsNotFound();
        }

        $allowed = $report->reporter_id === $user->id
            || in_array($report->status, HazardReport::PUBLIC_STATUSES, true);

        return $allowed ? Response::allow() : Response::denyAsNotFound();
    }
}
