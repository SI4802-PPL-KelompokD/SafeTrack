<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Catatan audit data master, atas nama akun Admin yang sedang login.
 */
trait RecordsMasterDataAudit
{
    /**
     * @param  array<string, mixed>|null  $before
     */
    private function audit(string $action, Model $entity, ?array $before = null): void
    {
        $request = request();
        // Data baru dicatat apa adanya; data lama dibaca ulang dari database.
        $after = $entity->wasRecentlyCreated ? $entity->toArray() : $entity->fresh()->toArray();

        DB::table('audit_logs')->insert([
            'actor_id' => $request->user()->id,
            'action' => $action,
            'entity_type' => $entity::class,
            'entity_id' => $entity->getKey(),
            'before_values' => $before ? json_encode($before) : null,
            'after_values' => json_encode([...$after, 'admin_name' => $request->user()->name]),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 1000),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
