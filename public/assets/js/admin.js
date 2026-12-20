// Admin PIN: forms marked data-pin ask for the PIN in a pop-up when the button is pressed.
// data-pin="publish unpublish" asks only when one of those buttons was pressed.
function pinNeeded(form, submitter) {
    if (!form.hasAttribute('data-pin')) {
        return false;
    }
    const only = (form.dataset.pin || '').trim();
    if (only === '') {
        return true;
    }
    return only.split(/\s+/).includes(submitter?.value || '');
}

function askForPin(message) {
    return new Promise((resolve) => {
        const dialog = document.createElement('dialog');
        dialog.className = 'pin-dialog';
        dialog.innerHTML = `
            <form method="dialog">
                <h2>Enter your Admin PIN</h2>
                <p class="pin-dialog-message"></p>
                <input class="pin-dialog-input" type="password" inputmode="numeric" maxlength="4" pattern="\\d{4}" autocomplete="off" aria-label="Admin PIN" required>
                <p class="pin-dialog-help">No PIN yet? Create one on the <a href="/admin?section=terminal">Terminal</a> page.</p>
                <div class="pin-dialog-actions">
                    <button class="button button-secondary" type="button" value="cancel">Cancel</button>
                    <button class="button" type="submit" value="ok">Continue</button>
                </div>
            </form>`;
        dialog.querySelector('.pin-dialog-message').textContent = message || 'This is a major change.';
        const input = dialog.querySelector('input');
        const finish = (value) => { dialog.close(); dialog.remove(); resolve(value); };
        input.addEventListener('input', () => { input.value = input.value.replace(/\D/g, '').slice(0, 4); });
        dialog.querySelector('button[value="cancel"]').addEventListener('click', () => finish(null));
        dialog.addEventListener('cancel', (event) => { event.preventDefault(); finish(null); });
        dialog.querySelector('form').addEventListener('submit', (event) => {
            event.preventDefault();
            if (/^\d{4}$/.test(input.value)) {
                finish(input.value);
            } else {
                input.focus();
            }
        });
        document.body.append(dialog);
        dialog.showModal();
        input.focus();
    });
}

document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || form.dataset.pinPassed === '1' || !pinNeeded(form, event.submitter)) {
        return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    const submitter = event.submitter;
    const pin = await askForPin(form.dataset.confirm);
    if (pin === null) {
        form.querySelectorAll('[data-revert-on-cancel]').forEach(function (box) { box.checked = !box.checked; });
        return;
    }
    let field = form.querySelector('input[name="pin"][data-pin-field]');
    if (!field) {
        field = document.createElement('input');
        field.type = 'hidden';
        field.name = 'pin';
        field.dataset.pinField = '1';
        form.append(field);
    }
    field.value = pin;
    form.dataset.pinPassed = '1';
    if (typeof form.requestSubmit === 'function') {
        form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
    } else {
        form.submit();
    }
    delete form.dataset.pinPassed;
}, true);

document.addEventListener('submit', (event) => {
    const form = event.target;
    const message = form instanceof HTMLFormElement && !form.hasAttribute('data-pin') ? form.dataset.confirm : null;
    if (message && !window.confirm(message)) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
});

// Demo users / apps: add or remove in small batches and show a status bar.
document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.dataset.demoJob || event.defaultPrevented) {
        return;
    }
    event.preventDefault();
    const panel = form.closest('.demo-tool');
    const bar = panel?.querySelector('[data-demo-progress]');
    const fill = panel?.querySelector('[data-demo-fill]');
    const text = panel?.querySelector('[data-demo-text]');
    const job = form.dataset.demoJob;
    const amountBox = form.querySelector('input[name="amount"]');
    const maximum = Number(form.dataset.demoMax || 100000);
    const total = amountBox
        ? Math.min(maximum, Math.max(1, Math.floor(Number(amountBox.value) || 0)))
        : Math.max(1, Number(form.dataset.demoTotal || 1));
    const size = Math.max(1, Number(form.dataset.demoSize || 10));
    const label = form.dataset.demoLabel || 'items';
    const adding = job.endsWith('-add');
    const token = form.querySelector('input[name="_token"]')?.value || '';
    document.querySelectorAll('.demo-tool button').forEach((button) => { button.disabled = true; });
    if (bar) bar.hidden = false;
    let done = 0;
    const show = (message) => {
        if (fill) fill.style.width = Math.min(100, Math.round((done / total) * 100)) + '%';
        if (text) text.textContent = message;
    };
    show((adding ? 'Adding ' : 'Removing ') + label + '… 0 of ' + total);
    try {
        while (done < total) {
            const body = new FormData();
            body.append('_token', token);
            body.append('job', job);
            body.append('size', String(Math.min(size, total - done)));
            const response = await fetch('/admin/demo/batch', { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const data = await response.json().catch(() => ({}));
            if (!response.ok || !data.ok) {
                throw new Error(data.error || 'Something went wrong.');
            }
            const step = adding ? Number(data.created || 0) : Number(data.removed || 0);
            done += step;
            if (step === 0) break;
            show((adding ? 'Adding ' : 'Removing ') + label + '… ' + Math.min(done, total) + ' of ' + total);
        }
        done = total;
        show('Done! ' + (adding ? 'Added ' : 'Removed ') + label + '. Refreshing…');
        window.setTimeout(() => window.location.reload(), 1200);
    } catch (error) {
        bar?.classList.add('is-error');
        show('Stopped: ' + error.message + ' Refresh the page to see what was done.');
        document.querySelectorAll('.demo-tool button').forEach((button) => { button.disabled = false; });
    }
});

