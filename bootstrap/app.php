<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureInspectionUser;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'active' => EnsureUserIsActive::class,
            'inspection-user' => EnsureInspectionUser::class,
        ]);
        $middleware->appendToGroup('web', EnsureUserIsActive::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnsureUserIsActive::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request): ?Response {
            if ($exception->getStatusCode() !== 403) {
                return null;
            }

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => 'Akses ditolak.'], 403);
            }

            $feature = 'ini';
            foreach (config('access.features', []) as $pattern => $label) {
                if (Str::is($pattern, $request->route()?->getName() ?? '')) {
                    $feature = $label;
                    break;
                }
            }

            $user = $request->user();
            $user?->loadMissing('department');
            $roleLabel = match (true) {
                $user?->isAdmin() === true => 'Admin/HSE',
                $user?->role === 'employee' && (bool) $user->department?->is_hse => 'Karyawan HSE',
                $user?->role === 'employee' => 'Karyawan',
                default => 'Tidak dikenal',
            };

            return response()->view('errors.403', [
                'title' => 'Akses ditolak',
                'pageTitle' => 'Akses Ditolak',
                'accessDenied' => true,
                'accessRoleLabel' => $roleLabel,
                'feature' => $feature,
                'user' => $user,
                'roleLabel' => $roleLabel,
            ], 403);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
