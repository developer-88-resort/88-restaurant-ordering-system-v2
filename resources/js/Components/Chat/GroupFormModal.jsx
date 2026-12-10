import Avatar from '@/Components/Avatar';
import { useTranslation } from '@/lib/i18n';
import { useMemo, useState } from 'react';

// Two jobs: a new group (name + members), or adding members to one —
// without a name field, and leaving out whoever is already in it.
export default function GroupFormModal({ directory, excludeIds = [], withName = true, title, submitLabel, onSubmit, onClose }) {
    const t = useTranslation();
    const [name, setName] = useState('');
    const [search, setSearch] = useState('');
    const [selected, setSelected] = useState([]);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState('');

    const people = useMemo(() => {
        const term = search.trim().toLowerCase();
        return directory
            .filter((u) => !excludeIds.includes(u.id))
            .filter((u) => !term || u.name.toLowerCase().includes(term));
    }, [directory, excludeIds, search]);

    const toggle = (id) => setSelected((current) => (current.includes(id) ? current.filter((x) => x !== id) : [...current, id]));

    const canSubmit = selected.length > 0 && (!withName || name.trim()) && !submitting;

    const submit = async (e) => {
        e.preventDefault();
        if (!canSubmit) return;
        setSubmitting(true);
        setError('');
        try {
            await onSubmit({ name: name.trim(), member_ids: selected });
        } catch {
            setError(t('Something went wrong. Please try again.'));
            setSubmitting(false);
        }
    };

    return (
        <div className="fixed inset-0 z-[80] flex items-end sm:items-center justify-center bg-black/40 p-0 sm:p-4" onClick={onClose}>
            <form
                onSubmit={submit}
                className="flex max-h-[85vh] w-full sm:max-w-md flex-col rounded-t-2xl sm:rounded-2xl bg-white shadow-2xl"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                    <h2 className="text-base font-bold text-slate-900">{title}</h2>
                    <button type="button" onClick={onClose} aria-label={t('Close')} className="rounded-md p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-700">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="2" stroke="currentColor" className="h-5 w-5">
                            <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div className="space-y-3 border-b border-slate-100 px-5 py-3">
                    {withName && (
                        <input
                            type="text"
                            autoFocus
                            maxLength={80}
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            placeholder={t('Group name (e.g. Kitchen, Cashiers)')}
                            aria-label={t('Group name')}
                            className="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold focus:border-[#8A3330] focus:outline-none focus:ring-1 focus:ring-[#8A3330]"
                        />
                    )}
                    <input
                        type="text"
                        autoFocus={!withName}
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('Search people…')}
                        aria-label={t('Search people…')}
                        className="w-full rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm focus:border-[#8A3330] focus:outline-none focus:ring-1 focus:ring-[#8A3330]"
                    />
                </div>

                <div className="flex-1 overflow-y-auto px-2 py-2">
                    {people.length === 0 && <p className="px-3 py-6 text-center text-sm text-gray-400">{t('No one found.')}</p>}
                    {people.map((u) => {
                        const isSelected = selected.includes(u.id);
                        return (
                            <button
                                key={u.id}
                                type="button"
                                onClick={() => toggle(u.id)}
                                aria-pressed={isSelected}
                                className={`flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left transition-colors ${isSelected ? 'bg-[#F3E1DC]/60' : 'hover:bg-slate-50'}`}
                            >
                                <Avatar user={u} className="h-9 w-9 text-xs" />
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-sm font-medium text-slate-900">{u.name}</span>
                                    <span className="block text-xs text-slate-400">{u.role_label}</span>
                                </span>
                                <span
                                    className={`flex h-5 w-5 shrink-0 items-center justify-center rounded-md border ${isSelected ? 'border-[#8A3330] bg-[#8A3330] text-white' : 'border-slate-300 bg-white'}`}
                                >
                                    {isSelected && (
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="3" stroke="currentColor" className="h-3 w-3">
                                            <path strokeLinecap="round" strokeLinejoin="round" d="M4.5 12.75l6 6 9-13.5" />
                                        </svg>
                                    )}
                                </span>
                            </button>
                        );
                    })}
                </div>

                <div className="flex items-center justify-between gap-3 border-t border-slate-100 px-5 py-4">
                    <span className="text-xs text-slate-500">
                        {error ? <span className="text-red-600">{error}</span> : `${selected.length} ${t('selected')}`}
                    </span>
                    <button
                        type="submit"
                        disabled={!canSubmit}
                        className="rounded-xl bg-[#8A3330] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-[#742927] disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-400"
                    >
                        {submitting ? t('Saving…') : submitLabel}
                    </button>
                </div>
            </form>
        </div>
    );
}
