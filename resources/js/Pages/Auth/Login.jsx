import Avatar from '@/Components/Avatar';
import PinPad from '@/Components/PinPad';
import { ToastList } from '@/Components/Toast';
import GuestLayout from '@/Layouts/GuestLayout';
import { useTranslation } from '@/lib/i18n';
import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';

/**
 * Staff and Admin tap their name, then enter their PIN. Superadmin (and
 * anyone without a PIN yet) uses "Sign in with email".
 */
export default function Login({ canResetPassword, pinUsers = [], pinLength, posSystem = false }) {
    const t = useTranslation();
    const [mode, setMode] = useState(pinUsers.length ? 'names' : 'email');
    const [chosen, setChosen] = useState(null);

    const choose = (user) => {
        setChosen(user);
        setMode('pin');
    };

    return (
        <GuestLayout modern>
            <Head title={posSystem ? 'Massage, Minibar & Cosmetics POS' : 'Management Portal'} />

            <div className="grid w-full max-w-7xl overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-[0_24px_60px_-32px_rgba(15,23,42,0.35)] lg:min-h-[640px] lg:grid-cols-[340px_minmax(0,1fr)]">
                <BrandPanel posSystem={posSystem} />

                <div className="flex min-w-0 flex-col bg-[#F4F5F3] p-6 sm:p-8 lg:p-10">
                    {mode === 'names' && (
                        <NamePicker users={pinUsers} onChoose={choose} onUseEmail={() => setMode('email')} />
                    )}

                    {mode === 'pin' && chosen && (
                        <div className="flex flex-1 items-center justify-center">
                            <div className="w-full max-w-sm">
                                <PinEntry user={chosen} pinLength={pinLength} onBack={() => setMode('names')} />
                            </div>
                        </div>
                    )}

                    {mode === 'email' && (
                        <div className="mx-auto flex w-full max-w-md flex-1 flex-col justify-center">
                            <Greeting title={t('Sign in with email')} subtitle={t('Authorized personnel only. Contact management for access.')} />
                            <EmailForm
                                canResetPassword={canResetPassword}
                                onUsePin={pinUsers.length ? () => setMode('names') : null}
                            />
                        </div>
                    )}
                </div>
            </div>
        </GuestLayout>
    );
}

/**
 * The dark green side: which system this is, a live clock, and the
 * access notice. On phones it shrinks to a compact header strip.
 */
