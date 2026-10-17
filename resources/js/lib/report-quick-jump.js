// Reports: "Jump to section" beside the date filter — every section of the
// page (Summary, Collected, All Room Charges, Breakfast, Massage, …) listed
// in page order; picking one scrolls straight to it and highlights it for a
// moment. Built from the sections themselves ([data-report-section] and
// their titles), so a section added to the page later shows up here with no
// change. The section also lands in the URL (#massage), so a link to it
// opens there.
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

function setup(root) {
    if (root.dataset.ready) return;
    root.dataset.ready = '1';

    const button = root.querySelector('[data-report-jump-button]');
    const menu = root.querySelector('[data-report-jump-menu]');
    if (!button || !menu) return;

    const render = () => {
        menu.replaceChildren();
        for (const section of sectionsOnPage()) {
            const item = document.createElement('button');
            item.type = 'button';
            item.textContent = section.label;
            item.style.cssText = 'display:block;width:100%;text-align:left;padding:8px 12px;border:0;background:none;border-radius:8px;font-size:13px;color:#1E293B;cursor:pointer;';
            item.addEventListener('mouseenter', () => { item.style.background = '#F5EFE7'; });
            item.addEventListener('mouseleave', () => { item.style.background = 'none'; });
            item.addEventListener('click', () => {
                close();
                jumpTo(section);
            });
            menu.append(item);
        }
    };

    const open = () => {
        render();
        menu.style.display = 'block';
        button.setAttribute('aria-expanded', 'true');
    };
    const close = () => {
        menu.style.display = 'none';
        button.setAttribute('aria-expanded', 'false');
    };

    button.addEventListener('click', (event) => {
        event.stopPropagation();
        menu.style.display === 'block' ? close() : open();
    });
    document.addEventListener('click', (event) => {
        if (!root.contains(event.target)) close();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') close();
    });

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
