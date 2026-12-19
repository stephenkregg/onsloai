<?php
/** Living reference for the ONSLO design system. Every example below is a real component from App\View\Ui. */

use App\View\Ui;

$sampleChart = [
    'type' => 'line',
    'labels' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
    'datasets' => [
        ['label' => 'Series A', 'data' => [4, 6, 5, 9, 7, 11, 10], 'color' => 'blue'],
        ['label' => 'Series B', 'data' => [2, 3, 4, 3, 6, 5, 8], 'color' => 'purple'],
    ],
];
$sampleDoughnut = ['type' => 'doughnut', 'labels' => ['Docs', 'Media', 'Other'], 'datasets' => [['label' => 'Example split', 'data' => [5, 3, 2], 'colors' => ['blue', 'purple', 'orange']]]];
?>
<div class="ds">
    <header>
        <p class="ui-eyebrow">ONSLO</p>
        <h1 class="ui-h1">Design system</h1>
        <p class="ui-muted">Every component in both themes. Switch themes with the button at the bottom of the sidebar. Examples use placeholder content.</p>
    </header>

    <section class="ds-section" aria-labelledby="ds-colors">
        <h2 class="ui-h2" id="ds-colors">Colour tokens</h2>
        <div class="ds-grid">
            <?php foreach (['bg' => 'Background', 'sidebar' => 'Sidebar', 'card' => 'Cards', 'elevated' => 'Elevated cards', 'border' => 'Borders', 'text' => 'Primary text', 'text-2' => 'Secondary text', 'blue' => 'Primary blue', 'green' => 'Success green', 'orange' => 'Warning orange', 'purple' => 'Purple', 'red' => 'Danger red'] as $token => $name): ?>
                <div class="ds-swatch ds-swatch--<?= e($token) ?>"><i></i><strong><?= e($name) ?></strong><code>--onslo-<?= e($token) ?></code></div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="ds-section" aria-labelledby="ds-buttons">
        <h2 class="ui-h2" id="ds-buttons">Buttons</h2>
        <div class="ds-row">
            <?= Ui::button('Primary', ['variant' => 'primary', 'icon' => 'plus']) ?>
            <?= Ui::button('Secondary', ['variant' => 'secondary']) ?>
            <?= Ui::button('Default') ?>
            <?= Ui::button('Ghost', ['variant' => 'ghost']) ?>
            <?= Ui::button('Delete', ['variant' => 'danger', 'icon' => 'trash']) ?>
            <?= Ui::button('Small', ['size' => 'sm']) ?>
            <?= Ui::button('Large', ['size' => 'lg', 'variant' => 'primary']) ?>
            <?= Ui::button('Settings', ['iconOnly' => true, 'icon' => 'settings', 'tooltip' => 'Settings']) ?>
            <?= Ui::button('Saving', ['variant' => 'primary', 'class' => 'is-loading']) ?>
            <?= Ui::button('Disabled', ['attrs' => ['disabled' => true]]) ?>
        </div>
    </section>

    <section class="ds-section" aria-labelledby="ds-metrics">
        <h2 class="ui-h2" id="ds-metrics">Metric cards</h2>
        <div class="od-metrics">
            <?= Ui::metric('Example metric', '1,284', ['icon' => 'users', 'accent' => 'blue', 'badge' => Ui::badge('+12%', 'green') . ' ', 'caption' => 'vs last week']) ?>
            <?= Ui::metric('Example storage', '2.4 GB', ['icon' => 'database', 'accent' => 'green', 'caption' => '24% of 10 GB']) ?>
            <?= Ui::metric('Example count', '7', ['icon' => 'apps', 'accent' => 'purple', 'caption' => 'Caption text']) ?>
            <?= Ui::metric('No data yet', null, ['icon' => 'folder-kanban', 'accent' => 'orange', 'caption' => 'Empty metrics show a dash']) ?>
        </div>
    </section>

    <div class="od-grid">
        <div class="od-col">
            <?= Ui::card(['title' => 'Cards and charts', 'icon' => 'line-chart', 'subtitle' => 'Chart.js, themed from tokens', 'action' => Ui::badge('Live', 'green', true)],
                Ui::chart($sampleChart, ['label' => 'Example line chart'])) ?>

            <?= Ui::card(['title' => 'Tables'], '<div class="ui-table-wrap"><table class="ui-table"><thead><tr><th scope="col">Name</th><th scope="col">Status</th><th scope="col" class="is-numeric">Size</th></tr></thead><tbody>'
                . '<tr><td><span class="ds-row">' . Ui::avatar(1, 'Sample Person') . 'Sample Person</span></td><td>' . Ui::badge('Active', 'green', true) . '</td><td class="is-numeric">1.2 GB</td></tr>'
                . '<tr><td><span class="ds-row">' . Ui::avatar(2, 'Example User') . 'Example User</span></td><td>' . Ui::badge('Pending', 'orange', true) . '</td><td class="is-numeric">340 MB</td></tr>'
                . '<tr><td><span class="ds-row">' . Ui::avatar(3, 'Test Account') . 'Test Account</span></td><td>' . Ui::badge('Suspended', 'red', true) . '</td><td class="is-numeric">0 B</td></tr>'
                . '</tbody></table></div>') ?>

            <?= Ui::card(['title' => 'Forms'], static function (): void { ?>
                <div class="ds-grid">
                    <?= Ui::field('ds_name', 'Name', ['placeholder' => 'Type a name', 'hint' => 'Shown to your team.']) ?>
                    <?= Ui::field('ds_email', 'Email', ['type' => 'email', 'value' => 'not-an-email', 'error' => 'Enter a valid email address.']) ?>
                    <?= Ui::field('ds_role', 'Role', ['type' => 'select', 'options' => ['member' => 'Member', 'admin' => 'Admin']]) ?>
                    <?= Ui::field('ds_notes', 'Notes', ['type' => 'textarea', 'placeholder' => 'Optional']) ?>
                    <div class="ui-field"><span class="ui-label">Choices</span>
                        <label class="ui-check"><input type="checkbox" checked> Checkbox</label>
                        <?= Ui::switch('ds_switch', 'Switch', true) ?>
                    </div>
                    <div class="ui-field"><span class="ui-label">Search</span><?= Ui::search(['placeholder' => 'Search anything', 'shortcut' => true]) ?></div>
                </div>
            <?php }) ?>

            <?= Ui::card(['title' => 'Tabs'], Ui::tabs('ds-tabs', [
                'overview' => ['Overview', '<p class="ui-muted">Arrow keys move between tabs.</p>'],
                'activity' => ['Activity', Ui::skeleton('list', 2)],
                'settings' => ['Settings', Ui::skeleton('text', 3)],
            ])) ?>
        </div>

        <div class="od-col">
            <?= Ui::card(['title' => 'Overlays'], static function (): void { ?>
                <div class="ds-row">
                    <?= Ui::button('Open modal', ['attrs' => ['data-ui-open' => 'ds-modal']]) ?>
                    <?= Ui::button('Open drawer', ['attrs' => ['data-ui-open' => 'ds-drawer']]) ?>
                    <?= Ui::dropdown('Menu', [
                        ['label' => 'Edit', 'icon' => 'pencil', 'attrs' => []],
                        ['label' => 'Duplicate', 'icon' => 'copy', 'attrs' => []],
                        ['divider' => true],
                        ['label' => 'Delete', 'icon' => 'trash', 'danger' => true, 'attrs' => []],
                    ], ['variant' => 'secondary']) ?>
                    <form method="get" action="/design-system" data-confirm="This is an example confirmation. Nothing will be deleted." data-confirm-title="Delete example?" data-confirm-label="Delete">
                        <?= Ui::button('Confirm dialog', ['type' => 'submit', 'variant' => 'danger']) ?>
                    </form>
                    <?= Ui::button('Show toast', ['attrs' => ['data-ui-toast-trigger' => 'Changes saved', 'data-toast-text' => 'This is an example notification.', 'data-toast-kind' => 'success']]) ?>
                    <span data-tooltip="Tooltips also show on keyboard focus" tabindex="0"><?= Ui::badge('Hover for tooltip') ?></span>
                </div>
            <?php }) ?>

            <?= Ui::card(['title' => 'Badges and avatars'], '<div class="ds-row">' . Ui::badge('Neutral') . Ui::badge('Info', 'blue') . Ui::badge('Success', 'green', true) . Ui::badge('Warning', 'orange', true) . Ui::badge('Purple', 'purple') . Ui::badge('Danger', 'red', true) . '</div>'
                . '<div class="ds-row">' . Ui::avatar(7, 'Alex Rivera', 'sm') . Ui::avatar(8, 'Sam Lee') . Ui::avatar(9, 'Jo Park', 'lg') . '<span class="ui-avatar-group">' . Ui::avatar(10, 'A B') . Ui::avatar(11, 'C D') . Ui::avatar(12, 'E F') . '</span></div>') ?>

            <?= Ui::card(['title' => 'Progress'], static function () use ($sampleDoughnut): void { ?>
                <div class="od-storage">
                    <?= Ui::ring(64, '64%', 'used', 'green') ?>
                    <div class="od-storage__details">
                        <?= Ui::progress(30, 100, ['label' => 'Example 30%']) ?>
                        <?= Ui::progress(84, 100, ['label' => 'Example 84% (warning)']) ?>
                        <?= Ui::progress(97, 100, ['label' => 'Example 97% (danger)', 'size' => 'sm']) ?>
                    </div>
                </div>
                <?= Ui::chart($sampleDoughnut, ['label' => 'Example doughnut chart', 'size' => 'sm']) ?>
            <?php }) ?>

            <?= Ui::card(['title' => 'Notifications'], '<div class="ds-section">'
                . '<div class="ui-alert ui-accent-blue">' . Ui::icon('info') . '<span>Informational alert for inline messages.</span></div>'
                . '<div class="ui-alert ui-accent-orange">' . Ui::icon('alert-triangle') . '<span>Warning alert with an orange accent.</span></div></div>') ?>

            <?= Ui::card(['title' => 'Loading and empty states'], Ui::skeleton('metric') . Ui::emptyState('Nothing here yet', 'Empty states explain what will appear and how to start.', [
                'icon' => 'inbox', 'action' => Ui::button('Create something', ['variant' => 'secondary', 'size' => 'sm', 'icon' => 'plus']),
            ])) ?>
        </div>
    </div>
</div>

<?= Ui::modal('ds-modal', 'Example modal', '<p>Modals use the native dialog element: Esc closes them, focus is trapped and the backdrop dims the page.</p>' . Ui::field('ds_modal_name', 'Project name', ['placeholder' => 'Untitled project']), [
    'footer' => Ui::button('Cancel', ['attrs' => ['data-ui-close' => true]]) . Ui::button('Create', ['variant' => 'primary', 'attrs' => ['data-ui-close' => true]]),
]) ?>
<?= Ui::modal('ds-drawer', 'Example drawer', Ui::skeleton('list', 4), [
    'drawer' => true,
    'footer' => Ui::button('Close', ['attrs' => ['data-ui-close' => true]]),
]) ?>
