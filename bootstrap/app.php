<?php

use App\Http\Middleware\EnforceIdleTimeout;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsurePinIsSet;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserInDepartment;
use App\Http\Middleware\PreventCachingSignedInPages;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\VerifyPrinterBridgeToken;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
            'department' => EnsureUserInDepartment::class,
            'printer-bridge' => VerifyPrinterBridgeToken::class,
            'customer.department' => \App\Http\Middleware\ResolveCustomerDepartment::class,
            'not-department' => \App\Http\Middleware\EnsureNotInDepartment::class,
            'spaces.every-pos' => \App\Http\Middleware\SuperadminSeesEveryPosSpaces::class,
        ]);

        // A customer page's POS comes from its table's token, so it has to
        // be known before that table is looked up (route-model binding).
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\ResolveCustomerDepartment::class,
        );
        // Likewise a Superadmin's every-POS Spaces pages: a Minibar space
        // has to be found when it is looked up.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\SuperadminSeesEveryPosSpaces::class,
        );

        // Trust the Cloudflare Tunnel's X-Forwarded-Proto header so Laravel
        // knows the original request was HTTPS even though cloudflared
        // forwards it to this dev server as plain HTTP — otherwise every
        // generated asset/storage URL comes back as http:// and gets
        // blocked as mixed content on the https tunnel URL.
        $middleware->trustProxies(at: '*');

        // SetLocale must run before HandleInertiaRequests — Inertia's shared
        // 'locale' prop reads app()->getLocale(), which is only correct once
        // SetLocale has resolved it from the cookie/user preference.
        $middleware->web(append: [
            SetLocale::class,
            EnsureAccountIsActive::class,
            // Restaurant accounts on the main domain, Massage / Minibar on
            // the POS subdomain.
            \App\Http\Middleware\EnsureDepartmentHost::class,
            // Idle sign-out before the PIN check: an abandoned session is
            // ended, not sent to PIN setup.
            EnforceIdleTimeout::class,
            EnsurePinIsSet::class,
            // After the sign-in checks, so it knows who is signed in; a
            // Superadmin is the only one let through while it is on.
            \App\Http\Middleware\ShowMaintenancePage::class,
            PreventCachingSignedInPages::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
