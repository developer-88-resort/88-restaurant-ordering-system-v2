import Avatar from '@/Components/Avatar';
import ConfirmDialog from '@/Components/ConfirmDialog';
import Emoji from '@/Components/Chat/Emoji';
import EmojiPicker from '@/Components/Chat/EmojiPicker';
import GroupFormModal from '@/Components/Chat/GroupFormModal';
import GroupInfoModal from '@/Components/Chat/GroupInfoModal';
import MessageBubble from '@/Components/Chat/MessageBubble';
import ImageLightbox from '@/Components/Chat/ImageLightbox';
import NewChatPicker from '@/Components/Chat/NewChatPicker';
import TypingBubble from '@/Components/Chat/TypingBubble';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { loadEmojiBodies } from '@/lib/emoji';
import { formatFileSize } from '@/lib/format';
import { useTranslation } from '@/lib/i18n';
import { turboCleanup } from '@/lib/turbo-cleanup';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AnimatePresence } from 'framer-motion';
import { useEffect, useMemo, useRef, useState } from 'react';

const dateLocale = (locale) => (locale === 'ko' ? 'ko-KR' : 'en-PH');

const daysAgo = (date) => {
    const startOf = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
    return Math.round((startOf(new Date()) - startOf(date)) / 86400000);
};

// The conversation list: today's last message by its time, an older one by
// its weekday and date ("Fri, Oct 23"), so last week's isn't taken for today's.
const formatListTime = (iso, locale) => {
    if (!iso) return '';
    const date = new Date(iso);
    if (daysAgo(date) === 0) {
        return date.toLocaleTimeString(dateLocale(locale), { hour: 'numeric', minute: '2-digit' });
    }
    return date.toLocaleDateString(dateLocale(locale), {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        ...(date.getFullYear() !== new Date().getFullYear() ? { year: 'numeric' } : {}),
    });
};

// The divider above each day's messages: "Today · Thursday, Oct 29",
// "Yesterday · Wednesday, Oct 28", "Monday, Oct 26" (the year once it's not this year's).
const formatDayDivider = (iso, locale, t) => {
    const date = new Date(iso);
    const full = date.toLocaleDateString(dateLocale(locale), {
        weekday: 'long',
        month: 'short',
        day: 'numeric',
        ...(date.getFullYear() !== new Date().getFullYear() ? { year: 'numeric' } : {}),
    });
    const ago = daysAgo(date);
    if (ago === 0) return `${t('Today')} · ${full}`;
    if (ago === 1) return `${t('Yesterday')} · ${full}`;
    return full;
};

