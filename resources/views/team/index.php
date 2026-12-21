<?php $inSettings ??= false; $seatSummary ??= null; $inviteLink ??= null; $invitationLinksReady ??= true; ?>
<section class="page-heading">
    <div>
        <p class="eyebrow"><?= $inSettings ? 'SETTINGS' : 'WORKSPACE' ?></p>
        <h1><?= $inSettings ? 'Team Members' : 'Team' ?></h1>
        <p class="page-subtitle"><?= $inSettings ? 'Invite Team Members, manage pending invitations and seats.' : 'Team members can message one another in Messenger.' ?></p>
    </div>
</section>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>

<?php if ($teamSummary['team'] === null): ?>
    <?php if ($teamSummary['incomingInvitations'] !== []): ?>
        <section class="settings-card team-section">
            <h2>Team invitations</h2>
            <p class="page-subtitle">Accept an invitation to join that team. You can belong to one team at a time.</p>
            <div class="team-member-list">
                <?php foreach ($teamSummary['incomingInvitations'] as $invitation): ?>
                    <?php $hostName = trim($invitation['host_first_name'] . ' ' . $invitation['host_last_name']); ?>
                    <div class="team-member-row">
                        <?= user_avatar((int) $invitation['host_id'], $hostName) ?>
                        <div class="team-member-details">
                            <strong><?= e($hostName) ?></strong>
                            <span>Host Member · <?= e($invitation['host_email']) ?></span>
                        </div>
                        <form method="post" action="/team/accept">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="return_to" value="<?= e($teamBasePath ?? '/team') ?>">
                            <input type="hidden" name="invitation_id" value="<?= e((string) $invitation['id']) ?>">
                            <button class="button button-small" type="submit">Accept invite</button>
                        </form>
                        <form method="post" action="/team/invitations/decline">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="return_to" value="<?= e($teamBasePath ?? '/team') ?>">
                            <input type="hidden" name="invitation_id" value="<?= e((string) $invitation['id']) ?>">
                            <button class="button button-small button-ghost" type="submit">Decline</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php else: ?>
        <section class="settings-card team-empty">
            <span class="icon-tile tile-purple icon-tile-lg" aria-hidden="true"><?= icon_svg('team', 'icon-tile-svg') ?></span>
            <?php if ($teamSummary['canHost']): ?>
                <h2>You’re not on a team yet</h2>
                <p class="page-subtitle">Your active monthly plan makes you a Host Member. Create a team to invite Team Members and share storage.</p>
                <form method="post" action="/team/create">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="return_to" value="<?= e($teamBasePath ?? '/team') ?>">
                    <button class="button button-small" type="submit">Create a team</button>
                </form>
            <?php else: ?>
                <h2>Become a Host Member</h2>
                <p class="page-subtitle">Free accounts are Free Members. Choose an active monthly plan to host Team Members, share storage, and use Messenger with your team.</p>
                <a class="button button-small" href="/billing">View monthly plans</a>
            <?php endif; ?>
        </section>
    <?php endif; ?>
