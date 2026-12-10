<?php

namespace App\Http\Middleware;

use App\Enums\OrderStatus;
use App\Models\Message;
use App\Models\Order;
use App\Support\AvailableLocales;
use App\Support\Navigation;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user() ? [
                    ...$request->user()->toArray(),
                    'avatar_url' => $request->user()->avatarUrl(),
                    'initials' => $request->user()->initials(),
                    // Staff/Admin: PIN sign-in, Switch user, Change PIN.
                    'uses_pin' => $request->user()->usesPin(),
                    'has_password' => $request->user()->password !== null,
                ] : null,
            ],
            // Only a Superadmin gets past Maintenance Mode, so only they see this.
            'maintenanceMode' => fn () => $request->user()?->role === \App\Enums\UserRole::Superadmin
                && \App\Models\Setting::maintenanceIsOn(),
            'flash' => [
                'status' => $request->session()->get('status'),
                'error' => $request->session()->get('error'),
            ],
            'locale' => app()->getLocale(),
            'availableLocales' => AvailableLocales::labels(),
            // Shared with every Inertia page (not just the Dashboard) since
            // the sidebar's Order Management/Kitchen badges live in the
            // layout, mirroring the same inline query in layouts/app.blade.php.
            // Guarded behind auth: guest ordering pages are Inertia pages too,
            // and this count is meaningless (and leaks internal ops data) to
            // an anonymous diner.
            'pendingOrdersCount' => $request->user() ? Order::inDepartment(\App\Support\CurrentDepartment::orRestaurant())->where('status', OrderStatus::Pending)->count() : 0,
            // Which POS this page works in (App\Support\CurrentDepartment),
            // for the top bar's "Massage POS" badge and the Superadmin's
            // Massage / Minibar switch.
            'department' => fn () => $this->departmentProps($request),
            'unreadChatCount' => $request->user() ? Message::unreadCountForUser($request->user()->id) : 0,
            // THE sidebar, resolved once here from config/navigation.php via
            // App\Support\Navigation — the Blade layout resolves the exact
            // same call for its own pages, so the two render stacks can
            // never show a different menu. See config/navigation.php.
            'navigation' => Navigation::forUser($request->user()),
            // Mirrors the same file_exists() choice layouts/app.blade.php
            // makes for its top-bar logo, so the React chrome shows the same
            // logo/shape instead of always falling back to the circular mark.
            'logo' => file_exists(public_path('images/logo2024.png'))
                ? ['url' => asset('images/logo2024.png'), 'wide' => true]
                : ['url' => asset('images/logo.png'), 'wide' => false],
            // The JSON-keyed translation file for the current locale — 'en'
            // has none (the __() keys already ARE the English text, same
            // convention as the Blade side), so React's t() helper falls
            // back to the key itself exactly like Laravel's own __() does.
            'translations' => $this->currentTranslations(),
            // Only needed for the handful of plain (non-Inertia) native form
            // posts, like the language switcher — a real full page reload is
            // wanted there since it changes translations app-wide, not just
            // this page's props.
            'csrf_token' => csrf_token(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function departmentProps(Request $request): ?array
    {
        $department = \App\Support\CurrentDepartment::get();

        if (! $request->user() || ! $department) {
            return null;
        }

        $canSwitch = $department->isPos() && $request->user()->role === \App\Enums\UserRole::Superadmin;

        return [
            'value' => $department->value,
            'label' => $department->label(),
            'is_pos' => $department->isPos(),
            'can_switch' => $canSwitch,
            'options' => $canSwitch
                ? array_map(fn (\App\Enums\Department $option) => ['value' => $option->value, 'label' => $option->label()], \App\Enums\Department::posCases())
                : [],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function currentTranslations(): array
    {
        $path = lang_path(app()->getLocale().'.json');

        if (! file_exists($path)) {
            return [];
        }

        return json_decode(file_get_contents($path), true) ?? [];
    }
}
