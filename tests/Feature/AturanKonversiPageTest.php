<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AturanKonversiPageTest extends TestCase
{
    use DatabaseTransactions;

    #[TestWith(['admin'])]
    #[TestWith(['super_admin'])]
    public function test_authorized_admin_sees_both_rule_sections_and_their_json_endpoints(string $role): void
    {
        $admin = User::factory()->create(['role' => $role]);

        $this->actingAs($admin)->get(route('sap.aturan-konversi.index'))
            ->assertOk()
            ->assertViewIs('sap.aturan-konversi.index')
            ->assertSee('Aturan Konversi Poin dan Reward')
            ->assertSee('Reward Non-HSE')
            ->assertSee('Target HSE')
            ->assertSeeHtml('data-endpoint="'.route('sap.aturan-konversi.reward.index').'"')
            ->assertSeeHtml('data-endpoint="'.route('sap.aturan-konversi.target-hse.index').'"')
            ->assertSeeHtml('dusk="aturan-konversi-menu"')
            ->assertSeeHtml('href="'.route('admin.exports.index').'"')
            ->assertSeeHtml('href="'.route('audit.index').'"');
    }

    #[Group('TC22-13')]
    public function test_employee_cannot_open_the_page_and_does_not_see_its_sidebar_link(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);

        $this->actingAs($employee)->get(route('sap.aturan-konversi.index'))->assertForbidden();
        $this->get(route('daily-inspections.index'))->assertOk()
            ->assertDontSeeHtml('dusk="aturan-konversi-menu"');
    }

    #[Group('TC22-14')]
    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('sap.aturan-konversi.index'))->assertRedirectToRoute('login');
    }
}
