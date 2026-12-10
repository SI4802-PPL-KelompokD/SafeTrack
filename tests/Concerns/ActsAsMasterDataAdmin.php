<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Helper bersama untuk tes data master: akun Admin, identitas form (diabaikan), dan pengecekan audit.
 */
trait ActsAsMasterDataAdmin
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function identity(array $data = []): array
    {
        return [...$data, 'admin_name' => 'Nama Palsu Di Form'];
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
        $this->assertSame($this->admin()->name, $values['admin_name']);
        $this->assertArrayNotHasKey('action_reason', $values);
        $this->assertEquals($this->admin()->id, $audit->actor_id);
    }
}
