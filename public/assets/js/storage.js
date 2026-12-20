// Storage: Google Drive-style page. Upload, 5 views, right-click menu, drag and drop,
// folder Properties (About + Team Access) and an in-app viewer for images, audio, video and PDFs.
document.addEventListener('change', (event) => {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || !input.matches('[data-storage-auto-upload]')) {
        return;
    }
    if (input.files?.length) {
        input.form?.requestSubmit();
    }
});

(() => {
    const page = document.querySelector('[data-gd-page]');
    if (!page) {
        return;
    }
    const driveId = page.dataset.driveId || '';
    const currentFolder = page.dataset.folder || '';
    const trash = page.dataset.trash || 'Trash Bin';
    const canWrite = page.dataset.canWrite === '1';
    const csrf = page.dataset.csrf || '';
    const menu = page.querySelector('[data-gd-menu]');
    const actionForm = page.querySelector('[data-gd-action-form]');
    const toastEl = page.querySelector('[data-gd-toast]');
    const items = page.querySelector('[data-gd-items]');
    const CLIP_KEY = 'onslo-storage-clipboard';
    let target = null; // { el, type, name, perms, isDefault, data }
    // Folders inside folders are paths: "Projects/2027". leafName gives "2027".
    const leafName = (path) => path.slice(path.lastIndexOf('/') + 1);
    const parentOf = (path) => (path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '');
    const isWithin = (path, ancestor) => path === ancestor || path.startsWith(`${ancestor}/`);
    let toastTimer = 0;

    const toast = (message) => {
        if (!toastEl) { return; }
        toastEl.textContent = message;
        toastEl.hidden = false;
        window.clearTimeout(toastTimer);
        toastTimer = window.setTimeout(() => { toastEl.hidden = true; }, 3600);
    };
    const clipboard = () => {
        try { return JSON.parse(sessionStorage.getItem(CLIP_KEY) || 'null'); } catch { return null; }
    };
    const setClipboard = (value) => {
        try {
            if (value) { sessionStorage.setItem(CLIP_KEY, JSON.stringify(value)); } else { sessionStorage.removeItem(CLIP_KEY); }
        } catch { /* storage blocked: clipboard only lasts for this page */ }
        markCut();
    };
    const markCut = () => {
        const clip = clipboard();
        page.querySelectorAll('.gd-item').forEach((el) => {
            const isCut = !!clip && clip.mode === 'cut' && clip.driveId === driveId && el.dataset.name === clip.name
                && ((clip.type === 'folder' && el.dataset.gdItem === 'folder')
                    || (clip.type === 'file' && el.dataset.gdItem === 'file' && clip.folder === currentFolder));
            el.classList.toggle('is-cut', isCut);
        });
    };
    const submit = (fields) => {
        if (!actionForm) { return; }
        for (const input of actionForm.querySelectorAll('input:not([name="_token"])')) {
            if (input.name !== 'drive_id') { input.value = ''; }
        }
        for (const [key, value] of Object.entries(fields)) {
            const input = actionForm.querySelector(`input[name="${key}"]`);
            if (input) { input.value = value; }
        }
        actionForm.submit();
    };
    const describe = (el) => ({
        el,
        type: el.dataset.gdItem,
        name: el.dataset.name || '',
        perms: (el.dataset.perms || '').split(',').filter(Boolean),
        isDefault: el.dataset.default === '1',
        data: el.dataset,
    });

    // ---------- Name and confirm dialogs ----------
    const nameDialog = page.querySelector('[data-gd-name-dialog]');
    const askName = (title, value, note, folderRules) => new Promise((resolve) => {
        if (!nameDialog) { resolve(null); return; }
        const input = nameDialog.querySelector('[data-gd-name-input]');
        nameDialog.querySelector('[data-gd-name-title]').textContent = title;
        nameDialog.querySelector('[data-gd-name-note]').textContent = note || '';
        input.value = value;
        input.maxLength = folderRules ? 64 : 255;
        if (folderRules) { input.pattern = '[A-Za-z0-9 _\\-]+'; } else { input.removeAttribute('pattern'); }
        nameDialog.returnValue = '';
        nameDialog.addEventListener('close', () => {
            resolve(nameDialog.returnValue === 'ok' ? input.value.trim() : null);
        }, { once: true });
        nameDialog.showModal();
        const dot = !folderRules ? value.lastIndexOf('.') : -1;
        input.focus();
        input.setSelectionRange(0, dot > 0 ? dot : value.length);
    });
    const confirmDialog = page.querySelector('[data-gd-confirm-dialog]');
    const confirmBox = (title, text, okLabel) => new Promise((resolve) => {
        if (!confirmDialog) { resolve(window.confirm(text)); return; }
        confirmDialog.querySelector('[data-gd-confirm-title]').textContent = title;
        confirmDialog.querySelector('[data-gd-confirm-text]').textContent = text;
        confirmDialog.querySelector('[data-gd-confirm-ok]').textContent = okLabel;
        confirmDialog.returnValue = '';
        confirmDialog.addEventListener('close', () => resolve(confirmDialog.returnValue === 'ok'), { once: true });
        confirmDialog.showModal();
    });

    // ---------- Actions ----------
    const actions = {
        open(t) {
            if (t.type === 'folder') {
                window.location.href = `/storage?folder=${encodeURIComponent(t.name)}&drive_id=${encodeURIComponent(driveId)}`;
            } else {
                openViewer(t.el);
            }
        },
        download(t) {
            if (t.data.download) { window.location.href = t.data.download; }
        },
        cut(t) {
            setClipboard({ type: t.type, mode: 'cut', driveId, folder: t.type === 'file' ? currentFolder : '', name: t.name });
            toast(`Cut "${leafName(t.name)}". Right-click where you want it and choose Paste.`);
        },
        copy(t) {
            setClipboard({ type: t.type, mode: 'copy', driveId, folder: t.type === 'file' ? currentFolder : '', name: t.name });
            toast(`Copied "${leafName(t.name)}".`);
        },
        paste(t) {
            const clip = clipboard();
            if (!clip) { return; }
            if (clip.type === 'folder') {
                // Into the right-clicked folder, or into the folder that is open.
                const into = t && t.type === 'folder' ? t.name : currentFolder;
                submit({ op: 'paste', mode: clip.mode, source_drive_id: clip.driveId, source_folder: clip.name, target_folder: into });
            } else {
                const intoFolder = t && t.type === 'folder' ? t.name : currentFolder;
                submit({ op: 'file_paste', mode: clip.mode, source_drive_id: clip.driveId, source_folder: clip.folder, file: clip.name, folder: intoFolder });
            }
            if (clip.mode === 'cut') { setClipboard(null); }
        },
        duplicate(t) {
            if (t.type === 'folder') { submit({ op: 'duplicate', folder: t.name }); } else { submit({ op: 'file_duplicate', folder: currentFolder, file: t.name }); }
        },
        async newfolder() {
            const form = page.querySelector('[data-gd-new-folder-form]');
            const parentName = form?.dataset.parentName || '';
            if (currentFolder !== '' && parentName === '') {
                toast(`Folders can't be made inside ${leafName(currentFolder)}.`);
                return;
            }
            const name = await askName(parentName ? `New folder in ${parentName}` : 'New folder', 'Untitled folder', 'Letters, numbers, spaces, - and _ only.', true);
            if (!name) { return; }
            form.querySelector('input[name="name"]').value = name;
            form.submit();
        },
        async rename(t) {
            const isFolder = t.type === 'folder';
            const current = isFolder ? leafName(t.name) : t.name;
            const name = await askName('Rename', current, isFolder ? 'Letters, numbers, spaces, - and _ only.' : '', isFolder);
            if (!name || name === current) { return; }
            if (isFolder) { submit({ op: 'rename', folder: t.name, new_name: name }); } else { submit({ op: 'file_rename', folder: currentFolder, file: t.name, new_name: name }); }
        },
        async delete(t) {
            if (t.type === 'folder') {
                const ok = await confirmBox('Delete folder?', `"${leafName(t.name)}" will be removed, with every folder inside it. Its files will go to the Trash Bin.`, 'Delete');
                if (ok) { submit({ op: 'delete', folder: t.name }); }
                return;
            }
            if (currentFolder === trash) {
                const ok = await confirmBox('Delete forever?', `"${t.name}" will be deleted forever. This can't be undone.`, 'Delete forever');
                if (ok) { submit({ op: 'file_delete', folder: currentFolder, file: t.name }); }
                return;
            }
            submit({ op: 'file_delete', folder: currentFolder, file: t.name });
        },
        properties(t) { openProperties(t); },
        emptytrash() {
            confirmBox('Empty Trash?', 'Everything in the Trash Bin will be deleted forever. This can\'t be undone.', 'Empty Trash')
                .then((ok) => { if (ok) { submit({ op: 'empty_trash', folder: trash }); } });
        },
    };

    // ---------- Right-click menu ----------
    const has = (t, perm) => t.perms.includes(perm);
    const setItem = (act, show, enabled) => {
        const button = menu.querySelector(`[data-gd-act="${act}"]`);
        if (!button) { return; }
        button.hidden = !show;
        button.disabled = !enabled;
    };
    const openMenu = (x, y, t) => {
        if (!menu) { return; }
        target = t;
        const clip = clipboard();
        const isItem = !!t;
        const isFolder = isItem && t.type === 'folder';
        const isFile = isItem && t.type === 'file';
        let canPaste = false;
        let pasteLabel = 'Paste';
        if (clip) {
            if (clip.type === 'folder') {
                if (isFolder) {
                    canPaste = has(t, 'write') && t.data.holds === '1' && !(clip.driveId === driveId && isWithin(t.name, clip.name));
                    pasteLabel = 'Paste into folder';
                } else {
                    const here = page.querySelector('[data-gd-new-folder-form]')?.dataset.parentName || '';
                    canPaste = canWrite && !isItem && (currentFolder === '' || here !== '') && !(clip.driveId === driveId && currentFolder !== '' && isWithin(currentFolder, clip.name));
                }
            } else if (isFolder) {
                canPaste = has(t, 'write') && t.name !== trash;
                pasteLabel = 'Paste into folder';
            } else {
                canPaste = currentFolder !== '' && currentFolder !== trash && (page.querySelector('.storage-upload-input') !== null);
            }
        }
        setItem('open', isItem, true);
        setItem('download', isFile, isFile && !!t.data.download);
        menu.querySelector('[data-gd-sep="open"]').hidden = !isItem;
        setItem('cut', isItem, isItem && has(t, 'delete') && !t.isDefault);
        setItem('copy', isItem, isItem && has(t, 'read'));
        setItem('paste', true, canPaste);
        menu.querySelector('[data-gd-paste-label]').textContent = pasteLabel;
        menu.querySelector('[data-gd-paste-name]').textContent = clip ? clip.name : '';
        setItem('duplicate', isItem, isFolder ? canWrite && has(t, 'read') : isFile && has(t, 'write') && currentFolder !== trash);
        setItem('newfolder', !isItem, canWrite);
        setItem('rename', isItem, isItem && has(t, 'rename') && !t.isDefault);
        setItem('delete', isItem, isItem && has(t, 'delete') && !t.isDefault);
        menu.querySelector('[data-gd-delete-label]').textContent = isFile && currentFolder === trash ? 'Delete forever' : 'Delete';
        const isTrash = isFolder && t.name === trash;
        setItem('emptytrash', isTrash, isTrash && has(t, 'delete'));
        if (isTrash) {
            setItem('cut', false, false);
            setItem('copy', false, false);
            setItem('duplicate', false, false);
            setItem('rename', false, false);
            setItem('delete', false, false);
            setItem('paste', false, false);
        }
        menu.querySelector('[data-gd-sep="props"]').hidden = !isItem;
        setItem('properties', isItem, true);
        menu.hidden = false;
        const rect = menu.getBoundingClientRect();
        menu.style.left = `${Math.max(8, Math.min(x, window.innerWidth - rect.width - 8))}px`;
        menu.style.top = `${Math.max(8, Math.min(y, window.innerHeight - rect.height - 8))}px`;
        menu.querySelector('button:not([hidden]):not(:disabled)')?.focus();
    };
    const closeMenu = () => { if (menu) { menu.hidden = true; } };

    page.addEventListener('contextmenu', (event) => {
        const itemEl = event.target.closest('[data-gd-item]');
        const card = event.target.closest('[data-gd-card]');
        if (!itemEl && !card) { return; }
        event.preventDefault();
        page.querySelectorAll('.gd-item.is-selected').forEach((el) => el.classList.remove('is-selected'));
        if (itemEl) { itemEl.classList.add('is-selected'); }
        openMenu(event.clientX, event.clientY, itemEl ? describe(itemEl) : null);
    });
    page.addEventListener('click', (event) => {
        const more = event.target.closest('[data-gd-more]');
        if (more) {
            event.preventDefault();
            event.stopPropagation();
            const itemEl = more.closest('[data-gd-item]');
            const rect = more.getBoundingClientRect();
            page.querySelectorAll('.gd-item.is-selected').forEach((el) => el.classList.remove('is-selected'));
            itemEl.classList.add('is-selected');
            openMenu(rect.left, rect.bottom + 4, describe(itemEl));
            return;
        }
        const act = event.target.closest('[data-gd-act]');
        if (act && menu.contains(act)) {
            closeMenu();
            const run = actions[act.dataset.gdAct];
            if (run && !act.disabled) { run(target); }
            return;
        }
        if (!event.target.closest('[data-gd-menu]')) { closeMenu(); }
        const opener = event.target.closest('[data-gd-open]');
        if (opener) {
            openViewer(opener.closest('[data-gd-item]'));
        }
        if (event.target.closest('[data-gd-new-folder]')) { actions.newfolder(); }
        if (event.target.closest('[data-gd-empty-trash]')) {
            confirmBox('Empty Trash Bin?', 'Everything in the Trash Bin will be deleted forever. This can\'t be undone.', 'Empty Trash Bin')
                .then((ok) => { if (ok) { submit({ op: 'empty_trash', folder: trash }); } });
        }
    });
    document.addEventListener('scroll', closeMenu, true);
    window.addEventListener('resize', closeMenu);

    // Keyboard: Ctrl+C / Ctrl+X / Ctrl+V, Delete, F2, Escape
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') { closeMenu(); return; }
        if (event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement || document.querySelector('dialog[open]')) { return; }
        const focused = document.activeElement?.closest?.('[data-gd-item]') || page.querySelector('.gd-item.is-selected');
        const t = focused ? describe(focused) : null;
        const ctrl = event.ctrlKey || event.metaKey;
        if (ctrl && event.key.toLowerCase() === 'c' && t && has(t, 'read')) { event.preventDefault(); actions.copy(t); }
        else if (ctrl && event.key.toLowerCase() === 'x' && t && has(t, 'delete') && !t.isDefault) { event.preventDefault(); actions.cut(t); }
        else if (ctrl && event.key.toLowerCase() === 'v' && clipboard()) { event.preventDefault(); openMenu(-1, -1, t); const paste = menu.querySelector('[data-gd-act="paste"]'); closeMenu(); if (!paste.disabled) { actions.paste(t && t.type === 'folder' ? t : null); } else { toast('You can\'t paste that here.'); } }
        else if (event.key === 'Delete' && t && has(t, 'delete') && !t.isDefault) { event.preventDefault(); actions.delete(t); }
        else if (event.key === 'F2' && t && has(t, 'rename') && !t.isDefault) { event.preventDefault(); actions.rename(t); }
        else if (event.key === 'Enter' && t && focused?.classList.contains('gd-item')) { event.preventDefault(); actions.open(t); }
    });
    markCut();

    // ---------- X out of the Storage middle window ----------
    const layoutEl = page.querySelector('.gd-layout');
    const sideOpen = page.querySelector('[data-gd-side-open]');
    const setSide = (open) => {
        layoutEl?.classList.toggle('gd-side-hidden', !open);
        if (sideOpen) { sideOpen.hidden = open; }
        try { localStorage.setItem('onslo-storage-side', open ? '1' : '0'); } catch { /* ignore */ }
    };
    let sideStartsOpen = true;
    try { sideStartsOpen = localStorage.getItem('onslo-storage-side') !== '0'; } catch { sideStartsOpen = true; }
    setSide(sideStartsOpen);
    page.querySelector('[data-gd-side-close]')?.addEventListener('click', () => setSide(false));
    sideOpen?.addEventListener('click', () => setSide(true));

    // ---------- Drive tools: Split, Duplicate, Settings ----------
    page.querySelectorAll('[data-gd-open-dialog]').forEach((button) => {
        button.addEventListener('click', () => page.querySelector(`[data-gd-dialog="${button.dataset.gdOpenDialog}"]`)?.showModal());
    });
    page.querySelectorAll('[data-gd-close-dialog]').forEach((button) => {
        button.addEventListener('click', () => button.closest('dialog')?.close());
    });
    page.querySelectorAll('[data-gd-settings-tab]').forEach((tab) => {
        tab.addEventListener('click', () => {
            const dialog = tab.closest('dialog');
            dialog.querySelectorAll('[data-gd-settings-tab]').forEach((t) => {
                const on = t === tab;
                t.classList.toggle('is-active', on);
                t.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            dialog.querySelectorAll('[data-gd-settings-panel]').forEach((panel) => { panel.hidden = panel.dataset.gdSettingsPanel !== tab.dataset.gdSettingsTab; });
        });
    });

    // ---------- Expand / collapse each drive (each remembers its own state) ----------
    page.querySelectorAll('[data-gd-tree-toggle]').forEach((treeToggle) => {
        const treeFolders = document.getElementById(treeToggle.getAttribute('aria-controls') || '');
        if (!treeFolders) {
            return;
        }
        const key = 'onslo-storage-tree-open-' + (treeToggle.dataset.driveKey || 'main');
        const setOpen = (open) => {
            treeFolders.hidden = !open;
            treeToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            try { localStorage.setItem(key, open ? '1' : '0'); } catch { /* ignore */ }
        };
        let startOpen = true;
        try { startOpen = localStorage.getItem(key) !== '0'; } catch { startOpen = true; }
        setOpen(startOpen);
        treeToggle.addEventListener('click', () => setOpen(treeFolders.hidden));
    });

    // ---------- Double-click My Drive to rename it ----------
    const driveLink = page.querySelector('[data-gd-drive-rename]');
    const driveForm = page.querySelector('[data-gd-drive-rename-form]');
    if (driveLink && driveForm) {
        let clickTimer = 0;
        driveLink.addEventListener('click', (event) => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) { return; }
            event.preventDefault();
            window.clearTimeout(clickTimer);
            if (event.detail > 1) { return; }
            clickTimer = window.setTimeout(() => { window.location.href = driveLink.href; }, 260);
        });
        driveLink.addEventListener('dblclick', async (event) => {
            event.preventDefault();
            window.clearTimeout(clickTimer);
            const titleInput = driveForm.querySelector('input[name="title"]');
            const name = await askName('Rename drive', titleInput.value, 'Up to 64 characters. Your drive ID stays the same.', false);
            if (!name || name === titleInput.value) { return; }
            titleInput.value = name.slice(0, 64);
            driveForm.submit();
        });
    }

    // ---------- Views ----------
    page.querySelectorAll('[data-gd-view]').forEach((button) => {
        button.addEventListener('click', () => {
            const view = button.dataset.gdView;
            if (!items || items.dataset.view === view) { return; }
            const wasList = items.dataset.view === 'list';
            items.dataset.view = view;
            page.querySelectorAll('[data-gd-view]').forEach((b) => {
                const on = b === button;
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            const body = new FormData();
            body.append('_token', csrf);
            body.append('view', view);
            fetch('/storage/view-mode', { method: 'POST', body, credentials: 'same-origin' })
                .then(() => {
                    // Folder sizes are worked out only for List view, so reload once to show them.
                    if (view === 'list' && !wasList && currentFolder === '') { window.location.reload(); }
                })
                .catch(() => {});
        });
    });

    // ---------- Search at My Drive (filter folders as you type) ----------
    const search = page.querySelector('[data-gd-search]');
    if (search && currentFolder === '') {
        const noMatch = page.querySelector('[data-gd-no-match]');
        const filter = () => {
            const term = search.value.trim().toLowerCase();
            let shown = 0;
            page.querySelectorAll('.gd-items .gd-item').forEach((el) => {
                const match = term === '' || (el.dataset.name || '').toLowerCase().includes(term);
                el.hidden = !match;
                if (match) { shown += 1; }
            });
            if (noMatch) { noMatch.hidden = shown !== 0; }
        };
        search.addEventListener('input', filter);
        search.form?.addEventListener('submit', (event) => { event.preventDefault(); filter(); });
        filter();
    }

    // ---------- Drag and drop ----------
    let dragged = null;
    page.addEventListener('dragstart', (event) => {
        const el = event.target.closest?.('.gd-item[draggable="true"]');
        if (!el) { return; }
        dragged = describe(el);
        el.classList.add('is-dragging');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', dragged.name);
    });
    page.addEventListener('dragend', () => {
        page.querySelectorAll('.is-dragging, .is-drop').forEach((el) => el.classList.remove('is-dragging', 'is-drop'));
        dragged = null;
    });
    const dropTarget = (event) => event.target.closest?.('[data-gd-drop], [data-gd-drop-root]');
    const destinationOf = (el) => (el.hasAttribute('data-gd-drop-root') ? '' : el.dataset.name);
    // Where can the dragged item go? Files: into any other folder. Folders: into any folder that isn't
    // itself, inside itself, already its parent, or a folder that can't hold folders (Trash deletes it).
    const canDropOn = (el) => {
        const destination = destinationOf(el);
        if (dragged.type === 'file') {
            return destination !== '' && destination !== currentFolder;
        }
        if (dragged.isDefault) {
            return false;
        }
        if (destination === trash) {
            return true;
        }
        return !isWithin(destination, dragged.name) && destination !== parentOf(dragged.name)
            && (destination === '' || el.dataset.holds === '1');
    };
    page.addEventListener('dragover', (event) => {
        const over = dropTarget(event);
        const fromDesktop = !dragged && event.dataTransfer?.types?.includes('Files');
        if (over && dragged && canDropOn(over)) {
            event.preventDefault();
            page.querySelectorAll('.is-drop').forEach((el) => { if (el !== over) { el.classList.remove('is-drop'); } });
            over.classList.add('is-drop');
        } else if (fromDesktop && event.target.closest('[data-gd-card]') && page.querySelector('.storage-upload-input')) {
            event.preventDefault();
            event.target.closest('[data-gd-card]').classList.add('is-drop');
        }
    });
    page.addEventListener('dragleave', (event) => {
        const over = dropTarget(event) || event.target.closest?.('[data-gd-card]');
        if (over && !over.contains(event.relatedTarget)) { over.classList.remove('is-drop'); }
    });
    page.addEventListener('drop', async (event) => {
        page.querySelectorAll('.is-drop').forEach((el) => el.classList.remove('is-drop'));
        const over = dropTarget(event);
        if (!dragged) {
            // Files dragged in from the computer: upload into this folder.
            const input = page.querySelector('.storage-upload-input');
            const files = event.dataTransfer?.files;
            if (input && files && files.length && event.target.closest('[data-gd-card]')) {
                event.preventDefault();
                const transfer = new DataTransfer();
                transfer.items.add(files[0]);
                input.files = transfer.files;
                if (files.length > 1) { toast('Uploading the first file. Upload others one at a time.'); }
                input.form?.requestSubmit();
            }
            return;
        }
        if (!over || !canDropOn(over)) { return; }
        event.preventDefault();
        const destination = destinationOf(over);
        const item = dragged;
        dragged = null;
        if (item.type === 'file') {
            if (destination === currentFolder) { return; }
            submit({ op: 'file_move', folder: currentFolder, file: item.name, target_folder: destination });
            return;
        }
        if (destination === trash) {
            if (item.isDefault) { toast(`Built-in folders like ${item.name} can't be deleted.`); return; }
            actions.delete(item);
            return;
        }
        submit({ op: 'move_folder', folder: item.name, target_folder: destination });
    });

    // ---------- Properties ----------
    const props = page.querySelector('[data-gd-props-dialog]');
    const aboutList = props?.querySelector('[data-gd-about]');
    const accessTab = props?.querySelector('[data-gd-tab="access"]');
    const showTab = (name) => {
        props.querySelectorAll('[data-gd-tab]').forEach((tab) => {
            const on = tab.dataset.gdTab === name;
            tab.classList.toggle('is-active', on);
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        props.querySelectorAll('[data-gd-panel]').forEach((panel) => { panel.hidden = panel.dataset.gdPanel !== name; });
    };
    props?.querySelectorAll('[data-gd-tab]').forEach((tab) => tab.addEventListener('click', () => showTab(tab.dataset.gdTab)));
    props?.querySelectorAll('[data-gd-close]').forEach((button) => button.addEventListener('click', () => props.close()));
    const fillAbout = (rows) => {
        aboutList.textContent = '';
        for (const [label, value] of rows) {
            const row = document.createElement('div');
            const dt = document.createElement('dt');
            const dd = document.createElement('dd');
            dt.textContent = label;
            dd.textContent = value;
            row.append(dt, dd);
            aboutList.append(row);
        }
    };
    const buildAccess = (info) => {
        const wrap = props.querySelector('[data-gd-access]');
        const actionsRow = props.querySelector('[data-gd-access-actions]');
        wrap.textContent = '';
        props.querySelector('[data-gd-access-folder]').value = info.name;
        if (!info.members.length) {
            const p = document.createElement('p');
            p.className = 'gd-access-note';
            p.textContent = 'You have no team members yet. Invite people from Team, then choose what they can do in this folder.';
            wrap.append(p);
            actionsRow.hidden = true;
            return;
        }
        const keys = Object.keys(info.permissionLabels);
        const table = document.createElement('table');
        table.className = 'gd-access-table';
        const head = table.createTHead().insertRow();
        const nameHead = document.createElement('th');
        nameHead.textContent = 'Team member';
        head.append(nameHead);
        for (const key of keys) {
            const th = document.createElement('th');
            th.textContent = info.permissionLabels[key];
            head.append(th);
        }
        const body = table.createTBody();
        for (const member of info.members) {
            const row = body.insertRow();
            const off = member.driveAccess === 'none';
            row.classList.toggle('is-off', off);
            const who = row.insertCell();
            const strong = document.createElement('strong');
            strong.textContent = member.name;
            const small = document.createElement('small');
            small.textContent = off ? 'No access to this drive yet' : member.email;
            who.append(strong, small);
            for (const key of keys) {
                const cell = row.insertCell();
                const box = document.createElement('input');
                box.type = 'checkbox';
                box.name = `perm[${member.id}][]`;
                box.value = key;
                box.checked = member.permissions.includes(key);
                box.disabled = off;
                box.setAttribute('aria-label', `${member.name}: ${info.permissionLabels[key]}`);
                box.addEventListener('change', () => {
                    // Any other permission needs Read; turning Read off turns the rest off.
                    const boxes = row.querySelectorAll('input[type=checkbox]');
                    if (key === 'read' && !box.checked) { boxes.forEach((b) => { b.checked = false; }); }
                    if (key !== 'read' && box.checked) { boxes[0].checked = true; }
                });
                cell.append(box);
            }
        }
        wrap.append(table);
        const note = document.createElement('p');
        note.className = 'gd-access-note';
        note.textContent = 'Read lets them see the folder and open files. Write lets them upload and paste. Members without drive access must be given access in "Team drive access" first.';
        wrap.append(note);
        actionsRow.hidden = false;
    };
    const openProperties = (t) => {
        if (!props) { return; }
        props.querySelector('[data-gd-props-name]').textContent = t.name;
        const icon = props.querySelector('[data-gd-props-icon]');
        const sourceIcon = t.el.querySelector('.gd-thumb-folder .gd-folder-svg, .gd-tree-icon .gd-folder-svg, .gd-thumb-icon .nav-icon, .gd-thumb .nav-icon');
        icon.innerHTML = '';
        if (sourceIcon) { icon.append(sourceIcon.cloneNode(true)); }
        showTab('about');
        if (t.type === 'file') {
            accessTab.hidden = true;
            fillAbout([
                ['Name', t.name],
                ['Type', t.data.type || 'File'],
                ['Size', t.data.size || '—'],
                ['Location', `${page.dataset.driveTitle || 'My Drive'} › ${currentFolder}`],
                ['Drive', page.dataset.driveTitle || ''],
                ['Owner', page.dataset.owner || '—'],
                ['Created', t.data.date || '—'],
                ['Modified', t.data.date || '—'],
                ['Your access', t.perms.map((p) => p.charAt(0).toUpperCase() + p.slice(1)).join(', ') || '—'],
            ]);
            props.showModal();
            return;
        }
        accessTab.hidden = true;
        fillAbout([['Name', t.name], ['Loading…', '']]);
        props.showModal();
        fetch(`/storage/folders/info?drive_id=${encodeURIComponent(driveId)}&folder=${encodeURIComponent(t.name)}`, { credentials: 'same-origin' })
            .then((response) => (response.ok ? response.json() : Promise.reject(new Error('not found'))))
            .then((info) => {
                fillAbout([
                    ['Name', info.name],
                    ['Type', info.type],
                    ['Location', info.location],
                    ['Drive ID', info.drive],
                    ['Owner', info.owner || '—'],
                    ['Contains', `${info.files} file${info.files === 1 ? '' : 's'}`],
                    ['Size', info.size],
                    ['Created', info.created],
                    ['Modified', info.modified],
                    ['Your access', info.yourAccess.join(', ') || '—'],
                ]);
                accessTab.hidden = !info.canManage;
                if (info.canManage) { buildAccess(info); }
            })
            .catch(() => fillAbout([['Name', t.name], ['Details', 'Could not load folder details. Try again.']]));
    };

    // ---------- Viewer ----------
    const viewer = page.querySelector('[data-gd-viewer]');
    const stage = viewer?.querySelector('[data-gd-viewer-stage]');
    const svgIcon = (name) => page.querySelector(`.gd-menu [data-gd-act="${name}"] svg`)?.cloneNode(true);
    const openViewer = (el) => {
        if (!viewer || !el) { return; }
        const t = describe(el);
        const kind = t.data.kind;
        const url = t.data.view;
        viewer.querySelector('[data-gd-viewer-name]').textContent = t.name;
        viewer.querySelector('[data-gd-viewer-meta]').textContent = `${t.data.type || ''} · ${t.data.size || ''}`;
        const download = viewer.querySelector('[data-gd-viewer-download]');
        download.hidden = !t.data.download;
        download.href = t.data.download || '#';
        const newTab = viewer.querySelector('[data-gd-viewer-tab]');
        newTab.hidden = kind !== 'pdf';
        newTab.href = url || '#';
        stage.textContent = '';
        if (kind === 'image' && url) {
            const img = document.createElement('img');
            img.src = url;
            img.alt = t.name;
            stage.append(img);
        } else if (kind === 'video' && url) {
            const video = document.createElement('video');
            video.src = url;
            video.controls = true;
            video.autoplay = true;
            video.playsInline = true;
            stage.append(video);
        } else if (kind === 'audio' && url) {
            const card = document.createElement('div');
            card.className = 'gd-audio-card';
            const art = document.createElement('div');
            art.className = 'gd-audio-art';
            const note = el.querySelector('.gd-thumb-icon svg')?.cloneNode(true);
            if (note) { art.append(note); }
            const title = document.createElement('strong');
            title.textContent = t.name;
            const audio = document.createElement('audio');
            audio.src = url;
            audio.controls = true;
            audio.autoplay = true;
            card.append(art, title, audio);
            stage.append(card);
        } else if (kind === 'pdf' && url) {
            const frame = document.createElement('iframe');
            frame.src = url;
            frame.title = t.name;
            stage.append(frame);
        } else {
            const box = document.createElement('div');
            box.className = 'gd-no-preview';
            const icon = el.querySelector('.gd-thumb-icon svg')?.cloneNode(true) || svgIcon('download');
            if (icon) { box.append(icon); }
            const text = document.createElement('p');
            text.textContent = t.data.download ? 'No preview for this kind of file. Download it to open it.' : 'No preview for this kind of file.';
            box.append(text);
            stage.append(box);
        }
        viewer.showModal();
    };
    const closeViewer = () => {
        stage?.querySelectorAll('video, audio').forEach((media) => media.pause());
        if (stage) { stage.textContent = ''; }
        viewer?.close();
    };
    viewer?.querySelector('[data-gd-viewer-close]')?.addEventListener('click', closeViewer);
    viewer?.addEventListener('cancel', (event) => { event.preventDefault(); closeViewer(); });
    viewer?.addEventListener('click', (event) => { if (event.target === stage) { closeViewer(); } });
})();

// Refresh button: spin the arrow while the page reloads.
document.addEventListener('click', function (event) {
    var refresh = event.target.closest && event.target.closest('[data-gd-refresh]');
    if (refresh) {
        refresh.classList.add('is-spinning');
    }
});
