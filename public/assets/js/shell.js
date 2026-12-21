// App shell: independently collapsible/resizable windows, navigation, and mobile drawers.
// Layout choices are a per-browser convenience, so they live in localStorage.
(() => {
    const shell = document.querySelector('[data-app-shell]');
    if (!shell) {
        return;
    }

    const STORAGE_KEY = 'garwin.sidebar';
    const MIN_WIDTH = 160;
    // Dragging narrower than this snaps the sidebar to icons only.
    const SNAP_TO_ICONS = 110;
    // Always leave room for the main window.
    const MIN_MAIN = 360;
    const DEFAULT_WIDTH = 212;
    const mobileQuery = window.matchMedia('(max-width: 680px)');
    const toggles = shell.querySelectorAll('[data-sidebar-toggle]');
    const resizer = shell.querySelector('[data-sidebar-resizer]');
    const backdrop = shell.querySelector('[data-sidebar-backdrop]');

    const load = () => {
        try {
            const saved = JSON.parse(window.localStorage.getItem(STORAGE_KEY) || '{}');
            return saved && typeof saved === 'object' ? saved : {};
        } catch {
            return {};
        }
    };
    const state = Object.assign({
        collapsed: false, width: DEFAULT_WIDTH, moduleCollapsed: false, mainCollapsed: false, closed: [],
    }, load());
    if (!Array.isArray(state.closed)) {
        state.closed = [];
    }
    if (Number(state.width) === 248) {
        // The old default width: move to the new, narrower default.
        state.width = DEFAULT_WIDTH;
    }
    const save = () => {
        try {
            window.localStorage.setItem(STORAGE_KEY, JSON.stringify(state));
        } catch {
            // Storage can be unavailable (private mode); the layout still works for this page.
        }
    };

    const maxWidth = () => {
        const modulePane = shell.querySelector('.module-pane');
        const moduleWidth = modulePane
            ? (shell.classList.contains('module-pane-collapsed') ? 58 : modulePane.getBoundingClientRect().width)
            : 0;
        const mainMin = state.mainCollapsed ? 58 : MIN_MAIN;
        return Math.max(MIN_WIDTH, Math.min(window.innerWidth * 0.32, window.innerWidth - moduleWidth - mainMin));
    };
    const clampWidth = (width) => Math.min(maxWidth(), Math.max(MIN_WIDTH, Math.round(Number(width) || DEFAULT_WIDTH)));
    const applyWidth = () => shell.style.setProperty('--sidebar-width', `${clampWidth(state.width)}px`);
    const syncToggle = () => {
        const expanded = mobileQuery.matches ? shell.classList.contains('sidebar-open') : !state.collapsed;
        toggles.forEach((button) => button.setAttribute('aria-expanded', expanded ? 'true' : 'false'));
    };
    const applyCollapsed = () => {
        shell.classList.toggle('sidebar-collapsed', Boolean(state.collapsed));
        syncToggle();
    };
    const moduleToggles = shell.querySelectorAll('[data-module-pane-toggle]');
    const moduleMobileToggle = shell.querySelector('[data-module-pane-mobile-toggle]');
    const moduleBackdrop = shell.querySelector('[data-module-pane-backdrop]');
    const applyModuleCollapsed = () => {
        shell.classList.toggle('module-pane-collapsed', Boolean(state.moduleCollapsed));
        moduleToggles.forEach((button) => {
            button.setAttribute('aria-expanded', state.moduleCollapsed ? 'false' : 'true');
            if (button.classList.contains('module-pane-toggle')) {
                button.setAttribute('aria-label', state.moduleCollapsed ? 'Expand window' : 'Collapse window to icons');
                button.title = state.moduleCollapsed ? 'Expand window' : 'Collapse to icons';
            }
        });
    };
    const mainToggles = shell.querySelectorAll('[data-main-pane-toggle]');
    const applyMainCollapsed = () => {
        shell.classList.toggle('main-pane-collapsed', Boolean(state.mainCollapsed));
        mainToggles.forEach((button) => {
            button.setAttribute('aria-expanded', state.mainCollapsed ? 'false' : 'true');
            button.setAttribute('aria-label', state.mainCollapsed ? 'Restore main window' : 'Minimize main window');
            button.title = state.mainCollapsed ? 'Restore main window' : 'Minimize main window';
        });
        applyWidth();
    };

    applyWidth();
    applyCollapsed();
    applyModuleCollapsed();
    applyMainCollapsed();
    window.addEventListener('resize', applyWidth);

    toggles.forEach((button) => button.addEventListener('click', () => {
        if (mobileQuery.matches) {
            shell.classList.toggle('sidebar-open');
        } else {
            state.collapsed = !state.collapsed;
            applyCollapsed();
            save();
        }
        syncToggle();
    }));
    backdrop?.addEventListener('click', () => {
        shell.classList.remove('sidebar-open');
        syncToggle();
    });
    moduleToggles.forEach((button) => button.addEventListener('click', () => {
        if (mobileQuery.matches) {
            shell.classList.remove('module-pane-open');
            moduleMobileToggle?.setAttribute('aria-expanded', 'false');
            return;
        }
        state.moduleCollapsed = !state.moduleCollapsed;
        applyModuleCollapsed();
        applyWidth();
        save();
        const focusTarget = !state.moduleCollapsed && button.dataset.focusAfter ? document.querySelector(button.dataset.focusAfter) : null;
        if (focusTarget) { focusTarget.focus(); }
    }));
    moduleMobileToggle?.addEventListener('click', () => {
        const open = !shell.classList.contains('module-pane-open');
        shell.classList.toggle('module-pane-open', open);
        moduleMobileToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    moduleBackdrop?.addEventListener('click', () => {
        shell.classList.remove('module-pane-open');
        moduleMobileToggle?.setAttribute('aria-expanded', 'false');
    });
    mainToggles.forEach((button) => button.addEventListener('click', () => {
        state.mainCollapsed = !state.mainCollapsed;
        applyMainCollapsed();
        save();
    }));
    mobileQuery.addEventListener('change', () => {
        shell.classList.remove('sidebar-open');
        shell.classList.remove('module-pane-open');
        syncToggle();
        moduleMobileToggle?.setAttribute('aria-expanded', 'false');
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && shell.classList.contains('sidebar-open')) {
            shell.classList.remove('sidebar-open');
            syncToggle();
        }
        if (event.key === 'Escape' && shell.classList.contains('module-pane-open')) {
            shell.classList.remove('module-pane-open');
            moduleMobileToggle?.setAttribute('aria-expanded', 'false');
        }
    });

    // Drag the right edge of the sidebar to resize it.
    if (resizer) {
        let dragging = false;
        resizer.addEventListener('pointerdown', (event) => {
            if (state.collapsed || mobileQuery.matches) {
                return;
            }
            dragging = true;
            resizer.setPointerCapture(event.pointerId);
            shell.classList.add('sidebar-resizing');
            event.preventDefault();
        });
        resizer.addEventListener('pointermove', (event) => {
            if (!dragging) {
                return;
            }
            const raw = event.clientX - shell.getBoundingClientRect().left;
            if (raw < SNAP_TO_ICONS) {
                dragging = false;
                shell.classList.remove('sidebar-resizing');
                state.collapsed = true;
                applyCollapsed();
                save();
                return;
            }
            state.width = clampWidth(raw);
            applyWidth();
        });
        const stop = () => {
            if (!dragging) {
                return;
            }
            dragging = false;
            shell.classList.remove('sidebar-resizing');
            save();
        };
        resizer.addEventListener('pointerup', stop);
        resizer.addEventListener('pointercancel', stop);
        resizer.addEventListener('dblclick', () => {
            state.width = DEFAULT_WIDTH;
            applyWidth();
            save();
        });
        resizer.addEventListener('keydown', (event) => {
            if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
                return;
            }
            state.width = clampWidth(clampWidth(state.width) + (event.key === 'ArrowRight' ? 16 : -16));
            applyWidth();
            save();
            event.preventDefault();
        });
    }

    const paneWidthsKey = 'garwin.panes.v1';
    const paneWidths = (() => {
        try {
            const saved = JSON.parse(window.localStorage.getItem(paneWidthsKey) || '{}');
            return saved && typeof saved === 'object' ? saved : {};
        } catch {
            return {};
        }
    })();
    const savePaneWidths = () => {
        try {
            window.localStorage.setItem(paneWidthsKey, JSON.stringify(paneWidths));
        } catch {
            // Resizing still works when browser storage is unavailable.
        }
    };
    const paneResizers = [...shell.querySelectorAll('[data-pane-resizer]')];
    paneResizers.forEach((paneResizer) => {
        const container = paneResizer.parentElement;
        const key = paneResizer.dataset.paneKey;
        const property = paneResizer.dataset.paneProperty;
        const side = paneResizer.dataset.paneSide;
        const target = paneResizer.dataset.paneRoot === 'shell' ? shell : container;
        const minWidth = Number(paneResizer.dataset.paneMin) || 150;
        const configuredMax = Number(paneResizer.dataset.paneMax) || 400;
        const minMainWidth = Number(paneResizer.dataset.paneMainMin) || MIN_MAIN;
        const defaultWidth = Number(paneResizer.dataset.paneDefault) || minWidth;
        const pointerOffset = paneResizer.dataset.paneOffset === undefined ? 4 : Number(paneResizer.dataset.paneOffset);
        if (!container || !key || !property || !['left', 'right'].includes(side)) {
            return;
        }

        let width = Number(paneWidths[key]) || defaultWidth;
        let dragging = false;
        const limits = () => {
            const availableWidth = target === shell
                ? shell.clientWidth - (shell.querySelector('.sidebar')?.getBoundingClientRect().width ?? 0)
                    - (state.mainCollapsed ? 58 : minMainWidth)
                : container.clientWidth - minMainWidth;
            const max = Math.max(minWidth, Math.min(configuredMax, availableWidth, window.innerWidth * 0.28));
            return { min: minWidth, max };
        };
        const applyWidth = (nextWidth) => {
            const bounds = limits();
            width = Math.min(bounds.max, Math.max(bounds.min, Math.round(nextWidth)));
            target.style.setProperty(property, `${width}px`);
            paneResizer.setAttribute('aria-valuemin', String(bounds.min));
            paneResizer.setAttribute('aria-valuemax', String(bounds.max));
            paneResizer.setAttribute('aria-valuenow', String(width));
        };
        const pointerWidth = (clientX) => {
            const bounds = container.getBoundingClientRect();
            return side === 'right' ? bounds.right - clientX - pointerOffset : clientX - bounds.left - pointerOffset;
        };
        const stopDragging = () => {
            if (!dragging) {
                return;
            }
            dragging = false;
            shell.classList.remove('pane-resizing');
            paneWidths[key] = width;
            savePaneWidths();
        };

        applyWidth(width);
        paneResizer.addEventListener('pointerdown', (event) => {
            if (event.button !== 0 || mobileQuery.matches || window.getComputedStyle(paneResizer).display === 'none') {
                return;
            }
            dragging = true;
            paneResizer.setPointerCapture(event.pointerId);
            shell.classList.add('pane-resizing');
            event.preventDefault();
        });
        paneResizer.addEventListener('pointermove', (event) => {
            if (dragging) {
                applyWidth(pointerWidth(event.clientX));
            }
        });
        paneResizer.addEventListener('pointerup', stopDragging);
        paneResizer.addEventListener('pointercancel', stopDragging);
        paneResizer.addEventListener('dblclick', () => {
            applyWidth(defaultWidth);
            paneWidths[key] = width;
            savePaneWidths();
        });
        paneResizer.addEventListener('keydown', (event) => {
            if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
                return;
            }
            const direction = event.key === 'ArrowRight' ? 1 : -1;
            applyWidth(width + direction * (side === 'right' ? -16 : 16));
            paneWidths[key] = width;
            savePaneWidths();
            event.preventDefault();
        });
        window.addEventListener('resize', () => applyWidth(width));
    });

    // Expandable sidebar sections and nested menu items.
    const sections = [
        ...[...shell.querySelectorAll('[data-nav-group]')].map((element) => ({
            element, key: `group:${element.dataset.navGroup}`, button: element.querySelector('[data-group-toggle]'),
        })),
        ...[...shell.querySelectorAll('[data-nav-tree]')].map((element) => ({
            element, key: `tree:${element.dataset.navTree}`, button: element.querySelector('[data-tree-toggle]'),
        })),
    ];
    if (state.navigationDefaultsVersion !== 2) {
        state.closed = sections.map(({ key }) => key);
        state.navigationDefaultsVersion = 2;
        save();
    }
    sections.forEach(({ element, key, button }) => {
        const setClosed = (closed) => {
            element.classList.toggle('is-closed', closed);
            button?.setAttribute('aria-expanded', closed ? 'false' : 'true');
        };
        setClosed(state.closed.includes(key));
        button?.addEventListener('click', () => {
            const closed = !element.classList.contains('is-closed');
            setClosed(closed);
            state.closed = state.closed.filter((entry) => entry !== key);
            if (closed) {
                state.closed.push(key);
            }
            save();
        });
    });

})();

