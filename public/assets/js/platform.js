// ONSLO platform shell: Ctrl+K search, the notifications panel and the sidebar preference.
// Loaded on every signed-in page; no dependencies. All data comes from server endpoints that
// check permissions (/search/api, /notifications/api).
(() => {
    'use strict';

    const shell = document.querySelector('[data-app-shell]');
    if (!shell) return;
    const csrf = shell.dataset.csrf || '';
    const isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);
    const escapeHtml = (text) => String(text).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const iconPaths = {
        apps: '<rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/>',
        folder: '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
        file: '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/>',
        users: '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        messenger: '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        calendar: '<path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/>',
        doc: '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>',
        bell: '<path d="M10.268 21a2 2 0 0 0 3.464 0"/><path d="M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326"/>',
    };
    const iconFor = (type) => ({ apps: 'apps', files: 'folder', members: 'users', conversations: 'messenger', projects: 'doc', events: 'calendar' }[type] || 'doc');
    const svg = (name) => `<svg class="ui-icon" viewBox="0 0 24 24" aria-hidden="true">${iconPaths[name] || iconPaths.doc}</svg>`;

    /* Shortcut label ------------------------------------------------------------------- */
    document.querySelectorAll('[data-shortcut-label]').forEach((node) => { node.textContent = isMac ? '⌘K' : 'Ctrl K'; });

    /* Ctrl+K search ------------------------------------------------------------------- */
    const palette = document.querySelector('[data-command-palette]');
    const input = palette?.querySelector('[data-command-input]');
    const results = palette?.querySelector('[data-command-results]');
    const seeAll = palette?.querySelector('[data-command-all]');
    let timer = null;
    let controller = null;
    let options = [];
    let activeIndex = -1;

    function openPalette() {
        if (!palette || palette.open) return;
        palette.showModal();
        input.focus();
        input.select();
    }
    function setActive(index) {
        options.forEach((option, i) => option.setAttribute('aria-selected', i === index ? 'true' : 'false'));
        activeIndex = index;
        if (index >= 0 && options[index]) {
            input.setAttribute('aria-activedescendant', options[index].id);
            options[index].scrollIntoView({ block: 'nearest' });
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    }
    function render(data) {
        const query = data.query || '';
        seeAll.href = '/search?q=' + encodeURIComponent(query);
        if (query.length < (data.min_length || 2)) {
            results.innerHTML = '<p class="command-palette-hint">Type at least 2 letters. Use ↑ ↓ to move, Enter to open.</p>';
        } else if (!data.groups.length) {
            results.innerHTML = `<p class="command-palette-hint">Nothing matched “${escapeHtml(query)}”.</p>`;
        } else {
            let n = 0;
            results.innerHTML = data.groups.map((group) => `
                <section class="command-palette-group" role="group" aria-label="${escapeHtml(group.label)}">
                    <h3>${escapeHtml(group.label)}${group.has_more ? ` <a href="/search?q=${encodeURIComponent(query)}&type=${encodeURIComponent(group.type)}">See all</a>` : ''}</h3>
                    ${group.items.map((item) => `
                        <a class="command-palette-option" id="command-option-${n++}" role="option" aria-selected="false" href="${escapeHtml(item.href)}">
                            <span class="ui-tile ui-tile--sm ui-accent-blue" aria-hidden="true">${svg(iconFor(group.type))}</span>
                            <span class="command-palette-text"><strong>${escapeHtml(item.title)}</strong><small>${escapeHtml(item.detail)}</small></span>
                        </a>`).join('')}
                </section>`).join('');
        }
        options = [...results.querySelectorAll('[role="option"]')];
        input.setAttribute('aria-expanded', options.length ? 'true' : 'false');
        setActive(options.length ? 0 : -1);
    }
    function runSearch() {
        const query = input.value.trim();
        controller?.abort();
        if (query.length < 2) {
            render({ query, groups: [] });
            return;
        }
        controller = new AbortController();
        results.setAttribute('aria-busy', 'true');
        fetch('/search/api?q=' + encodeURIComponent(query), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
            .then((response) => response.ok ? response.json() : Promise.reject(response.status))
            .then(render)
            .catch((error) => {
                if (error?.name !== 'AbortError') results.innerHTML = '<p class="command-palette-hint">Search is not available right now. Try again.</p>';
            })
            .finally(() => results.removeAttribute('aria-busy'));
    }
    if (palette) {
        input.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(runSearch, 220); // Debounce: one request after typing pauses.
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                // A search field would only clear its text on the first Esc; close straight away.
                event.preventDefault();
                palette.close();
                return;
            }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (options.length) setActive((activeIndex + (event.key === 'ArrowDown' ? 1 : -1) + options.length) % options.length);
            } else if (event.key === 'Enter' && activeIndex >= 0 && options[activeIndex]) {
                event.preventDefault();
                window.location.href = options[activeIndex].href;
            }
        });
        palette.addEventListener('click', (event) => {
            if (event.target === palette) palette.close(); // Backdrop click.
        });
        palette.addEventListener('close', () => { controller?.abort(); });
    }
    document.addEventListener('keydown', (event) => {
        if ((event.ctrlKey || event.metaKey) && !event.altKey && (event.key === 'k' || event.key === 'K')) {
            event.preventDefault();
            palette?.open ? palette.close() : openPalette();
        }
    });
    document.addEventListener('click', (event) => {
        if (event.target.closest?.('[data-command-open]')) {
            event.preventDefault();
            openPalette();
        }
    });

    /* Notifications panel ------------------------------------------------------------- */
    const bell = document.querySelector('[data-notifications]');
    const toggle = bell?.querySelector('[data-notifications-toggle]');
    const panel = bell?.querySelector('.app-notifications-panel');
    const list = bell?.querySelector('[data-notifications-list]');
    const count = bell?.querySelector('[data-notifications-count]');
    function setCount(unread) {
        if (!count) return;
        count.hidden = unread <= 0;
        count.textContent = unread > 99 ? '99+' : String(unread);
        toggle.setAttribute('aria-label', unread > 0 ? `Notifications, ${unread} unread` : 'Notifications');
    }
    function post(url, body) {
        return fetch(url, {
            method: 'POST',
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            body: new URLSearchParams(Object.assign({ _token: csrf }, body)),
        }).then((response) => response.ok ? response.json() : Promise.reject(response.status));
    }
    function loadNotifications() {
        fetch('/notifications/api', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((response) => response.ok ? response.json() : Promise.reject(response.status))
            .then((data) => {
                setCount(data.unread);
                if (!data.items.length) {
                    list.innerHTML = '<div class="ui-empty ui-empty--compact"><p class="ui-empty__title">No notifications yet</p><p class="ui-empty__text">Updates from your apps will appear here.</p></div>';
                    return;
                }
                list.innerHTML = '<ul class="ui-list">' + data.items.map((item) => `
                    <li class="${item.read ? 'is-read' : 'is-unread'}">
                        <a class="ui-list__item app-notification" href="${escapeHtml(item.link || '/notifications')}" data-id="${item.id}" data-read="${item.read ? 1 : 0}">
                            <span class="ui-tile ui-tile--sm ui-accent-blue" aria-hidden="true">${svg('bell')}</span>
                            <span class="ui-list__main">
                                <span class="ui-list__title">${item.read ? '' : '<span class="sr-only">Unread: </span>'}${escapeHtml(item.title)}</span>
                                ${item.body ? `<span class="ui-list__meta">${escapeHtml(item.body)}</span>` : ''}
                                <span class="ui-list__meta">${escapeHtml(item.category_label)} · ${escapeHtml(item.ago)}</span>
                            </span>
                        </a>
                    </li>`).join('') + '</ul>';
            })
            .catch(() => { list.innerHTML = '<p class="command-palette-hint">Notifications could not be loaded.</p>'; });
    }
    function setPanel(open) {
        if (!panel) return;
        panel.hidden = !open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) loadNotifications();
    }
    if (bell) {
        toggle.addEventListener('click', () => setPanel(panel.hidden));
        document.addEventListener('click', (event) => {
            if (!panel.hidden && !bell.contains(event.target)) setPanel(false);
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !panel.hidden) {
                setPanel(false);
                toggle.focus();
            }
        });
        list.addEventListener('click', (event) => {
            const link = event.target.closest('.app-notification');
            if (!link || link.dataset.read === '1') return;
            event.preventDefault();
            post('/notifications/read', { id: link.dataset.id })
                .catch(() => null)
                .finally(() => { window.location.href = link.href; });
        });
        panel.querySelector('[data-notifications-read-all]').addEventListener('click', () => {
            post('/notifications/read-all', {}).then((data) => { setCount(data.unread); loadNotifications(); })
                .catch(() => window.OnsloUI?.toast('Could not mark notifications as read', { kind: 'warning' }));
        });
    }

    /* Sidebar tooltips: when collapsed to icons, show each item's name beside it --------- */
    const tip = document.createElement('div');
    tip.className = 'shell-tooltip';
    tip.setAttribute('role', 'tooltip');
    tip.hidden = true;
    document.body.append(tip);
    const showTip = (link) => {
        if (!shell.classList.contains('sidebar-collapsed') || window.matchMedia('(max-width: 680px)').matches) return;
        const box = link.getBoundingClientRect();
        tip.textContent = link.dataset.tooltip;
        tip.hidden = false;
        tip.style.top = `${Math.round(box.top + box.height / 2 - tip.offsetHeight / 2)}px`;
        tip.style.left = `${Math.round(box.right + 10)}px`;
    };
    const hideTip = () => { tip.hidden = true; };
    const sidebar = shell.querySelector('.sidebar');
    sidebar?.addEventListener('mouseover', (event) => { const link = event.target.closest('.nav-link[data-tooltip]'); if (link) showTip(link); });
    sidebar?.addEventListener('mouseout', (event) => { if (event.target.closest('.nav-link[data-tooltip]')) hideTip(); });
    sidebar?.addEventListener('focusin', (event) => { const link = event.target.closest('.nav-link[data-tooltip]'); if (link) showTip(link); });
    sidebar?.addEventListener('focusout', hideTip);
    sidebar?.addEventListener('scroll', hideTip, true);

    /* Sidebar preference: saved to the account so it follows the member across devices -- */
    let lastCollapsed = shell.classList.contains('sidebar-collapsed');
    new MutationObserver(() => {
        const collapsed = shell.classList.contains('sidebar-collapsed');
        if (collapsed === lastCollapsed || window.matchMedia('(max-width: 680px)').matches) return;
        lastCollapsed = collapsed;
        fetch('/preferences/shell', {
            method: 'POST',
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            body: new URLSearchParams({ _token: csrf, sidebar_collapsed: collapsed ? 'true' : 'false' }),
        }).catch(() => null);
    }).observe(shell, { attributes: true, attributeFilter: ['class'] });
})();