<?php else: ?>
    <?php $isHost = $teamSummary['team']['role_key'] === 'host'; ?>
    <?php if (!$teamSummary['teamActive']): ?>
        <div class="admin-alert error" role="status">This team is suspended because the Host Member’s paid plan is inactive. Team membership and data are retained, but shared storage and messaging are unavailable until the host renews.</div>
    <?php endif; ?>
    <?php if ($canManageTeam && $seatSummary !== null): ?>
        <section class="settings-card team-section" aria-labelledby="team-seats-title">
            <div class="team-section-heading">
                <div>
                    <h2 id="team-seats-title">Team seats</h2>
                    <p class="page-subtitle">Your plan and Seat Packs include <?= e((string) $seatSummary['limit']) ?> Team Member <?= $seatSummary['limit'] === 1 ? 'seat' : 'seats' ?>. Pending invitations hold a seat until they are accepted, cancelled or expire after 7 days.</p>
                </div>
                <a class="button button-small button-secondary" href="/upgrade#seat-packs">Add seats</a>
            </div>
            <div class="team-seat-stats">
                <div class="team-seat-stat"><strong><?= e((string) $seatSummary['occupied']) ?></strong><span>Occupied by members</span></div>
                <div class="team-seat-stat"><strong><?= e((string) $seatSummary['reserved']) ?></strong><span>Held by pending invites</span></div>
                <div class="team-seat-stat is-available"><strong><?= e((string) $seatSummary['available']) ?></strong><span>Available</span></div>
                <div class="team-seat-stat"><strong><?= e((string) $seatSummary['limit']) ?></strong><span>Total seats</span></div>
            </div>
            <?php $seatPercent = $seatSummary['limit'] > 0 ? (int) round(100 * min(1, ($seatSummary['occupied'] + $seatSummary['reserved']) / $seatSummary['limit'])) : 100; ?>
            <div class="team-seat-bar" role="img" aria-label="<?= e((string) ($seatSummary['occupied'] + $seatSummary['reserved'])) ?> of <?= e((string) $seatSummary['limit']) ?> seats in use">
                <span class="team-seat-bar-fill" data-seat-percent="<?= e((string) $seatPercent) ?>"></span>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($canManageTeam && $inviteLink !== null): ?>
        <section class="settings-card team-section team-invite-link" aria-labelledby="invite-link-title">
            <h2 id="invite-link-title">Invitation link for <?= e($inviteLink['email']) ?></h2>
            <p class="page-subtitle">Send this link to the invitee yourself. For security it is shown only now, works once, expires in 7 days, and only for an account using <?= e($inviteLink['email']) ?>.</p>
            <label class="visually-hidden" for="team-invite-link-input">Invitation link</label>
            <input id="team-invite-link-input" class="team-invite-link-input" type="text" readonly value="<?= e($inviteLink['url']) ?>" data-select-on-focus>
        </section>
    <?php endif; ?>

    <?php if ($canManageTeam && !$invitationLinksReady): ?>
        <div class="admin-alert error" role="status">Invitation links need a database update. Ask the site admin to run Admin → System Overview → Fix (or <code>php bin/console migrate</code>).</div>
    <?php endif; ?>

    <section class="settings-card team-section">
        <div class="team-section-heading">
            <div>
                <h2>Team members</h2>
                <p class="page-subtitle">Accepted members · <?= e((string) $teamSummary['memberCount']) ?> of <?= e((string) $teamSummary['seatLimit']) ?> member seats occupied · members share the host’s Storage drives and can message one another</p>
            </div>
            <span class="team-role"><?= $isHost ? 'Host Member' : 'Team ' . e(App\Auth\Policies\TeamPolicy::ROLES[$teamSummary['team']['member_role']] ?? 'Member') ?></span>
        </div>
        <div class="team-member-list">
            <?php foreach ($teamSummary['members'] as $member): ?>
                <?php $memberName = trim($member['first_name'] . ' ' . $member['last_name']); ?>
                <div class="team-member-row">
                    <?= user_avatar((int) $member['id'], $memberName) ?>
                    <div class="team-member-details">
                        <strong><?= e($memberName) ?></strong>
                        <span><?= e($member['email']) ?></span>
                    </div>
                    <?php $memberRow = ['team_id' => (int) $teamSummary['team']['id'], 'user_id' => (int) $member['id'], 'role_key' => (string) $member['role_key'], 'member_role' => (string) $member['member_role'], 'status' => (string) $member['status']]; ?>
                    <?php if ($member['status'] === 'suspended'): ?><span class="provider-badge">Suspended</span><?php endif; ?>
                    <?php if (App\Auth\Gate::allows($user, 'team.member.manage', $memberRow)): ?>
                        <form method="post" action="/team/members/role" class="team-member-action">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="return_to" value="<?= e($teamBasePath ?? '/team') ?>">
                            <input type="hidden" name="member_id" value="<?= e((string) $member['id']) ?>">
                            <label class="visually-hidden" for="role-<?= e((string) $member['id']) ?>">Role for <?= e($memberName) ?></label>
                            <select id="role-<?= e((string) $member['id']) ?>" name="member_role">
                                <?php foreach (App\Auth\Policies\TeamPolicy::ROLES as $roleKey => $roleLabel): ?>
                                    <?php if ($roleKey !== 'manager' || $isTeamHost): ?>
                                        <option value="<?= e($roleKey) ?>" <?= $member['member_role'] === $roleKey ? 'selected' : '' ?>><?= e($roleLabel) ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                            <button class="button button-small button-secondary" type="submit">Save role</button>
                        </form>
                        <form method="post" action="/team/members/status" class="team-member-action">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="return_to" value="<?= e($teamBasePath ?? '/team') ?>">
                            <input type="hidden" name="member_id" value="<?= e((string) $member['id']) ?>">
                            <input type="hidden" name="status" value="<?= $member['status'] === 'suspended' ? 'active' : 'suspended' ?>">
                            <button class="button button-small button-secondary" type="submit"><?= $member['status'] === 'suspended' ? 'Resume' : 'Suspend' ?></button>
                        </form>
                        <form method="post" action="/team/members/remove" class="team-member-action" data-confirm-submit="Remove <?= e($memberName) ?> from your team? They lose access to your drives and calendars.">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="return_to" value="<?= e($teamBasePath ?? '/team') ?>">
                            <input type="hidden" name="member_id" value="<?= e((string) $member['id']) ?>">
                            <button class="button button-small button-danger" type="submit">Remove</button>
                        </form>
                    <?php else: ?>
                        <span class="team-member-role"><?= $member['role_key'] === 'host' ? 'Host Member' : e(App\Auth\Policies\TeamPolicy::ROLES[$member['member_role']] ?? 'Member') ?></span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="settings-card team-section">
        <h2>What each role can do</h2>
        <ul class="plan-features">
            <li><strong>Manager</strong>: everything a Member can, plus invite, remove and suspend Members and Viewers.</li>
            <li><strong>Member</strong>: uses the drives, folders and calendars you share with them.</li>
            <li><strong>Viewer</strong>: can open what you share, but never change or upload anything.</li>
        </ul>
        <p class="field-hint">Choose which drives each person can use in Storage → Manage access.</p>
    </section>

    <?php $seatsUsed = $seatSummary !== null ? $seatSummary['occupied'] + $seatSummary['reserved'] : $teamSummary['memberCount'] + count($teamSummary['invitations']) + count($teamSummary['phoneInvitations']); ?>
    <?php if ($canManageTeam && $teamSummary['teamActive'] && $seatsUsed >= $teamSummary['seatLimit']): ?>
        <dialog class="storage-alert is-high" data-auto-dialog aria-labelledby="seat-alert-title">
            <div class="storage-alert-icon" aria-hidden="true">!</div>
            <h2 id="seat-alert-title">All team seats are in use</h2>
            <p>You have reached the maximum amount of Team Member Seats available with your Membership Plan. Please choose an option below to add more available seats.</p>
            <div class="storage-alert-actions">
                <a class="button storage-alert-buy" href="/upgrade#seat-packs">Add More Seats</a>
                <a class="button button-secondary" href="/upgrade">Upgrade Plan</a>
            </div>
            <button class="text-link link-button" type="button" data-dialog-close>Not now</button>
        </dialog>
    <?php endif; ?>

    <?php if ($canManageTeam && $teamSummary['teamActive']): ?>
        <section class="settings-card team-section">
            <h2>Invite a Team Member</h2>
            <p class="page-subtitle">We email a secure ONSLO invitation link that works once, for that email address only, and expires after seven days. You can also send a single-use SMS link.</p>
            <?php if ($seatsUsed >= $teamSummary['seatLimit']): ?>
                <p class="team-capacity-note">All member seats are in use or reserved by pending invites.</p>
                <div class="settings-actions">
                    <a class="button button-small" href="/upgrade#seat-packs">Add More Seats</a>
                    <a class="button button-small button-secondary" href="/upgrade">Upgrade Plan</a>
                </div>
            <?php else: ?>
                <form class="team-invite-form" method="post" action="/team/invite">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="return_to" value="<?= e($teamBasePath ?? '/team') ?>">
                    <label>
                        Member email
                        <input type="email" name="email" maxlength="255" required autocomplete="email" placeholder="name@example.com">
                    </label>
                    <button class="button button-small" type="submit">Send invite</button>
                </form>
                <form class="team-invite-form" method="post" action="/team/invite/phone">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="return_to" value="<?= e($teamBasePath ?? '/team') ?>">
                    <label>
                        Member phone number
                        <input type="tel" name="phone" maxlength="16" required autocomplete="tel" placeholder="+14155550123">
                    </label>
                    <button class="button button-small button-secondary" type="submit">Send SMS invite</button>
                </form>
            <?php endif; ?>

            <?php if ($teamSummary['invitations'] !== []): ?>
                <h3 class="team-subheading">Pending invitations</h3>
                <div class="team-member-list">
                    <?php foreach ($teamSummary['invitations'] as $invitation): ?>
                        <?php
                        $inviteExpires = is_string($invitation['expires_at'] ?? null) ? (int) strtotime($invitation['expires_at'] . ' UTC') : null;
                        $inviteExpired = $inviteExpires !== null && $inviteExpires <= time();
                        $inviteSent = is_string($invitation['last_sent_at'] ?? null) ? (int) strtotime($invitation['last_sent_at'] . ' UTC') : (int) strtotime((string) $invitation['created_at'] . ' UTC');
                        ?>
                        <div class="team-member-row">
                            <?= icon_tile('mail-new', 'sm') ?>
                            <div class="team-member-details">
                                <strong><?= e($invitation['email']) ?></strong>
                                <span>
                                    <?php if ($inviteExpired): ?>Expired <?= e(gmdate('M j, Y', $inviteExpires)) ?> · no seat held
                                    <?php elseif ($inviteExpires !== null): ?>Pending · expires <?= e(gmdate('M j, Y', $inviteExpires)) ?>
                                    <?php else: ?>Pending<?php endif; ?>
                                    · last sent <?= e(gmdate('M j, Y', $inviteSent)) ?><?= (int) ($invitation['send_count'] ?? 0) > 1 ? ' · sent ' . e((string) $invitation['send_count']) . ' times' : '' ?>
                                </span>
                            </div>
                            <?php if ($inviteExpired): ?><span class="provider-badge">Expired</span><?php endif; ?>
                            <?php if ($invitationLinksReady): ?>
                                <form method="post" action="/team/invitations/resend">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="return_to" value="<?= e($teamBasePath ?? '/team') ?>">
                                    <input type="hidden" name="invitation_id" value="<?= e((string) $invitation['id']) ?>">
                                    <input type="hidden" name="email" value="<?= e($invitation['email']) ?>">
                                    <button class="button button-small button-secondary" type="submit">Resend</button>
                                </form>
                            <?php endif; ?>
                            <form method="post" action="/team/invitations/cancel" data-confirm-submit="Cancel the invitation for <?= e($invitation['email']) ?>? Its link will stop working.">
                                <input type="hidden" name="email" value="<?= e($invitation['email']) ?>">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="return_to" value="<?= e($teamBasePath ?? '/team') ?>">
                                <input type="hidden" name="invitation_id" value="<?= e((string) $invitation['id']) ?>">
                                <button class="button button-small button-ghost" type="submit">Cancel</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($teamSummary['phoneInvitations'] !== []): ?>
                <h3 class="team-subheading">Pending phone invites</h3>
                <div class="team-member-list">
                    <?php foreach ($teamSummary['phoneInvitations'] as $invitation): ?>
                        <div class="team-member-row">
                            <?= icon_tile('mail-new', 'sm') ?>
                            <div class="team-member-details">
                                <strong><?= e($invitation['phone']) ?></strong>
                                <span>Expires <?= e(gmdate('M j, Y', strtotime((string) $invitation['expires_at']))) ?></span>
                            </div>
                            <form method="post" action="/team/invitations/phone/cancel">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="return_to" value="<?= e($teamBasePath ?? '/team') ?>">
                                <input type="hidden" name="invitation_id" value="<?= e((string) $invitation['id']) ?>">
                                <button class="button button-small button-ghost" type="submit">Cancel</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
