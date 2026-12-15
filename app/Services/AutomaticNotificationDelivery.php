<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AutomaticNotificationDelivery
{
    /**
     * @param  list<int>  $recipientIds
     * @param  array{title: string, message: string, url: string, context?: array<string, mixed>}  $payload
     */
    public function store(array $recipientIds, string $type, int $entityId, array $payload): void
    {
        $data = [
            'title' => $payload['title'],
            'message' => $payload['message'],
            'notification_type' => $type,
            'related_entity_id' => $entityId,
            'url' => $payload['url'],
            ...($payload['context'] ?? []),
        ];
        $recipients = User::query()->where('is_active', true)->whereIn('id', array_unique($recipientIds))->get();
        $missing = array_diff(array_unique($recipientIds), $recipients->modelKeys());
        if ($recipients->isEmpty() || $missing !== []) {
            Log::warning('Penerima notifikasi otomatis tidak ditemukan.', [
                'notification_type' => $type,
                'related_entity_id' => $entityId,
                'missing_recipient_ids' => array_values($missing),
            ]);
        }

        foreach ($recipients as $recipient) {
            $this->storeForRecipient($recipient, $type, $data);
        }
    }

    /** @param array<string, mixed> $data */
    private function storeForRecipient(User $recipient, string $type, array $data): void
    {
        try {
            $recipient->notifications()->create([
                'id' => (string) Str::uuid(),
                'type' => $type,
                'data' => $data,
                'read_at' => null,
            ]);
        } catch (Throwable $exception) {
            Log::error('Penyimpanan notifikasi otomatis gagal.', [
                'notification_type' => $type,
                'related_entity_id' => $data['related_entity_id'],
                'recipient_id' => $recipient->id,
                'reason' => $exception->getMessage(),
            ]);
        }
    }
}
