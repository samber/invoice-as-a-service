<?php

use App\Helpers\TrustedProxies;
use App\Http\Middleware\LimitRequestSize;
use App\Http\Middleware\RequireApiToken;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        // Web routes skip the "web" middleware group (cookies, session, CSRF): the app is stateless.
        then: function () {
            Route::group([], base_path('routes/web.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The API is stateless: cap each client at 120 requests per minute.
        // LimitRequestSize and RequireApiToken run after the throttle, so rejected requests count against the limit.
        // RequireApiToken lets every request through when API_TOKEN is unset.
        $middleware->api(prepend: ['throttle:120,1', LimitRequestSize::class], append: [RequireApiToken::class]);
    })
    // The limiter is keyed on $request->ip(). Behind a load balancer that is the balancer's
    // address, unless the proxy is trusted. TRUSTED_PROXIES defaults to trusting the direct
    // peer, see TrustedProxies for the other values.
    // This runs while the app boots, not in withMiddleware(): that callback fires before the
    // .env file is loaded, so it would only see variables of the real process environment.
    // Always an array or "*", never null, so a previous value cannot linger in the static state.
    ->booting(function (): void {
        TrustProxies::at(TrustedProxies::parse(env('TRUSTED_PROXIES')));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
