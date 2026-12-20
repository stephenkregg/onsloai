<?php
/**
 * Website status, changes from Claude, and Update (builder.onsloai.com → www.onsloai.com).
 * Shown on System Overview and on Admin → Settings → Website.
 * Needs: $site, $publish, $isBuilder, $autoUpdate, $pinIsSet, $csrfToken; $siteReturn ('overview' | 'website').
 */
$lastUpdate = $site['last_update'];
?>
                <div class="system-overview-strip<?= $isBuilder ? ' has-three' : '' ?>">
                    <div class="system-overview-item">
                        <p class="eyebrow">WEBSITE</p>
                        <strong><span class="health-dot <?= $site['offline'] ? 'health-black' : 'health-dark-green' ?>"></span> <?= $site['offline'] ? 'Offline' : 'Online' ?></strong>
                        <span><?= $site['offline'] ? 'Since ' . e((string) $site['offline_since']) . ' UTC' : 'Everyone can use it' ?></span>
                        <form method="post" action="/admin/site-status" data-confirm="<?= $site['offline'] ? 'Turn the website back ON for everyone?' : 'Turn the website OFF? Visitors will see a back soon page.' ?>">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="return" value="<?= e($siteReturn ?? 'overview') ?>">
                            <input type="hidden" name="status" value="<?= $site['offline'] ? 'online' : 'offline' ?>">
                            <button class="button button-small <?= $site['offline'] ? '' : 'button-danger' ?>" type="submit"><?= $site['offline'] ? 'Go online' : 'Go offline' ?></button>
                        </form>
                    </div>
                    <?php if ($isBuilder): ?>
                        <div class="system-overview-item">
                            <p class="eyebrow">CHANGES FROM CLAUDE</p>
                            <?php if ($autoUpdate === null): ?>
                                <strong><span class="health-dot health-gray"></span> Not received yet</strong>
                                <span>Turns on with the cron job in cPanel</span>
                            <?php else: ?>
                                <?php $receivedAt = (int) strtotime($autoUpdate['at'] . ' UTC'); ?>
                                <strong><span class="health-dot <?= $autoUpdate['ok'] ? 'health-dark-green' : 'health-orange' ?>"></span> <?= $autoUpdate['ok'] ? 'Received' : 'Needs a look' ?> <time datetime="<?= e(gmdate('c', $receivedAt)) ?>"><?= e(date('M j, g:i A', $receivedAt)) ?></time></strong>
                                <span title="<?= e($autoUpdate['text']) ?>"><?= e($autoUpdate['text']) ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php
                    $pending = $publish !== null ? $publish['changed'] + $publish['added'] : 0;
                    $pendingMigrations = $publish !== null ? count($publish['migrations']) : 0;
                    $liveInfo = $publish !== null && is_array($publish['live_info']) && isset($publish['live_info']['deployed_at']) ? $publish['live_info'] : null;
                    $shownUpdate = $isBuilder ? $liveInfo : $lastUpdate;
                    $shownAt = $shownUpdate !== null ? (int) strtotime($shownUpdate['deployed_at'] . ' UTC') : null;
                    ?>
                    <div class="system-overview-item">
                        <p class="eyebrow"><?= $isBuilder ? 'LIVE SITE LAST UPDATED' : 'LAST UPDATED' ?></p>
                        <?php if ($shownAt !== null): ?>
                            <strong><time datetime="<?= e(gmdate('c', $shownAt)) ?>"><?= e(date('M j, Y g:i A', $shownAt)) ?></time></strong>
                            <?php $shownCommit = substr((string) ($shownUpdate['commit'] ?? ''), 0, 7); ?>
                            <span title="<?= e((string) ($shownUpdate['message'] ?? '')) ?>"><?= $shownCommit !== '' ? 'Version <code>' . e($shownCommit) . '</code>' . (isset($shownUpdate['message']) ? ' · ' : '') : '' ?><?= e((string) ($shownUpdate['message'] ?? '')) ?></span>
                        <?php else: ?>
                            <strong>Not recorded yet</strong>
                            <span>Shows after the next update</span>
                        <?php endif; ?>
                        <?php if ($isBuilder && $publish['enabled'] && $pinIsSet && $publish['database_error'] === null): ?>
                            <form method="post" action="/admin/publish" data-pin
                                  data-confirm="<?= e($pending > 0 || $pendingMigrations > 0 ? 'Update www.onsloai.com now?' . ($pendingMigrations > 0 ? ' ' . $pendingMigrations . ' database update' . ($pendingMigrations === 1 ? '' : 's') . ' will run first.' : '') . ($pending > 0 ? ' ' . $pending . ' changed file' . ($pending === 1 ? '' : 's') . ' will be copied.' : '') . ' Members will see the changes right away.' : 'The live site already matches this site. Update anyway?') ?>">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="return" value="<?= e($siteReturn ?? 'overview') ?>">
                                <button class="button button-small" type="submit">Update</button>
                            </form>
                        <?php elseif ($isBuilder): ?>
                            <button class="button button-small" type="button" disabled>Update</button>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($isBuilder): ?>
                    <div class="system-overview-update">
                        <?php if ($publish['error'] !== null): ?>
                            <span class="field-hint"><?= e($publish['error']) ?></span>
                        <?php elseif (!$pinIsSet): ?>
                            <span class="field-hint">Create your Admin PIN on the <a href="/admin/settings?tab=security">Security</a> tab first. Update asks for it.</span>
                        <?php elseif ($publish['database_error'] !== null): ?>
                            <span class="field-hint"><?= e($publish['database_error']) ?> Update won't run until this is fixed.</span>
                        <?php else: ?>
                            <?php if ($pending > 0): ?>
                                <?= App\View\Ui::badge($pending . ' file' . ($pending === 1 ? '' : 's') . ' to copy to www.onsloai.com', 'blue', true) ?>
                            <?php endif; ?>
                            <?php if ($pendingMigrations > 0): ?>
                                <?= App\View\Ui::badge($pendingMigrations . ' database update' . ($pendingMigrations === 1 ? '' : 's') . ' waiting', 'orange', true) ?>
                            <?php endif; ?>
                            <?php if ($pending === 0 && $pendingMigrations === 0): ?>
                                <?= App\View\Ui::badge('www.onsloai.com matches this site', 'green', true) ?>
                            <?php endif; ?>
                            <?php if ($publish['files'] !== [] || $publish['migrations'] !== []): ?>
                                <details class="system-overview-files">
                                    <summary>What Update will change</summary>
                                    <?php if ($publish['migrations'] !== []): ?>
                                        <p class="field-hint">Database updates (run first; a SQLite database is backed up): <?= e(implode(', ', array_map(static fn (string $m): string => preg_replace('/\.php$/', '', $m), $publish['migrations']))) ?></p>
                                    <?php endif; ?>
                                    <?php if ($publish['files'] !== []): ?>
                                        <ul>
                                            <?php foreach (array_slice($publish['files'], 0, 12) as $file): ?><li><code><?= e($file) ?></code></li><?php endforeach; ?>
                                            <?php if (count($publish['files']) > 12): ?><li>and <?= count($publish['files']) - 12 ?> more</li><?php endif; ?>
                                        </ul>
                                    <?php endif; ?>
                                </details>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($publish['backups'] !== [] && $pinIsSet): $last = $publish['backups'][0]; ?>
                            <form class="system-overview-rollback" method="post" action="/admin/publish/rollback" data-pin data-confirm="Put back the code of www.onsloai.com from before the update on <?= e($last['created']) ?> UTC? Database updates stay in place; they only add, so the previous code works with them.">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="return" value="<?= e($siteReturn ?? 'overview') ?>">
                                <button class="button button-small button-secondary" type="submit">Roll back</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

