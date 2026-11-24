<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // Customer mobile API (stateless, bearer tokens): docs/modules/customer-api.md
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            \App\Http\Middleware\SetTenantContext::class,
            \App\Http\Middleware\TrackDevice::class,
            \App\Http\Middleware\RequireMfa::class,
            \App\Http\Middleware\SecurityHeaders::class,
        ]);
        // Tenant context must exist before route-model binding so bound records are tenant-scoped.
        $middleware->prependToPriorityList(before: \Illuminate\Routing\Middleware\SubstituteBindings::class, prepend: \App\Http\Middleware\SetTenantContext::class);
        // Mobile API: no session/cookies/CSRF; context + auth come from headers (docs/modules/customer-api.md).
        $middleware->api(prepend: [\App\Http\Middleware\Api\ApiContext::class]);
        $middleware->prependToPriorityList(before: \Illuminate\Routing\Middleware\SubstituteBindings::class, prepend: \App\Http\Middleware\Api\AuthenticateApiToken::class);
        $middleware->prependToPriorityList(before: \App\Http\Middleware\Api\AuthenticateApiToken::class, prepend: \App\Http\Middleware\Api\ApiContext::class);
        $middleware->alias([
            'api.auth' => \App\Http\Middleware\Api\AuthenticateApiToken::class,
            'type' => \App\Http\Middleware\EnsureUserType::class,
            'feature' => \App\Http\Middleware\RequireFeature::class,
        ]);
        $middleware->validateCsrfTokens(except: ['webhooks/*']);
        $middleware->redirectGuestsTo(fn ($request) => $request->is('platform*') ? route('platform.login') : ($request->is('ops*', 'vendor*') ? route('staff.login') : route('home')));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([\App\Exceptions\DomainException::class]);
        $exceptions->render(function (\App\Exceptions\TenantIsolationViolation $e, $request) {
            report($e);
            if ($request->is('api/*')) {
                return null; // rendered as JSON 404 below
            }
            abort(404);
        });
        // Customer mobile API: every error is JSON with a stable code and a user-safe message; never internals.
        $exceptions->render(function (\Throwable $e, $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $err = fn (string $code, string $msg, int $status, array $fields = []) => \App\Http\Middleware\Api\ApiContext::error($code, $msg, $status, $fields);

            return match (true) {
                $e instanceof \App\Exceptions\DomainException => $err('business_rule', $e->getMessage(), 422),
                $e instanceof \Illuminate\Validation\ValidationException => $err('validation', __('Please check the highlighted fields.'), 422, $e->errors()),
                $e instanceof \Illuminate\Auth\AuthenticationException => $err('unauthenticated', __('Your session has expired. Please sign in again.'), 401),
                $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException, $e instanceof \App\Exceptions\TenantIsolationViolation
                    => $err('not_found', __('The record no longer exists or is not accessible.'), 404),
                $e instanceof \Illuminate\Http\Exceptions\ThrottleRequestsException => $err('rate_limited', __('Too many requests. Please wait and try again.'), 429),
                $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface => $err(match ($e->getStatusCode()) {
                    403 => 'forbidden', 404 => 'not_found', 405 => 'method_not_allowed', 413 => 'payload_too_large', default => 'http_error' },
                    $e->getStatusCode() === 404 ? __('The record no longer exists or is not accessible.') : ($e->getMessage() ?: __('The request could not be completed.')), $e->getStatusCode()),
                default => tap($err('server_error', __('Something went wrong on our side. Please try again.'), 500), fn () => report($e)),
            };
        });
    })->create();