// My Apps: Details button expands a card to full width with gallery and About.
(function () {
    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        if (!target) { return; }
        var toggle = target.closest('[data-my-app-details], [data-my-app-details-close]');
        if (toggle) {
            var card = toggle.closest('.my-apps-card');
            if (!card) { return; }
            var panel = card.querySelector('.my-apps-details');
            var button = card.querySelector('[data-my-app-details]');
            var open = toggle.hasAttribute('data-my-app-details-close') ? false : !card.classList.contains('is-expanded');
            document.querySelectorAll('.my-apps-card.is-expanded').forEach(function (other) {
                if (other === card) { return; }
                other.classList.remove('is-expanded');
                var otherPanel = other.querySelector('.my-apps-details');
                var otherButton = other.querySelector('[data-my-app-details]');
                if (otherPanel) { otherPanel.hidden = true; }
                if (otherButton) { otherButton.setAttribute('aria-expanded', 'false'); }
            });
            card.classList.toggle('is-expanded', open);
            if (panel) { panel.hidden = !open; }
            if (button) { button.setAttribute('aria-expanded', open ? 'true' : 'false'); }
            if (open) { card.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } else if (button) { button.focus(); }
            return;
        }
        var thumb = target.closest('[data-my-app-gallery-thumb]');
        if (thumb) {
            var gallery = thumb.closest('[data-my-app-gallery]');
            var main = gallery ? gallery.querySelector('[data-my-app-gallery-main]') : null;
            if (!main) { return; }
            main.src = thumb.getAttribute('data-src') || main.src;
            main.alt = thumb.getAttribute('data-alt') || main.alt;
            gallery.querySelectorAll('[data-my-app-gallery-thumb]').forEach(function (t) { t.classList.toggle('is-active', t === thumb); });
        }
    });
}());

