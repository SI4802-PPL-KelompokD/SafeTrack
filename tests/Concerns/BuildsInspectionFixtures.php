<?php

namespace Tests\Concerns;

use App\Models\DailyInspection;
use App\Models\InspectionFinding;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Data uji inspeksi harian dan temuan untuk PBI-25 (review Admin dan tindak lanjut PIC).
 */
trait BuildsInspectionFixtures
{
    /** @var array<int, string> */
    protected const FINDING_DESCRIPTIONS = [
        'Jalur evakuasi di area front loading tertutup tumpukan material.',
        'Pekerja tidak mengenakan helm saat unit beroperasi.',
    ];

    protected function userByUsername(string $username): User
    {
        return User::where('username', $username)->firstOrFail();
    }

    protected function maintenanceDepartmentId(): int
    {
        return (int) (DB::table('departments')->where('code', 'MNT')->value('id')
            ?? DB::table('departments')->insertGetId([
                'code' => 'MNT',
                'name' => 'Maintenance',
                'is_hse' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
    }

    /**
     * Buat inspeksi lengkap dengan jawaban per pertanyaan aktif area. Jawaban "no" otomatis menjadi temuan.
     *
     * @param  array<int, string>  $answers  Jawaban per urutan pertanyaan (yes, no, atau na).
     * @param  array{status?: string, findingStatus?: string, withPhotos?: bool}  $options
     */
    protected function createInspection(
        string $areaName,
        int $departmentId,
        array $answers,
        array $options = []
    ): DailyInspection {
        $area = WorkArea::where('name', $areaName)->firstOrFail();
        $inspector = $this->userByUsername('hse');

        $inspection = DailyInspection::create([
            'client_request_id' => (string) Str::uuid(),
            'inspector_id' => $inspector->id,
            'department_id' => $departmentId,
            'work_area_id' => $area->id,
            'shift_id' => Shift::where('code', 'PAGI')->firstOrFail()->id,
            'inspection_date' => now()->toDateString(),
            'status' => $options['status'] ?? 'submitted',
        ]);

        $questions = $area->questions()->activeOrdered()->get()->values();

        foreach ($questions as $index => $question) {
            $answerValue = $answers[$index] ?? 'yes';

            $answer = $inspection->answers()->create([
                'inspection_question_id' => $question->id,
                'question_snapshot' => $question->question,
                'answer' => $answerValue,
                'notes' => $answerValue === 'no' ? (self::FINDING_DESCRIPTIONS[$index - 1] ?? 'Kondisi tidak sesuai standar.') : null,
            ]);

            if ($answerValue !== 'no') {
                continue;
            }

            DB::table('detail_daily_inspection')->insert([
                'inspection_answer_id' => $answer->id,
                'pic_id' => null,
                'description' => self::FINDING_DESCRIPTIONS[$index - 1] ?? 'Kondisi tidak sesuai standar.',
                'status' => $options['findingStatus'] ?? 'open',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($options['withPhotos'] ?? false) {
                DB::table('inspection_photos')->insert([
                    'inspection_answer_id' => $answer->id,
                    'uploaded_by' => $inspector->id,
                    'disk' => 'local',
                    'path' => 'inspection-photos/temuan_'.$answer->id.'.jpg',
                    'original_name' => 'temuan_'.$answer->id.'.jpg',
                    'mime_type' => 'image/jpeg',
                    'size_bytes' => 120000,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return $inspection->refresh();
    }

    /**
     * @return Collection<int, InspectionFinding>
     */
    protected function findingsOf(DailyInspection $inspection)
    {
        return InspectionFinding::query()
            ->whereIn('inspection_answer_id', $inspection->answers()->select('id'))
            ->orderBy('id')
            ->get();
    }
}
