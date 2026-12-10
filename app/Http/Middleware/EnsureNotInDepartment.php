<?php

namespace App\Http\Middleware;

use App\Enums\Department;
use App\Support\CurrentDepartment;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `not-department:massage,minibar` — a page those POS do without (Massage
 * and Minibar have no Kitchen or Quotations): not found while working in
 * one of them. Every other POS keeps the page.
 */
class EnsureNotInDepartment
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$departments): Response
    {
        $current = CurrentDepartment::orRestaurant();

        abort_if(in_array($current, array_map(fn (string $department) => Department::from($department), $departments), true), 404);

        return $next($request);
    }
}
