<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class RequireHttps
{
    public function __construct(
        private readonly Router $router,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isSecure() || (bool) config('tds.demo') && $this->isMemberRoute($request)) {
            return $next($request);
        }

        $origin = rtrim((string) config('app.url'), '/');
        abort_unless(
            in_array($request->method(), ['GET', 'HEAD'], true)
            && parse_url($origin, PHP_URL_SCHEME) === 'https'
            && is_string(parse_url($origin, PHP_URL_HOST)),
            404,
        );

        return redirect()->away($origin . $request->getRequestUri(), 308);
    }

    private function isMemberRoute(Request $request): bool
    {
        try {
            $route = $this->router->getRoutes()->match($request);
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return false;
        }

        return in_array('member', $route->middleware(), true);
    }
}
