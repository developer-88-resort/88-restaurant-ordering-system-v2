<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Laravel') }}</title>

        @if (file_exists(public_path('images/logo.png')))
            <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}">
        @endif

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600|playfair-display:500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans text-gray-900 antialiased">
        <x-toast />

        <div class="fixed top-4 right-4 z-50">
            <x-language-switcher />
        </div>

        <div class="min-h-screen flex items-center justify-center {{ request()->routeIs('password.confirm') ? 'bg-slate-50 px-4 pb-8 pt-20 sm:px-8' : 'bg-[#F7F0E3] px-6' }}">
            {{ $slot }}
        </div>
    </body>
</html>
