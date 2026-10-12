// Reports: long lists show ten at a time with Prev / Next, so "All time" or a
// busy day doesn't turn the page into one endless scroll. Every row is still
// in the page (totals and the PDF are unchanged) — only the display is paged.
//
// A table opts in with data-paginate="10". Rows that belong together (a
// room's charges and its subtotal) share data-page-group and are never split
// across pages.

const navStyle = 'display:flex;align-items:center;justify-content:flex-end;gap:8px;padding:10px 20px;border-top:1px solid #F1F5F9;font-size:12px;color:#64748B;';
const buttonStyle = 'border:1px solid #E2E8F0;background:#fff;border-radius:8px;padding:4px 10px;font-weight:600;color:#334155;cursor:pointer;';

function groupsOf(tbody) {
    const groups = [];
    for (const row of tbody.rows) {
        const key = row.dataset.pageGroup;
        const last = groups[groups.length - 1];
        if (key && last && last.key === key) {
            last.rows.push(row);
        } else {
            groups.push({ key, rows: [row] });
        }
    }
    return groups;
}

function setup(table) {
    if (table.dataset.paginated) return;
    table.dataset.paginated = '1';

    const size = parseInt(table.dataset.paginate, 10) || 10;
    const tbody = table.tBodies[0];
    if (!tbody) return;
    const groups = groupsOf(tbody);
    if (groups.length <= size) return;

    const pages = Math.ceil(groups.length / size);
    let page = 0;

    const nav = document.createElement('div');
    nav.style.cssText = navStyle;
    nav.dataset.reportPager = '';
    const label = document.createElement('span');
    const prev = document.createElement('button');
    const next = document.createElement('button');
    prev.type = next.type = 'button';
    prev.textContent = '‹ Prev';
    next.textContent = 'Next ›';
    prev.style.cssText = next.style.cssText = buttonStyle;
    nav.append(label, prev, next);

    const show = () => {
        groups.forEach((group, i) => {
            const visible = i >= page * size && i < (page + 1) * size;
            group.rows.forEach((row) => { row.style.display = visible ? '' : 'none'; });
        });
        const first = page * size + 1;
        const last = Math.min((page + 1) * size, groups.length);
        label.textContent = `${first}–${last} of ${groups.length} · Page ${page + 1} of ${pages}`;
        prev.disabled = page === 0;
        next.disabled = page === pages - 1;
        prev.style.opacity = prev.disabled ? '0.4' : '1';
        next.style.opacity = next.disabled ? '0.4' : '1';
    };

    prev.addEventListener('click', () => { if (page > 0) { page--; show(); } });
    next.addEventListener('click', () => { if (page < pages - 1) { page++; show(); } });

    // Below the table's scroll wrapper, so it stays put when the table scrolls sideways.
    const anchor = table.closest('.overflow-x-auto') ?? table;
    anchor.after(nav);
    show();
}

export function initReportPagination(root = document) {
    root.querySelectorAll('table[data-paginate]').forEach(setup);
}

export function initReportPaginationOnLoad() {
    const run = () => initReportPagination(document);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run);
    } else {
        run();
    }
    document.addEventListener('turbo:load', run);
}
