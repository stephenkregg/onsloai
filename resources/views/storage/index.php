<?php
$gdIcons = require __DIR__ . '/../partials/icons.php';
$gdIcon = static fn (string $name, string $class = 'nav-icon'): string => '<svg class="' . $class . '" viewBox="0 0 24 24" aria-hidden="true">' . ($gdIcons[$name] ?? $gdIcons['app']) . '</svg>';
$folderSvg = '<svg class="gd-folder-svg" viewBox="0 0 48 40" aria-hidden="true"><path class="gd-folder-back" d="M4 4.5A3.5 3.5 0 0 1 7.5 1h11.2c1 0 1.9.4 2.6 1.1L24.6 5.4H40.5A3.5 3.5 0 0 1 44 8.9V35a3.5 3.5 0 0 1-3.5 3.5h-33A3.5 3.5 0 0 1 4 35z"/><path class="gd-folder-front" d="M4 12.5A3.5 3.5 0 0 1 7.5 9h33a3.5 3.5 0 0 1 3.5 3.5V35a3.5 3.5 0 0 1-3.5 3.5h-33A3.5 3.5 0 0 1 4 35z"/></svg>';
$driveId = (int) $drive['id'];
$trashFolder = \App\Services\StorageProvisioner::TRASH_FOLDER;
$defaultFolders = \App\Services\StorageProvisioner::DEFAULT_FOLDERS;
$currentAccess = $selectedFolder !== '' ? ($folderAccess[$selectedFolder] ?? []) : [];
$canUploadHere = $selectedFolder !== '' ? in_array('write', $currentAccess, true) && $selectedFolder !== $trashFolder : $canWriteDrive;
$uploadFolder = $selectedFolder !== '' && $selectedFolder !== $trashFolder ? $selectedFolder : 'Documents';
$folderOrder = array_flip($defaultFolders);
// Built-in folders first, then the member's own folders, and the Trash Bin always last.
$folderRank = static fn (string $name): int => $name === $trashFolder ? 2 : (isset($folderOrder[$name]) ? 0 : 1);
$folderSort = static fn (string $a, string $b): int => [$folderRank($a), $folderOrder[$a] ?? 0, strtolower($a)] <=> [$folderRank($b), $folderOrder[$b] ?? 0, strtolower($b)];
$byFolderOrder = $folderSort;
// Top-level folders (built-in ones first), and the folders inside the open folder.
$sortedFolders = \App\Support\FolderPath::children($folders, '');
usort($sortedFolders, $byFolderOrder);
$childFolders = $selectedFolder === '' ? $sortedFolders : \App\Support\FolderPath::children($folders, $selectedFolder);
if ($selectedFolder !== '') {
    usort($childFolders, static fn (string $a, string $b): int => strcasecmp($a, $b));
}
// Sidebar tree: each folder followed by the folders inside it, indented.
$treeFolders = [];
$addTree = static function (string $parent) use (&$addTree, &$treeFolders, $folders, $byFolderOrder): void {
    $children = \App\Support\FolderPath::children($folders, $parent);
    usort($children, $parent === '' ? $byFolderOrder : static fn (string $a, string $b): int => strcasecmp($a, $b));
    foreach ($children as $child) {
        $treeFolders[] = $child;
        $addTree($child);
    }
};
$addTree('');
$canHoldFolders = static fn (string $path): bool => !in_array(\App\Support\FolderPath::root($path), [$trashFolder, 'System'], true);
$newFolderParent = $selectedFolder !== '' && $canHoldFolders($selectedFolder) && in_array('write', $currentAccess, true) ? $selectedFolder : '';
$fileKind = static function (string $name): string {
    $type = \App\Http\Controllers\StorageController::previewType($name);
    if ($type !== null) {
        return $type[0];
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return match (true) {
        in_array($ext, ['doc', 'docx', 'txt', 'rtf', 'md', 'odt'], true) => 'doc',
        in_array($ext, ['xls', 'xlsx', 'csv', 'ods'], true) => 'sheet',
        in_array($ext, ['ppt', 'pptx', 'key', 'odp'], true) => 'slides',
        in_array($ext, ['zip', 'rar', '7z', 'gz', 'tar'], true) => 'zip',
        default => 'file',
    };
};
$kindLabel = ['image' => 'Image', 'audio' => 'Audio', 'video' => 'Video', 'pdf' => 'PDF document', 'doc' => 'Document', 'sheet' => 'Spreadsheet', 'slides' => 'Presentation', 'zip' => 'Archive', 'file' => 'File'];
$kindIcon = ['image' => 'image', 'audio' => 'music', 'video' => 'video', 'pdf' => 'pdf', 'doc' => 'file', 'sheet' => 'spreadsheets', 'slides' => 'pages', 'zip' => 'archive', 'file' => 'file'];
$formatSize = static function (int $bytes): string {
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    $units = ['KB', 'MB', 'GB'];
    $v = $bytes / 1024;
    $i = 0;
    while ($v >= 1024 && $i < 2) {
        $v /= 1024;
        $i++;
    }
    return number_format($v, $v >= 10 ? 0 : 1) . ' ' . $units[$i];
};
$formatDate = static fn (int $time): string => $time > 0 ? gmdate('M j, Y', $time) : '—';
$usedGb = (int) $account['used_bytes'] / 1073741824;
$quotaGb = (int) $account['quota_bytes'] / 1073741824;
$systemGb = \App\Services\StorageProvisioner::SYSTEM_FILES_BYTES / 1073741824;
$isFirstDrive = (int) ($drive['drive_number'] ?? 1) === 1;
$otherDrives = array_values(array_filter($drives, static fn (array $d): bool => (int) $d['id'] !== $driveId));
$views = ['list' => 'List', 'small' => 'Thumbnail', 'medium' => 'Medium', 'large' => 'Large', 'jumbo' => 'Jumbo'];
$fileEntries = array_values(array_filter($contents, static fn (array $entry): bool => $entry['type'] !== 'folder'));
?>
<section class="gd-page" data-gd-page data-drive-id="<?= $driveId ?>" data-folder="<?= e($selectedFolder) ?>" data-trash="<?= e($trashFolder) ?>"
         data-drive-title="<?= e($drive['title']) ?>" data-owner="<?= e(trim((string) ($drive['owner_first_name'] ?? '') . ' ' . (string) ($drive['owner_last_name'] ?? ''))) ?>"
         data-can-write="<?= $canWriteDrive ? '1' : '0' ?>" data-can-manage="<?= $canManageDrive ? '1' : '0' ?>" data-csrf="<?= e($csrfToken) ?>">
    <div class="gd-layout">
        <div class="pane-resizer gd-side-resizer" data-pane-resizer data-pane-key="storage-side" data-pane-property="--gd-side-width" data-pane-side="left"
             data-pane-default="264" data-pane-min="210" data-pane-max="480" data-pane-main-min="420" data-pane-offset="0"
             role="separator" aria-orientation="vertical" aria-label="Resize the Storage window" tabindex="0" title="Drag to resize. Double-click to reset."></div>
        <aside class="gd-side" aria-label="Storage">
            <header class="gd-side-head">
                <button class="gd-side-close" type="button" data-gd-side-close aria-label="Close the Storage window" title="Close window"><?= $gdIcon('close') ?></button>
                <span class="gd-side-icon"><?= $gdIcon('storage') ?></span>
                <h1>Storage</h1>
            </header>

            <nav class="gd-tree" aria-label="Drives and folders">
                <div class="gd-tree-drive-row">
                    <button class="gd-tree-toggle" type="button" data-gd-tree-toggle data-drive-key="<?= $driveId ?>" aria-expanded="true" aria-controls="gd-tree-folders" aria-label="Show or hide folders">▾</button>
                    <div class="gd-drive-pill<?= $selectedFolder === '' ? ' is-active' : '' ?>">
                        <a class="gd-tree-drive is-open<?= $selectedFolder === '' ? ' is-active' : '' ?>" href="/storage?drive_id=<?= $driveId ?>#gd-big" data-gd-drop-root
                           <?= $isDriveOwner ? 'data-gd-drive-rename title="Double-click to rename this drive"' : '' ?>>
                            <span class="gd-drive-badge"><?= $gdIcon('drive') ?></span>
                            <span class="gd-tree-drive-text"><strong><?= e($drive['title']) ?></strong><small><?= e($driveLabel) ?></small></span>
                        </a>
                        <?php if ($isDriveOwner): ?>
                            <div class="gd-drive-tools">
                                <?php if ($canSplitDrives): ?>
                                    <button type="button" class="gd-drive-tool" data-gd-open-dialog="split" title="Split Drive" aria-label="Split Drive"><?= $gdIcon('cut') ?></button>
                                    <button type="button" class="gd-drive-tool" data-gd-open-dialog="duplicate" title="Duplicate Drive" aria-label="Duplicate Drive"><?= $gdIcon('copy') ?></button>
                                <?php endif; ?>
                                <button type="button" class="gd-drive-tool" data-gd-open-dialog="settings" title="Settings" aria-label="Drive settings"><?= $gdIcon('gear') ?></button>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="gd-tree-folders" id="gd-tree-folders" data-gd-tree-folders>
                    <?php foreach ($treeFolders as $folder): ?>
                        <?php $depth = \App\Support\FolderPath::depth($folder); ?>
                        <a class="gd-tree-link gd-tree-depth-<?= min($depth, 8) ?><?= $selectedFolder === $folder ? ' is-active' : '' ?><?= $folder === $trashFolder ? ' is-trash' : '' ?>"
                           href="/storage?folder=<?= rawurlencode($folder) ?>&amp;drive_id=<?= $driveId ?>#gd-big"
                           data-gd-item="folder" data-name="<?= e($folder) ?>" data-leaf="<?= e(\App\Support\FolderPath::name($folder)) ?>" data-default="<?= in_array($folder, $defaultFolders, true) ? '1' : '0' ?>"
                           data-perms="<?= e(implode(',', $folderAccess[$folder] ?? [])) ?>" data-holds="<?= $canHoldFolders($folder) ? '1' : '0' ?>" data-gd-drop>
                            <span class="gd-tree-icon"><?= $folder === $trashFolder ? $gdIcon('trash') : $folderSvg ?></span><span class="gd-tree-name"><?= e(\App\Support\FolderPath::name($folder)) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php foreach ($otherDrives as $otherDrive): ?>
                    <?php
                    $otherId = (int) $otherDrive['id'];
                    $otherFolders = \App\Support\FolderPath::children($otherDriveFolders[$otherId] ?? [], '');
                    usort($otherFolders, $folderSort);
                    ?>
                    <div class="gd-tree-drive-row">
                        <button class="gd-tree-toggle" type="button" data-gd-tree-toggle data-drive-key="<?= $otherId ?>" aria-expanded="true" aria-controls="gd-tree-folders-<?= $otherId ?>" aria-label="Show or hide folders">▾</button>
                        <div class="gd-drive-pill">
                            <a class="gd-tree-drive" href="/storage?drive_id=<?= $otherId ?>#gd-big">
                                <span class="gd-drive-badge"><?= $gdIcon('drive') ?></span>
                                <span class="gd-tree-drive-text"><strong><?= e($otherDrive['title']) ?></strong><small><?= e($otherDrive['drive_identifier']) ?></small></span>
                            </a>
                        </div>
                    </div>
                    <div class="gd-tree-folders" id="gd-tree-folders-<?= $otherId ?>" data-gd-tree-folders>
                        <?php foreach ($otherFolders as $folder): ?>
                            <a class="gd-tree-link<?= $folder === $trashFolder ? ' is-trash' : '' ?>" href="/storage?folder=<?= rawurlencode($folder) ?>&amp;drive_id=<?= $otherId ?>#gd-big">
                                <span class="gd-tree-icon"><?= $folder === $trashFolder ? $gdIcon('trash') : $folderSvg ?></span><span class="gd-tree-name"><?= e($folder) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </nav>

            <div class="gd-quota">
                <p class="gd-quota-title"><?= $gdIcon('storage') ?> Available Storage</p>
                <progress class="meter <?= $storagePercent >= 92 ? 'meter-danger' : ($storagePercent >= 80 ? 'meter-warning' : '') ?>" max="100" value="<?= $storagePercent ?>" aria-label="Storage used"></progress>
                <p class="storage-drive-usage"><strong><?= number_format($usedGb, 2) ?> GB</strong> of <?= number_format($quotaGb, 2) ?> GB used</p>
                <p class="gd-quota-free"><?= number_format(max(0, $quotaGb - $usedGb), 2) ?> GB available</p>
                <a class="gd-quota-link" href="/billing">Get More Storage</a>
            </div>


        </aside>

        <div class="gd-main" id="gd-big">
            <?php if ($flashMessage !== null): ?>
                <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
            <?php endif; ?>

            <div class="gd-toolbar">
                <button class="gd-tool gd-side-open" type="button" data-gd-side-open title="Show Storage window" aria-label="Show the Storage window" hidden><?= $gdIcon('sidebar') ?><span>Show Storage window</span></button>
                <?php if ($canWriteDrive): ?>
                    <button class="gd-tool" type="button" data-gd-new-folder title="New Folder"><svg class="gd-new-folder-icon" viewBox="0 0 28 24" aria-hidden="true"><path fill="#f6b21b" d="M2 4.5A2.5 2.5 0 0 1 4.5 2h5.2c.7 0 1.3.3 1.8.8L13 4.3h8.5A2.5 2.5 0 0 1 24 6.8v11.7a2.5 2.5 0 0 1-2.5 2.5h-17A2.5 2.5 0 0 1 2 18.5z"/><path fill="#fcc934" d="M2 8.5A2.5 2.5 0 0 1 4.5 6h17A2.5 2.5 0 0 1 24 8.5v10a2.5 2.5 0 0 1-2.5 2.5h-17A2.5 2.5 0 0 1 2 18.5z"/><circle cx="21.5" cy="17.5" r="5.5" fill="#16a34a" stroke="#fff" stroke-width="1.5"/><path d="M21.5 14.8v5.4M18.8 17.5h5.4" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/></svg><span>New Folder</span></button>
                <?php endif; ?>
                <?php if ($canUploadHere): ?>
                    <form class="gd-upload-form" method="post" action="/storage/upload" enctype="multipart/form-data">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="drive_id" value="<?= $driveId ?>">
                        <input type="hidden" name="folder" value="<?= e($uploadFolder) ?>">
                        <input class="storage-upload-input" id="storage-upload-action" type="file" name="upload" required data-storage-auto-upload>
                        <label class="gd-tool" for="storage-upload-action" title="Upload to <?= e($uploadFolder) ?>"><?= $gdIcon('upload') ?><span>Upload</span></label>
                    </form>
                <?php endif; ?>
                <form class="gd-search" method="get" action="/storage" role="search" data-gd-search-form>
                    <input type="hidden" name="drive_id" value="<?= $driveId ?>">
                    <?php if ($selectedFolder !== ''): ?><input type="hidden" name="folder" value="<?= e($selectedFolder) ?>"><?php endif; ?>
                    <?= $gdIcon('search') ?>
                    <label class="visually-hidden" for="storage-search">Search</label>
                    <input id="storage-search" type="search" name="q" value="<?= e($searchQuery) ?>" placeholder="<?= $selectedFolder !== '' ? 'Search in ' . e($selectedFolder) : 'Search folders' ?>" data-gd-search>
                </form>
                <a class="gd-refresh-button" href="/storage?drive_id=<?= $driveId ?><?= $selectedFolder !== '' ? '&amp;folder=' . rawurlencode($selectedFolder) : '' ?>#gd-big" title="Refresh" aria-label="Refresh" data-gd-refresh><?= $gdIcon('refresh') ?></a>
                <?php if (in_array($trashFolder, $folders, true)): ?>
                    <a class="gd-trash-button<?= $selectedFolder === $trashFolder ? ' is-active' : '' ?>" href="/storage?folder=<?= rawurlencode($trashFolder) ?>&amp;drive_id=<?= $driveId ?>#gd-big"
                       title="Trash Bin (drag files here to delete)" aria-label="Open the Trash Bin"
                       data-gd-item="folder" data-name="<?= e($trashFolder) ?>" data-default="1" data-perms="<?= e(implode(',', $folderAccess[$trashFolder] ?? [])) ?>" data-gd-drop><?= $gdIcon('trash') ?></a>
                <?php endif; ?>
                <div class="gd-views" role="group" aria-label="View">
                    <?php foreach ($views as $viewKey => $viewName): ?>
                        <button type="button" class="gd-view-button<?= $storageView === $viewKey ? ' is-active' : '' ?>" data-gd-view="<?= $viewKey ?>"
                                aria-pressed="<?= $storageView === $viewKey ? 'true' : 'false' ?>" title="<?= e($viewName) ?> view" aria-label="<?= e($viewName) ?> view"><?= $gdIcon('view-' . $viewKey) ?></button>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="gd-card" data-gd-card>
                <div class="gd-card-head">
                    <nav class="gd-breadcrumb" aria-label="Location">
                        <a href="/storage?drive_id=<?= $driveId ?>" data-gd-drop-root><?= e($drive['title']) ?></a>
                        <?php if ($selectedFolder !== ''): ?>
                            <?php $crumbs = explode('/', $selectedFolder); $crumbPath = ''; ?>
                            <?php foreach ($crumbs as $index => $crumb): ?>
                                <?php $crumbPath = \App\Support\FolderPath::join($crumbPath, $crumb); ?>
                                <span aria-hidden="true">›</span>
                                <?php if ($index === count($crumbs) - 1): ?>
                                    <strong><?= e($crumb) ?></strong>
                                <?php else: ?>
                                    <a href="/storage?folder=<?= rawurlencode($crumbPath) ?>&amp;drive_id=<?= $driveId ?>" data-gd-drop data-gd-crumb data-name="<?= e($crumbPath) ?>" data-holds="<?= $canHoldFolders($crumbPath) ? '1' : '0' ?>"><?= e($crumb) ?></a>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </nav>
                    <?php if ($selectedFolder === $trashFolder && $fileEntries !== [] && in_array('delete', $currentAccess, true)): ?>
                        <button class="gd-empty-trash" type="button" data-gd-empty-trash><?= $gdIcon('trash') ?>Empty Trash Bin</button>
                    <?php endif; ?>
                </div>
                <?php if ($selectedFolder === $trashFolder): ?>
                    <p class="gd-trash-note">Items in the Trash Bin still use storage. Deleting them here removes them forever.</p>
                <?php endif; ?>

                <div class="gd-list-head" aria-hidden="true"><span>Name</span><span>Created</span><span>Modified</span><span>Size</span><span></span></div>
                <div class="gd-items" data-gd-items data-view="<?= e($storageView) ?>">
                    <?php foreach ($childFolders as $folder): ?>
                            <?php
                            $isTrash = $folder === $trashFolder;
                            $stats = $folderStats[$folder] ?? null;
                            ?>
                            <div class="gd-item gd-item-folder<?= $isTrash ? ' is-trash' : '' ?>" tabindex="0" draggable="true"
                                 data-gd-item="folder" data-name="<?= e($folder) ?>" data-leaf="<?= e(\App\Support\FolderPath::name($folder)) ?>" data-holds="<?= $canHoldFolders($folder) ? '1' : '0' ?>" data-default="<?= in_array($folder, $defaultFolders, true) ? '1' : '0' ?>"
                                 data-perms="<?= e(implode(',', $folderAccess[$folder] ?? [])) ?>" data-href="/storage?folder=<?= rawurlencode($folder) ?>&amp;drive_id=<?= $driveId ?>" data-gd-drop>
                                <a class="gd-item-main" href="/storage?folder=<?= rawurlencode($folder) ?>&amp;drive_id=<?= $driveId ?>" draggable="false">
                                    <span class="gd-thumb gd-thumb-folder">
                                        <?php if ($isTrash): ?>
                                            <span class="gd-trash-art"><?= $gdIcon('trash') ?></span>
                                        <?php else: ?>
                                            <?= $folderSvg ?>
                                        <?php endif; ?>
                                    </span>
                                    <span class="gd-item-name"><?= e($isTrash ? 'Trash' : \App\Support\FolderPath::name($folder)) ?></span>
                                </a>
                                <span class="gd-col"><?= e($formatDate($folderDates[$folder] ?? 0)) ?></span>
                                <span class="gd-col"><?= e($formatDate((int) ($stats['modified'] ?? ($folderDates[$folder] ?? 0)))) ?></span>
                                <span class="gd-col"><?= $stats !== null ? e($formatSize((int) $stats['bytes']) . ' · ' . (int) $stats['items'] . ' item' . ((int) $stats['items'] === 1 ? '' : 's')) : '—' ?></span>
                                <button class="gd-more" type="button" data-gd-more aria-label="More actions for <?= e(\App\Support\FolderPath::name($folder)) ?>" title="More actions">⋮</button>
                            </div>
                    <?php endforeach; ?>
                    <?php if ($selectedFolder !== ''): ?>
                        <?php foreach ($fileEntries as $entry): ?>
                            <?php
                            $kind = $fileKind($entry['name']);
                            $query = 'folder=' . rawurlencode($selectedFolder) . '&drive_id=' . $driveId . '&file=' . rawurlencode($entry['name']);
                            $viewUrl = in_array($kind, ['image', 'audio', 'video', 'pdf'], true) ? '/storage/view?' . $query : '';
                            $downloadUrl = in_array('download', $currentAccess, true) ? '/storage/download?' . $query : '';
                            $ext = strtoupper(pathinfo($entry['name'], PATHINFO_EXTENSION) ?: 'FILE');
                            ?>
                            <div class="gd-item gd-item-file gd-kind-<?= e($kind) ?>" tabindex="0" draggable="true"
                                 data-gd-item="file" data-name="<?= e($entry['name']) ?>" data-kind="<?= e($kind) ?>" data-type="<?= e($kindLabel[$kind]) ?>"
                                 data-size="<?= e($formatSize((int) $entry['size'])) ?>" data-date="<?= e(gmdate('M j, Y g:i A', (int) $entry['modified_at'])) ?> UTC"
                                 data-view="<?= e($viewUrl) ?>" data-download="<?= e($downloadUrl) ?>" data-perms="<?= e(implode(',', $currentAccess)) ?>">
                                <button class="gd-item-main" type="button" data-gd-open aria-label="Open <?= e($entry['name']) ?>">
                                    <span class="gd-thumb">
                                        <?php if ($kind === 'image'): ?>
                                            <img src="<?= e($viewUrl) ?>" alt="" loading="lazy" decoding="async" draggable="false">
                                        <?php else: ?>
                                            <span class="gd-thumb-icon"><?= $gdIcon($kindIcon[$kind]) ?><span class="gd-ext"><?= e($ext) ?></span></span>
                                        <?php endif; ?>
                                        <?php if (in_array($kind, ['audio', 'video'], true)): ?><span class="gd-play-badge"><?= $gdIcon('play') ?></span><?php endif; ?>
                                    </span>
                                    <span class="gd-item-name storage-item-name" title="<?= e($entry['name']) ?>"><?= e($entry['name']) ?></span>
                                </button>
                                <span class="gd-col"><?= e($formatDate((int) $entry['modified_at'])) ?></span>
                                <span class="gd-col"><?= e($formatDate((int) $entry['modified_at'])) ?></span>
                                <span class="gd-col"><?= e($formatSize((int) $entry['size'])) ?></span>
                                <button class="gd-more" type="button" data-gd-more aria-label="More actions for <?= e($entry['name']) ?>" title="More actions">⋮</button>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <?php if ($selectedFolder !== '' && $fileEntries === [] && $childFolders === []): ?>
                    <div class="gd-empty-box">
                        <span class="gd-thumb-folder gd-empty-folder"><?= $selectedFolder === $trashFolder ? $gdIcon('trash') : $folderSvg ?></span>
                        <p><?= $searchQuery !== '' ? 'No files match "' . e($searchQuery) . '".' : ($selectedFolder === $trashFolder ? 'The Trash Bin is empty.' : 'This folder is empty. Drop files or folders here, or use Upload or New Folder.') ?></p>
                    </div>
                <?php endif; ?>
                <p class="gd-empty-box" data-gd-no-match hidden>No folders match your search.</p>
            </div>



            <?php if ($isDriveOwner): ?>
                <form method="post" action="/storage/drives/rename" hidden data-gd-drive-rename-form>
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="drive_id" value="<?= $driveId ?>">
                    <input type="hidden" name="title" value="<?= e($drive['title']) ?>">
                </form>
            <?php endif; ?>
        </div>
    </div>

    <!-- Right-click menu -->
    <div class="gd-menu" role="menu" hidden data-gd-menu>
        <button type="button" role="menuitem" data-gd-act="open"><?= $gdIcon('external') ?>Open</button>
        <button type="button" role="menuitem" data-gd-act="download"><?= $gdIcon('download') ?>Download</button>
        <hr data-gd-sep="open">
        <button type="button" role="menuitem" data-gd-act="cut"><?= $gdIcon('cut') ?>Cut<kbd>Ctrl+X</kbd></button>
        <button type="button" role="menuitem" data-gd-act="copy"><?= $gdIcon('copy') ?>Copy<kbd>Ctrl+C</kbd></button>
        <button type="button" role="menuitem" data-gd-act="paste"><?= $gdIcon('paste') ?><span data-gd-paste-label>Paste</span><small data-gd-paste-name></small></button>
        <button type="button" role="menuitem" data-gd-act="duplicate"><?= $gdIcon('duplicate') ?>Duplicate</button>
        <hr>
        <button type="button" role="menuitem" data-gd-act="newfolder"><?= $gdIcon('folder-plus') ?>New Folder</button>
        <button type="button" role="menuitem" data-gd-act="rename"><?= $gdIcon('pencil') ?>Rename</button>
        <button type="button" role="menuitem" data-gd-act="delete" class="is-danger"><?= $gdIcon('trash') ?><span data-gd-delete-label>Delete</span></button>
        <button type="button" role="menuitem" data-gd-act="emptytrash" class="is-danger"><?= $gdIcon('trash') ?>Empty Trash</button>
        <hr data-gd-sep="props">
        <button type="button" role="menuitem" data-gd-act="properties"><?= $gdIcon('info') ?>Properties</button>
    </div>

    <form method="post" action="/storage/folders/action" hidden data-gd-action-form>
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="drive_id" value="<?= $driveId ?>">
        <input type="hidden" name="op" value="">
        <input type="hidden" name="folder" value="">
        <input type="hidden" name="file" value="">
        <input type="hidden" name="new_name" value="">
        <input type="hidden" name="target_folder" value="">
        <input type="hidden" name="mode" value="">
        <input type="hidden" name="source_drive_id" value="">
        <input type="hidden" name="source_folder" value="">
    </form>
    <form method="post" action="/storage/folders" hidden data-gd-new-folder-form data-parent-name="<?= e($newFolderParent !== '' ? \App\Support\FolderPath::name($newFolderParent) : '') ?>">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="drive_id" value="<?= $driveId ?>">
        <input type="hidden" name="parent" value="<?= e($newFolderParent) ?>">
        <input type="hidden" name="name" value="">
    </form>

    <dialog class="gd-dialog" data-gd-name-dialog aria-labelledby="gd-name-title">
        <form method="dialog" class="gd-dialog-body">
            <h2 id="gd-name-title" data-gd-name-title>Rename</h2>
            <label class="visually-hidden" for="gd-name-input">Name</label>
            <input id="gd-name-input" type="text" maxlength="255" required data-gd-name-input>
            <p class="gd-dialog-note" data-gd-name-note></p>
            <div class="gd-dialog-actions">
                <button class="button button-small button-secondary" value="cancel" formnovalidate>Cancel</button>
                <button class="button button-small" value="ok">OK</button>
            </div>
        </form>
    </dialog>

    <dialog class="gd-dialog" data-gd-confirm-dialog aria-labelledby="gd-confirm-title">
        <form method="dialog" class="gd-dialog-body">
            <h2 id="gd-confirm-title" data-gd-confirm-title>Delete?</h2>
            <p data-gd-confirm-text></p>
            <div class="gd-dialog-actions">
                <button class="button button-small button-secondary" value="cancel">Cancel</button>
                <button class="button button-small button-danger" value="ok" data-gd-confirm-ok>Delete</button>
            </div>
        </form>
    </dialog>

    <dialog class="gd-dialog gd-props" data-gd-props-dialog aria-labelledby="gd-props-title">
        <div class="gd-dialog-body">
            <div class="gd-props-head">
                <span class="gd-props-icon" data-gd-props-icon></span>
                <h2 id="gd-props-title" data-gd-props-name>Properties</h2>
                <button class="gd-icon-button" type="button" data-gd-close aria-label="Close"><?= $gdIcon('close') ?></button>
            </div>
            <div class="gd-tabs" role="tablist">
                <button type="button" role="tab" class="is-active" aria-selected="true" data-gd-tab="about">About</button>
                <button type="button" role="tab" aria-selected="false" data-gd-tab="access">Team Access</button>
            </div>
            <div class="gd-tab-panel" data-gd-panel="about">
                <dl class="gd-about" data-gd-about></dl>
            </div>
            <div class="gd-tab-panel" data-gd-panel="access" hidden>
                <form method="post" action="/storage/folders/permissions" data-gd-access-form>
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="drive_id" value="<?= $driveId ?>">
                    <input type="hidden" name="folder" value="" data-gd-access-folder>
                    <div class="gd-access-wrap" data-gd-access></div>
                    <div class="gd-dialog-actions" data-gd-access-actions hidden>
                        <button class="button button-small button-secondary" type="button" data-gd-close>Cancel</button>
                        <button class="button button-small" type="submit">Save team access</button>
                    </div>
                </form>
            </div>
        </div>
    </dialog>

<?php $driveFreeGb = max(0, intdiv((int) $drive['quota_bytes'] - (int) $drive['used_bytes'], 1073741824)); ?>
    <?php if ($isDriveOwner && $canSplitDrives): ?>
        <dialog class="gd-dialog" data-gd-dialog="split" aria-labelledby="gd-split-title">
            <form method="post" action="/storage/drives" class="gd-dialog-body">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="drive_id" value="<?= $driveId ?>">
                <h2 id="gd-split-title">Split Drive</h2>
                <p>Make a new drive from <?= e($drive['title']) ?>'s free space. You have <strong><?= $driveFreeGb ?> GB</strong> free to split off.</p>
                <label class="gd-dialog-field">How many GB for the new drive?
                    <input type="number" name="size_gb" min="1" max="<?= max(1, $driveFreeGb) ?>" step="1" value="<?= min(10, max(1, $driveFreeGb)) ?>" required>
                </label>
                <div class="gd-dialog-actions">
                    <button class="button button-small button-secondary" type="button" data-gd-close-dialog>Cancel</button>
                    <button class="button button-small" type="submit"<?= $driveFreeGb < 1 ? ' disabled' : '' ?>>Split Drive</button>
                </div>
            </form>
        </dialog>
        <dialog class="gd-dialog" data-gd-dialog="duplicate" aria-labelledby="gd-dup-title">
            <form method="post" action="/storage/drives/duplicate" class="gd-dialog-body">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="drive_id" value="<?= $driveId ?>">
                <h2 id="gd-dup-title">Duplicate Drive</h2>
                <p>Make a new drive, "Copy of <?= e($drive['title']) ?>", with a copy of every folder and file. Its space comes from this drive's free space (<strong><?= $driveFreeGb ?> GB</strong> free), and the copied files count toward your storage.</p>
                <label class="gd-dialog-field">Size of the copy in GB (at least as big as your files)
                    <input type="number" name="size_gb" min="1" max="<?= max(1, $driveFreeGb) ?>" step="1" value="<?= min(10, max(1, $driveFreeGb)) ?>" required>
                </label>
                <div class="gd-dialog-actions">
                    <button class="button button-small button-secondary" type="button" data-gd-close-dialog>Cancel</button>
                    <button class="button button-small" type="submit"<?= $driveFreeGb < 1 ? ' disabled' : '' ?>>Duplicate Drive</button>
                </div>
            </form>
        </dialog>
    <?php endif; ?>
    <?php if ($isDriveOwner): ?>
        <dialog class="gd-dialog gd-props" data-gd-dialog="settings" aria-labelledby="gd-settings-title">
            <div class="gd-dialog-body">
                <div class="gd-props-head">
                    <span class="gd-props-icon"><?= $gdIcon('drive') ?></span>
                    <h2 id="gd-settings-title"><?= e($drive['title']) ?> settings</h2>
                    <button class="gd-icon-button" type="button" data-gd-close-dialog aria-label="Close"><?= $gdIcon('close') ?></button>
                </div>
                <div class="gd-tabs" role="tablist">
                    <button type="button" role="tab" class="is-active" aria-selected="true" data-gd-settings-tab="about">About</button>
                    <button type="button" role="tab" aria-selected="false" data-gd-settings-tab="access">Team Access</button>
                </div>
                <div class="gd-tab-panel" data-gd-settings-panel="about">
                    <dl class="gd-about">
                        <div><dt>Name</dt><dd><?= e($drive['title']) ?> <small class="gd-muted">(double-click it to rename)</small></dd></div>
                        <div><dt>Drive ID</dt><dd><?= e($driveLabel) ?></dd></div>
                        <div><dt>Owner</dt><dd><?= e(trim((string) ($drive['owner_first_name'] ?? '') . ' ' . (string) ($drive['owner_last_name'] ?? ''))) ?></dd></div>
                        <div><dt>Size</dt><dd><?= number_format($quotaGb, 2) ?> GB</dd></div>
                        <div><dt>Used</dt><dd><?= number_format($usedGb, 2) ?> GB (<?= $storagePercent ?>%)</dd></div>
                        <div><dt>Available</dt><dd><?= number_format(max(0, $quotaGb - $usedGb), 2) ?> GB</dd></div>
                        <div><dt>Folders</dt><dd><?= count($folders) ?></dd></div>
                        <div><dt>Created</dt><dd><?= e(gmdate('M j, Y', (int) strtotime((string) ($drive['created_at'] ?? 'now') . ' UTC'))) ?></dd></div>
                    </dl>
                </div>
                <div class="gd-tab-panel" data-gd-settings-panel="access" hidden>
                    <?php if ($canManageDrive && $teamAccess !== []): ?>
                        <p class="gd-access-note">Choose who on your team can open this whole drive. Fine-tune each folder in its Properties → Team Access.</p>
                        <div class="team-member-list gd-drive-access-list">
                            <?php foreach ($teamAccess as $memberAccess): ?>
                                <form class="team-member-row" method="post" action="/storage/drives/access">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="drive_id" value="<?= $driveId ?>">
                                    <input type="hidden" name="member_id" value="<?= (int) $memberAccess['id'] ?>">
                                    <div class="team-member-details">
                                        <strong><?= e($memberAccess['name']) ?></strong>
                                        <span><?= e($memberAccess['email']) ?></span>
                                    </div>
                                    <label>
                                        <span class="visually-hidden">Drive permission for <?= e($memberAccess['name']) ?></span>
                                        <select name="permission">
                                            <option value="none" <?= $memberAccess['permission'] === 'none' ? 'selected' : '' ?>>No access</option>
                                            <option value="read" <?= $memberAccess['permission'] === 'read' ? 'selected' : '' ?>>Read only</option>
                                            <option value="write" <?= $memberAccess['permission'] === 'write' ? 'selected' : '' ?>>Can edit</option>
                                        </select>
                                    </label>
                                    <button class="button button-small button-secondary" type="submit">Save</button>
                                </form>
                            <?php endforeach; ?>
                        </div>
                    <?php elseif ($canManageDrive): ?>
                        <p class="gd-access-note">You have no team members yet. Invite people from Team, then choose who can open this drive.</p>
                    <?php else: ?>
                        <p class="gd-access-note">Team Access is available to Host members with a team.</p>
                    <?php endif; ?>
                </div>
            </div>
        </dialog>
    <?php endif; ?>

    <dialog class="gd-viewer" data-gd-viewer aria-label="File preview">
        <div class="gd-viewer-bar">
            <span class="gd-viewer-title"><strong data-gd-viewer-name></strong><small data-gd-viewer-meta></small></span>
            <a class="gd-viewer-button" href="#" target="_blank" rel="noopener" data-gd-viewer-tab hidden><?= $gdIcon('external') ?><span>Open in new tab</span></a>
            <a class="gd-viewer-button" href="#" data-gd-viewer-download hidden><?= $gdIcon('download') ?><span>Download</span></a>
            <button class="gd-viewer-button gd-viewer-close" type="button" data-gd-viewer-close aria-label="Close preview"><?= $gdIcon('close') ?></button>
        </div>
        <div class="gd-viewer-stage" data-gd-viewer-stage></div>
    </dialog>

    <div class="gd-toast" role="status" aria-live="polite" hidden data-gd-toast></div>
</section>

<script src="/assets/js/storage.js?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/public/assets/js/storage.js') ?>" defer></script>
