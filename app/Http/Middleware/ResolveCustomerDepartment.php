<?php

namespace App\Http\Middleware;

use App\Enums\Department;
use App\Models\Order;
use App\Models\Space;
use App\Models\SpaceSession;
use App\Support\CurrentDepartment;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A customer page works in the POS of the table (or slip) its QR was made
 * for, whoever opens it and on whichever address: a Minibar table's QR
 * shows the Minibar's menu. Runs before route-model binding (see the
 * priority list in bootstrap/app.php), reading the raw token.
 *
 * `customer.department:space` — {space} is a table's qr_token
 * `customer.department:session` — {token} is a table session's public token
 * `customer.department:order` — {token} is an order's public token
 * `customer.department:restaurant` — the lobby QR pages: the restaurant's
 */
class ResolveCustomerDepartment
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $from): Response
    {
        $token = (string) ($from === 'space' ? $request->route('space') : $request->route('token'));

        $department = match ($from) {
            'space' => Space::withoutGlobalScope('department')->where('qr_token', $token)->value('department'),
            'session' => SpaceSession::withoutGlobalScope('department')->where('public_token', $token)->value('department'),
            'order' => Order::withoutGlobalScope('department')->where('public_token', $token)->value('department'),
            default => Department::from($from),
        };

        // Unknown token: the restaurant's, and the page itself 404s.
        CurrentDepartment::set($department instanceof Department ? $department : (Department::tryFrom((string) $department) ?? Department::Restaurant));

        return $next($request);
    }
}
