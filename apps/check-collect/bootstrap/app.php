<?php

use App\CheckCollect\ContractError;
use App\CheckCollect\ContractViolation;
use App\Http\Controllers\MemberPageController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\MemberRequest;
use App\Http\Middleware\RequireHttps;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifySessionCsrf;
use App\Support\Locale;
use App\Support\SanitizedErrors;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$usesCheckContract = static fn(Request $request): bool => $request->routeIs(
    'member.*',
    'collector.checks.*',
    'collector.batches.*',
    'secretary.batches.*',
    'batches.reports.*',
    'admin.batches.amend',
);

$formatExceptionResponse = static function (Response $response) use ($usesCheckContract): Response {
    if ($usesCheckContract(request())) {
        if ($response->getStatusCode() >= 500 && $response->getStatusCode() !== 503) {
            $response = response()->json(
                ['error' => ['code' => 'E-UNEXPECTED', 'message' => __('check_collect.errors.E-UNEXPECTED')]],
                500,
                ['Cache-Control' => 'private, no-store'],
            );
        }

        return request()->routeIs('member.*') ? MemberRequest::headers($response) : $response;
    }
    if ($response->getStatusCode() < 500) {
        return $response;
    }

    return response()->json(
        ['message' => __('security.server_error'), 'error_id' => request()->attributes->get('tds_error_id')],
        $response->getStatusCode(),
        ['Cache-Control' => 'no-store'],
    );
};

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
        $middleware->group('member', [MemberRequest::class]);
        $middleware->trimStrings(except: [static fn(Request $request) => $request->is('s/*')]);
        $middleware->convertEmptyStringsToNull(except: [static fn(Request $request) => $request->is('s/*')]);
        $middleware->web(replace: [PreventRequestForgery::class => VerifySessionCsrf::class]);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) use ($usesCheckContract, $formatExceptionResponse): void {
        $exceptions->report(SanitizedErrors::report(...));
        $exceptions->render(static function (HttpExceptionInterface $error, Request $request): ?Response {
            if ($error->getStatusCode() !== 419 || !$request->expectsJson()) {
                return null;
            }

            $cookie = $request->cookie(Locale::COOKIE);
            $locale = is_string($cookie) ? Locale::tryFrom($cookie) : null;

            return response()->json(
                [
                    'error' => [
                        'code' => 'E-CSRF',
                        'message' => __('check_collect.errors.E-CSRF', [], ($locale ?? Locale::Chinese)->laravel()),
                    ],
                ],
                419,
                ['Cache-Control' => 'private, no-store'],
            );
        });
        $exceptions->render(static function (ContractViolation $error, Request $request): ?Response {
            if (!$request->routeIs('member.*') || $request->routeIs('member.api.*', 'member.photo')) {
                return null;
            }

            return MemberPageController::page(
                'unavailable',
                [
                    'code' => $error->error->value,
                ],
                $error->getStatusCode(),
            )->withHeaders($error->getHeaders());
        });
        $exceptions->render(static function (PostTooLargeException $error, Request $request): ?Response {
            if (!$request->is('s/*')) {
                return null;
            }
            app()->setLocale(MemberRequest::locale($request)->laravel());

            return MemberRequest::headers(response()->json([
                'error' => [
                    'code' => ContractError::ImageSize->value,
                    'message' => __('check_collect.errors.E-IMG-SIZE'),
                ],
            ], 413));
        });
        $exceptions->render(static function (PDOException $error, Request $request) use (
            $usesCheckContract,
        ): ?Response {
            $cause = $error->getPrevious() ?? $error;
            $code = $cause instanceof PDOException ? $cause->errorInfo[1] ?? null : null;
            if (!$usesCheckContract($request) || !is_int($code) || ($code & 255) !== 5) {
                return null;
            }

            return response()->json(
                [
                    'error' => ['code' => 'E-BUSY', 'message' => __('check_collect.errors.E-BUSY')],
                ],
                503,
                ['Retry-After' => '1', 'Cache-Control' => 'private, no-store'],
            );
        });
        $exceptions->respond($formatExceptionResponse);
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', '_token']);
        $exceptions->shouldRenderJsonWhen(
            fn(Request $request) => (
                $request->is('api/*')
                || $request->routeIs('member.api.*')
                || $request->expectsJson()
            ),
        );
    })
    ->create()
    ->useEnvironmentPath(Env::get('TDS_ENV_PATH', dirname(__DIR__)));
