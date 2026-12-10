<?php

/**
 * THE single source of truth for the admin sidebar.
 *
 * Two completely different render stacks show this menu — the legacy
 * Blade+Alpine layout (layouts/app.blade.php) and the Inertia+React one
 * (AuthenticatedLayout.jsx) — and before M4 each hardcoded its own item
 * list. They drifted: Weigh & Order and Daily Market Prices existed only
 * in the React sidebar, Quotations only in the Blade one. A user on
 * /orders and a user on /weigh saw two different apps.
 *
 * Both layouts now read this array through App\Support\Navigation, which
 * resolves visibility (permission), translation (label), and the active
 * route highlight identically for either stack. Add a page here once and
 * it appears everywhere, correctly, immediately.
 *
 * 'permission' is one of:
 *   null            — visible to any operational user (superadmin/admin/staff)
 *   'superadmin'     — superadmin only
 *   'reports'        — superadmin or admin
 *   any other string — a Gate ability, checked via $user->can($ability)
 *
 * 'members_only' (optional) - shown only to that department's own Admin/Staff,
 * not to a Superadmin (who sees the department through its own group).
 *
 * 'department' (optional) - a page only that POS has (Weigh & Order and
 * Promotions are the restaurant's): shown only while working in it
 * (App\Support\CurrentDepartment), a Superadmin included. Every other item
 * shows on every POS, each on its own data.
 *
 * 'except_departments' (optional) - hidden while working in one of these
 * POS (Massage and Minibar have no Kitchen or Quotations).
 *
 * 'overrides' (optional) - per POS, what the item opens instead while
 * working in it (label, route, active, inertia, badge), in the same place in
 * the sidebar. Massage keeps its own pages and names from before its POS:
 * its Overview, Massage Orders and Massage Services. Cosmetics only renames
 * two: Cosmetics Orders and Products.
 *
 * 'icon' is a key, not markup — each render stack keeps its own small SVG
 * lookup by that key (Blade: resources/views/components/sidebar-icon.blade.php,
 * React: the `icons` object in AuthenticatedLayout.jsx). The two SVG sets
 * only need to agree on which KEYS exist, not on markup, since Blade and
 * JSX can't share a literal template — see the nav parity test, which
 * fails loudly if a route's rendered sidebar is missing an item the config
 * says it should have.
 */