// Narrow My Apps window: search and 10 apps per page with page numbers.
(function () {
    var list = document.querySelector('[data-pane-app-list]');
    if (!list) { return; }
    var search = document.querySelector('[data-pane-app-search]');
    var pages = list.querySelector('[data-pane-app-pages]');
    var empty = list.querySelector('[data-pane-app-empty]');
    var rows = Array.prototype.slice.call(list.querySelectorAll('[data-pane-app-row]'));
    var perPage = 10;
    var page = 1;
    // Start on the page that holds the app open in the big window, so it stays in view.
    var openIndex = rows.findIndex(function (row) { return row.classList.contains('is-open'); });
    if (openIndex >= 0) { page = Math.floor(openIndex / perPage) + 1; }
    function render() {
        var term = search ? search.value.trim().toLowerCase() : '';
        var matches = rows.filter(function (row) { return term === '' || (row.getAttribute('data-name') || '').indexOf(term) !== -1; });
        var total = Math.max(1, Math.ceil(matches.length / perPage));
        if (page > total) { page = total; }
        rows.forEach(function (row) { row.hidden = true; });
        matches.slice((page - 1) * perPage, page * perPage).forEach(function (row) { row.hidden = false; });
        if (empty) { empty.hidden = matches.length !== 0; }
        if (!pages) { return; }
        pages.textContent = '';
        pages.hidden = total <= 1;
        for (var i = 1; i <= total; i++) {
            var button = document.createElement('button');
            button.type = 'button';
            button.textContent = String(i);
            button.setAttribute('aria-label', 'Page ' + i);
            if (i === page) { button.setAttribute('aria-current', 'page'); }
            button.addEventListener('click', (function (n) { return function () { page = n; render(); }; }(i)));
            pages.appendChild(button);
        }
    }
    if (search) { search.addEventListener('input', function () { page = 1; render(); }); }
    render();
}());

