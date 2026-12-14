<?php

namespace App\Http\Controllers;

use App\Http\Requests\ArchiveSafetyTalkRequest;
use App\Http\Requests\VerifySafetyTalkRequest;
use App\Models\SafetyTalk;
use App\Services\SafetyTalkService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * PBI-22 — Verifikasi dan kelola (arsip/pulihkan) Safety Talk. Route berada di grup middleware `admin`.
 */
class SafetyTalkManagementController extends Controller
{
    public function __construct(private readonly SafetyTalkService $service)
    {
    }

    public function verify(VerifySafetyTalkRequest $request, SafetyTalk $safetyTalk): RedirectResponse
    {
        Gate::authorize('verify', $safetyTalk);

        $ok = $this->service->verify($safetyTalk, $request->user(), $request->validated('note'));

        if (! $ok) {
            return redirect()
                ->route('safety-talks.show', $safetyTalk)
                ->with('error', 'Safety Talk sudah diverifikasi atau diarsipkan.');
        }

        return redirect()
            ->route('safety-talks.show', $safetyTalk)
            ->with('success', 'Kegiatan terverifikasi. Pencapaian SAP diperbarui.');
    }

    public function archive(ArchiveSafetyTalkRequest $request, SafetyTalk $safetyTalk): RedirectResponse
    {
        Gate::authorize('archive', $safetyTalk);

        $ok = $this->service->archive($safetyTalk, $request->user(), $request->validated('reason'));

        if (! $ok) {
            return redirect()->route('safety-talks.index')->with('error', 'Safety Talk sudah diarsipkan.');
        }

        return redirect()
            ->route('safety-talks.index')
            ->with('success', 'Safety talk diarsipkan. SAP diperbarui.');
    }

    public function restore(Request $request, SafetyTalk $safetyTalk): RedirectResponse
    {
        Gate::authorize('restore', $safetyTalk);

        $ok = $this->service->restore($safetyTalk, $request->user());

        if (! $ok) {
            return redirect()
                ->route('safety-talks.show', $safetyTalk)
                ->with('error', 'Safety Talk tidak sedang diarsipkan.');
        }

        return redirect()
            ->route('safety-talks.show', $safetyTalk)
            ->with('success', 'Safety talk dipulihkan. SAP diperbarui.');
    }
}
