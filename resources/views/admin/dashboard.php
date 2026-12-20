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
            <div class="admin-overview-grid">
            <section class="admin-panel health-panel">
                <div class="health-light-wrap">
                    <span class="health-light health-<?= e($health['color']) ?>" role="img" aria-label="System health: <?= e($health['label']) ?>"></span>
                    <div>
                        <p class="eyebrow">SYSTEM HEALTH</p>
                        <h2><?= e($health['label']) ?></h2>
                        <p><?= e($health['summary']) ?></p>
                        <?php if ($health['issues'] !== []): ?>
                            <a class="button button-small health-fix-button" href="#health-issues"><?= e((string) count($health['issues'])) ?> to fix <span aria-hidden="true">↓</span></a>
                        <?php endif; ?>
                    </div>
                </div>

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
                                <form class="health-fix-form" method="post" action="/admin/health/fix"<?= App\Services\HealthFixService::needsPin($issue['key']) ? ' data-pin data-confirm="Let ONSLO AI try to fix: ' . e($issue['title']) . '?"' : '' ?>>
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
            </section>

            <section class="admin-panel site-panel" id="website-status">
                <div class="site-panel-row">
                    <div>
                        <p class="eyebrow">WEBSITE</p>
                        <h2><span class="health-dot <?= $site['offline'] ? 'health-black' : 'health-dark-green' ?>"></span> <?= $site['offline'] ? 'Offline' : 'Online' ?></h2>
                        <p><?= $site['offline'] ? 'Visitors see a "back soon" page since ' . e((string) $site['offline_since']) . ' UTC. You can still use everything.' : 'Everyone can use the website.' ?></p>
                    </div>
                    <form class="site-action" method="post" action="/admin/site-status" data-pin data-confirm="<?= $site['offline'] ? 'Turn the website back ON for everyone?' : 'Turn the website OFF? Visitors will see a back soon page.' ?>">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="status" value="<?= $site['offline'] ? 'online' : 'offline' ?>">
                        <button class="button <?= $site['offline'] ? '' : 'button-danger' ?>" type="submit"><?= $site['offline'] ? 'Go online' : 'Go offline' ?></button>
                    </form>
                </div>
                <div class="site-panel-row">
                    <div>
                        <p class="eyebrow">LAST UPDATED</p>
                        <?php if ($site['last_update'] !== null): ?>
                            <h2><?= e(date('M j, Y g:i A', (int) strtotime($site['last_update']['deployed_at'] . ' UTC'))) ?> <small>(<?= e($site['last_update']['deployed_at']) ?> UTC)</small></h2>
                            <p>Version <code><?= e(substr($site['last_update']['commit'], 0, 7)) ?></code> · <?= e($site['last_update']['message']) ?></p>
                        <?php else: ?>
                            <h2>Not recorded yet</h2>
                            <p>The date and time appear here after the next update.</p>
                        <?php endif; ?>
                    </div>
                    <?php if ($site['can_update']): ?>
                        <form class="site-action" method="post" action="/admin/receive-claude" data-confirm="Merge the edits Claude made in chat into the website and publish them?">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                            <button class="button button-orange" type="submit">Receive Claude</button>
                        </form>
                        <form class="site-action" method="post" action="/admin/update" data-pin data-confirm="Update the website with the newest version from GitHub?">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                            <button class="button button-green" type="submit">Update</button>
                        </form>
                    <?php else: ?>
                        <div class="site-action site-action-note">
                            <button class="button button-orange" type="button" disabled>Receive Claude</button>
                            <button class="button button-green" type="button" disabled>Update</button>
                            <small>Needs a GitHub token in <code>.env</code> (<code>GITHUB_DEPLOY_TOKEN</code>).</small>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if (!$pinIsSet): ?>
                    <p class="field-hint">These buttons ask for your Admin PIN. Create it on the <a href="/admin?section=terminal">Terminal</a> page first.</p>
                <?php endif; ?>
            </section>

            </div>

            <?php if (($flaggedAccounts ?? []) !== []): ?>
                <section class="admin-panel plan-panel" id="marked-for-deletion">
                    <p class="eyebrow">MARKED FOR DELETION</p>
                    <h2><?= e((string) count($flaggedAccounts)) ?> account<?= count($flaggedAccounts) === 1 ? '' : 's' ?> at 100% for <?= App\Services\UsageLimitService::GRACE_DAYS ?>+ days</h2>
                    <p class="field-hint">These members filled their storage or Assistant tokens and haven't upgraded in <?= App\Services\UsageLimitService::GRACE_DAYS ?> days. Nothing has been deleted; review each one in Members. The flag clears by itself if they upgrade or free up space.</p>
                    <div class="team-member-list">
                        <?php foreach ($flaggedAccounts as $flagged): ?>
                            <div class="team-member-row">
                                <div class="team-member-details">
                                    <strong><?= e(trim($flagged['first_name'] . ' ' . $flagged['last_name'])) ?> · <?= e($flagged['email']) ?></strong>
                                    <span>ID <?= e($flagged['user_id']) ?> · full since <?= e(substr((string) $flagged['usage_blocked_since'], 0, 10)) ?> · flagged <?= e(substr((string) $flagged['deletion_flagged_at'], 0, 10)) ?></span>
                                </div>
                                <a class="button button-small button-secondary" href="/admin?section=members&amp;q=<?= e(rawurlencode((string) $flagged['user_id'])) ?>">Review</a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>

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
            <?php $terminalOpen = \App\Http\Controllers\AdminController::terminalUnlocked(); ?>
            <section class="admin-panel console-panel">
                <div class="console-head">
                    <div>
                        <p class="eyebrow">WEBSITE COMMANDS</p>
                        <h2>Terminal</h2>
                        <p>Runs the website's own commands (the same as <code>php bin/console</code>), never server commands. Commands marked [PIN] make big changes and ask for your PIN in a pop-up.</p>
                    </div>
                    <?php if ($terminalOpen): ?>
                        <div class="term-head-actions">
                            <span class="term-unlocked">Unlocked until <?= e(gmdate('H:i', (int) $_SESSION['_terminal_unlocked_until'])) ?> UTC</span>
                            <form method="post" action="/admin/terminal/clear">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <button class="button button-secondary" type="submit">Clear</button>
                            </form>
                            <form method="post" action="/admin/terminal/lock">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <button class="button button-secondary" type="submit">Lock</button>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if (!$terminalOpen): ?>
                    <div class="term-locked">
                        <?= icon_svg('lock', 'term-lock-icon') ?>
                        <p>The Terminal is locked. Enter your Admin PIN to open it for 30 minutes.</p>
                        <form method="post" action="/admin/terminal/unlock" data-pin data-confirm="Unlock the Terminal for 30 minutes?">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                            <button class="button" type="submit">Unlock Terminal</button>
                        </form>
                    </div>
                <?php else: ?>
                    <div class="admin-term">
                        <div class="term-line term-muted">ONSLO terminal. Type help and press Enter. ↑ / ↓ for earlier commands, Tab to finish a name.</div>
                        <?php foreach (array_reverse($terminalHistory) as $entry): ?>
                            <div class="term-line"><span class="term-prompt">admin@onslo:~$</span> <?= e($entry['command']) ?></div>
                            <pre class="term-output<?= (int) $entry['code'] !== 0 ? ' term-error' : '' ?>"><?= e($entry['output']) ?></pre>
                        <?php endforeach; ?>
                        <form class="term-input-row" method="post" action="/admin/terminal/run" id="terminal-end" data-terminal
                              data-pin-commands="<?= e(implode(' ', array_keys(array_filter(\App\Services\AdminTerminalService::COMMANDS, static fn (array $c): bool => $c[0])))) ?>"
                              data-all-commands="<?= e(implode(' ', array_keys($terminalCommands))) ?>"
                              data-history="<?= e(json_encode(array_values(array_unique(array_map(static fn (array $h): string => (string) $h['command'], array_reverse($terminalHistory))))) ?: '[]') ?>">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="pin" value="" data-terminal-pin>
                            <span class="term-prompt">admin@onslo:~$</span>
                            <input class="term-input" type="text" name="command" autocomplete="off" spellcheck="false" autofocus aria-label="Command" placeholder="help" data-terminal-input>
                            <button class="term-run" type="submit">Run</button>
                        </form>
                    </div>
                    <div class="term-commands">
                        <?php foreach ($terminalCommands as $commandName => [$needsPin, $description]): ?>
                            <button type="button" class="term-command" data-terminal-fill="<?= e($commandName) ?>"><code><?= e($commandName) ?></code> <?= e($description) ?><?= $needsPin ? ' <strong>[PIN]</strong>' : '' ?></button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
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
                    ['/admin/settings?tab=plans', 'Plans', 'Membership prices, storage, and team seats', 'billing'],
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
