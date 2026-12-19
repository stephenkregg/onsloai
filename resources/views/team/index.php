<section class="page-heading">
    <div>
        <p class="eyebrow">WORKSPACE</p>
        <h1>Team</h1>
        <p class="page-subtitle">Team members can message one another in Messenger.</p>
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
                            <input type="hidden" name="invitation_id" value="<?= e((string) $invitation['id']) ?>">
                            <button class="button button-small" type="submit">Accept invite</button>
                        </form>
                        <form method="post" action="/team/invitations/decline">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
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
    <section class="settings-card team-section">
        <div class="team-section-heading">
            <div>
                <h2>Team members</h2>
                <p class="page-subtitle"><?= e((string) $teamSummary['memberCount']) ?> of <?= e((string) $teamSummary['seatLimit']) ?> member seats used · members share the host’s Storage drives and can message one another</p>
            </div>
            <span class="team-role"><?= $isHost ? 'Host Member' : 'Team Member' ?></span>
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
                    <span class="team-member-role"><?= $member['role_key'] === 'host' ? 'Host Member' : 'Team Member' ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <?php if ($isHost && $teamSummary['teamActive']): ?>
        <section class="settings-card team-section">
            <h2>Invite a Team Member</h2>
            <p class="page-subtitle">Invite by email or send a single-use SMS link that expires after seven days.</p>
            <?php $pendingInvitations = count($teamSummary['invitations']) + count($teamSummary['phoneInvitations']); ?>
            <?php if ($teamSummary['memberCount'] + $pendingInvitations >= $teamSummary['seatLimit']): ?>
                <p class="team-capacity-note">All member seats are in use or reserved by pending invites.</p>
            <?php else: ?>
                <form class="team-invite-form" method="post" action="/team/invite">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <label>
                        Member email
                        <input type="email" name="email" maxlength="255" required autocomplete="email" placeholder="name@example.com">
                    </label>
                    <button class="button button-small" type="submit">Send invite</button>
                </form>
                <form class="team-invite-form" method="post" action="/team/invite/phone">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <label>
                        Member phone number
                        <input type="tel" name="phone" maxlength="16" required autocomplete="tel" placeholder="+14155550123">
                    </label>
                    <button class="button button-small button-secondary" type="submit">Send SMS invite</button>
                </form>
            <?php endif; ?>

            <?php if ($teamSummary['invitations'] !== []): ?>
                <h3 class="team-subheading">Pending invites</h3>
                <div class="team-member-list">
                    <?php foreach ($teamSummary['invitations'] as $invitation): ?>
                        <div class="team-member-row">
                            <?= icon_tile('mail-new', 'sm') ?>
                            <div class="team-member-details">
                                <strong><?= e($invitation['email']) ?></strong>
                                <?php
                                $emailStatus = (string) ($invitation['email_status'] ?? '');
                                $emailedAt = $invitation['emailed_at'] ?? null;
                                ?>
                                <span>
                                    <?php if ($emailStatus === 'sent' && $emailedAt !== null): ?>
                                        Invitation pending · emailed <time datetime="<?= e(gmdate('c', (int) strtotime($emailedAt . ' UTC'))) ?>"><?= e(date('M j, g:i A', (int) strtotime($emailedAt . ' UTC'))) ?></time>
                                    <?php elseif ($emailStatus === 'email not set up'): ?>
                                        Invitation pending · not emailed (email isn't set up yet)
                                    <?php elseif ($emailStatus !== ''): ?>
                                        Invitation pending · email didn't go through
                                    <?php else: ?>
                                        Invitation pending
                                    <?php endif; ?>
                                </span>
                            </div>
                            <form method="post" action="/team/invitations/resend">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="invitation_id" value="<?= e((string) $invitation['id']) ?>">
                                <button class="button button-small button-secondary" type="submit"><?= $emailStatus === 'sent' ? 'Resend email' : 'Send email' ?></button>
                            </form>
                            <form method="post" action="/team/invitations/cancel">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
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