// Pop-ups the server asks for (usage warnings, "all team seats are in use"): open them one after another.
(function () {
    var boxes = Array.prototype.slice.call(document.querySelectorAll('[data-storage-alert], [data-auto-dialog]'));
    var next = function () {
        var box = boxes.shift();
        if (!box || typeof box.showModal !== 'function') { return; }
        box.addEventListener('close', next, { once: true });
        box.querySelectorAll('[data-storage-alert-close], [data-dialog-close]').forEach(function (button) {
            button.addEventListener('click', function () { box.close(); });
        });
        box.showModal();
    };
    next();
}());

// File pickers that upload as soon as a file is chosen (e.g. My Apps → Upload App).
document.addEventListener('change', function (event) {
    var input = event.target;
    if (input instanceof HTMLInputElement && input.matches('[data-auto-submit]') && input.files && input.files.length) {
        input.form && input.form.requestSubmit();
    }
});

// Dark / light mode toggle (top right). Signed-in pages start dark; the choice is kept for a year.
document.addEventListener('click', function (event) {
    var button = event.target instanceof Element ? event.target.closest('[data-theme-toggle]') : null;
    if (!button) {
        return;
    }
    var root = document.documentElement;
    var next = root.dataset.theme === 'dark' ? 'light' : 'dark';
    root.dataset.theme = next;
    root.dataset.bsTheme = next;
    document.cookie = 'onslo_theme=' + next + '; path=/; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) {
        meta.setAttribute('content', next === 'dark' ? '#111316' : '#f4f5f7');
    }
    button.title = 'Switch to ' + (next === 'dark' ? 'light' : 'dark') + ' mode';
});

