<?php

namespace App\Policies;

use App\Models\SafetyTalk;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class SafetyTalkPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_active;
    }

    /** Admin: semua (termasuk arsip). Karyawan: hanya miliknya & tidak terarsip; selain itu 404. */
    public function view(User $user, SafetyTalk $talk): Response
    {
        if ($user->isAdmin()) {
            return Response::allow();
        }

        if ($talk->trashed() || $talk->created_by !== $user->id) {
            return Response::denyAsNotFound();
        }

        return Response::allow();
    }

    /** Pencatatan dilakukan karyawan (non-admin). */
    public function create(User $user): bool
    {
        return $user->is_active && ! $user->isAdmin();
    }

    public function verify(User $user, SafetyTalk $talk): bool
    {
        return $user->isAdmin();
    }

    public function archive(User $user, SafetyTalk $talk): bool
    {
        return $user->isAdmin();
    }

    public function restore(User $user, SafetyTalk $talk): bool
    {
        return $user->isAdmin();
    }
}
