<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        {{-- Which POS this page works in: its live-update channels end in it ("kitchen.minibar"). --}}
        <meta name="pos-department" content="{{ \App\Support\CurrentDepartment::orRestaurant()->value }}">
        @auth
            {{-- Same as layouts/app.blade.php: marks the page as signed-in
                 for resources/js/lib/session-guard.js. --}}
            <meta name="auth-user" content="{{ Auth::id() }}" data-logout-url="{{ route('logout') }}">
            {{-- Maintenance Mode doesn't reload a Superadmin's screen (lib/maintenance-watch.js). --}}
            <meta name="maintenance-exempt" content="{{ auth()->user()?->role === \App\Enums\UserRole::Superadmin ? 1 : 0 }}">
        @endauth
        <x-idle-timeout-meta />

        <title inertia>{{ config('app.name', 'Laravel') }}</title>

        @if (file_exists(public_path('images/logo.png')))
            <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}">
        @endif

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600|playfair-display:500,600|inter:400,600|poppins:400,600|montserrat:400,600|nunito:400,600|lexend:400,600|merriweather:400,700|lora:400,600|eb-garamond:400,600|oswald:400,600|comfortaa:400,600|pacifico:400|caveat:400,600|roboto-mono:400,500&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @routes
        @viteReactRefresh
        @vite(['resources/js/app.jsx', "resources/js/Pages/{$page['component']}.jsx"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
        @include('partials.assistant-root')
    </body>
</html>
