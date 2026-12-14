<?php

namespace App\Http\Controllers;

use App\Http\Requests\SafetyTalkFilterRequest;
use App\Http\Requests\StoreSafetyTalkRequest;
use App\Models\SafetyTalk;
use App\Services\SafetyTalkService;
use App\Support\IdFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * PBI-20 — Pencatatan Safety Talk (karyawan) + daftar/detail untuk semua peran.
 */
class SafetyTalkController extends Controller
{
    public function index(SafetyTalkFilterRequest $request): View
    {
        Gate::authorize('viewAny', SafetyTalk::class);

        $user = $request->user();
        $archive = $user->isAdmin() && $request->boolean('archive');
        $base = SafetyTalk::query()->visibleTo($user);

        $stats = null;
        if (! $archive) {
            [$monthStart, $monthEnd] = IdFormat::currentMonthRangeUtc();
            $stats = [
                'total' => (clone $base)->count(),
                'verified' => (clone $base)->verified()->count(),
                'pending' => (clone $base)->pending()->count(),
                'this_month' => (clone $base)->whereBetween('held_at', [$monthStart, $monthEnd])->count(),
            ];
        }

        $talks = (clone $base)
            ->with(['creator:id,name', 'department:id,name'])
            ->when($archive, fn ($q) => $q->onlyTrashed())
            ->filter($request->validated())
            ->orderByDesc('held_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('safety-talks.index', [
            'talks' => $talks,
            'stats' => $stats,
            'archive' => $archive,
            'isAdmin' => $user->isAdmin(),
            'filters' => $request->validated(),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', SafetyTalk::class);

        $user = $request->user()->loadMissing('department:id,name');

        return view('safety-talks.create', [
            'user' => $user,
            'clientRequestId' => (string) Str::uuid(),
            'today' => IdFormat::today(),
        ]);
    }

    public function store(StoreSafetyTalkRequest $request, SafetyTalkService $service): RedirectResponse
    {
        [$talk, $created] = $service->record($request->user(), $request->validated());

        return redirect()
            ->route('safety-talks.show', $talk)
            ->with('success', $created
                ? 'Safety Talk dicatat dan menunggu verifikasi HSE.'
                : 'Safety Talk ini sudah tercatat sebelumnya.');
    }

    public function show(Request $request, SafetyTalk $safetyTalk): View
    {
        Gate::authorize('view', $safetyTalk);

        $safetyTalk->load(['creator:id,name', 'department:id,name', 'verifier:id,name', 'deleter:id,name']);

        return view('safety-talks.show', [
            'talk' => $safetyTalk,
            'isAdmin' => $request->user()->isAdmin(),
        ]);
    }
}
