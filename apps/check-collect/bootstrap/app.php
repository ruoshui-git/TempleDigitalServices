<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\MemberRequest;
use App\Http\Middleware\RequireHttps;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifySessionCsrf;
use App\Support\SanitizedErrors;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        then: static function (): void {
            Route::get('/up', static fn() => response()->json(['status' => 'ok']));
            Route::prefix('s')
                ->middleware('member')
                ->group(__DIR__ . '/../routes/member.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->append(RequireHttps::class);
        $middleware->group('member', [MemberRequest::class, 'throttle:60,1']);
        $middleware->web(replace: [PreventRequestForgery::class => VerifySessionCsrf::class]);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(SanitizedErrors::report(...));
        $exceptions->respond(static function (Response $response): Response {
            if ($response->getStatusCode() < 500) {
                return $response;
            }

            return response()->json(
                ['message' => __('security.server_error'), 'error_id' => request()->attributes->get('tds_error_id')],
                $response->getStatusCode(),
                ['Cache-Control' => 'no-store'],
            );
        });
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', '_token']);
        $exceptions->shouldRenderJsonWhen(fn(Request $request) => $request->is('api/*') || $request->expectsJson());
    })
    ->create()
    ->useEnvironmentPath(Env::get('TDS_ENV_PATH', dirname(__DIR__)));
