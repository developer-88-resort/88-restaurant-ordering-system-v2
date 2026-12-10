<?php

namespace App\Http\Middleware;

use App\Enums\Department;
use App\Support\CurrentDepartment;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `department:restaurant` — a page only that POS has (Weigh & Order,
 * Promotions): open only while working in it, i.e. on the main domain for
 * the restaurant. See App\Support\CurrentDepartment.
 */
class EnsureUserInDepartment
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $department): Response
    {
        $user = $request->user();
        $department = Department::from($department);

        abort_unless($user && $user->worksIn($department) && CurrentDepartment::get() === $department, 403);

        return $next($request);
    }
}
