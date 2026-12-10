<?php

namespace App\Http\Middleware;

use App\Enums\Department;
use App\Enums\UserRole;
use App\Support\CurrentDepartment;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `spaces.every-pos` — on the main domain a Superadmin's Spaces pages (the
 * list, a space's status, edit, QR and print, areas and their categories)
 * show and manage every POS's spaces, not just the restaurant's: the
 * Minibar's MN-T tables stay in view after it got its own POS. Everyone
 * else, and every other page, keeps to its own POS.
 *
 * Runs before route-model binding (see the priority list in
 * bootstrap/app.php), so a Minibar space opens here too. What is added
 * still lands in the right POS: a space takes its area's department.
 */
class SuperadminSeesEveryPosSpaces
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->role === UserRole::Superadmin && ! CurrentDepartment::isPosHost($request)) {
            CurrentDepartment::limitTo(Department::cases());
        }

        return $next($request);
    }
}
