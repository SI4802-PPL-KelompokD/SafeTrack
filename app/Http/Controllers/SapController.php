<?php

namespace App\Http\Controllers;

use App\Models\SapMonthlySummary;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

/**
 * PBI-10: Monitoring Pencapaian SAP (UC-24 / FR-26) - READ ONLY.
 *
 * Controller ini hanya MEMBACA rekap yang ada di sap_monthly_summaries.
 * Tidak ada perhitungan poin, refresh, konversi reward, atau pemenuhan target
 * (itu PBI-23 dan PBI-24 di Sprint 2).
 */
class SapController extends Controller
{
    /**
     * Target bulanan HSE bersifat tetap dan tidak dikonfigurasi Admin.
     * Safety Talk ditampilkan sebagai realisasi saja (tanpa target).
     */
    public const TARGET_HAZARD = 4;

    public const TARGET_INSPECTION = 3;

    public function index(Request $request): View
    {
        $validated = $request->validate([
            'month' => ['sometimes', 'required', 'integer', 'between:1,12'],
            'year' => ['sometimes', 'required', 'integer', 'between:2000,2050'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $selectedYear = (int) ($validated['year'] ?? Carbon::now()->year);
        $selectedMonth = (int) ($validated['month'] ?? Carbon::now()->month);

        $periodCarbon = Carbon::createFromDate($selectedYear, $selectedMonth, 1)->startOfMonth();
        $periodDate = $periodCarbon->format('Y-m-01');
        $search = trim($validated['search'] ?? '');

        $user = $request->user();
        $user->loadMissing('department');

        // UC-24 langkah 2: sistem mengidentifikasi role pengguna.
        if ($user->isAdmin()) {
            $data = $this->adminData($periodDate, $search);
        } else {
            abort_unless($user->role === 'employee' && $user->department !== null, 403);
            $data = $this->employeeData($user, $periodDate);
        }

        return view('sap.index', $data + [
            'selectedYear' => $selectedYear,
            'selectedMonth' => $selectedMonth,
            'periodCarbon' => $periodCarbon,
            'periodDate' => $periodDate,
            'search' => $search,
        ]);
    }

    /**
     * UC-24 langkah 3: Admin melihat target dan pencapaian seluruh karyawan HSE,
     * serta Top 3 kontribusi karyawan Non-HSE.
     */
    protected function adminData(string $periodDate, string $search): array
    {
        $summaries = collect();
        $hseRows = collect();
        $dataError = false;

        try {
            $searchUsers = static function ($query) use ($search): void {
                if ($search === '') {
                    return;
                }

                $query->where(function ($q) use ($search): void {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%")
                        ->orWhereHas('employeeRegistry', function ($r) use ($search): void {
                            $r->where('nik', 'like', "%{$search}%")
                                ->orWhere('full_name', 'like', "%{$search}%");
                        });
                });
            };

            // Top 3 Non-HSE: diurut dari jumlah kontribusi (hazard + inspeksi + safety talk).
            $table = (new SapMonthlySummary)->getTable();
            $contributionSql = "({$table}.hazard_count + {$table}.inspection_count + {$table}.safety_talk_count)";

            $summaries = SapMonthlySummary::query()
                ->with(['user.employeeRegistry', 'department'])
                ->where('period', $periodDate)
                ->where('is_hse_snapshot', false)
                ->whereRaw("{$contributionSql} > 0")
                ->whereHas('user', function ($query) use ($searchUsers): void {
                    $query->where('role', 'employee')
                        ->whereHas('department', fn ($d) => $d->where('is_hse', false));
                    $searchUsers($query);
                })
                ->orderByRaw("{$contributionSql} desc")
                ->orderBy('user_id')
                ->limit(3)
                ->get();

            // Pencapaian karyawan HSE terhadap target.
            $hseSummaries = SapMonthlySummary::query()
                ->with(['user.employeeRegistry', 'department'])
                ->where('period', $periodDate)
                ->where('is_hse_snapshot', true)
                ->whereHas('user', function ($query) use ($searchUsers): void {
                    $query->where('role', 'employee')
                        ->whereHas('department', fn ($d) => $d->where('is_hse', true));
                    $searchUsers($query);
                })
                ->orderBy('user_id')
                ->paginate(15)
                ->withQueryString();

            $hseRows = $hseSummaries->through(fn (SapMonthlySummary $s): array => [
                'name' => $s->user?->name ?? 'Karyawan',
                'department' => $s->department?->name ?? '-',
                'hazard' => $this->progress((int) $s->hazard_count, self::TARGET_HAZARD),
                'inspection' => $this->progress((int) $s->inspection_count, self::TARGET_INSPECTION),
                'safety_talk' => ['actual' => (int) $s->safety_talk_count],
            ]);
        } catch (Throwable $e) {
            Log::error('Gagal memuat monitoring pencapaian SAP.', [
                'period' => $periodDate,
                'exception' => $e,
            ]);

            $summaries = collect();
            $hseRows = collect();
            $dataError = true;
        }

        return [
            'userIsAdmin' => true,
            'summaries' => $summaries,
            'hseRows' => $hseRows,
            'targetHazard' => self::TARGET_HAZARD,
            'targetInspection' => self::TARGET_INSPECTION,
            'dataError' => $dataError,
        ];
    }

    /**
     * UC-24 langkah 4-5: karyawan hanya melihat data miliknya sendiri.
     * - HSE     : target, realisasi, persentase, sisa target.
     * - Non-HSE : akumulasi kontribusi (0 jika belum ada).
     */
    protected function employeeData($user, string $periodDate): array
    {
        $isHse = (bool) $user->department->is_hse;

        $employeeSap = [
            'hazard' => $this->progress(0, self::TARGET_HAZARD),
            'inspection' => $this->progress(0, self::TARGET_INSPECTION),
            'safety_talk' => 0,
            'total_contribution' => 0,
            'has_data' => false,
        ];
        $dataError = false;

        try {
            $summary = SapMonthlySummary::query()
                ->where('user_id', $user->id)
                ->where('period', $periodDate)
                ->where('is_hse_snapshot', $isHse)
                ->first();

            if ($summary) {
                $hazard = (int) $summary->hazard_count;
                $inspection = (int) $summary->inspection_count;
                $safetyTalk = (int) $summary->safety_talk_count;

                $employeeSap['hazard'] = $this->progress($hazard, self::TARGET_HAZARD);
                $employeeSap['inspection'] = $this->progress($inspection, self::TARGET_INSPECTION);
                $employeeSap['safety_talk'] = $safetyTalk;
                $employeeSap['total_contribution'] = $hazard + $inspection + $safetyTalk;
                // Alternatif (A1/A2): has_data=false -> Blade tampilkan "belum terdapat data pencapaian".
                $employeeSap['has_data'] = $employeeSap['total_contribution'] > 0;
            }
        } catch (Throwable $e) {
            Log::error('Gagal memuat pencapaian SAP karyawan.', [
                'user_id' => $user->id,
                'period' => $periodDate,
                'exception' => $e,
            ]);
            $dataError = true;
        }

        return [
            'userIsAdmin' => false,
            'userIsHse' => $isHse,
            'userName' => $user->name,
            'employeeSap' => $employeeSap,
            'dataError' => $dataError,
        ];
    }

    /**
     * Realisasi vs target untuk tampilan (bukan perhitungan poin SAP).
     */
    protected function progress(int $actual, int $target): array
    {
        return [
            'actual' => $actual,
            'target' => $target,
            'percentage' => $target > 0 ? min(100.0, round(($actual / $target) * 100, 1)) : null,
            'remaining' => max($target - $actual, 0),
        ];
    }
}