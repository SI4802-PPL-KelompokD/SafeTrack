<?php

namespace App\Http\Controllers;

use App\Services\DashboardService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

class DashboardController extends Controller
{
    public function __construct(
        protected DashboardService $dashboardService
    ) {}

    /**
     * Menampilkan halaman Dashboard (Ringkasan) sesuai role pengguna (UC-05).
     */
    public function index(Request $request): View
    {
        $user = $request->user();

        try {
            $dashboardData = $this->dashboardService->getDashboardData($user);

            return view('dashboard', [
                'dashboardData' => $dashboardData,
                'dashboardError' => null,
                'sapSummary' => $dashboardData['sap']['summary'] ?? null,
            ]);
        } catch (Throwable $e) {
            Log::error('Gagal memuat data dashboard SafeTrack: ' . $e->getMessage(), [
                'user_id' => $user?->id,
                'exception' => $e,
            ]);

            return view('dashboard', [
                'dashboardData' => null,
                'dashboardError' => 'Data dashboard tidak dapat dimuat saat ini karena gangguan sistem. Silakan muat ulang halaman beberapa saat lagi.',
                'sapSummary' => null,
            ]);
        }
    }
}
