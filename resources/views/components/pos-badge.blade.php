{{--
    Which POS this page works in, on the second POS only ("Massage POS").
    A Superadmin gets the Massage / Minibar switch here instead; staff are
    always in their own. The React layout has the same (PosBadge.jsx).
--}}
@php
    $posDepartment = \App\Support\CurrentDepartment::get();
@endphp

@if ($posDepartment?->isPos())
    @if (Auth::user()->role === \App\Enums\UserRole::Superadmin)
        <form method="POST" action="{{ route('pos.department.update') }}" data-turbo="false" class="inline-flex items-center rounded-full border border-[#E6CBC3] bg-[#F8EAE6] p-0.5">
            @csrf
            @foreach (\App\Enums\Department::posCases() as $option)
                <button type="submit" name="department" value="{{ $option->value }}"
                    @class([
                        'rounded-full px-2.5 py-1 text-xs font-semibold uppercase tracking-wide transition',
                        'bg-[#8A3330] text-white shadow-sm' => $option === $posDepartment,
                        'text-[#8A3330] hover:bg-[#F3E1DC]' => $option !== $posDepartment,
                    ])
                    @if ($option === $posDepartment) aria-current="true" @endif>
                    {{ $option->label() }}
                </button>
            @endforeach
        </form>
    @else
        <span class="inline-flex items-center rounded-full bg-[#8A3330] px-2.5 py-1 text-xs font-semibold uppercase tracking-wide text-white">
            {{ __(':department POS', ['department' => $posDepartment->label()]) }}
        </span>
    @endif
@endif
