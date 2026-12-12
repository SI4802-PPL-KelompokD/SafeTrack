<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\View\View;

class NotificationController extends Controller
{
    /**
     * Menampilkan daftar notifikasi milik user yang sedang login.
     */
    public function index(Request $request): View
    {
        $user = $request->user();

        $notifications = $user->notifications()
            ->latest()
            ->paginate(10);

        $unreadCount = $user->unreadNotifications()->count();

        return view('notifications.index', compact(
            'notifications',
            'unreadCount'
        ));
    }

    /**
     * Menandai satu notifikasi sebagai sudah dibaca.
     */
    public function markAsRead(
        Request $request,
        string $notification
    ): RedirectResponse {
        $notification = DatabaseNotification::find($notification);

        if (! $notification) {
            abort(404);
        }

        $user = $request->user();

        if (
            $notification->notifiable_id !== $user->id
            || $notification->notifiable_type !== $user->getMorphClass()
        ) {
            abort(403);
        }

        if (! $notification->read_at) {
            $notification->markAsRead();
        }

        return back()->with(
            'success',
            'Notifikasi ditandai sudah dibaca.'
        );
    }

    /**
     * Menandai semua notifikasi milik user sebagai sudah dibaca.
     */
    public function markAllAsRead(Request $request): RedirectResponse
    {
        $request->user()
            ->unreadNotifications
            ->markAsRead();

        return back()->with(
            'success',
            'Semua notifikasi ditandai sudah dibaca.'
        );
    }
}
