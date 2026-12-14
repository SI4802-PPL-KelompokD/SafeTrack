<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Notifikasi sederhana (tabel `notifications` bawaan Laravel, channel database).
 * Tidak di-queue: kegagalan dikendalikan pemanggil agar tidak membatalkan data yang sudah tersimpan.
 */
class SafeTrackNotification extends Notification
{
    public function __construct(
        public string $title,
        public string $message,
        public ?string $url = null,
    ) {
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->url,
        ];
    }
}