export default function Index({ conversations, directory, onlineUserIds, canCreateGroups, activeConversation }) {
    const t = useTranslation();
    const { auth, locale } = usePage().props;
    const currentUser = auth.user;

    const [conversationList, setConversationList] = useState(conversations);
    const [search, setSearch] = useState('');
    const [showPicker, setShowPicker] = useState(false);
    const [messages, setMessages] = useState(activeConversation?.messages ?? []);
    // The open photo viewer: which of this conversation's photos is showing.
    const [viewerIndex, setViewerIndex] = useState(null);
    const [hasMore, setHasMore] = useState(activeConversation?.has_more ?? false);
    const [body, setBody] = useState('');
    const [sending, setSending] = useState(false);
    const [loadingOlder, setLoadingOlder] = useState(false);
    const [partnerTyping, setPartnerTyping] = useState(false);
    const [showEmojiPicker, setShowEmojiPicker] = useState(false);
    const [emojiBodies, setEmojiBodies] = useState(null);
    const [replyingTo, setReplyingTo] = useState(null);
    const [attachmentFile, setAttachmentFile] = useState(null);
    const [pins, setPins] = useState(activeConversation?.pins ?? []);
    const [showPins, setShowPins] = useState(false);
    // A group's members with how far each has read — for "Seen by".
    const [members, setMembers] = useState(activeConversation?.members ?? []);
    const [showNewGroup, setShowNewGroup] = useState(false);
    const [showGroupInfo, setShowGroupInfo] = useState(false);
    const [unsendTarget, setUnsendTarget] = useState(null);
    const isGroup = Boolean(activeConversation?.is_group);
    const messageListRef = useRef(null);
    const typingTimeoutRef = useRef(null);
    const lastWhisperRef = useRef(0);
    const composerInputRef = useRef(null);
    const fileInputRef = useRef(null);

    useEffect(() => {
        setConversationList(conversations);
    }, [conversations]);

    // Loaded once per page visit (cached by the browser on repeat visits
    // since it's a hashed, long-cache-lifetime asset) so both the emoji
    // picker and already-sent message bubbles can render Fluent Emoji
    // artwork instead of relying on the OS's own emoji font.
    useEffect(() => {
        loadEmojiBodies().then(setEmojiBodies);
    }, []);

    useEffect(() => {
        setMessages(activeConversation?.messages ?? []);
        setHasMore(activeConversation?.has_more ?? false);
        setPartnerTyping(false);
        setReplyingTo(null);
        setAttachmentFile(null);
        setShowPins(false);
        setShowGroupInfo(false);
        clearTimeout(typingTimeoutRef.current);
    }, [activeConversation?.id]);

    // Also set again when a group reload brings new members or pins.
    useEffect(() => {
        setPins(activeConversation?.pins ?? []);
        setMembers(activeConversation?.members ?? []);
    }, [activeConversation]);

    useEffect(() => {
        if (messageListRef.current) {
            messageListRef.current.scrollTop = messageListRef.current.scrollHeight;
        }
    }, [activeConversation?.id, messages.length, partnerTyping]);

    // Per-conversation channel — this component is its only ever subscriber,
    // so a plain join/leave per active-thread change is correct here.
    // Also carries the typing indicator (a client "whisper" — never touches
    // the Laravel backend, purely peer-to-peer over the socket) and message
    // status flips (Delivered → Seen) for the other participant.
    useEffect(() => {
        if (!activeConversation) return;

        const channelName = `chat.conversation.${activeConversation.id}`;
        const onMessage = (e) => {
            setMessages((current) => (current.some((m) => m.id === e.id) ? current : [...current, e]));
            setPartnerTyping(false);
        };
        const onStatus = (e) => {
            setMessages((current) => current.map((m) => (e.message_ids.includes(m.id)
                ? { ...m, read_at: e.read_at, delivered_at: m.delivered_at ?? e.read_at }
                : m)));
        };
        const onReaction = (e) => {
            setMessages((current) => current.map((m) => (m.id === e.message_id
                ? {
                    ...m,
                    reactions: e.reactions.map((r) => ({ ...r, reacted_by_me: r.user_ids.includes(currentUser.id) })),
                }
                : m)));
        };
        const onEdited = (e) => {
            setMessages((current) => current.map((m) => (m.id === e.message_id
                ? { ...m, body: e.body, edited_at: e.edited_at }
                : m)));
        };
        const onUnsent = (e) => {
            setMessages((current) => current.map((m) => {
                if (m.id === e.message_id) {
                    return { ...m, body: null, attachment: null, reactions: [], pinned_at: null, unsent_at: e.unsent_at };
                }
                // A reply quoting it stops showing the quoted text.
                return m.reply_to?.id === e.message_id ? { ...m, reply_to: { ...m.reply_to, body: '', unsent: true } } : m;
            }));
        };
        const onPins = (e) => {
            setPins(e.pins);
            const pinnedIds = e.pins.map((p) => p.id);
            setMessages((current) => current.map((m) => {
                const pinned = pinnedIds.includes(m.id);
                return pinned === Boolean(m.pinned_at) ? m : { ...m, pinned_at: pinned ? new Date().toISOString() : null };
            }));
        };
        const onGroupRead = (e) => {
            setMembers((current) => current.map((u) => (u.id === e.user_id ? { ...u, last_read_message_id: e.last_read_message_id } : u)));
        };
        const onGroupUpdated = (e) => {
            if (!e.member_ids.includes(currentUser.id)) {
                router.visit(route('chat.index'));
                return;
            }
            router.reload({ only: ['activeConversation', 'conversations'] });
        };
        // A group's whisper says who is typing; a direct chat's is always the other person.
        const onTyping = (e) => {
            setPartnerTyping(e?.user ?? true);
            clearTimeout(typingTimeoutRef.current);
            typingTimeoutRef.current = setTimeout(() => setPartnerTyping(false), 3000);
        };

        const channel = window.Echo.private(channelName);
        channel.listen('.MessageSent', onMessage);
        channel.listen('.MessageStatusUpdated', onStatus);
        channel.listen('.MessageReactionUpdated', onReaction);
        channel.listen('.MessageEdited', onEdited);
        channel.listen('.MessageUnsent', onUnsent);
        channel.listen('.MessagePinsUpdated', onPins);
        channel.listen('.GroupReadUpdated', onGroupRead);
        channel.listen('.GroupUpdated', onGroupUpdated);
        channel.listenForWhisper('typing', onTyping);

        const leave = () => {
            clearTimeout(typingTimeoutRef.current);
            window.Echo.leave(channelName);
        };
        turboCleanup(leave);
        return leave;
    }, [activeConversation?.id]);

    // Online/offline dots — someone signing in or out anywhere broadcasts a
    // payload-less ping on this channel (same event Manage Users already
    // relies on); a partial reload just refetches onlineUserIds so dots
    // update live without a full page refresh. This page is the only
    // subscriber to this channel, so a plain join/leave is correct here.
    // Login/logout alone isn't enough, though: the other participant's own
    // "online" status is itself just their sessions.last_activity column
    // (kept fresh by their own AuthenticatedLayout heartbeat), so this also
    // re-polls on an interval to pick up that quietly-changing value even
    // when nobody has actually signed in or out.
    useEffect(() => {
        const refresh = () => router.reload({ only: ['onlineUserIds'] });
        window.Echo.private('user-presence').listen('.UserPresenceChanged', refresh);
        const interval = setInterval(refresh, 30000);

        const leave = () => {
            clearInterval(interval);
            window.Echo.leave('user-presence');
        };
        turboCleanup(leave);
        return leave;
    }, []);

    // Shared inbox channel — AuthenticatedLayout owns its join/leave lifecycle
    // (it needs the same channel for the persistent sidebar badge), so this
    // effect only ever adds/removes ITS OWN callback via stopListening, never
    // Echo.leave(), or it would silently kill the sidebar badge on navigation.
    useEffect(() => {
        const channelName = `chat-inbox.${currentUser.id}`;
        const onInbox = (e) => {
            // This user just read a thread (here or on another device): only
            // that row's badge changes.
            if (e.read) {
                setConversationList((current) => current.map((c) => (c.id === e.conversation_id ? { ...c, unread_count: e.conversation_unread_count } : c)));
                return;
            }
            setConversationList((current) => {
                const idx = current.findIndex((c) => c.id === e.conversation_id);
                if (idx === -1) {
                    // A conversation not yet in this list (someone started a
                    // brand new thread with us) — simplest correct fix is a
                    // partial reload, same idiom Dashboard.jsx uses for pings.
                    router.reload({ only: ['conversations'] });
                    return current;
                }

                const isActiveThread = activeConversation?.id === e.conversation_id;
                const updated = [...current];
                const [item] = updated.splice(idx, 1);
                updated.unshift({
                    ...item,
                    last_message: { body: e.preview, sender_id: null, created_at: new Date().toISOString() },
                    // Set to the server's authoritative count, not a local
                    // +1 — this tab may not be the one that reads it, and a
                    // naive increment would drift out of sync in that case.
                    unread_count: isActiveThread ? 0 : e.conversation_unread_count,
                });
                return updated;
            });
        };

        window.Echo.private(channelName).listen('.ChatInboxUpdated', onInbox);
        const cleanup = () => window.Echo.private(channelName).stopListening('.ChatInboxUpdated', onInbox);
        turboCleanup(cleanup);
        return cleanup;
    }, [currentUser.id, activeConversation?.id]);

    // Every photo of the open conversation, oldest first — what the viewer
    // steps through with its ‹ › buttons.
    const conversationImages = useMemo(() => messages
        .filter((m) => m.attachment?.mime?.startsWith('image/'))
        .map((m) => ({ id: m.id, url: m.attachment.url, name: m.attachment.name })), [messages]);

    const filteredConversations = useMemo(() => {
        const term = search.trim().toLowerCase();
        if (!term) return conversationList;
        return conversationList.filter((c) => c.name.toLowerCase().includes(term));
    }, [conversationList, search]);

    // The latest own message always shows a Sent/Delivered/Seen label —
    // matches the Messenger/Instagram convention the design was asked to
    // follow. The "seen" avatar, though, belongs on whichever own message
    // was MOST RECENTLY actually read — if the very last message you sent
    // hasn't been opened yet, the avatar stays put on the last one that
    // was, exactly like Messenger does, rather than vanishing.
    const lastOwnMessageId = useMemo(() => {
        for (let i = messages.length - 1; i >= 0; i--) {
            if (messages[i].sender.id === currentUser.id && !messages[i].unsent_at) return messages[i].id;
        }
        return null;
    }, [messages, currentUser.id]);

    const lastSeenOwnMessageId = useMemo(() => {
        for (let i = messages.length - 1; i >= 0; i--) {
            if (messages[i].sender.id === currentUser.id && messages[i].read_at) return messages[i].id;
        }
        return null;
    }, [messages, currentUser.id]);

    // A group's "Seen by": the other members whose read position has reached
    // your latest message.
    const groupSeenBy = useMemo(() => {
        if (!isGroup || !lastOwnMessageId) return [];
        return members.filter((u) => u.id !== currentUser.id && (u.last_read_message_id ?? 0) >= lastOwnMessageId);
    }, [isGroup, members, lastOwnMessageId, currentUser.id]);

    const statusFor = (message) => {
        if (isGroup) return groupSeenBy.length ? null : t('Sent');
        if (message.read_at) return t('Seen');
        if (message.delivered_at) return t('Delivered');
        return t('Sent');
    };

    const handleBodyChange = (e) => {
        setBody(e.target.value);
        if (!activeConversation) return;

        // Throttled — one whisper per ~2s of active typing, not per keystroke.
        const now = Date.now();
        if (now - lastWhisperRef.current > 2000) {
            lastWhisperRef.current = now;
            window.Echo.private(`chat.conversation.${activeConversation.id}`).whisper('typing', isGroup
                ? { user: { id: currentUser.id, name: currentUser.name, initials: currentUser.initials, avatar_url: currentUser.avatar_url } }
                : {});
        }
    };

    const handleEmojiSelect = (emoji) => {
        const input = composerInputRef.current;
        const start = input?.selectionStart ?? body.length;
        const end = input?.selectionEnd ?? body.length;
        const next = body.slice(0, start) + emoji + body.slice(end);
        setBody(next);

        requestAnimationFrame(() => {
            input?.focus();
            const cursor = start + emoji.length;
            input?.setSelectionRange(cursor, cursor);
        });
    };

    const handleStartChat = (userId) => {
        setShowPicker(false);
        router.post(route('chat.start'), { user_id: userId });
    };

    const handleAttachmentSelect = (e) => {
        const file = e.target.files?.[0];
        if (file) setAttachmentFile(file);
        e.target.value = ''; // allows re-selecting the same file later
    };

    const handleSend = async (e) => {
        e.preventDefault();
        const trimmed = body.trim();
        if ((!trimmed && !attachmentFile) || sending || !activeConversation) return;

        setSending(true);
        try {
            let payload;
            if (attachmentFile) {
                // Axios sets the multipart Content-Type automatically for a
                // FormData body — no manual header or _method spoof needed,
                // this is a plain POST (unlike the PUT+file forms elsewhere
                // in this app that spoof via _method).
                payload = new FormData();
                if (trimmed) payload.append('body', trimmed);
                if (replyingTo) payload.append('reply_to_message_id', replyingTo.id);
                payload.append('attachment', attachmentFile);
            } else {
                payload = { body: trimmed, reply_to_message_id: replyingTo?.id ?? null };
            }

            const { data } = await window.axios.post(route('chat.messages.store', activeConversation.id), payload);
            setMessages((current) => (current.some((m) => m.id === data.message.id) ? current : [...current, data.message]));
            setConversationList((current) => {
                const row = current.find((c) => c.id === activeConversation.id);
                if (!row) return current;
                return [
                    {
                        ...row,
                        last_message: {
                            body: data.message.body || (data.message.attachment ? `📎 ${data.message.attachment.name}` : ''),
                            sender_id: currentUser.id,
                            created_at: data.message.created_at,
                        },
                    },
                    ...current.filter((c) => c.id !== row.id),
                ];
            });
            setBody('');
            setReplyingTo(null);
            setAttachmentFile(null);
        } finally {
            setSending(false);
        }
    };

    // If the quoted message isn't in the currently-loaded window (scrolled
    // away, older/paginated-out), this is a no-op — same limitation
    // Messenger itself has for quotes that aren't loaded.
    const handleJumpTo = (messageId) => {
        const node = document.getElementById(`message-${messageId}`);
        if (!node) return;

        node.scrollIntoView({ behavior: 'smooth', block: 'center' });
        node.classList.add('ring-2', 'ring-[#8A3330]', 'rounded-2xl');
        setTimeout(() => node.classList.remove('ring-2', 'ring-[#8A3330]', 'rounded-2xl'), 1200);
    };

    const handleReact = async (messageId, emoji) => {
        if (!activeConversation) return;

        const { data } = await window.axios.post(
            route('chat.messages.react', [activeConversation.id, messageId]),
            { emoji },
        );
        setMessages((current) => current.map((m) => (m.id === messageId ? { ...m, reactions: data.reactions } : m)));
    };

    const handleEditMessage = async (messageId, body) => {
        if (!activeConversation) return;

        const { data } = await window.axios.patch(
            route('chat.messages.update', [activeConversation.id, messageId]),
            { body },
        );
        setMessages((current) => current.map((m) => (m.id === messageId ? data.message : m)));
    };

    const handlePin = async (messageId) => {
        if (!activeConversation) return;

        const { data } = await window.axios.post(route('chat.messages.pin', [activeConversation.id, messageId]));
        setPins(data.pins);
        const pinnedIds = data.pins.map((p) => p.id);
        setMessages((current) => current.map((m) => (m.id === messageId
            ? { ...m, pinned_at: pinnedIds.includes(m.id) ? new Date().toISOString() : null }
            : m)));
    };

    const confirmUnsend = async () => {
        const target = unsendTarget;
        setUnsendTarget(null);
        if (!target || !activeConversation) return;

        const { data } = await window.axios.delete(route('chat.messages.unsend', [activeConversation.id, target.id]));
        setMessages((current) => current.map((m) => (m.id === target.id ? data.message : m)));
        setPins((current) => current.filter((p) => p.id !== target.id));
        if (replyingTo?.id === target.id) setReplyingTo(null);
        if (messages[messages.length - 1]?.id === target.id) {
            setConversationList((current) => current.map((c) => (c.id === activeConversation.id && c.last_message
                ? { ...c, last_message: { ...c.last_message, body: '', unsent: true } }
                : c)));
        }
    };

    // A pinned message may be older than what's loaded — load older pages
    // until it's there, then jump to it.
    const jumpToPinned = async (messageId) => {
        setShowPins(false);
        let loaded = messages;
        let more = hasMore;
        while (!loaded.some((m) => m.id === messageId) && more && loaded.length) {
            const { data } = await window.axios.get(route('chat.messages', activeConversation.id), { params: { before: loaded[0].id } });
            loaded = [...data.messages, ...loaded];
            more = data.has_more;
        }
        if (loaded !== messages) {
            setMessages(loaded);
            setHasMore(more);
        }
        requestAnimationFrame(() => handleJumpTo(messageId));
    };

    const handleCreateGroup = ({ name, member_ids }) => new Promise((resolve, reject) => {
        router.post(route('chat.groups.store'), { name, member_ids }, {
            onSuccess: () => { setShowNewGroup(false); resolve(); },
            onError: reject,
        });
    });

    const handleRenameGroup = async (name) => {
        await window.axios.patch(route('chat.groups.rename', activeConversation.id), { name });
        router.reload({ only: ['activeConversation', 'conversations'] });
    };

    const handleAddMembers = async (memberIds) => {
        await window.axios.post(route('chat.groups.members.store', activeConversation.id), { member_ids: memberIds });
        router.reload({ only: ['activeConversation', 'conversations'] });
    };

    const handleRemoveMember = async (user) => {
        const { data } = await window.axios.delete(route('chat.groups.members.destroy', [activeConversation.id, user.id]));
        if (data.left) {
            router.visit(route('chat.index'));
            return;
        }
        router.reload({ only: ['activeConversation', 'conversations'] });
    };

    const loadOlder = async () => {
        if (!hasMore || loadingOlder || messages.length === 0 || !activeConversation) return;

        setLoadingOlder(true);
        const oldestId = messages[0].id;
        const previousHeight = messageListRef.current?.scrollHeight ?? 0;
        try {
            const { data } = await window.axios.get(route('chat.messages', activeConversation.id), { params: { before: oldestId } });
            setMessages((current) => [...data.messages, ...current]);
            setHasMore(data.has_more);
            requestAnimationFrame(() => {
                if (messageListRef.current) {
                    messageListRef.current.scrollTop = messageListRef.current.scrollHeight - previousHeight;
                }
            });
        } finally {
            setLoadingOlder(false);
        }
    };

    return (
        <AuthenticatedLayout>
            <Head title={t('Chat')} />

            <div className="flex h-[calc(100dvh-6rem)] min-h-[360px] overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm sm:h-[calc(100dvh-7rem)] xl:h-[calc(100dvh-8rem)]">
                {/* Conversation list */}
                <div className={`w-full md:w-72 xl:w-80 shrink-0 flex-col border-r border-slate-200 bg-white ${activeConversation ? 'hidden md:flex' : 'flex'}`}>
                    <div className="flex h-20 shrink-0 items-center justify-between px-5">
                        <h1 className="text-xl font-semibold tracking-tight text-slate-900">{t('Chat')}</h1>
                        <div className="flex items-center gap-2">
                        {canCreateGroups && (
                            <button
                                type="button"
                                onClick={() => setShowNewGroup(true)}
                                aria-label={t('New Group')}
                                title={t('New Group')}
                                className="inline-flex min-h-10 items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 transition-colors hover:border-slate-300 hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#8A3330]"
                            >
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="2" stroke="currentColor" className="h-3.5 w-3.5">
                                <path strokeLinecap="round" strokeLinejoin="round" d="M18 18.72a9.094 9.094 0 003.741-.479 3 3 0 00-4.682-2.72m.94 3.198l.001.031c0 .225-.012.447-.037.666A11.944 11.944 0 0112 21c-2.17 0-4.207-.576-5.963-1.584A6.062 6.062 0 016 18.719m12 0a5.971 5.971 0 00-.941-3.197m0 0A5.995 5.995 0 0012 12.75a5.995 5.995 0 00-5.058 2.772m0 0a3 3 0 00-4.681 2.72 8.986 8.986 0 003.74.477m.94-3.197a5.971 5.971 0 00-.94 3.197M15 6.75a3 3 0 11-6 0 3 3 0 016 0zm6 3a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0zm-13.5 0a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0z" />
                            </svg>
                                <span className="hidden xl:inline">{t('New Group')}</span>
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={() => setShowPicker(true)}
                            className="inline-flex min-h-10 items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 transition-colors hover:border-slate-300 hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#8A3330]"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="2" stroke="currentColor" className="h-3.5 w-3.5">
                                <path strokeLinecap="round" strokeLinejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                            </svg>
                            {t('New Chat')}
                        </button>
                        </div>
                    </div>

                    <div className="px-4 pb-4">
                        <input
                            type="text"
                            aria-label={t('Search conversations')}
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder={t('Search conversations…')}
                            className="w-full rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700 placeholder:text-slate-400 focus:border-slate-300 focus:bg-white focus:outline-none focus:ring-2 focus:ring-slate-200"
                        />
                    </div>

                    <div className="min-h-0 flex-1 space-y-1 overflow-y-auto px-3 pb-3">
                        {filteredConversations.length === 0 && (
                            <p className="px-4 py-8 text-center text-sm text-gray-400">{t('No conversations yet.')}</p>
                        )}
                        {filteredConversations.map((c) => {
                            const isOnline = !c.is_group && onlineUserIds.includes(c.other_user.id);
                            const isActive = activeConversation?.id === c.id;
                            const lastFrom = c.last_message?.sender_id === currentUser.id
                                ? t('You')
                                : c.last_message?.sender_name;
                            const preview = c.last_message
                                ? `${lastFrom ? `${lastFrom}: ` : ''}${c.last_message.unsent ? t('Message unsent') : c.last_message.body}`
                                : t('No messages yet');

                            return (
                                <Link
                                    key={c.id}
                                    href={route('chat.show', c.id)}
                                    onClick={() => setConversationList((current) => current.map((row) => (row.id === c.id ? { ...row, unread_count: 0 } : row)))}
                                    data-turbo="false"
                                    data-turbo-prefetch="false"
                                    className={`flex items-center gap-3 rounded-xl border p-3 transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-[#8A3330] ${isActive ? 'border-slate-200 bg-slate-100/80' : 'border-transparent hover:bg-slate-50'}`}
                                >
                                    <div className="relative shrink-0">
                                        <Avatar user={c.avatar} className="h-11 w-11 text-sm" />
                                        {c.is_group ? (
                                            <span className="absolute -bottom-0.5 -right-0.5 flex h-4 w-4 items-center justify-center rounded-full bg-white text-slate-500 ring-1 ring-slate-200">
                                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" className="h-2.5 w-2.5">
                                                    <path d="M7 8a3 3 0 100-6 3 3 0 000 6zM14.5 9a2.5 2.5 0 100-5 2.5 2.5 0 000 5zM1.615 16.428a1.224 1.224 0 01-.569-1.175 6.002 6.002 0 0111.908 0c.058.467-.172.92-.57 1.174A9.953 9.953 0 017 18a9.953 9.953 0 01-5.385-1.572zM14.5 16h-.106c.07-.297.088-.611.048-.933a7.47 7.47 0 00-1.588-3.755 4.502 4.502 0 015.874 2.636.818.818 0 01-.36.98A7.465 7.465 0 0114.5 16z" />
                                                </svg>
                                            </span>
                                        ) : (
                                            <span
                                                className={`absolute bottom-0 right-0 h-2.5 w-2.5 rounded-full ring-2 ring-white ${isOnline ? 'bg-green-500' : 'bg-gray-300'}`}
                                            />
                                        )}
                                    </div>
                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-center justify-between gap-2">
                                            <p className="truncate text-sm font-semibold text-slate-900">{c.name}</p>
                                            {c.last_message && (
                                                <span className="shrink-0 text-[11px] text-slate-500">{formatListTime(c.last_message.created_at, locale)}</span>
                                            )}
                                        </div>
                                        <div className="flex items-center justify-between gap-2">
                                            <p className="truncate text-xs text-gray-500">{preview}</p>
                                            {c.unread_count > 0 && (
                                                <span className="flex h-5 min-w-[1.25rem] shrink-0 items-center justify-center rounded-full bg-[#8A3330] px-1.5 text-[11px] font-bold text-white">
                                                    {c.unread_count}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                </Link>
                            );
                        })}
                    </div>
                </div>

                {/* Active thread */}
                <div className={`min-w-0 flex-1 flex-col ${!activeConversation ? 'hidden md:flex' : 'flex'}`}>
                    {activeConversation ? (
                        <>
                            <div className="flex h-20 shrink-0 items-center gap-3 border-b border-slate-100 bg-white px-5 sm:px-6">
                                <Link href={route('chat.index')} aria-label={t('Back')} data-turbo="false" data-turbo-prefetch="false" className="md:hidden -ml-1 rounded-md p-1 text-gray-500 hover:bg-gray-100">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="2" stroke="currentColor" className="h-5 w-5">
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5" />
                                    </svg>
                                </Link>
                                {isGroup ? (
                                    <button
                                        type="button"
                                        onClick={() => setShowGroupInfo(true)}
                                        className="flex min-w-0 flex-1 items-center gap-3 rounded-xl p-1 -m-1 text-left hover:bg-slate-50"
                                    >
                                        <Avatar user={activeConversation.avatar} className="h-11 w-11 text-sm" />
                                        <span className="min-w-0">
                                            <span className="block truncate text-sm font-semibold text-slate-900">{activeConversation.name}</span>
                                            <span className="block truncate text-[11px] text-slate-500">
                                                {members.length} {t('members')}
                                                {' · '}
                                                {members.filter((u) => u.id !== currentUser.id && onlineUserIds.includes(u.id)).length} {t('online')}
                                            </span>
                                        </span>
                                    </button>
                                ) : (
                                    <>
                                        <div className="relative shrink-0">
                                            <Avatar user={activeConversation.other_user} className="h-11 w-11 text-sm" />
                                            <span
                                                className={`absolute bottom-0 right-0 h-2 w-2 rounded-full ring-2 ring-white ${
                                                    onlineUserIds.includes(activeConversation.other_user.id) ? 'bg-green-500' : 'bg-gray-300'
                                                }`}
                                            />
                                        </div>
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-semibold text-slate-900">{activeConversation.other_user.name}</p>
                                            <p className="text-[11px] text-slate-500">{activeConversation.other_user.role_label}</p>
                                        </div>
                                    </>
                                )}
                            </div>

                            {pins.length > 0 && (
                                <div className="relative z-20 shrink-0 border-b border-amber-100 bg-amber-50/70">
                                    <div className="flex items-center gap-2 px-4 py-2 sm:px-6">
                                        <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-amber-100 text-amber-700">
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" className="h-3.5 w-3.5">
                                                <path d="M16 3a1 1 0 0 1 .7 1.7L15 6.4v4.2l2.7 2.7a1 1 0 0 1-.7 1.7h-4v5.5a1 1 0 0 1-2 0V15H7a1 1 0 0 1-.7-1.7L9 10.6V6.4L7.3 4.7A1 1 0 0 1 8 3h8Z" />
                                            </svg>
                                        </span>
                                        <button type="button" onClick={() => jumpToPinned(pins[0].id)} className="min-w-0 flex-1 text-left">
                                            <span className="block text-[11px] font-semibold text-amber-800">{t('Pinned message')}</span>
                                            <span className="block truncate text-xs text-slate-700">{pins[0].body}</span>
                                        </button>
                                        {pins.length > 1 && (
                                            <button
                                                type="button"
                                                onClick={() => setShowPins((v) => !v)}
                                                aria-expanded={showPins}
                                                className="shrink-0 rounded-lg px-2 py-1 text-xs font-semibold text-amber-800 hover:bg-amber-100"
                                            >
                                                {showPins ? t('Hide') : `${t('See all')} (${pins.length})`}
                                            </button>
                                        )}
                                    </div>
                                    {showPins && (
                                        <div className="absolute inset-x-0 top-full max-h-72 overflow-y-auto border-b border-amber-100 bg-white shadow-lg">
                                            {pins.map((p) => (
                                                <button
                                                    key={p.id}
                                                    type="button"
                                                    onClick={() => jumpToPinned(p.id)}
                                                    className="block w-full border-b border-slate-100 px-4 py-2.5 text-left last:border-b-0 hover:bg-amber-50/60 sm:px-6"
                                                >
                                                    <span className="block truncate text-sm text-slate-800">{p.body}</span>
                                                    <span className="block text-[11px] text-slate-500">
                                                        {p.sender_name}
                                                        {p.pinned_by_name ? ` · ${t('pinned by')} ${p.pinned_by_name}` : ''}
                                                    </span>
                                                </button>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            )}

                            <div ref={messageListRef} onScroll={(e) => e.target.scrollTop === 0 && loadOlder()} className="min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain bg-slate-50/70 px-4 py-6 sm:px-6">
                                {hasMore && (
                                    <p className="text-center text-xs text-gray-400">{loadingOlder ? t('Loading…') : t('Scroll up for older messages')}</p>
                                )}
                                {messages.length === 0 && (
                                    <p className="flex h-full min-h-24 items-center justify-center text-center text-sm text-slate-500">{t('Say hello 👋')}</p>
                                )}
                                <AnimatePresence>
                                {messages.flatMap((m, index) => [
                                    // A divider wherever a new day starts.
                                    ...(index === 0 || new Date(messages[index - 1].created_at).toDateString() !== new Date(m.created_at).toDateString()
                                        ? [
                                              <div key={`day-${m.id}`} className="flex items-center gap-3 py-1" role="separator">
                                                  <span className="h-px flex-1 bg-slate-200" />
                                                  <span className="rounded-full border border-slate-200 bg-white px-3 py-1 text-[11px] font-semibold text-slate-500 shadow-sm">
                                                      {formatDayDivider(m.created_at, locale, t)}
                                                  </span>
                                                  <span className="h-px flex-1 bg-slate-200" />
                                              </div>,
                                          ]
                                        : []),
                                    <MessageBubble
                                        key={m.id}
                                        message={m}
                                        isOwn={m.sender.id === currentUser.id}
                                        statusLabel={m.id === lastOwnMessageId ? statusFor(m) : null}
                                        seenByUser={!isGroup && m.id === lastSeenOwnMessageId ? activeConversation.other_user : null}
                                        seenByUsers={isGroup && m.id === lastOwnMessageId ? groupSeenBy : []}
                                        senderName={isGroup && m.sender.id !== currentUser.id && messages[index - 1]?.sender.id !== m.sender.id ? m.sender.name : null}
                                        onPin={handlePin}
                                        onUnsend={setUnsendTarget}
                                        emojiBodies={emojiBodies}
                                        onReact={handleReact}
                                        onReply={setReplyingTo}
                                        onJumpTo={handleJumpTo}
                                        onEdit={handleEditMessage}
                                        onOpenImage={(messageId) => setViewerIndex(conversationImages.findIndex((image) => image.id === messageId))}
                                    />,
                                ])}
                                </AnimatePresence>
                                {viewerIndex !== null && viewerIndex >= 0 && (
                                    <ImageLightbox
                                        images={conversationImages}
                                        index={viewerIndex}
                                        onIndexChange={setViewerIndex}
                                        onClose={() => setViewerIndex(null)}
                                    />
                                )}
                                {partnerTyping && <TypingBubble user={partnerTyping === true ? activeConversation.other_user : partnerTyping} />}
                            </div>

                            <div className="relative z-10 shrink-0 bg-white">
                                {attachmentFile && (
                                    <div className="flex items-center gap-2 border-t border-slate-200 px-4 py-2">
                                        <div className="min-w-0 flex-1 rounded-lg bg-black/[0.04] px-2 py-1">
                                            <p className="truncate text-xs font-semibold text-[#6B5D52]">{attachmentFile.name}</p>
                                            <p className="text-[11px] text-slate-500">{formatFileSize(attachmentFile.size)}</p>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => setAttachmentFile(null)}
                                            className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-slate-500 hover:bg-slate-100"
                                        >
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="2" stroke="currentColor" className="h-3.5 w-3.5">
                                                <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
                                            </svg>
                                        </button>
                                    </div>
                                )}
                                {replyingTo && (
                                    <div className="flex items-center gap-2 border-t border-slate-200 px-4 py-2">
                                        <div className="min-w-0 flex-1 border-l-2 border-[#8A3330] pl-2">
                                            <p className="text-[11px] font-semibold text-[#8A3330]">
                                                {t('Replying to')} {replyingTo.sender.id === currentUser.id ? t('yourself') : replyingTo.sender.name}
                                            </p>
                                            <p className="truncate text-xs text-slate-500">{replyingTo.body}</p>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => setReplyingTo(null)}
                                            className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-slate-500 hover:bg-slate-100"
                                        >
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="2" stroke="currentColor" className="h-3.5 w-3.5">
                                                <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
                                            </svg>
                                        </button>
                                    </div>
                                )}
                                <form onSubmit={handleSend} className="flex items-center gap-3 border-t border-slate-100 p-4 sm:px-6">
                                <input
                                    ref={fileInputRef}
                                    type="file"
                                    hidden
                                    accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip"
                                    onChange={handleAttachmentSelect}
                                />
                                <div className="relative min-w-0 flex-1">
                                    <div className="flex min-h-12 items-center gap-1 overflow-hidden rounded-2xl border border-slate-200 bg-slate-50 pl-2 pr-2 transition-colors focus-within:border-slate-300 focus-within:bg-white focus-within:ring-2 focus-within:ring-slate-100">
                                        <input
                                            ref={composerInputRef}
                                            type="text"
                                            aria-label={t('Type a message')}
                                            value={body}
                                            onChange={handleBodyChange}
                                            placeholder={t('Type a message…')}
                                            className="min-w-0 flex-1 border-0 bg-transparent py-2 text-sm shadow-none outline-none ring-0 focus:border-0 focus:shadow-none focus:outline-none focus:ring-0"
                                        />
                                        <button
                                            type="button"
                                            aria-label={t('Attach file')}
                                            onClick={() => fileInputRef.current?.click()}
                                            className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-slate-500 hover:bg-slate-100"
                                        >
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="1.5" stroke="currentColor" className="h-5 w-5">
                                                <path strokeLinecap="round" strokeLinejoin="round" d="M18.375 12.739l-7.693 7.693a4.5 4.5 0 01-6.364-6.364l10.94-10.94A3 3 0 1119.5 7.372L8.552 18.32m.009-.01l-.01.01m5.699-9.941l-7.81 7.81a1.5 1.5 0 002.112 2.13" />
                                            </svg>
                                        </button>
                                        <button
                                            type="button"
                                            aria-label={t('Emoji')}
                                            aria-expanded={showEmojiPicker}
                                            onClick={() => setShowEmojiPicker((v) => !v)}
                                            className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full hover:bg-slate-100"
                                        >
                                            <Emoji char="🙂" bodies={emojiBodies} className="h-5 w-5" />
                                        </button>
                                    </div>
                                    {showEmojiPicker && (
                                        <EmojiPicker
                                            onSelect={handleEmojiSelect}
                                            onClose={() => setShowEmojiPicker(false)}
                                            bodies={emojiBodies}
                                        />
                                    )}
                                </div>
                                <button
                                    type="submit"
                                    aria-label={t('Send message')}
                                    disabled={(!body.trim() && !attachmentFile) || sending}
                                    className="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-[#229ED9] text-white transition-colors hover:bg-[#168AC2] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#229ED9] disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-400"
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32" fill="currentColor" className="h-6 w-6">
                                        <path d="M29.919 6.163l-4.225 19.925c-0.319 1.406-1.15 1.756-2.331 1.094l-6.438-4.744-3.106 2.988c-0.344 0.344-0.631 0.631-1.294 0.631l0.463-6.556 11.931-10.781c0.519-0.462-0.113-0.719-0.806-0.256l-14.75 9.288-6.35-1.988c-1.381-0.431-1.406-1.381 0.288-2.044l24.837-9.569c1.15-0.431 2.156 0.256 1.781 2.013z" />
                                    </svg>
                                </button>
                                </form>
                            </div>
                        </>
                    ) : (
                        <div className="flex flex-1 flex-col items-center justify-center gap-5 bg-slate-50/50 p-8 text-center">
                            <div className="flex h-20 w-20 items-center justify-center rounded-3xl border border-slate-200 bg-white text-slate-400 shadow-sm">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="1.5" stroke="currentColor" className="h-6 w-6">
                                    <path strokeLinecap="round" strokeLinejoin="round" d="M8.625 12a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H8.25m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H12m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 01-2.555-.337A5.972 5.972 0 015.41 20.97a5.969 5.969 0 01-.474-.065 4.48 4.48 0 00.978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25z" />
                                </svg>
                            </div>
                            <p className="text-sm font-medium text-gray-500">{t('Select a conversation or start a new chat')}</p>
                        </div>
                    )}
                </div>
            </div>

            {showPicker && <NewChatPicker directory={directory} onlineUserIds={onlineUserIds} onSelect={handleStartChat} onClose={() => setShowPicker(false)} />}
            {showNewGroup && (
                <GroupFormModal
                    directory={directory}
                    title={t('New Group')}
                    submitLabel={t('Create group')}
                    onSubmit={handleCreateGroup}
                    onClose={() => setShowNewGroup(false)}
                />
            )}
            {showGroupInfo && isGroup && (
                <GroupInfoModal
                    conversation={{ ...activeConversation, members }}
                    currentUser={currentUser}
                    directory={directory}
                    onlineUserIds={onlineUserIds}
                    onRename={handleRenameGroup}
                    onAddMembers={handleAddMembers}
                    onRemove={handleRemoveMember}
                    onClose={() => setShowGroupInfo(false)}
                />
            )}
            <ConfirmDialog
                show={unsendTarget !== null}
                title={t('Unsend this message?')}
                message={t('It will be removed for everyone in this chat.')}
                confirmLabel={t('Unsend')}
                onConfirm={confirmUnsend}
                onCancel={() => setUnsendTarget(null)}
            />
        </AuthenticatedLayout>
    );
}
