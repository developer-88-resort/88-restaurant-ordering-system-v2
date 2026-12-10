<x-guest-layout>
    <div class="w-full max-w-sm py-8 sm:py-12">

        {{-- Logo --}}
        <div class="flex flex-col items-center mb-8">
            @if (file_exists(public_path('images/logo.png')))
                <img
                    src="{{ asset('images/logo.png') }}"
                    alt="88 Hot Spring Resort"
                    class="h-24 w-24 object-contain mb-6"
                >
            @else
                <div class="h-24 w-24 rounded-full bg-slate-800 flex items-center justify-center mb-4">
                    <span class="text-white text-3xl font-semibold">88</span>
                </div>
            @endif

            <h1
                class="text-[28px] font-semibold tracking-tight text-center text-slate-900 leading-tight"

            >
                88 Hot Spring Resort
            </h1>

            <p class="text-slate-500 text-base mt-2 font-medium">
                {{ __('Confirm Password') }}
            </p>
        </div>

        <p class="mb-6 text-sm leading-6 text-slate-500 text-center">
            {{ __('This is a secure area of the application. Please confirm your password before continuing.') }}
        </p>

        <form method="POST" action="{{ route('password.confirm') }}">
            @csrf

            <label for="password" class="sr-only">{{ __('Password') }}</label>
            <div class="relative mb-4" x-data="{ showPassword: false }">
                <input
                    id="password"
                    :type="showPassword ? 'text' : 'password'"
                    name="password"
                    placeholder="{{ __('Password') }}"
                    autocomplete="current-password"
                    required
                    autofocus
                    class="min-h-12 w-full rounded-xl border border-slate-200 bg-white px-4 py-3.5 pr-12 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm outline-none transition-colors hover:border-slate-300 focus:border-slate-400 focus:ring-4 focus:ring-slate-200/50"
                >
                <button
                    type="button"
                    @click="showPassword = !showPassword"
                    class="absolute inset-y-0 right-0 flex w-12 items-center justify-center rounded-r-xl text-slate-400 hover:text-slate-700 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-400"
                    :aria-label="showPassword ? '{{ __('Hide password') }}' : '{{ __('Show password') }}'"
                >
                    <svg x-show="!showPassword" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" class="h-5 w-5">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                    </svg>
                    <svg x-show="showPassword" x-cloak xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" class="h-5 w-5">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.45 10.45 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.523 10.523 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21m-3.228-3.228l-3.65-3.65m0 0a3 3 0 10-4.243-4.243m4.242 4.242L9.88 9.88" />
                    </svg>
                </button>
            </div>

            @if ($errors->any())
                <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3">
                    <p class="text-sm text-red-700">
                        {{ $errors->first() }}
                    </p>
                </div>
            @endif

            <button
                type="submit"
                class="min-h-12 w-full rounded-xl bg-slate-800 px-4 py-3.5 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-slate-700 active:bg-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-400 focus-visible:ring-offset-2"
            >
                {{ __('Confirm') }}
            </button>
        </form>

    </div>
</x-guest-layout>
