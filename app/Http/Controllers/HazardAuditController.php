<?php

namespace App\Http\Controllers;

use App\Support\IdFormat;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class HazardAuditController extends Controller
{
    private const ACTIONS = [
        'tambah' => 'Tambah',
        'ubah' => 'Ubah',
        'hapus' => 'Hapus',
        'pulihkan' => 'Pulihkan',
    ];

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', Rule::in(array_keys(self::ACTIONS))],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        try {
            $query = $this->entries();
            $term = $filters['q'] ?? null;

            if (filled($term)) {
                $like = '%'.IdFormat::escapeLike($term).'%';
                $query->where(function (Builder $matches) use ($like, $term): void {
                    $matches->whereLike('users.name', $like)->orWhereLike('audit_logs.action', $like);

                    if (str_contains('hapus', mb_strtolower($term))) {
                        $matches->orWhere('audit_logs.action', 'arsip');
                    }

                    if (ctype_digit($term)) {
                        $matches->orWhere('audit_logs.entity_id', $term);
                    }
                });
            }

            if ($action = $filters['action'] ?? null) {
                $query->whereIn('audit_logs.action', $action === 'hapus' ? ['hapus', 'arsip'] : [$action]);
            }

            if ($date = $filters['date'] ?? null) {
                $query->whereBetween('audit_logs.created_at', [IdFormat::startOfDayUtc($date), IdFormat::endOfDayUtc($date)]);
            }

            $logs = $query->orderByDesc('audit_logs.created_at')->orderByDesc('audit_logs.id')
                ->paginate(15)->appends($filters);
        } catch (QueryException $exception) {
            return $this->loadError($exception);
        }

        return response()->view('audit.index', ['logs' => $logs, 'filters' => $filters, 'actions' => self::ACTIONS]);
    }

    public function show(string $id): Response
    {
        try {
            $log = $this->entries()->where('audit_logs.id', $id)->first();
        } catch (QueryException $exception) {
            return $this->loadError($exception);
        }

        abort_if($log === null, 404);

        return response()->view('audit.show', [
            'log' => $log,
            'actions' => self::ACTIONS,
            'before' => json_decode($log->before_values ?? '{}', true) ?? [],
            'after' => json_decode($log->after_values ?? '{}', true) ?? [],
        ]);
    }

    private function entries(): Builder
    {
        return DB::table('audit_logs')
            ->leftJoin('users', 'users.id', '=', 'audit_logs.actor_id')
            ->where('audit_logs.entity_type', 'hazard_report')
            ->whereIn('audit_logs.action', [...array_keys(self::ACTIONS), 'arsip'])
            ->select('audit_logs.*', 'users.name as actor_name');
    }

    private function loadError(QueryException $exception): Response
    {
        report($exception);

        return response()->view('audit.error', [], 500);
    }
}
