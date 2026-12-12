<?php

namespace Tests\Feature;

use App\Models\InspectionQuestion;
use App\Models\User;
use App\Models\WorkArea;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsMasterDataAdmin;
use Tests\TestCase;

/**
 * PBI-19 (ST-29) Kelola Pertanyaan Inspeksi.
 */
class InspectionQuestionManagementTest extends TestCase
{
    use ActsAsMasterDataAdmin;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    public function test_inactive_questions_are_listed_last(): void
    {
        $area = WorkArea::factory()->create();
        $off = InspectionQuestion::factory()->create(['work_area_id' => $area->id, 'sort_order' => 1, 'is_active' => false]);
        $on = InspectionQuestion::factory()->create(['work_area_id' => $area->id, 'sort_order' => 9, 'is_active' => true]);

        $this->actingAs($this->admin())
            ->get(route('admin.work-areas.show', $area))
            ->assertViewHas('questions', fn ($questions) => $questions->pluck('id')->all() === [$on->id, $off->id]);
    }

    public function test_add_update_and_disable_question_preserves_record_and_audit(): void
    {
        $area = WorkArea::factory()->create();
        $this->actingAs($this->admin())->post(route('admin.work-areas.questions.store', $area), $this->identity(['question' => 'APAR tersedia?', 'sort_order' => 1]))->assertSessionHas('success');
        $question = $area->questions()->firstOrFail();
        $this->patch(route('admin.work-areas.questions.toggle-status', [$area, $question]), $this->identity(['is_active' => false]))->assertSessionHas('success');
        $this->put(route('admin.work-areas.questions.update', [$area, $question]), $this->identity(['question' => 'APAR layak?', 'sort_order' => 2]))->assertSessionHas('success');
        $this->assertFalse($question->fresh()->is_active);
        $this->assertNull($question->fresh()->deleted_at);
        $this->assertAudit('inspection_question.status_changed', $question->id);
    }

    public function test_duplicate_question_order_and_owner_validation(): void
    {
        $question = InspectionQuestion::firstOrFail();
        $data = $this->identity(['question' => $question->question, 'sort_order' => 1]);
        $this->actingAs($this->admin())->post(route('admin.work-areas.questions.store', $question->workArea), $data)->assertSessionHasErrors('question');
        $other = WorkArea::factory()->create();
        $this->post(route('admin.work-areas.questions.store', $other), $data)->assertSessionHas('success');
        $this->put(route('admin.work-areas.questions.update', [$question->workArea, $question]), $this->identity(['question' => 'Test?', 'sort_order' => 0]))->assertSessionHasErrors('sort_order');
        $this->put(route('admin.work-areas.questions.update', [$other, $question]), $data)->assertNotFound();
    }

    public function test_question_delete_endpoint_is_unavailable_and_record_remains(): void
    {
        $area = WorkArea::factory()->create();
        $question = InspectionQuestion::factory()->create(['work_area_id' => $area->id]);

        $this->actingAs($this->admin())
            ->delete('/admin/work-areas/'.$area->id.'/questions/'.$question->id, $this->identity())
            ->assertStatus(405);

        $this->assertNotSoftDeleted('inspection_questions', ['id' => $question->id]);
    }

    public function test_employee_cannot_call_question_endpoints_or_change_data(): void
    {
        $employee = User::where('username', 'karyawan')->firstOrFail();
        $area = WorkArea::firstOrFail();
        $question = $area->questions()->firstOrFail();
        $before = [];
        foreach (['inspection_questions', 'audit_logs'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        $this->actingAs($employee);
        foreach ([
            ['POST', route('admin.work-areas.questions.store', $area)],
            ['PUT', route('admin.work-areas.questions.update', [$area, $question])],
            ['PATCH', route('admin.work-areas.questions.toggle-status', [$area, $question])],
        ] as [$method, $url]) {
            $this->json($method, $url, ['role' => 'super_admin', 'userId' => $employee->id + 1])->assertForbidden();
        }

        foreach ($before as $table => $snapshot) {
            $this->assertSame($snapshot, DB::table($table)->orderBy('id')->get()->toJson());
        }
    }
}