// Admin Console: poll for new activity every few seconds and add it to the live log.
(() => {
    const feed = document.querySelector('[data-console-feed]');
    if (!feed) {
        return;
    }
    const status = document.querySelector('[data-console-status]');
    const pauseButton = document.querySelector('[data-console-pause]');
    const filters = document.querySelector('[data-console-filters]');
    let since = feed.dataset.consoleSince || '';
    let paused = false;
    const hidden = new Set();

    const applyFilters = () => {
        feed.querySelectorAll('.term-line[data-type]').forEach((line) => {
            line.classList.toggle('is-hidden', hidden.has(line.dataset.type));
        });
    };
    const scrollToEnd = () => { feed.scrollTop = feed.scrollHeight; };

    filters?.addEventListener('change', (event) => {
        const box = event.target;
        if (box instanceof HTMLInputElement) {
            box.checked ? hidden.delete(box.value) : hidden.add(box.value);
            applyFilters();
        }
    });
    pauseButton?.addEventListener('click', () => {
        paused = !paused;
        pauseButton.textContent = paused ? 'Resume' : 'Pause';
        if (status) status.textContent = paused ? 'Paused' : 'Live';
    });

    const addEvent = (item) => {
        const line = document.createElement('div');
        line.className = 'term-line';
        line.dataset.type = item.type;
        const time = document.createElement('span');
        time.className = 'term-time';
        time.textContent = item.time;
        const tag = document.createElement('span');
        tag.className = 'term-tag console-type-' + item.type;
        tag.textContent = item.type.toUpperCase();
        line.append(time, ' ', tag, ' ', document.createTextNode(item.text));
        if (hidden.has(item.type)) line.classList.add('is-hidden');
        feed.append(line);
    };

    const onlineList = document.querySelector('[data-online-list]');
    const onlineCount = document.querySelector('[data-online-count]');
    const renderOnline = (people) => {
        if (!onlineList) return;
        onlineList.replaceChildren();
        if (onlineCount) onlineCount.textContent = String(people.length);
        if (people.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'online-empty';
            empty.textContent = 'Nobody else is using the app right now.';
            onlineList.append(empty);
            return;
        }
        people.forEach((person) => {
            const item = document.createElement('li');
            const dot = document.createElement('span');
            dot.className = 'health-dot health-dark-green';
            const link = document.createElement('a');
            link.href = '/admin?section=members&id=' + encodeURIComponent(person.id);
            link.textContent = person.name;
            const code = document.createElement('code');
            code.textContent = person.user_id;
            item.append(dot, ' ', link, ' ', code, ' ');
            if (person.is_admin) {
                const tag = document.createElement('span');
                tag.className = 'member-type member-type-admin';
                tag.textContent = 'Admin';
                item.append(tag, ' ');
            }
            if (person.is_demo) {
                const tag = document.createElement('span');
                tag.className = 'demo-tag';
                tag.textContent = 'demo';
                item.append(tag, ' ');
            }
            const when = document.createElement('small');
            when.textContent = 'active ' + person.last_seen + ' UTC';
            item.append(when);
            onlineList.append(item);
        });
    };

    const poll = async () => {
        if (!paused) {
            try {
                const response = await fetch('/admin/console/feed?since=' + encodeURIComponent(since), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (response.ok) {
                    const data = await response.json();
                    const atBottom = feed.scrollHeight - feed.scrollTop - feed.clientHeight < 40;
                    (data.events || []).forEach(addEvent);
                    renderOnline(data.online || []);
                    since = data.now || since;
                    if (atBottom) scrollToEnd();
                    if (status) status.textContent = 'Live · last checked ' + new Date().toLocaleTimeString();
                } else if (status) {
                    status.textContent = 'Connection problem, retrying…';
                }
            } catch (error) {
                if (status) status.textContent = 'Connection problem, retrying…';
            }
        }
        window.setTimeout(poll, 4000);
    };

    scrollToEnd();
    window.setTimeout(poll, 4000);
})();

// Admin Terminal: keep the newest output in view.
document.querySelectorAll('.admin-term').forEach((term) => {
    if (!term.hasAttribute('data-console-feed')) term.scrollTop = term.scrollHeight;
});

// Support tickets: send the browser's time-zone offset with Auto Pilot, and show times in local time.
document.querySelectorAll('[data-tz-offset]').forEach((input) => {
    input.value = String(new Date().getTimezoneOffset());
});
document.querySelectorAll('time[data-local-time]').forEach((element) => {
    const utc = new Date(element.dataset.localTime.replace(' ', 'T') + 'Z');
    if (!Number.isNaN(utc.getTime())) {
        element.textContent = utc.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
    }
});

// Storage bars: set each bar's width from its data-width (percent).
document.querySelectorAll('.usd-fill[data-width]').forEach((bar) => {
    bar.style.width = Math.max(0, Math.min(100, Number(bar.dataset.width) || 0)) + '%';
});

// System Health Fix: show that it's working (AI can take a few seconds).
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.classList.contains('health-fix-form') || event.defaultPrevented) {
        return;
    }
    const button = form.querySelector('[data-busy-text]');
    if (button) {
        setTimeout(() => { button.disabled = true; button.textContent = button.dataset.busyText; }, 0);
    }
});