<?php endif; ?>

<?php if (($teamActivity ?? []) !== []): ?>
    <?php
    $activityLabels = [
        'invite.email' => 'sent an invite to', 'invite.resent' => 'resent an invite to', 'invite.cancelled' => 'cancelled the invite for',
        'member.joined' => 'joined the team', 'member.role' => 'changed the role of',
        'member.suspended' => 'suspended', 'member.resumed' => 'resumed', 'member.removed' => 'removed',
    ];
    ?>
    <section class="settings-card team-section">
        <h2>Team activity</h2>
        <div class="team-member-list">
            <?php foreach ($teamActivity as $entry): ?>
                <?php
                $actor = trim((string) $entry['actor_first_name'] . ' ' . (string) $entry['actor_last_name']) ?: 'Someone';
                $target = trim((string) $entry['target_first_name'] . ' ' . (string) $entry['target_last_name']);
                $what = $activityLabels[$entry['action']] ?? $entry['action'];
                $detail = $entry['action'] === 'member.role' ? ' → ' . (App\Auth\Policies\TeamPolicy::ROLES[$entry['detail']] ?? $entry['detail']) : '';
                ?>
                <div class="team-member-row">
                    <div class="team-member-details">
                        <strong><?= e($actor . ' ' . $what . ($entry['action'] === 'member.joined' ? '' : ' ' . ($target !== '' ? $target : (string) $entry['detail'])) . $detail) ?></strong>
                        <span><?= e(date('M j, Y g:i A', (int) strtotime((string) $entry['created_at'] . ' UTC'))) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
