<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Helper bersama untuk tes data master: akun Admin, identitas petugas, dan pengecekan audit.
 */
trait ActsAsMasterDataAdmin
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function identity(array $data = []): array
    {
        return [...$data, 'admin_name' => 'Petugas Test', 'action_reason' => 'Penyesuaian checklist keselamatan kerja.'];
    }

    private function admin(): User
    {
        return User::where('username', 'admin')->firstOrFail();
    }

    private function assertAudit(string $action, int $id): void
    {
        $audit = DB::table('audit_logs')->where('action', $action)->where('entity_id', $id)->latest('id')->first();
        $this->assertNotNull($audit);
        $values = json_decode($audit->after_values, true);
        $this->assertSame('Petugas Test', $values['admin_name']);
        $this->assertSame('Penyesuaian checklist keselamatan kerja.', $values['action_reason']);
        $this->assertEquals($this->admin()->id, $audit->actor_id);
    }
}
