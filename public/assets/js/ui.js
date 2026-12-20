// ONSLO design system behaviour: theme switching, dropdowns, dialogs, tabs, toasts,
// confirmation dialogs and charts. Loaded on every signed-in page. No dependencies;
// Chart.js is fetched only on pages that have a chart.
(() => {
    'use strict';

    const root = document.documentElement;
    const iconPath = {
        check: '<path d="M21.801 10A10 10 0 1 1 17 3.335"/><path d="m9 11 3 3L22 4"/>',
        alert: '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        info: '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
        close: '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
    };
    const svg = (name) => `<svg class="ui-icon" viewBox="0 0 24 24" aria-hidden="true">${iconPath[name]}</svg>`;
    const escapeHtml = (text) => String(text).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    /* Toasts ------------------------------------------------------------------------------ */
    function toast(title, options = {}) {
        let stack = document.querySelector('.ui-toast-stack');
        if (!stack) {
            stack = document.createElement('div');
            stack.className = 'ui-toast-stack';
            stack.setAttribute('role', 'region');
            stack.setAttribute('aria-label', 'Notifications');
            document.body.append(stack);
        }
        const kind = options.kind || 'info';
        const accent = { success: 'green', error: 'red', warning: 'orange', info: 'blue' }[kind] || 'blue';
        const item = document.createElement('div');
        item.className = `ui-toast ui-accent-${accent}`;
        item.setAttribute('role', kind === 'error' ? 'alert' : 'status');
        item.innerHTML = `${svg(kind === 'success' ? 'check' : kind === 'info' ? 'info' : 'alert')}<div class="ui-toast__text"><strong>${escapeHtml(title)}</strong>${options.text ? `<span>${escapeHtml(options.text)}</span>` : ''}</div><button class="ui-close" type="button" aria-label="Dismiss">${svg('close')}</button>`;
        const remove = () => {
            item.classList.add('is-leaving');
            window.setTimeout(() => item.remove(), 200);
        };
        item.querySelector('.ui-close').addEventListener('click', remove);
        stack.append(item);
        window.setTimeout(remove, options.duration || 5000);
        return item;
    }

    // Any element with data-ui-toast-trigger="Title" shows a toast when clicked.
    document.addEventListener('click', (event) => {
        const trigger = event.target.closest?.('[data-ui-toast-trigger]');
        if (trigger) toast(trigger.dataset.uiToastTrigger, { kind: trigger.dataset.toastKind, text: trigger.dataset.toastText });
    });

    /* Confirmation dialog ------------------------------------------------------------------ */
    let confirmDialog = null;
    function confirmAction(message, options = {}) {
        if (typeof HTMLDialogElement !== 'function') {
            return Promise.resolve(window.confirm(message));
        }
        if (!confirmDialog) {
            confirmDialog = document.createElement('dialog');
            confirmDialog.className = 'ui-modal ui-modal--sm ui-confirm';
            confirmDialog.setAttribute('aria-labelledby', 'ui-confirm-title');
            confirmDialog.setAttribute('aria-describedby', 'ui-confirm-text');
            confirmDialog.innerHTML = '<div class="ui-modal__header"><div><span class="ui-tile ui-accent-red ui-confirm__icon" aria-hidden="true">' + svg('alert') + '</span><h2 class="ui-modal__title" id="ui-confirm-title"></h2></div></div>'
                + '<div class="ui-modal__body"><p id="ui-confirm-text"></p></div>'
                + '<footer class="ui-modal__footer"><button class="ui-btn" type="button" value="cancel">Cancel</button><button class="ui-btn ui-btn--danger" type="button" value="ok"></button></footer>';
            document.body.append(confirmDialog);
        }
        confirmDialog.querySelector('#ui-confirm-title').textContent = options.title || 'Are you sure?';
        confirmDialog.querySelector('#ui-confirm-text').textContent = message;
        const ok = confirmDialog.querySelector('button[value="ok"]');
        ok.textContent = options.confirmLabel || 'Confirm';
        return new Promise((resolve) => {
            const finish = (answer) => {
                confirmDialog.removeEventListener('close', onClose);
                confirmDialog.querySelectorAll('footer button').forEach((b) => { b.onclick = null; });
                if (confirmDialog.open) confirmDialog.close();
                resolve(answer);
            };
            const onClose = () => finish(false);
            confirmDialog.addEventListener('close', onClose);
            confirmDialog.querySelector('button[value="cancel"]').onclick = () => finish(false);
            ok.onclick = () => finish(true);
            confirmDialog.showModal();
            confirmDialog.querySelector('button[value="cancel"]').focus();
        });
    }

    // Forms with data-confirm="Message" get the styled dialog instead of the browser's.
    // Forms that also need the admin PIN (data-pin) keep admin.js's own flow.
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm') || form.hasAttribute('data-pin') || form.dataset.uiConfirmed === '1') {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        const submitter = event.submitter;
        const message = form.dataset.confirm;
        confirmAction(message, { title: form.dataset.confirmTitle, confirmLabel: form.dataset.confirmLabel || submitter?.textContent?.trim() || 'Confirm' }).then((ok) => {
            if (!ok) return;
            // Hide the message from the other handlers for this one submission, then put it back.
            form.dataset.uiConfirmed = '1';
            form.removeAttribute('data-confirm');
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
            } else {
                form.submit();
            }
            form.setAttribute('data-confirm', message);
            delete form.dataset.uiConfirmed;
        });
    }, true);

    /* Theme ----------------------------------------------------------------------------- */
    const themeColors = { dark: '#080C13', light: '#F5F7FB' };
    function applyTheme(theme) {
        root.classList.add('theme-transition');
        root.dataset.theme = theme;
        root.dataset.bsTheme = theme;
        document.querySelector('meta[name="theme-color"]')?.setAttribute('content', themeColors[theme]);
        document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
            button.setAttribute('aria-pressed', theme === 'light' ? 'true' : 'false');
            const label = theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode';
            button.setAttribute('aria-label', label);
            button.setAttribute('title', label);
        });
        document.querySelectorAll('input[data-theme-choice]').forEach((input) => { input.checked = input.value === theme; });
        window.setTimeout(() => root.classList.remove('theme-transition'), 250);
        document.dispatchEvent(new CustomEvent('onslo:themechange', { detail: { theme } }));
    }

    async function saveTheme(theme, token) {
        const body = new URLSearchParams({ _token: token || '', theme });
        try {
            const response = await fetch('/settings/theme', { method: 'POST', body, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) throw new Error(String(response.status));
        } catch (error) {
            toast('Theme not saved', { kind: 'warning', text: 'It will reset when you reload. Check your connection and try again.' });
        }
    }

    function setTheme(theme, token) {
        if (theme !== 'dark' && theme !== 'light' || theme === root.dataset.theme) return;
        applyTheme(theme);
        saveTheme(theme, token);
    }

    document.addEventListener('click', (event) => {
        const toggle = event.target.closest?.('[data-theme-toggle]');
        if (!toggle) return;
        event.preventDefault();
        setTheme(root.dataset.theme === 'light' ? 'dark' : 'light', toggle.dataset.csrf);
    });
    document.addEventListener('change', (event) => {
        const input = event.target;
        if (input instanceof HTMLInputElement && input.matches('[data-theme-choice]') && input.checked) {
            setTheme(input.value, input.dataset.csrf || input.form?.querySelector('input[name="_token"]')?.value);
        }
    });

    /* Dropdowns ------------------------------------------------------------------------- */
    function closeDropdowns(except) {
        document.querySelectorAll('[data-ui-dropdown-trigger][aria-expanded="true"]').forEach((trigger) => {
            if (trigger === except) return;
            trigger.setAttribute('aria-expanded', 'false');
            document.getElementById(trigger.getAttribute('aria-controls'))?.setAttribute('hidden', '');
        });
    }
    document.addEventListener('click', (event) => {
        const trigger = event.target.closest?.('[data-ui-dropdown-trigger]');
        if (trigger) {
            const menu = document.getElementById(trigger.getAttribute('aria-controls'));
            const open = trigger.getAttribute('aria-expanded') !== 'true';
            closeDropdowns(trigger);
            trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
            menu?.toggleAttribute('hidden', !open);
            if (open) menu?.querySelector('[role="menuitem"]')?.focus();
            return;
        }
        if (!event.target.closest?.('.ui-dropdown__menu') || event.target.closest?.('[role="menuitem"]')) {
            closeDropdowns();
        }
    });
    document.addEventListener('keydown', (event) => {
        const menu = event.target.closest?.('.ui-dropdown__menu');
        if (event.key === 'Escape' && menu) {
            const trigger = document.querySelector(`[aria-controls="${menu.id}"]`);
            closeDropdowns();
            trigger?.focus();
            return;
        }
        if (menu && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            const items = [...menu.querySelectorAll('[role="menuitem"]')];
            const index = items.indexOf(document.activeElement);
            items[(index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length]?.focus();
        }
    });

    /* Modals and drawers ---------------------------------------------------------------- */
    document.addEventListener('click', (event) => {
        const opener = event.target.closest?.('[data-ui-open]');
        if (opener) {
            const dialog = document.getElementById(opener.dataset.uiOpen);
            if (dialog instanceof HTMLDialogElement) {
                event.preventDefault();
                dialog.showModal();
            }
            return;
        }
        const closer = event.target.closest?.('[data-ui-close]');
        if (closer) {
            closer.closest('dialog')?.close();
            return;
        }
        // Clicking the backdrop closes .ui-modal / .ui-drawer dialogs.
        if (event.target instanceof HTMLDialogElement && event.target.matches('.ui-modal, .ui-drawer')) {
            const box = event.target.getBoundingClientRect();
            const inside = event.clientX >= box.left && event.clientX <= box.right && event.clientY >= box.top && event.clientY <= box.bottom;
            if (!inside) event.target.close();
        }
    });

    /* Tabs ------------------------------------------------------------------------------ */
    function selectTab(tab) {
        const list = tab.closest('[role="tablist"]');
        list.querySelectorAll('[role="tab"]').forEach((other) => {
            const selected = other === tab;
            other.setAttribute('aria-selected', selected ? 'true' : 'false');
            other.tabIndex = selected ? 0 : -1;
            document.getElementById(other.getAttribute('aria-controls'))?.toggleAttribute('hidden', !selected);
        });
    }
    document.addEventListener('click', (event) => {
        const tab = event.target.closest?.('[data-ui-tabs] [role="tab"]');
        if (tab) selectTab(tab);
    });
    document.addEventListener('keydown', (event) => {
        const tab = event.target.closest?.('[data-ui-tabs] [role="tab"]');
        if (!tab || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const tabs = [...tab.closest('[role="tablist"]').querySelectorAll('[role="tab"]')];
        const index = tabs.indexOf(tab);
        const next = event.key === 'Home' ? tabs[0] : event.key === 'End' ? tabs[tabs.length - 1]
            : tabs[(index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length];
        next.focus();
        selectTab(next);
    });

    /* Search shortcut: "/" focuses the page's main search -------------------------------- */
    document.addEventListener('keydown', (event) => {
        if (event.key !== '/' || event.metaKey || event.ctrlKey || event.altKey) return;
        const target = event.target;
        if (target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) return;
        const search = document.querySelector('[data-ui-search-shortcut]');
        if (search) {
            event.preventDefault();
            search.focus();
        }
    });

    /* Charts (Chart.js, loaded on demand) ------------------------------------------------ */
    const charts = [];
    let chartLibrary = null;
    function loadChartLibrary() {
        if (window.Chart) return Promise.resolve(window.Chart);
        chartLibrary ??= new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = '/assets/vendor/chart.umd.min.js';
            script.onload = () => resolve(window.Chart);
            script.onerror = reject;
            document.head.append(script);
        });
        return chartLibrary;
    }
    const token = (name) => getComputedStyle(root).getPropertyValue(`--onslo-${name}`).trim();
    const withAlpha = (hex, alpha) => {
        const value = hex.replace('#', '');
        const n = parseInt(value.length === 3 ? [...value].map((c) => c + c).join('') : value, 16);
        return `rgba(${(n >> 16) & 255}, ${(n >> 8) & 255}, ${n & 255}, ${alpha})`;
    };

    function chartOptions(config) {
        const text2 = token('text-2');
        const grid = token('border');
        const isCircle = config.type === 'doughnut' || config.type === 'pie';
        const datasets = config.datasets.map((dataset) => {
            const color = token(dataset.color || 'blue') || token('blue');
            if (isCircle) {
                const colors = (dataset.colors || ['blue', 'green', 'orange', 'purple', 'red']).map((name) => token(name));
                return { label: dataset.label, data: dataset.data, backgroundColor: colors, borderColor: token('card'), borderWidth: 2, hoverOffset: 4 };
            }
            if (config.type === 'bar') {
                return { label: dataset.label, data: dataset.data, backgroundColor: color, borderRadius: 4, maxBarThickness: 18 };
            }
            return {
                label: dataset.label, data: dataset.data, borderColor: color, backgroundColor: withAlpha(color, root.dataset.theme === 'dark' ? 0.14 : 0.1),
                fill: config.datasets.length === 1, tension: 0.35, cubicInterpolationMode: 'monotone', borderWidth: 2, pointRadius: 0, pointHoverRadius: 4, pointBackgroundColor: color,
            };
        });
        return {
            type: config.type,
            data: { labels: config.labels, datasets },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 500 },
                interaction: { mode: 'index', intersect: false },
                cutout: isCircle ? '72%' : undefined,
                plugins: {
                    legend: { display: config.datasets.length > 1 || isCircle, position: 'bottom', labels: { color: text2, boxWidth: 8, boxHeight: 8, usePointStyle: true, font: { family: 'Inter', size: 12 } } },
                    tooltip: { backgroundColor: token('elevated'), titleColor: token('text'), bodyColor: text2, borderColor: grid, borderWidth: 1, padding: 10, cornerRadius: 8, titleFont: { family: 'Inter', weight: '600' }, bodyFont: { family: 'Inter' } },
                },
                scales: isCircle ? {} : {
                    x: { stacked: Boolean(config.stacked), grid: { display: false }, border: { display: false }, ticks: { color: text2, font: { family: 'Inter', size: 11 }, maxRotation: 0, autoSkipPadding: 12 } },
                    y: { stacked: Boolean(config.stacked), beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text2, font: { family: 'Inter', size: 11 }, precision: 0, maxTicksLimit: 5 } },
                },
            },
        };
    }

    function renderCharts() {
        const canvases = document.querySelectorAll('canvas[data-ui-chart]');
        if (canvases.length === 0) return;
        loadChartLibrary().then((Chart) => {
            charts.splice(0).forEach((chart) => chart.destroy());
            canvases.forEach((canvas) => {
                try {
                    charts.push(new Chart(canvas, chartOptions(JSON.parse(canvas.dataset.uiChart))));
                } catch (error) {
                    canvas.closest('.ui-chart')?.classList.add('is-error');
                }
            });
        }).catch(() => {
            canvases.forEach((canvas) => canvas.closest('.ui-chart')?.classList.add('is-error'));
        });
    }
    document.addEventListener('onslo:themechange', () => window.setTimeout(renderCharts, 30));

    /* Flash messages marked data-ui-toast show as toasts --------------------------------- */
    function showFlashToasts() {
        document.querySelectorAll('[data-ui-toast]').forEach((node) => {
            toast(node.dataset.uiToast, { kind: node.dataset.kind || 'info', text: node.dataset.text });
            node.remove();
        });
    }

    function init() {
        renderCharts();
        showFlashToasts();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();

    /* Redraw one chart after its data-ui-chart JSON changed (e.g. a range switch). */
    function redrawChart(canvas) {
        loadChartLibrary().then((Chart) => {
            const index = charts.findIndex((chart) => chart.canvas === canvas);
            if (index >= 0) charts.splice(index, 1)[0].destroy();
            charts.push(new Chart(canvas, chartOptions(JSON.parse(canvas.dataset.uiChart))));
        }).catch(() => canvas.closest('.ui-chart')?.classList.add('is-error'));
    }

    window.OnsloUI = { toast, confirm: confirmAction, redrawChart, setTheme: (theme) => setTheme(theme, document.querySelector('[data-theme-toggle]')?.dataset.csrf) };
})();