function BrandPanel({ posSystem }) {
    const t = useTranslation();
    const now = useNow();

    return (
        <aside className="relative flex flex-col overflow-hidden bg-[#1D4A38] p-6 text-white sm:p-8 lg:p-10">
            {/* Mountains along the bottom, behind everything else. */}
            <svg aria-hidden="true" viewBox="0 0 340 160" preserveAspectRatio="none" className="pointer-events-none absolute inset-x-0 bottom-0 hidden h-48 w-full lg:block">
                <path d="M0 120 L60 70 L105 104 L170 40 L235 98 L280 66 L340 108 V160 H0 Z" fill="white" fillOpacity="0.05" />
                <path d="M0 140 L70 100 L130 128 L200 86 L265 124 L340 96 V160 H0 Z" fill="white" fillOpacity="0.06" />
            </svg>

            <div className="relative flex items-center gap-4 lg:block">
                <div className="flex h-14 w-14 shrink-0 items-center justify-center rounded-full bg-white p-1.5 shadow-sm lg:h-16 lg:w-16">
                    <img src="/images/logo.png" alt="88 Hot Spring Resort" className="h-full w-full object-contain" />
                </div>

                <div className="min-w-0 lg:mt-8">
                    {/* Which system this sign-in is for: the second POS lists and lets in only Massage, Minibar and Cosmetics accounts. */}
                    <span className="inline-flex items-center gap-1.5 rounded-full border border-white/15 bg-white/10 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wider text-emerald-100">
                        <svg aria-hidden="true" viewBox="0 0 20 20" fill="currentColor" className="h-3 w-3">
                            <path fillRule="evenodd" d="M10 1a4.5 4.5 0 0 0-4.5 4.5V9H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2h-.5V5.5A4.5 4.5 0 0 0 10 1Zm3 8V5.5a3 3 0 1 0-6 0V9h6Z" clipRule="evenodd" />
                        </svg>
                        {posSystem ? t('Massage, Minibar & Cosmetics POS') : t('Ordering System')}
                    </span>
                    <h1 className="mt-2 text-2xl font-bold leading-[1.05] tracking-tight lg:mt-4 lg:text-[2.5rem]">88 Hot Spring Resort</h1>
                    <p className="mt-1 text-sm text-emerald-100/75 lg:mt-3">{t('Management Portal')}</p>
                </div>
            </div>

            {/* Hot-spring steam. */}
            <svg aria-hidden="true" viewBox="0 0 80 90" fill="none" className="relative mx-auto my-10 hidden h-24 w-20 text-white/25 lg:block">
                <path d="M16 86c-8-12 8-20 0-32s8-20 0-32 6-16 2-20" stroke="currentColor" strokeWidth="2" strokeLinecap="round" />
                <path d="M40 86c-8-12 8-20 0-32s8-20 0-32 6-16 2-20" stroke="currentColor" strokeWidth="2" strokeLinecap="round" />
                <path d="M64 86c-8-12 8-20 0-32s8-20 0-32 6-16 2-20" stroke="currentColor" strokeWidth="2" strokeLinecap="round" />
            </svg>

            <div className="relative mt-auto hidden lg:block">
                <p className="text-4xl font-bold tracking-tight tabular-nums">
                    {now.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' })}
                </p>
                <p className="mt-1 text-sm text-emerald-100/75">
                    {now.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' })}
                </p>

                <div className="mt-6 border-t border-white/15 pt-5">
                    <p className="text-xs leading-5 text-emerald-100/75">{t('Authorized personnel only. Contact management for access.')}</p>
                    {/* A full page load (data-turbo="false"): /status is a plain Blade
                        page, and Turbo swapping it in and back again leaves this React
                        page blank. */}
                    <a href={route('status')} data-turbo="false" className="mt-3 inline-flex items-center gap-1.5 rounded-full bg-white/10 px-3 py-1 text-xs font-semibold text-white hover:bg-white/20">
                        <span className="h-1.5 w-1.5 rounded-full bg-emerald-400" />
                        {t('System status')}
                    </a>
                </div>
            </div>
        </aside>
    );
}

/** The current time, re-read every 15 seconds — enough for an h:mm clock. */
function useNow() {
    const [now, setNow] = useState(() => new Date());

    useEffect(() => {
        const timer = setInterval(() => setNow(new Date()), 15000);
        return () => clearInterval(timer);
    }, []);

    return now;
}

function Greeting({ title, subtitle }) {
    const t = useTranslation();
    const hour = useNow().getHours();
    const greeting = hour < 12 ? t('Good morning') : hour < 18 ? t('Good afternoon') : t('Good evening');

    return (
        <div>
            <p className="text-sm font-semibold text-emerald-700">{greeting}</p>
            <h2 className="mt-1 text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl">{title}</h2>
            {subtitle && <p className="mt-2 text-sm text-slate-500">{subtitle}</p>}
        </div>
    );
}

// Literal class names so Tailwind keeps them; "!" beats Avatar's own colours.
const AVATAR_TINTS = [
    '!border-sky-100 !bg-sky-50 !text-sky-700',
    '!border-amber-100 !bg-amber-50 !text-amber-700',
    '!border-emerald-100 !bg-emerald-50 !text-emerald-700',
    '!border-violet-100 !bg-violet-50 !text-violet-700',
    '!border-rose-100 !bg-rose-50 !text-rose-700',
    '!border-teal-100 !bg-teal-50 !text-teal-700',
];

const ROLE_BADGE = {
    admin: 'bg-red-50 text-[#8A3330]',
    staff: 'bg-slate-100 text-slate-500',
};

function NamePicker({ users, onChoose, onUseEmail }) {
    const t = useTranslation();
    const [search, setSearch] = useState('');
    const [role, setRole] = useState('all');

    const filters = useMemo(
        () =>
            [
                { key: 'all', label: t('All'), count: users.length },
                { key: 'admin', label: t('Admin'), count: users.filter((user) => user.role === 'admin').length },
                { key: 'staff', label: t('Staff'), count: users.filter((user) => user.role === 'staff').length },
            ].filter((filter) => filter.key === 'all' || filter.count > 0),
        [users, t],
    );

    const shown = useMemo(() => {
        const needle = search.trim().toLowerCase();
        return users.filter(
            (user) => (role === 'all' || user.role === role) && (!needle || user.name.toLowerCase().includes(needle)),
        );
    }, [users, search, role]);

    return (
        <div className="flex flex-1 flex-col">
            <Greeting title={t("Who's signing in?")} subtitle={t('Tap your name, then enter your PIN.')} />

            <div className="mt-6 flex flex-col gap-3 sm:flex-row sm:items-center">
                <label className="relative block min-w-0 flex-1">
                    <svg aria-hidden="true" viewBox="0 0 20 20" fill="currentColor" className="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400">
                        <path fillRule="evenodd" d="M9 3.5a5.5 5.5 0 1 0 0 11 5.5 5.5 0 0 0 0-11ZM2 9a7 7 0 1 1 12.45 4.39l3.08 3.08a.75.75 0 1 1-1.06 1.06l-3.08-3.08A7 7 0 0 1 2 9Z" clipRule="evenodd" />
                    </svg>
                    <input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('Find your name')}
                        aria-label={t('Find your name')}
                        className="block w-full rounded-xl border border-slate-200 bg-white py-3 pl-11 pr-4 text-sm outline-none focus:border-emerald-600 focus:ring-2 focus:ring-emerald-600/20"
                    />
                </label>

                {filters.length > 2 && (
                    <div className="flex gap-2">
                        {filters.map((filter) => (
                            <button
                                key={filter.key}
                                type="button"
                                onClick={() => setRole(filter.key)}
                                aria-pressed={role === filter.key}
                                className={`min-h-11 whitespace-nowrap rounded-full border px-4 text-xs font-semibold transition-colors ${
                                    role === filter.key
                                        ? 'border-[#1D4A38] bg-[#1D4A38] text-white'
                                        : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300'
                                }`}
                            >
                                {filter.label} · {filter.count}
                            </button>
                        ))}
                    </div>
                )}
            </div>

            {/* Desktop caps the list (~4 rows, the 5th peeking out as a scroll cue) so a long staff list scrolls instead of stretching the whole card. */}
            <div className="-mx-1 mt-5 grid grid-cols-1 gap-3 p-1 min-[420px]:grid-cols-2 md:grid-cols-3 xl:grid-cols-4 lg:max-h-[24rem] lg:content-start lg:overflow-y-auto lg:pr-2">
                {shown.map((user) => (
                    <button
                        key={user.id}
                        type="button"
                        onClick={() => onChoose(user)}
                        className="group flex min-h-[4.5rem] min-w-0 items-center gap-3 rounded-2xl border border-slate-200/80 bg-white p-3 text-left shadow-[0_1px_2px_rgba(15,23,42,0.04)] transition hover:-translate-y-0.5 hover:border-emerald-700/40 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600 focus-visible:ring-offset-2"
                    >
                        <Avatar user={user} className={`h-10 w-10 border text-sm ${AVATAR_TINTS[user.id % AVATAR_TINTS.length]}`} />
                        <span className="min-w-0 flex-1">
                            <span className="block truncate text-sm font-semibold text-slate-900">{user.name}</span>
                            <span className={`mt-1 inline-flex rounded px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wider ${ROLE_BADGE[user.role] ?? ROLE_BADGE.staff}`}>
                                {user.role_label}
                            </span>
                        </span>
                    </button>
                ))}
            </div>

            {shown.length === 0 && <p className="mt-6 text-center text-sm text-slate-500">{t('No names match your search.')}</p>}

            <div className="mt-auto flex flex-col items-center gap-3 border-t border-slate-200 pt-5 sm:flex-row sm:justify-between lg:mt-8">
                <p className="text-sm text-slate-400">{t("Don't see your name?")}</p>
                <button type="button" onClick={onUseEmail} className="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                    <svg aria-hidden="true" viewBox="0 0 20 20" fill="currentColor" className="h-4 w-4 text-slate-500">
                        <path d="M3 4a2 2 0 0 0-2 2v1.16l8.34 4.6a1.5 1.5 0 0 0 1.32 0L19 7.16V6a2 2 0 0 0-2-2H3Z" />
                        <path d="m19 8.84-7.62 4.2a3 3 0 0 1-2.76 0L1 8.84V14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V8.84Z" />
                    </svg>
                    {t('Sign in with email instead')}
                </button>
            </div>

            <p className="mt-5 text-center text-xs leading-5 text-slate-500 lg:hidden">
                {t('Authorized personnel only. Contact management for access.')}
                <a href={route('status')} data-turbo="false" className="mt-1 block font-semibold text-slate-600 underline-offset-4 hover:underline">{t('System status')}</a>
            </p>
        </div>
    );
}

function PinEntry({ user, pinLength, onBack }) {
    const t = useTranslation();
    const { data, setData, post, processing, errors, clearErrors } = useForm({
        user_id: user.id,
        pin: '',
    });

    const change = (pin) => {
        if (errors.pin) clearErrors('pin');
        setData('pin', pin);
    };

    const submit = () =>
        post(route('login.pin'), {
            onError: () => setData('pin', ''),
        });

    return (
        <div className="rounded-3xl border border-slate-200 bg-white p-6 shadow-[0_12px_40px_-24px_rgba(15,23,42,0.25)] sm:p-7">
            <div className="flex items-center gap-3">
                <button
                    type="button"
                    onClick={onBack}
                    className="rounded-lg px-2 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-100"
                >
                    {t('Not you?')}
                </button>
            </div>

            <div className="mt-4 flex items-center gap-4 border-b border-slate-100 pb-5">
                <Avatar user={user} className="h-14 w-14 text-lg !bg-slate-100 !text-slate-700 !border-slate-200" />
                <div>
                <p className="text-lg font-semibold text-slate-900">{user.name}</p>
                <p className="text-sm text-slate-500">{t('Enter your PIN')}</p>
                </div>
            </div>

            <div className="mt-5">
                <PinPad modern
                    value={data.pin}
                    onChange={change}
                    onSubmit={submit}
                    length={pinLength}
                    disabled={processing}
                    error={errors.pin}
                    submitLabel={t('Sign in')}
                />
            </div>
        </div>
    );
}

function EmailForm({ canResetPassword, onUsePin }) {
    const t = useTranslation();
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
        remember: false,
    });
    const [showPassword, setShowPassword] = useState(false);
    const [toasts, setToasts] = useState([]);

    useEffect(() => {
        const message = Object.values(errors)[0];
        if (message) setToasts([{ id: Date.now(), type: 'error', message }]);
    }, [errors]);

    const dismissToast = (id) => setToasts((current) => current.filter((toast) => toast.id !== id));

    const submit = (e) => {
        e.preventDefault();

        post(route('login'), {
            onFinish: () => reset('password'),
        });
    };

    return (
        <form onSubmit={submit} className="mt-6 w-full">
            <input
                id="email"
                type="email"
                name="email"
                placeholder={t('Email')}
                aria-label={t('Email')}
                autoComplete="username"
                value={data.email}
                required
                autoFocus
                onChange={(e) => setData('email', e.target.value)}
                className="w-full mb-4 rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm text-[#333] placeholder:text-gray-400 outline-none focus:border-slate-400 focus:ring-2 focus:ring-slate-300"
            />

            <div className="relative mb-4">
                <input
                    id="password"
                    type={showPassword ? 'text' : 'password'}
                    name="password"
                    placeholder={t('Password')}
                    aria-label={t('Password')}
                    autoComplete="current-password"
                    value={data.password}
                    required
                    onChange={(e) => setData('password', e.target.value)}
                    className="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 pr-11 text-sm text-[#333] placeholder:text-gray-400 outline-none focus:border-slate-400 focus:ring-2 focus:ring-slate-300"
                />
                <button
                    type="button"
                    onClick={() => setShowPassword((v) => !v)}
                    className="absolute inset-y-0 right-0 flex items-center px-3 text-gray-400 hover:text-slate-700 transition-colors"
                    aria-label={showPassword ? t('Hide password') : t('Show password')}
                >
                    {showPassword ? (
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="1.8" stroke="currentColor" className="h-5 w-5">
                            <path strokeLinecap="round" strokeLinejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.45 10.45 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.523 10.523 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21m-3.228-3.228l-3.65-3.65m0 0a3 3 0 10-4.243-4.243m4.242 4.242L9.88 9.88" />
                        </svg>
                    ) : (
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="1.8" stroke="currentColor" className="h-5 w-5">
                            <path strokeLinecap="round" strokeLinejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" />
                            <path strokeLinecap="round" strokeLinejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                        </svg>
                    )}
                </button>
            </div>

            <ToastList toasts={toasts} onDismiss={dismissToast} />

            <button
                type="submit"
                disabled={processing}
                className="w-full rounded-xl bg-[#1D4A38] hover:bg-[#163a2c] text-white font-semibold py-3 transition duration-200 disabled:opacity-70"
            >
                {t('Sign in')}
            </button>

            {/* Going back to the name list comes first: most people here
                opened this form by mistake, while a forgotten password is
                for the few who sign in with one. */}
            {onUsePin && (
                <p className="mt-4 text-center text-sm">
                    <button type="button" onClick={onUsePin} className="text-slate-700 hover:underline font-medium">
                        {t('Sign in with your name and PIN')}
                    </button>
                </p>
            )}

            {canResetPassword && (
                <p className={`${onUsePin ? 'mt-3' : 'mt-4'} text-center text-sm`}>
                    <Link href={route('password.request')} className="text-slate-700 hover:underline font-medium">
                        {t('Forgot your password?')}
                    </Link>
                </p>
            )}
        </form>
    );
}
