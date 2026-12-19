<details class="create-menu">
    <summary class="create-menu-trigger" aria-label="Create new" title="Create something new">
        <span aria-hidden="true">+</span><span>New</span>
    </summary>
    <div class="create-menu-panel" role="dialog" aria-label="Create new">
        <p>Create new</p>
        <ul>
            <li><a href="/assistant"><?= icon_tile('assistant', 'sm') ?><span>AI Project</span></a></li>
            <li><a href="/storage?folder=Documents#storage-upload"><?= icon_tile('drive', 'sm') ?><span>File</span></a></li>
            <li><a href="/storage"><?= icon_tile('folder', 'sm') ?><span>Folder</span></a></li>
            <li><a href="/messenger/compose"><?= icon_tile('compose', 'sm') ?><span>Message</span></a></li>
            <li><a href="/calendar"><?= icon_tile('calendar', 'sm') ?><span>Calendar</span></a></li>
            <li><a href="/calendar#event-form"><?= icon_tile('calendar', 'sm') ?><span>Calendar Event</span></a></li>
            <li><form method="post" action="/pages/create">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="type" value="doc">
                <button type="submit"><?= icon_tile('pages', 'sm') ?><span>Page</span></button>
            </form></li>
            <li><form method="post" action="/wordbase/save">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button type="submit"><?= icon_tile('wordbase', 'sm') ?><span>WordBase</span></button>
            </form></li>
            <li><form method="post" action="/pages/create">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="type" value="sheet">
                <button type="submit"><?= icon_tile('spreadsheets', 'sm') ?><span>Spreadsheet</span></button>
            </form></li>
            <li><a href="/codebase"><?= icon_tile('codebase', 'sm') ?><span>CodeBase</span></a></li>
            <li><form method="post" action="/dashboard/windows">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="kind" value="note">
                <button type="submit"><?= icon_tile('note', 'sm') ?><span>Note</span></button>
            </form></li>
            <li><a href="/help/tickets#new"><?= icon_tile('headset', 'sm') ?><span>Support Ticket</span></a></li>
            <li><a href="/team"><?= icon_tile('users', 'sm') ?><span>Team Member</span></a></li>
        </ul>
    </div>
</details>
