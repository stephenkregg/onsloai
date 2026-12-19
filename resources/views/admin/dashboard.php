<section class="page-heading">
    <div>
        <p class="eyebrow">ONSLO AI ADMINISTRATION</p>
        <h1>Admin</h1>
        <p class="page-subtitle">Run the platform: health, members, support, money, and storage.</p>
    </div>
    <span class="plan-pill"><?= icon_svg('lock', 'nav-icon') ?> Super Admin</span>
</section>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>

<div class="admin-console">
    <div class="admin-console-body">
        <?php if ($section === 'overview' && $health !== null): ?>
            <?php if ($healthFixReport !== null): ?>
                <section class="admin-panel health-fix-report <?= $healthFixReport['fixed'] ? 'is-fixed' : 'needs-you' ?>" id="health-fix-report">
                    <div class="health-fix-report-head">
                        <span class="health-dot <?= $healthFixReport['fixed'] ? 'health-dark-green' : 'health-yellow' ?>"></span>
                        <div>
                            <p class="eyebrow"><?= $healthFixReport['fixed'] ? 'FIXED AUTOMATICALLY' : 'NEEDS YOU' ?></p>
                            <h2><?= e($healthFixReport['title']) ?></h2>
                        </div>
                        <a class="health-fix-close" href="/admin?section=overview" aria-label="Close">×</a>
                    </div>
                    <?php if ($healthFixReport['tried'] !== []): ?>
                        <p class="health-fix-tried"><strong>What ONSLO AI tried:</strong> <?= e(implode(' ', $healthFixReport['tried'])) ?></p>
                    <?php endif; ?>
                    <?php if ($healthFixReport['result'] !== ''): ?>
                        <p class="health-fix-result"><strong>Result:</strong> <?= e($healthFixReport['result']) ?></p>
                    <?php endif; ?>
                    <?php if ($healthFixReport['directions'] !== []): ?>
                        <h3>How to fix it <small>(steps by <?= e($healthFixReport['directions_by']) ?>)</small></h3>
                        <ol class="health-fix-steps">
                            <?php foreach ($healthFixReport['directions'] as $step): ?>
                                <li><?= e($step) ?></li>
                            <?php endforeach; ?>
                        </ol>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <?php
            $lastUpdate = $site['last_update'];
            $updatedAt = $lastUpdate !== null ? (int) strtotime($lastUpdate['deployed_at'] . ' UTC') : null;
            ?>
            <section class="admin-panel health-panel system-overview" id="website-status" aria-label="System overview">
                <div class="system-overview-head">
                    <span class="health-light health-<?= e($health['color']) ?>" role="img" aria-label="System health: <?= e($health['label']) ?>"></span>
                    <div class="system-overview-title">
                        <p class="eyebrow">SYSTEM HEALTH</p>
                        <h2><?= e($health['label']) ?></h2>
                        <p><?= e($health['summary']) ?></p>
                    </div>
                    <?php if ($health['issues'] !== []): ?>
                        <a class="button button-small health-fix-button" href="#health-issues"><?= e((string) count($health['issues'])) ?> to fix <span aria-hidden="true">↓</span></a>
                    <?php endif; ?>
                </div>

                <div class="system-overview-strip">
                    <div class="system-overview-item">
                        <p class="eyebrow">WEBSITE</p>
                        <strong><span class="health-dot <?= $site['offline'] ? 'health-black' : 'health-dark-green' ?>"></span> <?= $site['offline'] ? 'Offline' : 'Online' ?></strong>
                        <span><?= $site['offline'] ? 'Since ' . e((string) $site['offline_since']) . ' UTC' : 'Everyone can use it' ?></span>
                        <form method="post" action="/admin/site-status" data-confirm="<?= $site['offline'] ? 'Turn the website back ON for everyone?' : 'Turn the website OFF? Visitors will see a back soon page.' ?>">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="status" value="<?= $site['offline'] ? 'online' : 'offline' ?>">
                            <button class="button button-small <?= $site['offline'] ? '' : 'button-danger' ?>" type="submit"><?= $site['offline'] ? 'Go online' : 'Go offline' ?></button>
                        </form>
                    </div>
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
                        <span class="field-hint system-overview-auto">
                            <?php if ($autoUpdate === null): ?>
                                Automatic updates from GitHub: not set up yet (add the cron job).
                            <?php else: ?>
                                <span class="health-dot <?= $autoUpdate['ok'] ? 'health-dark-green' : 'health-orange' ?>"></span>
                                <span>Automatic update from GitHub, <time datetime="<?= e(gmdate('c', (int) strtotime($autoUpdate['at'] . ' UTC'))) ?>"><?= e(date('M j, g:i A', (int) strtotime($autoUpdate['at'] . ' UTC'))) ?></time>: <?= e($autoUpdate['text']) ?></span>
                            <?php endif; ?>
                        </span>
                        <?php if ($publish['backups'] !== [] && $pinIsSet): $last = $publish['backups'][0]; ?>
                            <form class="system-overview-rollback" method="post" action="/admin/publish/rollback" data-pin data-confirm="Put back the code of www.onsloai.com from before the update on <?= e($last['created']) ?> UTC? Database updates stay in place; they only add, so the previous code works with them.">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <button class="button button-small button-secondary" type="submit">Roll back</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ($health['issues'] !== []): ?>
                    <ul class="health-issues" id="health-issues">
                        <?php foreach ($health['issues'] as $issue): ?>
                            <?php $issueColor = App\Services\SystemHealthService::LEVELS[$issue['level']]['key']; ?>
                            <li>
                                <span class="health-dot health-<?= e($issueColor) ?>" aria-hidden="true"></span>
                                <div>
                                    <strong><?= e($issue['title']) ?></strong>
                                    <span><?= e($issue['detail']) ?></span>
                                </div>
                                <form class="health-fix-form" method="post" action="/admin/health/fix">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="issue" value="<?= e($issue['key']) ?>">
                                    <button class="health-fix" type="submit" data-busy-text="Fixing…">Fix</button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <details class="health-legend">
                    <summary>View Color Code Chart</summary>
                    <table class="color-code-chart">
                        <thead><tr><th>Color</th><th>Status</th><th>What it means</th></tr></thead>
                        <tbody>
                            <?php foreach ([
                                ['dark-green', 'Dark green', 'Healthy', 'Online and running properly.'],
                                ['light-green', 'Light green', 'Needs attention', 'Online, but Stripe or the Assistant isn\'t set up, or messages or support tickets have waited over 24 hours.'],
                                ['yellow', 'Yellow', 'Warning', 'Messages or tickets waiting over 48 hours, the website is slow, or the domain renews within 30 days.'],
                                ['orange', 'Orange', 'Serious', 'Messages or tickets waiting over 72 hours, or many more tickets than usual.'],
                                ['red', 'Red', 'Critical', 'Missing website files, database update needed, user storage down, critical errors, or the domain expires within 14 days.'],
                                ['black', 'Black', 'Offline', 'Website offline. Needs an outside uptime monitor, because a site can\'t report that it\'s down.'],
                            ] as [$colorKey, $colorName, $statusName, $meaning]): ?>
                                <tr class="<?= $health['color'] === $colorKey ? 'is-current' : '' ?>">
                                    <td><span class="color-swatch health-<?= e($colorKey) ?>" aria-hidden="true"></span><?= e($colorName) ?></td>
                                    <td><strong><?= e($statusName) ?></strong><?= $health['color'] === $colorKey ? ' <span class="color-now">Now</span>' : '' ?></td>
                                    <td><?= e($meaning) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
                <?php if (!$pinIsSet): ?>
                    <p class="field-hint">Update and Roll back ask for your Admin PIN. Create it on the <a href="/admin/settings?tab=security">Security</a> tab first.</p>
                <?php endif; ?>
            </section>

        <?php elseif ($section === 'members' && $members !== null): ?>
            <?php require __DIR__ . '/members.php'; ?>
        <?php elseif ($section === 'storage' && $usd !== null): ?>
            <?php require __DIR__ . '/storage.php'; ?>
        <?php elseif ($section === 'financial' && $financial !== null): ?>
            <?php require __DIR__ . '/financial.php'; ?>
        <?php elseif ($section === 'remote' && $remote !== null): ?>
            <?php require __DIR__ . '/remote.php'; ?>
        <?php elseif ($section === 'tickets' && $tickets !== null): ?>
            <?php require __DIR__ . '/tickets.php'; ?>
        <?php elseif ($section === 'console'): ?>
            <section class="admin-panel console-panel">
                <div class="console-head">
                    <div>
                        <p class="eyebrow">LIVE ACTIVITY</p>
                        <h2>Console</h2>
                        <p>Everything happening on the website, updating every few seconds. Message contents are never shown.</p>
                    </div>
                    <button class="button button-secondary" type="button" data-console-pause>Pause</button>
                </div>
                <div class="console-filters" data-console-filters>
                    <?php foreach ($consoleTypes as $typeKey => $typeLabel): ?>
                        <label class="console-filter console-type-<?= e($typeKey) ?>"><input type="checkbox" value="<?= e($typeKey) ?>" checked> <?= e($typeLabel) ?></label>
                    <?php endforeach; ?>
                </div>
                <div class="admin-term" data-console-feed data-console-since="<?= e(gmdate('Y-m-d H:i:s')) ?>" role="log" aria-live="polite">
                    <div class="term-line term-muted">Showing the last 24 hours. Times are UTC. Waiting for new activity…</div>
                    <?php foreach ($consoleEvents as $event): ?>
                        <div class="term-line" data-type="<?= e($event['type']) ?>"><span class="term-time"><?= e($event['time']) ?></span> <span class="term-tag console-type-<?= e($event['type']) ?>"><?= e(strtoupper($event['type'])) ?></span> <?= e($event['text']) ?></div>
                    <?php endforeach; ?>
                </div>
                <p class="field-hint" data-console-status>Live</p>
            </section>
            <section class="admin-panel console-panel">
                <p class="eyebrow">USING THE APP NOW</p>
                <h2>Online <span class="tab-count" data-online-count><?= e((string) count($consoleOnline)) ?></span></h2>
                <p class="field-hint">Members active in the last 5 minutes. Updates live.</p>
                <ul class="online-list" data-online-list>
                    <?php if ($consoleOnline === []): ?>
                        <li class="online-empty">Nobody else is using the app right now.</li>
                    <?php endif; ?>
                    <?php foreach ($consoleOnline as $person): ?>
                        <li>
                            <span class="health-dot health-dark-green"></span>
                            <a href="/admin?section=members&amp;id=<?= e((string) $person['id']) ?>"><?= e($person['name']) ?></a>
                            <code><?= e($person['user_id']) ?></code>
                            <?php if ($person['is_admin']): ?><span class="member-type member-type-admin">Admin</span><?php endif; ?>
                            <?php if ($person['is_demo']): ?><span class="demo-tag">demo</span><?php endif; ?>
                            <small>active <?= e($person['last_seen']) ?> UTC</small>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php elseif ($section === 'terminal'): ?>
            <section class="admin-panel console-panel">
                <div class="console-head">
                    <div>
                        <p class="eyebrow">WEBSITE COMMANDS</p>
                        <h2>Terminal</h2>
                        <p>Runs the website's own commands (the same as <code>php bin/console</code>). Asks for your Admin PIN once when you open it. For anything else, use Terminal in cPanel.</p>
                    </div>
                    <form method="post" action="/admin/terminal/clear">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <button class="button button-secondary" type="submit">Clear</button>
                    </form>
                </div>
                <?php if (!$terminalUnlocked && $pinIsSet): ?>
                    <form class="pin-form term-unlock" method="post" action="/admin/terminal/unlock">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <label for="terminal-pin">Enter your Admin PIN to open Terminal. You won't be asked again until you sign out.</label>
                        <input id="terminal-pin" type="password" name="pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required autofocus autocomplete="off" placeholder="PIN" aria-label="Admin PIN">
                        <button class="button" type="submit">Open Terminal</button>
                    </form>
                <?php elseif ($terminalUnlocked): ?>
                <div class="admin-term">
                    <div class="term-line term-muted">ONSLO AI terminal. Type help and press Enter.</div>
                    <?php foreach (array_reverse($terminalHistory) as $entry): ?>
                        <div class="term-line"><span class="term-prompt">admin@onsloai:~$</span> <?= e($entry['command']) ?></div>
                        <pre class="term-output<?= (int) $entry['code'] !== 0 ? ' term-error' : '' ?>"><?= e($entry['output']) ?></pre>
                    <?php endforeach; ?>
                    <form class="term-input-row" method="post" action="/admin/terminal/run" id="terminal-end">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <span class="term-prompt">admin@onsloai:~$</span>
                        <input class="term-input" type="text" name="command" autocomplete="off" spellcheck="false" autofocus aria-label="Command" placeholder="help">
                        <button class="term-run" type="submit">Run</button>
                    </form>
                </div>
                <?php endif; ?>
                <div class="term-commands">
                    <?php foreach ($terminalCommands as $commandName => [, $description]): ?>
                        <span><code><?= e($commandName) ?></code> <?= e($description) ?></span>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php if (!$pinIsSet): ?>
                <section class="admin-panel">
                    <div>
                        <p class="eyebrow">ADMIN PIN</p>
                        <h2>Create your 4-digit Admin PIN</h2>
                        <p>You'll type it before any major change. Only a scrambled copy is saved, so nobody can read it back.</p>
                    </div>
                    <form class="pin-form" method="post" action="/admin/pin">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="return" value="terminal">
                        <input type="password" name="new_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="PIN" aria-label="New PIN">
                        <input type="password" name="new_pin_confirm" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="Again" aria-label="New PIN again">
                        <button class="button" type="submit">Save PIN</button>
                    </form>
                </section>
            <?php endif; ?>
        <?php elseif ($section === 'settings'): ?>
            <section class="admin-panel">
                <div>
                    <p class="eyebrow">SETTINGS</p>
                    <h2>Admin settings</h2>
                    <p>Choose a group to manage.</p>
                </div>
            </section>
            <div class="admin-settings-links">
                <?php foreach ([
                    ['/admin/settings?tab=launch', 'API Keys', 'Claude, Stripe, Resend, and Cloudflare R2 keys', 'admin'],
                    ['/admin/settings?tab=plans', 'Payment & Plans', 'Membership prices, storage, and team seats', 'billing'],
                    ['/admin/settings?tab=demo-users', 'Demo Users', 'Add or remove test accounts', 'users'],
                    ['/admin/appzone', 'AppZone', 'App catalog and publishing', 'appzone'],
                ] as [$href, $label, $hint, $iconName]): ?>
                    <a class="admin-settings-link" href="<?= e($href) ?>">
                        <?= icon_tile($iconName) ?>
                        <span><strong><?= e($label) ?></strong><small><?= e($hint) ?></small></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <section class="admin-panel admin-coming-soon">
                <?= icon_tile($sections[$section][1]) ?>
                <div>
                    <p class="eyebrow">COMING NEXT</p>
                    <h2><?= e($sections[$section][0]) ?></h2>
                    <p>This section is being built in the next update.</p>
                </div>
            </section>
        <?php endif; ?>
    </div>
</div>
