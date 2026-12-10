<?php

namespace App\Http\Middleware;

use App\Support\CurrentDepartment;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps each account on its own system: a restaurant account only on the
 * main domain, a Massage or Minibar account only on the POS subdomain. One
 * that is signed in on the wrong one is signed out and sent to the right
 * one's sign-in page. A Superadmin may use both.
 *
 * Massage and Minibar never reach each other's data: on the POS they only
 * work in their own department (App\Support\CurrentDepartment).
 */
class EnsureDepartmentHost
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->mayUseHost($request)) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $url = CurrentDepartment::urlFor($user->homeDepartment(), '/login');

        return $request->header('X-Inertia')
            ? \Inertia\Inertia::location($url)
            : redirect()->away($url);
    }
}
