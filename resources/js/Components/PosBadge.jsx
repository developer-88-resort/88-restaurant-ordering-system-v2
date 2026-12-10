import { usePage } from '@inertiajs/react';
import { useTranslation } from '@/lib/i18n';

// Which POS this page works in, on the second POS only ("Massage POS"). A
// Superadmin gets the Massage / Minibar switch instead; staff are always in
// their own. The Blade layout has the same (components/pos-badge.blade.php).
export default function PosBadge() {
    const { department, csrf_token: csrfToken } = usePage().props;
    const t = useTranslation();

    if (!department?.is_pos) return null;

    if (!department.can_switch) {
        return (
            <span className="inline-flex items-center rounded-full bg-[#8A3330] px-2.5 py-1 text-xs font-semibold uppercase tracking-wide text-white">
                {t(':department POS').replace(':department', department.label)}
            </span>
        );
    }

    // A plain form post: switching reloads every page's data for the other POS.
    // data-turbo="false": left to Turbo, the reply's HTML is swapped in
    // without starting React, leaving a blank page.
    return (
        <form method="POST" action={route('pos.department.update')} data-turbo="false" className="inline-flex items-center rounded-full border border-[#E6CBC3] bg-[#F8EAE6] p-0.5">
            <input type="hidden" name="_token" value={csrfToken} />
            {department.options.map((option) => {
                const active = option.value === department.value;

                return (
                    <button
                        key={option.value}
                        type="submit"
                        name="department"
                        value={option.value}
                        aria-current={active ? 'true' : undefined}
                        className={`rounded-full px-2.5 py-1 text-xs font-semibold uppercase tracking-wide transition ${active ? 'bg-[#8A3330] text-white shadow-sm' : 'text-[#8A3330] hover:bg-[#F3E1DC]'}`}
                    >
                        {option.label}
                    </button>
                );
            })}
        </form>
    );
}
