import Avatar from '@/Components/Avatar';
import ConfirmDialog from '@/Components/ConfirmDialog';
import GroupFormModal from '@/Components/Chat/GroupFormModal';
import { useTranslation } from '@/lib/i18n';
import { useState } from 'react';

// A group's members and settings. Renaming, adding and removing are for
// whoever can manage it (can_manage); anyone can leave.
export default function GroupInfoModal({ conversation, currentUser, directory, onlineUserIds = [], onRename, onAddMembers, onRemove, onClose }) {
    const t = useTranslation();
    const [name, setName] = useState(conversation.name);
    const [savingName, setSavingName] = useState(false);
    const [showAdd, setShowAdd] = useState(false);
    // The member about to be removed — or currentUser, for leaving.
    const [confirming, setConfirming] = useState(null);

    const canManage = conversation.can_manage;
    const nameChanged = name.trim() && name.trim() !== conversation.name;

    const saveName = async (e) => {
        e.preventDefault();
        if (!nameChanged || savingName) return;
        setSavingName(true);
        try {
            await onRename(name.trim());
        } finally {
            setSavingName(false);
        }
    };

    const isLeaving = confirming?.id === currentUser.id;

    return (
        <>
            {/* Hidden while a confirmation is up — ConfirmDialog's layer sits below this one. */}
            {confirming === null && !showAdd && (
            <div className="fixed inset-0 z-[80] flex items-end sm:items-center justify-center bg-black/40 p-0 sm:p-4" onClick={onClose}>
                <div
                    className="flex max-h-[85vh] w-full sm:max-w-md flex-col rounded-t-2xl sm:rounded-2xl bg-white shadow-2xl"
                    onClick={(e) => e.stopPropagation()}
                >
                    <div className="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                        <h2 className="text-base font-bold text-slate-900">{t('Group info')}</h2>
                        <button type="button" onClick={onClose} aria-label={t('Close')} className="rounded-md p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-700">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="2" stroke="currentColor" className="h-5 w-5">
                                <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    <div className="flex flex-col items-center gap-2 border-b border-slate-100 px-5 py-5">
                        <Avatar user={conversation.avatar} className="h-16 w-16 text-lg" />
                        {canManage ? (
                            <form onSubmit={saveName} className="flex w-full max-w-xs items-center gap-2">
                                <input
                                    type="text"
                                    maxLength={80}
                                    value={name}
                                    onChange={(e) => setName(e.target.value)}
                                    aria-label={t('Group name')}
                                    className="min-w-0 flex-1 rounded-xl border border-slate-200 px-3 py-2 text-center text-sm font-semibold focus:border-[#8A3330] focus:outline-none focus:ring-1 focus:ring-[#8A3330]"
                                />
                                {nameChanged && (
                                    <button type="submit" disabled={savingName} className="rounded-xl bg-[#8A3330] px-3 py-2 text-xs font-semibold text-white hover:bg-[#742927]">
                                        {t('Save')}
                                    </button>
                                )}
                            </form>
                        ) : (
                            <p className="text-base font-semibold text-slate-900">{conversation.name}</p>
                        )}
                        <p className="text-xs text-slate-500">
                            {conversation.members.length} {t('members')}
                        </p>
                    </div>

                    <div className="flex-1 overflow-y-auto px-2 py-2">
                        {canManage && (
                            <button
                                type="button"
                                onClick={() => setShowAdd(true)}
                                className="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-semibold text-[#8A3330] hover:bg-[#F3E1DC]/50"
                            >
                                <span className="flex h-9 w-9 items-center justify-center rounded-full bg-[#F3E1DC]">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="2" stroke="currentColor" className="h-4 w-4">
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                    </svg>
                                </span>
                                {t('Add members')}
                            </button>
                        )}
                        {conversation.members.map((u) => {
                            const isOnline = onlineUserIds.includes(u.id);
                            const isMe = u.id === currentUser.id;
                            return (
                                <div key={u.id} className="flex items-center gap-3 rounded-xl px-3 py-2.5">
                                    <span className="relative shrink-0">
                                        <Avatar user={u} className="h-9 w-9 text-xs" />
                                        <span className={`absolute bottom-0 right-0 h-2.5 w-2.5 rounded-full ring-2 ring-white ${isOnline ? 'bg-green-500' : 'bg-gray-300'}`} />
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-medium text-slate-900">
                                            {u.name}
                                            {isMe && <span className="text-slate-400"> ({t('You')})</span>}
                                        </span>
                                        <span className="block text-xs text-slate-400">{u.role_label}</span>
                                    </span>
                                    {canManage && !isMe && (
                                        <button
                                            type="button"
                                            onClick={() => setConfirming(u)}
                                            className="rounded-lg px-2 py-1 text-xs font-semibold text-slate-500 hover:bg-red-50 hover:text-red-600"
                                        >
                                            {t('Remove')}
                                        </button>
                                    )}
                                </div>
                            );
                        })}
                    </div>

                    <div className="border-t border-slate-100 px-5 py-4">
                        <button
                            type="button"
                            onClick={() => setConfirming(currentUser)}
                            className="w-full rounded-xl border border-red-200 px-4 py-2.5 text-sm font-semibold text-red-600 hover:bg-red-50"
                        >
                            {t('Leave group')}
                        </button>
                    </div>
                </div>
            </div>
            )}

            {showAdd && (
                <GroupFormModal
                    directory={directory}
                    excludeIds={conversation.members.map((u) => u.id)}
                    withName={false}
                    title={t('Add members')}
                    submitLabel={t('Add')}
                    onSubmit={async ({ member_ids }) => {
                        await onAddMembers(member_ids);
                        setShowAdd(false);
                    }}
                    onClose={() => setShowAdd(false)}
                />
            )}

            <ConfirmDialog
                show={confirming !== null}
                title={isLeaving ? t('Leave this group?') : t('Remove from group?')}
                message={isLeaving
                    ? t('You will stop getting its messages. An admin can add you back.')
                    : `${confirming?.name ?? ''} ${t('will no longer see this group.')}`}
                confirmLabel={isLeaving ? t('Leave') : t('Remove')}
                onConfirm={() => {
                    const user = confirming;
                    setConfirming(null);
                    onRemove(user);
                }}
                onCancel={() => setConfirming(null)}
            />
        </>
    );
}
