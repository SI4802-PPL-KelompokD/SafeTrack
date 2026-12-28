<?php

namespace App\Observers;

use App\Models\SafetyTalk;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** @extends SapActivityObserver<SafetyTalk> */
class SafetyTalkObserver extends SapActivityObserver
{
    protected const SAP_FIELDS = ['created_by', 'held_at', 'published_at', 'status', 'verified_at', 'deleted_at'];

    protected const TRIGGER = 'auto_safety_talk';

    protected function recipients(Model $source): array
    {
        if (! $source->isVerified()) {
            return [];
        }

        $date = $source->held_at ?? $source->published_at ?? $source->created_at;
        $recipients = [$source->created_by => $date];

        $attendees = DB::table('safety_talk_attendees')->where('safety_talk_id', $source->id)->pluck('user_id');
        foreach ($attendees as $userId) {
            $recipients[$userId] = $date;
        }

        $readers = DB::table('safety_talk_reads')->where('safety_talk_id', $source->id)->pluck('read_at', 'user_id');
        foreach ($readers as $userId => $readAt) {
            $recipients[$userId] ??= Carbon::parse($readAt);
        }

        return $recipients;
    }
}
