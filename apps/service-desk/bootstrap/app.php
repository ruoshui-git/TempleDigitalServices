<?php

use App\Http\Middleware\DeskTransport;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KioskDevice;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifySessionCsrf;
use App\ServiceDesk\DeskError;
use App\Support\SanitizedErrors;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        then: static function (): void {
            Route::get('/up', static fn() => response()->json(['status' => 'ok']));
            foreach ([
                'manifest.webmanifest' => 'application/manifest+json',
                'kiosk-sw.js' => 'text/javascript; charset=UTF-8',
                'kiosk-offline.html' => 'text/html; charset=UTF-8',
                'kiosk-icons/kiosk-192.png' => 'image/png',
                'kiosk-icons/kiosk-512.png' => 'image/png',
                'kiosk-icons/kiosk-maskable-512.png' => 'image/png',
            ] as $path => $type) {
                Route::get($path, static fn(): BinaryFileResponse => response()->file(resource_path("kiosk/{$path}"), [
                    'Content-Type' => $type,
                ]));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->web(replace: [PreventRequestForgery::class => VerifySessionCsrf::class]);

        $middleware->prependToPriorityList(SubstituteBindings::class, VerifySessionCsrf::class);
        $middleware->prependToPriorityList(VerifySessionCsrf::class, KioskDevice::class);
        $middleware->prependToPriorityList(KioskDevice::class, DeskTransport::class);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(SanitizedErrors::report(...));
        $exceptions->render(static function (HttpExceptionInterface $exception, Request $request): ?Response {
            if ($request->routeIs('desk.api.*') && $exception->getStatusCode() === 419) {
                return new DeskError('E-CSRF')->render();
            }

            return null;
        });
        $exceptions->render(static function (QueryException|PDOException $exception, Request $request): ?Response {
            $code = $exception->errorInfo[1] ?? null;
            if ($request->routeIs('desk.api.*') && is_int($code) && ($code & 255) === 5) {
                $response = new DeskError('E-BUSY')->render();
                $response->headers->set('Retry-After', '1');

                return $response;
            }

            return null;
        });
        $exceptions->respond(static function (Response $response): Response {
            if ($response->getStatusCode() < 500) {
                return $response;
            }

            if (request()->routeIs('desk.api.*')) {
                return $response->getStatusCode() === 503 && $response->headers->has('Retry-After')
                    ? $response
                    : new DeskError('E-UNEXPECTED')->render();
            }

            return response()->json(
                ['message' => __('security.server_error'), 'error_id' => request()->attributes->get('tds_error_id')],
                $response->getStatusCode(),
                ['Cache-Control' => 'no-store'],
            );
        });
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', '_token']);
        $exceptions->shouldRenderJsonWhen(
            fn(Request $request) => $request->routeIs('desk.api.*') || $request->is('api/*') || $request->expectsJson(),
        );
    })
    ->create()
    ->useEnvironmentPath(Env::get('TDS_ENV_PATH', dirname(__DIR__)));
