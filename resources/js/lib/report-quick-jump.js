// Reports: "Jump to section" beside the date filter — every section of the
// page (Summary, Collected, All Room Charges, Breakfast, Massage, …) listed
// in page order; picking one scrolls straight to it and highlights it for a
// moment. Built from the sections themselves ([data-report-section] and
// their titles), so a section added to the page later shows up here with no
// change. The section also lands in the URL (#massage), so a link to it
// opens there. Once the button scrolls out of view, a copy stays fixed at
// the top right of the screen, with "Back to top" first in its list.
//
// Styled inline: Tailwind only scans .jsx under resources/js.

const slug = (text) => text.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');

function sectionsOnPage() {
    return [...document.querySelectorAll('[data-report-section]')].map((el) => {
        const title = el.querySelector('h3 span, h3');
        const label = el.dataset.reportSection === 'summary' ? 'Summary' : (title?.textContent ?? el.dataset.reportSection).trim().replace(/\s+/g, ' ');
        return { el, label, id: slug(label) || el.dataset.reportSection };
    });
}

function jumpTo(section, smooth = true) {
    section.el.style.scrollMarginTop = '88px'; // clear of the sticky top bar
    section.el.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'start' });
    history.replaceState(null, '', `#${section.id}`);

    const previous = section.el.style.boxShadow;
    section.el.style.transition = 'box-shadow 0.3s';
    section.el.style.boxShadow = '0 0 0 3px rgba(138, 51, 48, 0.45)';
    setTimeout(() => { section.el.style.boxShadow = previous; }, 1600);
}

const itemStyle = 'display:block;width:100%;text-align:left;padding:8px 12px;border:0;background:none;border-radius:8px;font-size:13px;color:#1E293B;cursor:pointer;';

// One button + its menu (the one in the filter bar, or the floating copy).
function bindMenu(container, button, menu) {
    const close = () => {
        menu.style.display = 'none';
        button.setAttribute('aria-expanded', 'false');
    };

    const addItem = (label, onPick, extra = '') => {
        const item = document.createElement('button');
        item.type = 'button';
        item.textContent = label;
        item.style.cssText = itemStyle + extra;
        item.addEventListener('mouseenter', () => { item.style.background = '#F5EFE7'; });
        item.addEventListener('mouseleave', () => { item.style.background = 'none'; });
        item.addEventListener('click', () => {
            close();
            onPick();
        });
        menu.append(item);
    };

    const open = () => {
        menu.replaceChildren();
        addItem('↑ Back to top', () => {
            window.scrollTo({ top: 0, behavior: 'smooth' });
            history.replaceState(null, '', window.location.pathname + window.location.search);
        }, 'color:#8A3330;font-weight:600;border-bottom:1px solid #F1F5F9;border-radius:8px 8px 0 0;');
        for (const section of sectionsOnPage()) addItem(section.label, () => jumpTo(section));
        menu.style.display = 'block';
        button.setAttribute('aria-expanded', 'true');
    };

    button.addEventListener('click', (event) => {
        event.stopPropagation();
        menu.style.display === 'block' ? close() : open();
    });
    document.addEventListener('click', (event) => {
        if (!container.contains(event.target)) close();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') close();
    });

    return close;
}

function setup(root) {
    if (root.dataset.ready) return;
    root.dataset.ready = '1';

    const button = root.querySelector('[data-report-jump-button]');
    const menu = root.querySelector('[data-report-jump-menu]');
    if (!button || !menu) return;
    bindMenu(root, button, menu);

    // Fixed copy: once the bar's own button scrolls out of view, the same
    // control stays at the top right of the screen, so any section is one
    // click away from anywhere on the page.
    const floating = root.cloneNode(true);
    floating.removeAttribute('data-report-jump');
    floating.removeAttribute('data-ready');
    floating.className = '';
    floating.style.cssText = 'position:fixed;top:76px;right:24px;z-index:45;display:none;filter:drop-shadow(0 10px 18px rgba(55,35,30,.18));';
    const floatingButton = floating.querySelector('[data-report-jump-button]');
    const floatingMenu = floating.querySelector('[data-report-jump-menu]');
    floatingButton.classList.remove('w-full');
    floatingMenu.style.display = 'none';
    document.body.append(floating);
    const closeFloating = bindMenu(floating, floatingButton, floatingMenu);

    new IntersectionObserver(([entry]) => {
        const show = !entry.isIntersecting && entry.boundingClientRect.top < 0;
        floating.style.display = show ? 'block' : 'none';
        if (!show) closeFloating();
    }).observe(button);

    // Opened with a #section in the URL: go there.
    const wanted = decodeURIComponent(window.location.hash.slice(1));
    if (wanted) {
        const section = sectionsOnPage().find((s) => s.id === wanted);
        if (section) setTimeout(() => jumpTo(section, false), 150);
    }
}

export function initReportQuickJump() {
    const run = () => document.querySelectorAll('[data-report-jump]').forEach(setup);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run);
    } else {
        run();
    }
    document.addEventListener('turbo:load', run);
}