// Plan builder: hide prices for FREE plans and fill the yearly price as 12 × monthly until it is edited by hand.
document.querySelectorAll('[data-plan-form]').forEach(function (form) {
    var monthly = form.querySelector('[data-plan-monthly]');
    var yearly = form.querySelector('[data-plan-yearly]');
    var sync = function () {
        var checked = form.querySelector('[data-plan-free]:checked');
        var free = !checked || checked.value === '1';
        form.querySelectorAll('[data-plan-paid]').forEach(function (field) { field.hidden = free; });
        if (monthly) { monthly.required = !free; }
    };
    form.querySelectorAll('[data-plan-free]').forEach(function (radio) { radio.addEventListener('change', sync); });
    if (form.querySelector('[data-plan-free]')) { sync(); }
    if (monthly && yearly) {
        var factor = parseFloat(monthly.getAttribute('data-yearly-discount') || '1');
        var autoFilled = yearly.value === '' || Math.abs(parseFloat(yearly.value) - parseFloat(monthly.value || '0') * 12 * factor) < 0.005;
        monthly.addEventListener('input', function () {
            var value = parseFloat(monthly.value);
            if (autoFilled && !isNaN(value)) { yearly.value = (value * 12 * factor).toFixed(2); }
        });
        yearly.addEventListener('input', function () { autoFilled = yearly.value === ''; });
    }
});

// Checkboxes that save as soon as they change (e.g. a plan's Available box); the form's PIN prompt still runs.
document.addEventListener('change', function (event) {
    var box = event.target;
    if (box instanceof HTMLInputElement && box.hasAttribute('data-submit-on-change') && box.form) {
        box.form.requestSubmit();
    }
});

// Terminal: ↑/↓ history, Tab completion, click a command to fill it in,
// and a PIN pop-up (not a box next to the prompt) for commands that make big changes.
document.querySelectorAll('[data-terminal]').forEach((form) => {
    const input = form.querySelector('[data-terminal-input]');
    const pinField = form.querySelector('[data-terminal-pin]');
    const pinCommands = (form.dataset.pinCommands || '').split(' ').filter(Boolean);
    const allCommands = (form.dataset.allCommands || '').split(' ').filter(Boolean);
    let history = [];
    try { history = JSON.parse(form.dataset.history || '[]'); } catch (error) { history = []; }
    let position = -1;
    input.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowUp' && history.length) {
            event.preventDefault();
            position = Math.min(position + 1, history.length - 1);
            input.value = history[position];
        } else if (event.key === 'ArrowDown') {
            event.preventDefault();
            position = Math.max(position - 1, -1);
            input.value = position >= 0 ? history[position] : '';
        } else if (event.key === 'Tab' && input.value.trim() !== '' && !input.value.includes(' ')) {
            const matches = allCommands.filter((name) => name.startsWith(input.value.trim()));
            if (matches.length) {
                event.preventDefault();
                let common = matches[0];
                matches.forEach((name) => { while (!name.startsWith(common)) { common = common.slice(0, -1); } });
                input.value = matches.length === 1 ? matches[0] + ' ' : common;
            }
        }
    });
    document.querySelectorAll('[data-terminal-fill]').forEach((button) => button.addEventListener('click', () => {
        input.value = button.dataset.terminalFill + ' ';
        input.focus();
        input.setSelectionRange(input.value.length, input.value.length);
    }));
    form.addEventListener('submit', async (event) => {
        const words = input.value.trim().replace(/^php\s+bin\/console\s+/, '').split(/\s+/);
        const needsPin = pinCommands.includes(words[0]) && !(words[0] === 'storage:copy-to-r2' && words.includes('--dry-run'));
        if (!needsPin || pinField.value !== '') { return; }
        event.preventDefault();
        const pin = await askForPin('Run "' + input.value.trim() + '"? This makes a big change.');
        if (pin === null) { return; }
        pinField.value = pin;
        form.submit();
    });
    const end = document.getElementById('terminal-end');
    if (end) { end.scrollIntoView({ block: 'end' }); }
});