// Team seats bar (widths are set here because the Content-Security-Policy blocks inline styles),
// and the one-time invitation link selects itself for copying.
Array.prototype.forEach.call(document.querySelectorAll('[data-seat-percent]'), function (bar) {
    var percent = Math.max(0, Math.min(100, parseInt(bar.getAttribute('data-seat-percent'), 10) || 0));
    bar.style.width = percent + '%';
});
document.addEventListener('focusin', function (event) {
    if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-select-on-focus')) {
        event.target.select();
    }
});

// Forms marked data-confirm-submit ask before they send (e.g. removing a team member).
document.addEventListener('submit', function (event) {
    var form = event.target;
    if (form instanceof HTMLFormElement && form.hasAttribute('data-confirm-submit') && !window.confirm(form.getAttribute('data-confirm-submit'))) {
        event.preventDefault();
    }
});

// Member pages: forms marked data-confirm ask first, and file pickers marked data-submit-on-change send right away.
// (Admins get the same from admin.js, which also handles the Admin PIN, so this stays out of its way.)
(function () {
    var adminScript = function () { return document.querySelector('script[src^="/assets/js/admin.js"]') !== null; };
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (adminScript() || !(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm') || form.hasAttribute('data-pin')) {
            return;
        }
        if (!window.confirm(form.getAttribute('data-confirm'))) {
            event.preventDefault();
        }
    });
    document.addEventListener('change', function (event) {
        var input = event.target;
        if (!adminScript() && input instanceof HTMLInputElement && input.hasAttribute('data-submit-on-change') && input.form) {
            input.form.requestSubmit();
        }
    });
})();
