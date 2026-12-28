<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    private const ACCOUNT_UNAVAILABLE_MESSAGE = 'Akun Anda berstatus nonaktif atau telah dihapus. Silakan hubungi Administrator atau tim HSE.';

    /**
     * Memastikan akun pengguna yang mengakses endpoint autentikasi berstatus aktif dan tidak di-soft-delete.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        $sessionUserId = $request->session()->get(Auth::guard('web')->getName());
        $account = $user?->exists ? User::withTrashed()->find($user->getAuthIdentifier()) : $user;
        if (! $account && $sessionUserId) {
            $account = User::withTrashed()->find($sessionUserId);
        }

        $sessionEnded = config('session.driver') === 'database'
            && DB::connection(config('session.connection'))->table(config('session.table'))
                ->where('id', $request->session()->getId())->where('is_active', false)->exists();

        if (! $user && ! $sessionUserId && ! $sessionEnded) {
            return $next($request);
        }

        $accountUnavailable = ! $account || ! $account->is_active || $account->trashed();
        if (! $sessionEnded && ! $accountUnavailable) {
            return $next($request);
        }

        $userId = $account?->getAuthIdentifier() ?? $sessionUserId;
        if ($userId && $accountUnavailable) {
            DB::connection(config('session.connection'))->table(config('session.table'))
                ->where('user_id', $userId)->where('is_active', true)
                ->update(['is_active' => false, 'logout_at' => now(), 'payload' => '']);
        }

        Auth::logout();
        $request->session()->flush();
        $request->session()->migrate(false);
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => self::ACCOUNT_UNAVAILABLE_MESSAGE], 403);
        }

        return redirect()->route('login')->withErrors(['login' => self::ACCOUNT_UNAVAILABLE_MESSAGE]);
    }
}
