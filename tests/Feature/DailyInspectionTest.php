<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\InspectionQuestion;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class DailyInspectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(DemoSeeder::class);
    }

    public function test_admin_cannot_open_create_daily_inspection(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('daily-inspections.create'))
            ->assertForbidden();
    }

    public function test_admin_cannot_store_daily_inspection(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('daily-inspections.store'), $this->validInspectionPayload())
            ->assertForbidden();

        $this->assertDatabaseCount('daily_inspection', 0);
    }

    public function test_admin_can_view_inspections_without_create_action(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('daily-inspections.index'))
            ->assertOk()
            ->assertViewIs('daily-inspections.index')
            ->assertViewHas('isAdmin', true)
            ->assertDontSee('+ Buat inspeksi');
    }

    public function test_hse_can_open_and_store_daily_inspection(): void
    {
        $hse = User::where('username', 'hse')->firstOrFail();

        $this->actingAs($hse)
            ->get(route('daily-inspections.create'))
            ->assertOk()
            ->assertViewIs('daily-inspections.index')
            ->assertViewHas('isAdmin', false)
            ->assertViewHas('openCreateModal', true);

        $this->actingAs($hse)
            ->post(route('daily-inspections.store'), $this->validInspectionPayload())
            ->assertRedirect(route('daily-inspections.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('daily_inspection', [
            'inspector_id' => $hse->id,
        ]);
    }

    public function test_non_hse_employee_can_open_and_store_daily_inspection(): void
    {
        $employee = User::where('username', 'karyawan')->firstOrFail();

        $this->actingAs($employee)
            ->get(route('daily-inspections.create'))
            ->assertOk()
            ->assertViewIs('daily-inspections.index')
            ->assertViewHas('isAdmin', false)
            ->assertViewHas('openCreateModal', true);

        $this->actingAs($employee)
            ->post(route('daily-inspections.store'), $this->validInspectionPayload())
            ->assertRedirect(route('daily-inspections.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('daily_inspection', [
            'inspector_id' => $employee->id,
        ]);
    }

    public function test_no_answer_requires_photo_and_description(): void
    {
        $user = User::where('username', 'karyawan')->firstOrFail();
        $area = WorkArea::where('name', 'PIT/Front Loading')->firstOrFail();
        $question = InspectionQuestion::whereBelongsTo($area)->firstOrFail();

        $response = $this->actingAs($user)->post(route('daily-inspections.store'), [
            'work_area_id' => $area->id,
            'shift_id' => Shift::where('code', 'PAGI')->firstOrFail()->id,
            'pic_department_id' => Department::where('code', 'HSE')->firstOrFail()->id,
            'inspection_date' => now()->toDateString(),
            'answers' => [
                [
                    'question_id' => (string) $question->id,
                    'answer' => 'no',
                ],
            ],
        ]);

        $response->assertSessionHasErrors([
            'answers.0.description',
            'answers.0.photo',
        ]);

        $this->assertDatabaseCount('daily_inspection', 0);
    }

    public function test_yes_answers_are_saved_with_question_snapshots(): void
    {
        $user = User::where('username', 'karyawan')->firstOrFail();
        $payload = $this->validInspectionPayload();

        $firstQuestion = InspectionQuestion::findOrFail(
            $payload['answers'][0]['question_id']
        );

        $response = $this->actingAs($user)
            ->post(route('daily-inspections.store'), $payload);

        $response->assertRedirect(route('daily-inspections.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('inspection_answer', [
            'inspection_question_id' => $firstQuestion->id,
            'question_snapshot' => $firstQuestion->question,
            'answer' => 'yes',
        ]);
    }

    public function test_employee_scope_and_forged_ownership_are_enforced(): void
    {
        $employee = User::where('username', 'karyawan')->firstOrFail();
        $other = User::where('username', 'hse')->firstOrFail();

        $payload = $this->validInspectionPayload();

        $this->actingAs($other)
            ->post(route('daily-inspections.store'), $payload)
            ->assertRedirect(route('daily-inspections.index'));

        $this->actingAs($employee)
            ->post(route('daily-inspections.store'), [
                ...$payload,
                'inspector_id' => $other->id,
                'department_id' => $other->department_id,
                'role' => 'admin',
            ])
            ->assertRedirect(route('daily-inspections.index'));

        $this->assertDatabaseHas('daily_inspection', [
            'inspector_id' => $employee->id,
            'department_id' => Department::where('code', 'HSE')->firstOrFail()->id,
        ]);

        $this->get(route('daily-inspections.index', [
            'inspector_id' => $other->id,
            'role' => 'admin',
        ]))
            ->assertOk()
            ->assertViewIs('daily-inspections.index')
            ->assertViewHas('inspections', fn ($inspections) =>
                $inspections->total() === 1
                && $inspections->first()->inspector_id === $employee->id
            )
            ->assertViewHas('isAdmin', false);

        $this->actingAs(User::where('username', 'admin')->firstOrFail())
            ->get(route('daily-inspections.index'))
            ->assertOk()
            ->assertViewIs('daily-inspections.index')
            ->assertViewHas('inspections', fn ($inspections) =>
                $inspections->total() === 2
            );
    }

    private function validInspectionPayload(): array
    {
        $area = WorkArea::where('name', 'PIT/Front Loading')->firstOrFail();

        $answers = InspectionQuestion::whereBelongsTo($area)
            ->activeOrdered()
            ->get()
            ->map(fn (InspectionQuestion $question): array => [
                'question_id' => (string) $question->id,
                'answer' => 'yes',
            ])
            ->all();

        return [
            'work_area_id' => $area->id,
            'shift_id' => Shift::where('code', 'PAGI')->firstOrFail()->id,
            'pic_department_id' => Department::where('code', 'HSE')->firstOrFail()->id,
            'inspection_date' => now()->toDateString(),
            'answers' => $answers,
        ];
    }
}
