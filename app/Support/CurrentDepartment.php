<?php

namespace App\Support;

use App\Enums\Department;
use App\Enums\UserRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * Which POS the current request is working in — the one value every
 * department-owned model (App\Concerns\BelongsToDepartment) is scoped by.
 *
 * - Signed in on the main domain: Restaurant.
 * - Signed in on the POS subdomain (config('app.pos_host')): the account's
 *   own department; a Superadmin's is the one picked with the POS switcher
 *   (session 'pos_department', Massage until they pick).
 * - A guest (customer QR pages): nothing until the page sets it from the
 *   table or slip it was opened for — see the customer controllers.
 * - Console, queue and the printer bridge: nothing, i.e. every department.
 *
 * Resolved lazily (the user is only known once the session has started) and
 * then kept for the rest of the request.
 */
class CurrentDepartment
{
    public const SESSION_KEY = 'pos_department';

    protected bool $resolved = false;

    protected ?Department $department = null;

    /** @var list<Department>|null */
    protected ?array $limitedTo = null;

    public static function get(): ?Department
    {
        return app(self::class)->resolve();
    }

    /**
     * The department, or the restaurant when nothing has been chosen (a
     * console command, an unscoped report) — for numbering and channels,
     * which always need one.
     */
    public static function orRestaurant(): Department
    {
        return self::get() ?? Department::Restaurant;
    }

    public static function set(?Department $department): void
    {
        $instance = app(self::class);
        $instance->department = $department;
        $instance->resolved = true;
    }

    /**
     * The departments the data is limited to (their values): the current
     * one, or the set given to limitTo(); null for every department.
     *
     * @return list<string>|null
     */
    public static function scopedValues(): ?array
    {
        $instance = app(self::class);

        if ($instance->limitedTo !== null) {
            return array_map(fn (Department $department) => $department->value, $instance->limitedTo);
        }

        $department = self::get();

        return $department ? [$department->value] : null;
    }

    /**
     * For the rest of this request, the data of these departments shows
     * instead of the current one's (Reports: the restaurant's covers
     * Massage too). The page still knows which POS it is on, for its
     * sidebar and live updates.
     *
     * @param  list<Department>  $departments
     */
    public static function limitTo(array $departments): void
    {
        app(self::class)->limitedTo = array_values($departments);
    }

    /**
     * `exists` for a department-owned table, limited to this POS's rows (or
     * the departments the page shows, see limitTo()) —
     * validation reads the table directly, past the model's scope, so a
     * plain rule would let one POS's form take another's menu item or table.
     */
    public static function exists(string $table, string $column = 'id'): Exists
    {
        return Rule::exists($table, $column)->whereIn('department', self::scopedValues() ?? [self::orRestaurant()->value]);
    }

    /**
     * `unique` within this POS only: Massage and the restaurant may both
     * have a DRINKS category.
     */
    public static function unique(string $table, string $column): Unique
    {
        return Rule::unique($table, $column)->whereIn('department', self::scopedValues() ?? [self::orRestaurant()->value]);
    }

    public static function isPosHost(?Request $request = null): bool
    {
        $posHost = config('app.pos_host');
        $request ??= request();

        return $posHost && $request && strcasecmp($request->getHost(), $posHost) === 0;
    }

    /**
     * The other system's address for the same path — where an account that
     * signed in on the wrong one is sent.
     */
    public static function urlFor(Department $department, string $path = '/'): string
    {
        $request = request();
        $host = $department->isPos() ? config('app.pos_host') : config('app.main_host');

        if (! $host) {
            return url($path);
        }

        $port = $request->getPort();
        $defaultPort = $request->isSecure() ? 443 : 80;

        return $request->getScheme().'://'.$host.($port && $port !== $defaultPort ? ':'.$port : '').'/'.ltrim($path, '/');
    }

    protected function resolve(): ?Department
    {
        if ($this->resolved) {
            return $this->department;
        }

        // Before the session has started (or outside HTTP) the user can't
        // be known yet: answer "every department" without remembering it,
        // so the next call, once the user is known, resolves properly.
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }

        $request = request();
        if (! $request->hasSession() || ! $request->session()->isStarted()) {
            return null;
        }

        $user = Auth::user();
        if (! $user) {
            return null;
        }

        $this->department = self::isPosHost($request)
            ? self::posDepartmentFor($user, $request)
            : Department::Restaurant;
        $this->resolved = true;

        return $this->department;
    }

    protected static function posDepartmentFor($user, Request $request): Department
    {
        if ($user->role === UserRole::Superadmin) {
            $picked = Department::tryFrom((string) $request->session()->get(self::SESSION_KEY));

            return $picked && $picked->isPos() ? $picked : Department::Massage;
        }

        // A restaurant account on the POS is stopped by EnsureDepartmentHost
        // before any page runs; Massage is only the safe fallback here.
        return $user->department?->isPos() ? $user->department : Department::Massage;
    }
}
