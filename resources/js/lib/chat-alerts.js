// A new chat message's sound and desktop (Windows) pop-up — tab-notifier.js
// calls these. Both are always on; there are no switches for them.
//
// The desktop pop-up needs the browser's permission, which can only be asked
// for from a click, so it's asked on the first click anywhere in the app. It
// only works on https (the live site) — on a plain http address the browser
// refuses it.

const LAST_CHIME_KEY = 'chatChimeAt';

const read = (key) => {
    try {
        return localStorage.getItem(key);
    } catch {
        return null;
    }
};

const write = (key, value) => {
    try {
        localStorage.setItem(key, value);
    } catch {
        // private window / storage blocked — the setting just won't stick
    }
};

/**
 * 'on' | 'off' (not asked yet) | 'blocked' (said no, or blocked in the
 * browser's site settings) | 'unsupported' (http address, or no support).
 */
const desktopState = () => {
    if (!('Notification' in window) || !window.isSecureContext) return 'unsupported';
    if (Notification.permission === 'granted') return 'on';
    if (Notification.permission === 'denied') return 'blocked';
    return 'off';
};

// Asked once per page load: closing the prompt without answering leaves it
// "not asked", and asking again on every click would be a nag.
let asked = false;
const askForDesktop = () => {
    if (asked || desktopState() !== 'off') return;
    asked = true;
    try {
        Notification.requestPermission().catch(() => {});
    } catch {
        // older browsers only take a callback — rare enough to ignore
    }
};
// click/keydown, not pointerdown: on phones only these count as the click
// the browser wants before it will show the prompt.
['click', 'keydown'].forEach((type) => window.addEventListener(type, askForDesktop, { passive: true }));

// ---- Sound -------------------------------------------------------------------
// public/sounds/chat-message.mp3, played through Web Audio. Browsers keep
// audio off until the person has clicked or typed on the page, so the audio
// is unlocked on the first such click — and the file is fetched then too, so
// it's ready before the first message comes in.
const SOUND_URL = '/sounds/chat-message.mp3';
let audio = null;
let soundBuffer = null;

const audioContext = () => {
    const Context = window.AudioContext || window.webkitAudioContext;
    if (!Context) return null;
    if (!audio) audio = new Context();
    return audio;
};

const loadSound = (context) => {
    if (!soundBuffer) {
        soundBuffer = fetch(SOUND_URL)
            .then((response) => response.arrayBuffer())
            .then((data) => context.decodeAudioData(data))
            .catch(() => {
                soundBuffer = null; // try again next time
                return null;
            });
    }
    return soundBuffer;
};

const unlock = () => {
    const context = audioContext();
    if (!context) return;
    if (context.state === 'suspended') context.resume().catch(() => {});
    loadSound(context);
};
['pointerdown', 'touchstart', 'keydown'].forEach((type) => window.addEventListener(type, unlock, { passive: true }));

export const playChime = () => {
    // With the app open in several tabs, only one of them rings.
    const now = Date.now();
    if (now - Number(read(LAST_CHIME_KEY) ?? 0) < 1500) return;
    write(LAST_CHIME_KEY, String(now));

    const context = audioContext();
    if (!context) return;
    // Not unlocked yet on this page (no click since it loaded): ask anyway —
    // Chrome allows it on a site the person often uses.
    const ready = context.state === 'running' ? Promise.resolve() : context.resume();
    Promise.all([ready, loadSound(context)])
        .then(([, buffer]) => {
            if (!buffer || context.state !== 'running') return;
            const source = context.createBufferSource();
            source.buffer = buffer;
            source.connect(context.destination);
            source.start();
        })
        .catch(() => {});
};

// ---- Desktop pop-up ------------------------------------------------------------
export const showDesktop = ({ title, body, href, tag }) => {
    if (desktopState() !== 'on') return;
    try {
        // Same tag = the same pop-up replaced, so several tabs (or a burst of
        // messages in one conversation) leave one pop-up, not a pile.
        const popup = new Notification(title, { body, tag, icon: '/images/logo2024.png' });
        popup.onclick = () => {
            window.focus();
            popup.close();
            if (href) window.location.href = href;
        };
    } catch {
        // some mobile browsers only allow pop-ups from a service worker
    }
};