return [
    'groups' => [
        [
            'key' => 'dashboard',
            'label' => 'Dashboard',
            'permission' => null,
            'items' => [
                [
                    'key' => 'overview',
                    'label' => 'Overview',
                    'icon' => 'overview',
                    'route' => 'superadmin.dashboard',
                    'active' => ['superadmin.dashboard'],
                    'inertia' => true,
                    'permission' => null,
                    'overrides' => [
                        'massage' => ['route' => 'massage.dashboard', 'active' => ['massage.dashboard'], 'inertia' => true],
                    ],
                ],
                [
                    'key' => 'chat',
                    'label' => 'Chat',
                    'icon' => 'chat',
                    'route' => 'chat.index',
                    'active' => ['chat.*'],
                    'inertia' => true,
                    'permission' => null,
                    'badge' => 'unread_chat',
                ],
            ],
        ],
        [
            'key' => 'operations',
            'label' => 'Operations',
            'permission' => null,
            'items' => [
                [
                    'key' => 'orders',
                    'label' => 'Order Management',
                    'overrides' => [
                        'massage' => ['label' => 'Massage Orders', 'route' => 'massage.orders.index', 'active' => ['massage.orders.*'], 'inertia' => false, 'badge' => null],
                        'cosmetics' => ['label' => 'Cosmetics Orders'],
                    ],
                    'icon' => 'orders',
                    'route' => 'orders.index',
                    'active' => ['orders.*'],
                    'inertia' => false,
                    'permission' => null,
                    'badge' => 'pending_orders',
                ],
                [
                    'key' => 'weigh',
                    'department' => 'restaurant',
                    'label' => 'Weigh & Order',
                    'icon' => 'scale',
                    'route' => 'weigh.station',
                    'active' => ['weigh.station'],
                    'inertia' => true,
                    'permission' => 'weigh.record',
                    // Everything for weighed products in one place: the
                    // station itself, with its setup pages under it (opens
                    // on any of them; the arrow toggles it elsewhere).
                    'children' => [
                        [
                            'key' => 'weigh-prices',
                            'department' => 'restaurant',
                            'label' => 'Daily Market Prices',
                            'icon' => 'marketPrices',
                            'route' => 'weigh.prices.index',
                            'active' => ['weigh.prices.*'],
                            'inertia' => true,
                            'permission' => 'weigh.set_daily_price',
                        ],
                        [
                            'key' => 'weigh-items',
                            'department' => 'restaurant',
                            'label' => 'Weighted Items',
                            'icon' => 'scale',
                            'route' => 'weigh.items.index',
                            'active' => ['weigh.items.*'],
                            'inertia' => true,
                            'permission' => 'weigh.set_daily_price',
                        ],
                        [
                            'key' => 'weigh-cooking-styles',
                            'department' => 'restaurant',
                            'label' => 'Cooking Styles',
                            'icon' => 'cookingStyles',
                            'route' => 'weigh.cooking-styles.index',
                            'active' => ['weigh.cooking-styles.*'],
                            'inertia' => true,
                            'permission' => 'weigh.set_daily_price',
                        ],
                    ],
                ],
                [
                    'key' => 'kitchen',
                    'except_departments' => ['massage', 'cosmetics'],
                    'label' => 'Kitchen',
                    'icon' => 'kitchen',
                    'route' => 'kitchen.index',
                    'active' => ['kitchen.*'],
                    'inertia' => false,
                    'permission' => null,
                    'badge' => 'pending_orders',
                ],
                [
                    'key' => 'quotations',
                    'except_departments' => ['massage', 'minibar', 'cosmetics'],
                    'label' => 'Quotations',
                    'icon' => 'quotations',
                    'route' => 'quotations.index',
                    'active' => ['quotations.*'],
                    'inertia' => true,
                    'permission' => null,
                ],
                [
                    'key' => 'spaces',
                    // Massage doesn't use Spaces for now (it takes a room number),
                    // nor Cosmetics (walk-in sales); remove it here and on the
                    // spaces.index route to bring it back.
                    'except_departments' => ['massage', 'cosmetics'],
                    'label' => 'Spaces',
                    'icon' => 'spaces',
                    'route' => 'spaces.index',
                    'active' => ['spaces.*', 'areas.*', 'space-categories.*'],
                    'inertia' => true,
                    'permission' => null,
                ],
            ],
        ],
        [
            'key' => 'management',
            'label' => 'Management',
            'permission' => null,
            'items' => [
                [
                    'key' => 'menu-items',
                    'label' => 'Menu Management',
                    'overrides' => [
                        'massage' => ['label' => 'Massage Services', 'route' => 'massage.services.index', 'active' => ['massage.services.*'], 'inertia' => false],
                        'cosmetics' => ['label' => 'Products'],
                    ],
                    'icon' => 'menu',
                    'route' => 'menu-items.index',
                    'active' => ['menu-items.*', 'menu-categories.*'],
                    'inertia' => true,
                    'permission' => null,
                ],
                [
                    // Weighed Lines (formerly the standalone /weigh/log
                    // page) is a tab on this same page now — active still
                    // matches so the sidebar highlights Reports on either
                    // tab, even though the tab itself is Inertia while the
                    // Overview tab is Blade.
                    'key' => 'reports',
                    'label' => 'Reports',
                    'icon' => 'reports',
                    'route' => 'superadmin.reports.index',
                    'active' => ['superadmin.reports.*'],
                    'inertia' => false,
                    'permission' => 'reports',
                ],
                [
                    'key' => 'promotions',
                    'department' => 'restaurant',
                    'label' => 'Promotions & Banners',
                    'icon' => 'promotions',
                    'route' => 'superadmin.promotions.index',
                    'active' => ['superadmin.promotions.*'],
                    'inertia' => true,
                    'permission' => 'promotions',
                ],
            ],
        ],
        [
            'key' => 'administration',
            'label' => 'Administration',
            'permission' => 'superadmin',
            'items' => [
                [
                    'key' => 'users',
                    'label' => 'User Management',
                    'icon' => 'users',
                    'route' => 'superadmin.users.index',
                    'active' => ['superadmin.users.*'],
                    'inertia' => false,
                    'permission' => 'superadmin',
                ],
                [
                    'key' => 'audit-logs',
                    'label' => 'Audit Logs',
                    'icon' => 'auditLogs',
                    'route' => 'superadmin.audit-logs.index',
                    'active' => ['superadmin.audit-logs.*'],
                    'inertia' => false,
                    'permission' => 'superadmin',
                ],
            ],
        ],
        [
            'key' => 'system',
            'label' => 'System',
            'permission' => 'superadmin',
            'items' => [
                [
                    'key' => 'settings',
                    'label' => 'Settings',
                    'icon' => 'settings',
                    'route' => 'superadmin.settings.edit',
                    'active' => ['superadmin.settings.*'],
                    'inertia' => false,
                    'permission' => 'superadmin',
                ],
                [
                    // Guest rooms a Room Charge can go on (copied from the
                    // front desk system's numbering).
                    'key' => 'rooms',
                    'label' => 'Rooms',
                    'icon' => 'spaces',
                    'route' => 'superadmin.rooms.index',
                    'active' => ['superadmin.rooms.*'],
                    'inertia' => false,
                    'permission' => 'superadmin',
                ],
            ],
        ],
    ],
];
