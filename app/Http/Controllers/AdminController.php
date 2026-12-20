<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AdminBootstrapService;
use App\Services\ApiSecretCipher;
use App\Services\DemoUserService;
use App\Services\IntegrationConfigService;
use App\Services\IntegrationVerifier;
use App\Services\MembershipPlanService;
use App\Services\PlatformLaunchService;
use App\Services\RegistrationService;
use App\Services\StorageProvisioner;
use App\Services\UserIdGenerator;
use App\Support\Csrf;
use InvalidArgumentException;
use RuntimeException;

final class AdminController
{
    /** The Admin menu: key => [label, icon, ready]. Sections not ready yet show a "coming next" note. */
    /** Settings, grouped into tabs. */
    public const SETTINGS_TABS = [
        'launch' => 'API Keys',
        'plans' => 'Plans',
        'storage' => 'Storage',
        'calendars' => 'Calendars',
        'apps' => 'Apps & AppZone',
        'integrations' => 'Email & Integrations',
        'legal' => 'Terms & Privacy',
        'security' => 'Security',
        'website' => 'Website',
        'updates' => 'Updates',
        'demo-users' => 'Demo Data',
    ];

    public const SECTIONS = [
        'overview' => ['System Overview', 'admin', true],
        'members' => ['Members', 'users', true],
        'plans' => ['Plans', 'billing', true],
        'tickets' => ['Support Tickets', 'headset', true],
        'remote' => ['Remote View', 'eye', true],
        'financial' => ['Financial', 'billing', true],
        'storage' => ['USD (User Storage Drives)', 'storage', true],
        'console' => ['Console', 'activity', true],
        'terminal' => ['Terminal', 'terminal', true],
        'settings' => ['Settings', 'gear', true],
    ];

    public function index(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null) {
            return;
        }

        $configs = $this->integrationConfigs();
        $launch = $this->launchService($configs);
        $section = (string) ($_GET['section'] ?? 'overview');
        if ($section === 'plans') {
            redirect('/admin/settings?tab=plans');
        }
        if ($section === 'settings') {
            redirect('/admin/settings');
        }
        if (!array_key_exists($section, self::SECTIONS)) {
            $section = 'overview';
        }
        $health = $section === 'overview'
            ? (new \App\Services\SystemHealthService(
                app_db(),
                $configs,
                new StorageProvisioner(dirname(__DIR__, 3)),
                dirname(__DIR__, 3)
            ))->report()
            : null;
        $members = null;
        if ($section === 'members') {
            $members = $this->membersData();
        }
        $tickets = $section === 'tickets' ? $this->ticketsData() : null;
        $usd = null;
        if ($section === 'storage') {
            $overview = new \App\Services\StorageOverviewService(app_db());
            $usdSort = (string) ($_GET['sort'] ?? 'used');
            $usdSort = in_array($usdSort, ['used', 'percent', 'name'], true) ? $usdSort : 'used';
            $usdQuery = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
            $r2Pdo = app_db();
            $r2Check = null;
            try {
                $checkRow = $r2Pdo->prepare("SELECT value_text FROM platform_settings WHERE setting_key = 'r2_live_check'");
                $checkRow->execute();
                $r2Check = json_decode((string) $checkRow->fetchColumn(), true);
            } catch (\Throwable) {
            }
            $r2Files = null;
            try {
                $r2Files = $r2Pdo->query('SELECT COUNT(*) AS drives, SUM(file_count) AS files, MAX(counted_at) AS counted FROM storage_drives')->fetch(\PDO::FETCH_ASSOC);
            } catch (\Throwable) {
            }
            $usd = [
                'r2' => [
                    'env' => strtolower(trim((string) \App\Support\Env::get('R2_ENV', ''))),
                    'storage_bucket' => (string) (\App\Support\Env::get('R2_STORAGE_BUCKET', '') ?: \App\Support\Env::get('R2_BUCKET', '')),
                    'apps_bucket' => (string) \App\Support\Env::get('R2_APPS_BUCKET', ''),
                    'check' => is_array($r2Check) ? $r2Check : null,
                    'move' => (new \App\Services\R2BucketService($r2Pdo))->moveStatus(),
                    'fresh' => (new \App\Services\R2BucketService($r2Pdo))->freshStartAt(),
                    'old_bucket' => (string) \App\Support\Env::get('R2_OLD_BUCKET', ''),
                    'files' => $r2Files,
                    'apps' => (new \App\Services\AppStorageService($r2Pdo))->stats(),
                    'activity' => \App\Services\StorageActivityService::recent($r2Pdo, 15),
                    'failures' => \App\Services\StorageActivityService::openFailures($r2Pdo, 15),
                ],
                'summary' => $overview->summary(),
                'list' => $overview->members($usdQuery, $usdSort, max(1, (int) ($_GET['page'] ?? 1))),
                'sort' => $usdSort,
                'query' => $usdQuery,
            ];
        }
        $financial = null;
        if ($section === 'financial') {
            $ledger = new \App\Services\FinancialLedgerService(app_db());
            $financialTab = (string) ($_GET['tab'] ?? 'overview');
            $financialTab = in_array($financialTab, ['overview', 'receivable', 'payable'], true) ? $financialTab : 'overview';
            $payTab = (string) ($_GET['pay'] ?? 'due');
            $payTab = in_array($payTab, ['due', 'pending', 'paid'], true) ? $payTab : 'due';
            $financial = ['ready' => $ledger->isReady(), 'tab' => $financialTab, 'pay' => $payTab];
            if ($financial['ready']) {
                $financial['data'] = match ($financialTab) {
                    'receivable' => $ledger->receivables(),
                    'payable' => $ledger->payables(),
                    default => $ledger->overview(),
                };
            }
        }
        $remote = null;
        if ($section === 'remote') {
            try {
                $remoteService = new \App\Services\RemoteViewService(app_db());
                $remoteQuery = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
                $remote = ['ready' => true, 'query' => $remoteQuery, 'results' => $remoteService->search($remoteQuery), 'recent' => $remoteService->recent()];
            } catch (\PDOException) {
                $remote = ['ready' => false];
            }
        }
        $consoleEvents = $section === 'console'
            ? (new \App\Services\ActivityFeedService(app_db()))->since(gmdate('Y-m-d H:i:s', time() - 86400))
            : [];
        render('admin/dashboard', [
            'title' => 'Super Admin',
            'members' => $members,
            'tickets' => $tickets,
            'usd' => $usd,
            'financial' => $financial,
            'remote' => $remote,
            'consoleEvents' => $consoleEvents,
            'consoleTypes' => \App\Services\ActivityFeedService::TYPES,
            'consoleOnline' => $section === 'console' ? (new \App\Services\ActivityFeedService(app_db()))->onlineUsers() : [],
            'terminalHistory' => $section === 'terminal' ? array_reverse((array) ($_SESSION['_admin_terminal'] ?? [])) : [],
            'terminalCommands' => \App\Services\AdminTerminalService::COMMANDS,
            'pinIsSet' => (new \App\Services\AdminPinService(app_db()))->isSet(),
            'healthFixReport' => $section === 'overview' ? $this->takeHealthFixReport() : null,
            'flaggedAccounts' => $section === 'overview' ? (static function (): array {
                $usage = new \App\Services\UsageLimitService(app_db());
                $usage->sweep();

                return $usage->flaggedAccounts();
            })() : [],
            'site' => $section === 'overview' ? (function (): array {
                $status = new \App\Services\SiteStatusService(app_db(), dirname(__DIR__, 3));

                return [
                    'offline' => $status->isOffline(),
                    'offline_since' => $status->offlineSince(),
                    'last_update' => $status->lastUpdate(),
                    'can_update' => $status->canUpdate(),
                ];
            })() : null,
            'user' => $admin,
            'sections' => self::SECTIONS,
            'section' => $section,
            'health' => $health,
            'requirements' => $launch->requirements(),
            'isLaunched' => $launch->isLaunched(),
            'demoUserCount' => $this->demoUsers()->count(),
            'flashMessage' => take_flash_message(),
        ]);
    }

    /** JSON feed for the live Console: events newer than ?since= (UTC). */
    public function consoleFeed(): void
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        $user = current_user();
        if ($user === null || !$user['is_admin']) {
            http_response_code(403);
            echo json_encode(['error' => 'Admins only.']);

            return;
        }
        $since = (string) ($_GET['since'] ?? '');
        if (preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $since) !== 1) {
            $since = gmdate('Y-m-d H:i:s', time() - 60);
        }
        echo json_encode([
            'now' => gmdate('Y-m-d H:i:s'),
            'events' => (new \App\Services\ActivityFeedService(app_db()))->since($since, 100),
            'online' => (new \App\Services\ActivityFeedService(app_db()))->onlineUsers(),
        ], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function membersData(): array
    {
        $service = $this->memberAdmin();
        $filter = (string) ($_GET['filter'] ?? 'all');
        $filter = array_key_exists($filter, \App\Services\MemberAdminService::FILTERS) ? $filter : 'all';
        $query = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
        $page = max(1, (int) ($_GET['page'] ?? 1));
        try {
            $data = ['ready' => true, 'filter' => $filter, 'query' => $query, 'counts' => $service->filterCounts()];
            if (isset($_GET['deleted_id'])) {
                $data['deleted'] = $service->findDeleted((int) $_GET['deleted_id']);
            } elseif (isset($_GET['id'])) {
                $data['member'] = $service->find((int) $_GET['id']);
            } elseif ($filter === 'deleted') {
                $data['list'] = $service->deleted($query, $page);
            } else {
                $data['list'] = $service->search($filter, $query, $page);
            }

            return $data;
        } catch (\PDOException) {
            return ['ready' => false];
        }
    }

    /** @return array<string, mixed> */
    private function ticketsData(): array
    {
        $service = new \App\Services\SupportTicketService(app_db());
        $filter = (string) ($_GET['filter'] ?? 'waiting');
        $filter = array_key_exists($filter, \App\Services\SupportTicketService::FILTERS) ? $filter : 'waiting';
        $query = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
        try {
            $data = [
                'ready' => true,
                'filter' => $filter,
                'query' => $query,
                'counts' => $service->counts(),
                'autopilot' => $service->autopilot(),
            ];
            if (isset($_GET['id'])) {
                $data['ticket'] = $service->adminTicket((int) $_GET['id']);
            } else {
                $data['list'] = $service->adminList($filter, $query, max(1, (int) ($_GET['page'] ?? 1)));
            }

            return $data;
        } catch (\PDOException) {
            return ['ready' => false];
        }
    }

    public function replyTicket(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        $id = (int) ($_POST['id'] ?? 0);
        try {
            $close = ($_POST['and_close'] ?? '') === '1';
            (new \App\Services\SupportTicketService(app_db()))->adminReply((int) $admin['id'], $id, (string) ($_POST['body'] ?? ''), $close);
            $this->auditSafely((int) $admin['id'], 'ticket.reply', 'Replied to ticket #' . $id . ($close ? ' and closed it' : ''));
            set_flash_message('success', $close ? 'Reply sent and ticket closed.' : 'Reply sent. The member gets a notice.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=tickets&id=' . $id);
    }

    public function setTicketStatus(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        $id = (int) ($_POST['id'] ?? 0);
        $status = (string) ($_POST['status'] ?? '');
        try {
            (new \App\Services\SupportTicketService(app_db()))->setStatus($id, $status);
            $this->auditSafely((int) $admin['id'], 'ticket.' . ($status === 'closed' ? 'close' : 'reopen'), 'Ticket #' . $id);
            set_flash_message('success', $status === 'closed' ? 'Ticket closed.' : 'Ticket reopened.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=tickets&id=' . $id);
    }

    public function setTicketAutopilot(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            $service = new \App\Services\SupportTicketService(app_db());
            $message = (string) ($_POST['message'] ?? '');
            if (($_POST['action'] ?? '') === 'off') {
                $service->setAutopilot(null, $message);
                $this->auditSafely((int) $admin['id'], 'tickets.autopilot', 'Auto Pilot turned off');
                set_flash_message('success', 'Auto Pilot is off.');
            } else {
                $local = (string) ($_POST['until'] ?? '');
                $offsetMinutes = (int) ($_POST['tz_offset'] ?? 0);
                $localTime = strtotime($local . ' UTC');
                if ($local === '' || $localTime === false) {
                    throw new InvalidArgumentException('Choose the date and time Auto Pilot should run until.');
                }
                // The browser sends its time-zone offset (minutes behind UTC), so the time you pick is your local time.
                $untilUtc = gmdate('Y-m-d H:i:s', $localTime + $offsetMinutes * 60);
                $service->setAutopilot($untilUtc, $message);
                $this->auditSafely((int) $admin['id'], 'tickets.autopilot', 'Auto Pilot on until ' . $untilUtc . ' UTC');
                set_flash_message('success', 'Auto Pilot is on. New tickets get your automatic reply until the time you chose.');
            }
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=tickets');
    }

    public function requestRemoteView(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $targetId = (int) ($_POST['id'] ?? 0);
            $service = new \App\Services\RemoteViewService(app_db());
            $member = $service->member($targetId);
            $service->requestPermission((int) $admin['id'], $targetId, (string) ($_POST['reason'] ?? ''));
            $this->auditSafely((int) $admin['id'], 'remote.request', 'Asked ' . $member['user_id'] . ' for permission to view their account');
            set_flash_message('success', 'Request sent. ' . $member['first_name'] . ' will see a pop-up asking to allow it. This page shows their answer.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=remote');
    }

    public function startRemoteView(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $service = new \App\Services\RemoteViewService(app_db());
            $override = ($_POST['mode'] ?? '') === 'override';
            if ($override) {
                $targetId = (int) ($_POST['id'] ?? 0);
                $service->override((int) $admin['id'], $targetId, (string) ($_POST['reason'] ?? ''));
            } else {
                $targetId = $service->startApproved((int) $admin['id'], (int) ($_POST['request_id'] ?? 0));
            }
            $member = $service->member($targetId);
            $this->auditSafely(
                (int) $admin['id'],
                $override ? 'remote.override' : 'remote.start',
                ($override ? 'OVERRIDE (member not notified) ' : '') . 'Viewing ' . $member['user_id'] . ($override ? ' — reason: ' . trim((string) ($_POST['reason'] ?? '')) : ' with permission')
            );
            session_regenerate_id(true);
            $_SESSION['remote_view'] = [
                'admin_id' => (int) $admin['id'],
                'target_id' => $targetId,
                'target_public_id' => (string) $member['user_id'],
                'started' => time(),
                'override' => $override,
            ];
            $_SESSION['user_id'] = $targetId;
            redirect('/assistant');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=remote');
    }

    public function payDeveloper(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            if (($_POST['confirm_paid'] ?? '') !== 'yes') {
                throw new InvalidArgumentException('Tick the box to confirm you already sent this payment by Cash App.');
            }
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $result = (new \App\Services\FinancialLedgerService(app_db()))->payDeveloper(
                (int) $admin['id'],
                (int) ($_POST['developer_id'] ?? 0),
                (string) ($_POST['cashtag'] ?? ''),
                (string) ($_POST['paid_on'] ?? ''),
                (string) ($_POST['note'] ?? '')
            );
            $money = '$' . number_format($result['amount_cents'] / 100, 2);
            $this->auditSafely((int) $admin['id'], 'payout.paid', 'Recorded ' . $money . ' Cash App payout #' . $result['payout_id'] . ' (email: ' . $result['email'] . ')');
            set_flash_message('success', 'Recorded the ' . $money . ' payment. The developer got a pop-up' . ($result['email'] === 'sent' ? ' and an email.' : '. Email: ' . $result['email'] . '.'));
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=financial&tab=payable&pay=due');
    }

    public function updateMember(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        $id = (int) ($_POST['id'] ?? 0);
        try {
            $service = $this->memberAdmin();
            $member = $service->find($id);
            if ($member === null) {
                throw new InvalidArgumentException('That member no longer exists.');
            }
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $status = (string) ($_POST['account_status'] ?? 'active');
            // Any edit to a member is a major change: it needs the Admin PIN.
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $service->update((int) $admin['id'], $id, (string) ($_POST['first_name'] ?? ''), (string) ($_POST['last_name'] ?? ''), $email, $status);
            set_flash_message('success', 'Member details saved.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=members&id=' . $id);
    }

    public function deleteMember(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        $id = (int) ($_POST['id'] ?? 0);
        try {
            if (($_POST['confirm_delete'] ?? '') !== 'yes') {
                throw new InvalidArgumentException('Tick the box to confirm you want to delete this member.');
            }
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $this->memberAdmin()->delete((int) $admin['id'], $id, (string) ($_POST['reason'] ?? ''));
            set_flash_message('success', 'Member deleted. Their details are saved under Deleted.');
            redirect('/admin?section=members&filter=deleted');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=members&id=' . $id . '#delete');
    }

    public function messageMember(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        $id = (int) ($_POST['id'] ?? 0);
        try {
            $this->memberAdmin()->message((int) $admin['id'], $id, (string) ($_POST['subject'] ?? ''), (string) ($_POST['body'] ?? ''));
            set_flash_message('success', 'Message sent. The member will see it as a pop-up the next time they open ONSLO AI.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=members&id=' . $id . '#message');
    }

    private function memberAdmin(): \App\Services\MemberAdminService
    {
        return new \App\Services\MemberAdminService(app_db(), new StorageProvisioner(dirname(__DIR__, 3)));
    }

    public function setSiteStatus(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $offline = ($_POST['status'] ?? '') === 'offline';
            (new \App\Services\SiteStatusService(app_db(), dirname(__DIR__, 3)))->setOffline($offline);
            $this->auditSafely((int) $admin['id'], 'site.' . ($offline ? 'offline' : 'online'), 'Website turned ' . ($offline ? 'offline' : 'online'));
            set_flash_message('success', $offline
                ? 'The website is now OFFLINE. Visitors see a "back soon" page; you can still use everything.'
                : 'The website is back ONLINE.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=overview');
    }

    /** System Health "Fix": try to repair the issue, otherwise show detailed directions. */
    public function fixHealthIssue(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        $key = (string) ($_POST['issue'] ?? '');
        $root = dirname(__DIR__, 3);
        try {
            $configs = $this->integrationConfigs();
            $storage = new StorageProvisioner($root);
            $issue = null;
            foreach ((new \App\Services\SystemHealthService(app_db(), $configs, $storage, $root))->report()['issues'] as $candidate) {
                if ($candidate['key'] === $key) {
                    $issue = $candidate;
                    break;
                }
            }
            if ($issue === null) {
                set_flash_message('success', 'That problem is already gone.');
                redirect('/admin?section=overview');
            }
            if (\App\Services\HealthFixService::needsPin($key)) {
                (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            }
            $report = (new \App\Services\HealthFixService(app_db(), $configs, $storage, $root))->fix($issue);
            $_SESSION['_health_fix_report'] = $report;
            $this->auditSafely((int) $admin['id'], 'health.fix', $issue['title'] . ': ' . ($report['fixed'] ? 'fixed automatically' : 'directions given'));
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=overview#health-fix-report');
    }

    private function takeHealthFixReport(): ?array
    {
        $report = $_SESSION['_health_fix_report'] ?? null;
        unset($_SESSION['_health_fix_report']);

        return is_array($report) ? $report : null;
    }

    public function startUpdate(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            (new \App\Services\SiteStatusService(app_db(), dirname(__DIR__, 3)))->startUpdate();
            $this->auditSafely((int) $admin['id'], 'site.update', 'Started an update from GitHub');
            set_flash_message('success', 'Update started. It usually takes 1–3 minutes; refresh this page to see the new "Last updated" time.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect($this->updatesReturnPath());
    }

    public function receiveClaude(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            $result = (new \App\Services\SiteStatusService(app_db(), dirname(__DIR__, 3)))->receiveClaude();
            $merged = $result['merged'];
            $this->auditSafely((int) $admin['id'], 'site.receive_claude', $merged === []
                ? 'Checked for Claude edits: none to merge'
                : 'Merged Claude edits: ' . implode(', ', $merged));
            $message = $merged === []
                ? 'No new edits from Claude are waiting.'
                : 'Received ' . count($merged) . ' edit(s) from Claude: ' . implode(', ', $merged)
                    . '. The website is updating now; it usually takes 1–3 minutes.';
            if ($result['conflicts'] !== []) {
                $message .= ' Could not merge (conflicts with main): ' . implode(', ', $result['conflicts']) . '. Ask Claude to fix these.';
            }
            set_flash_message($merged === [] && $result['conflicts'] !== [] ? 'error' : 'success', $message);
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect($this->updatesReturnPath());
    }

    /** Update / Receive Claude return to Settings → Updates when started from there. */
    private function updatesReturnPath(): string
    {
        return ($_POST['return'] ?? '') === 'updates' ? '/admin/settings?tab=updates' : '/admin?section=overview';
    }

    public function uploadUpdatePackage(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            $file = $_FILES['package'] ?? null;
            if (!is_array($file)) {
                throw new InvalidArgumentException(
                    'No file arrived. The zip may be larger than the server allows ('
                    . \App\Services\UpdatePackageService::formatBytes(\App\Services\UpdatePackageService::uploadLimit()) . ').'
                );
            }
            $meta = (new \App\Services\UpdatePackageService(dirname(__DIR__, 3)))->upload($file);
            $this->auditSafely((int) $admin['id'], 'site.zip_upload', 'Uploaded ' . $meta['name']);
            set_flash_message('success', 'Uploaded ' . $meta['name'] . ' (' . $meta['files'] . ' files). Nothing has changed yet; select Extract to put it live.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin/settings?tab=updates');
    }

    public function extractUpdatePackage(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $result = (new \App\Services\UpdatePackageService(dirname(__DIR__, 3)))->extract();
            $this->auditSafely((int) $admin['id'], 'site.zip_extract', 'Extracted ' . $result['name'] . ' (' . $result['written'] . ' files)');
            set_flash_message('success', 'Extracted ' . $result['name'] . ': ' . $result['written'] . ' files updated'
                . ($result['skipped'] !== [] ? ', ' . count($result['skipped']) . ' protected files left unchanged (.env, var/, uploads)' : '')
                . '. The changes are live.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin/settings?tab=updates');
    }

    public function discardUpdatePackage(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        (new \App\Services\UpdatePackageService(dirname(__DIR__, 3)))->discard();
        set_flash_message('success', 'The uploaded zip was removed. Nothing on the website changed.');
        redirect('/admin/settings?tab=updates');
    }

    public function runTerminal(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        if (!self::terminalUnlocked()) {
            set_flash_message('error', 'Unlock the Terminal with your Admin PIN first.');
            redirect('/admin?section=terminal');
        }
        $line = (string) ($_POST['command'] ?? '');
        if (trim($line) === 'clear') {
            $_SESSION['_admin_terminal'] = [];
            redirect('/admin?section=terminal#terminal-end');
        }
        $terminal = new \App\Services\AdminTerminalService(app_db(), dirname(__DIR__, 3));
        $entry = ['command' => trim($line), 'time' => gmdate('H:i:s'), 'code' => 1, 'output' => ''];
        try {
            $parts = $terminal->parse($line);
            if ($terminal->needsPin($parts)) {
                (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            }
            $result = $terminal->run($parts);
            $entry['code'] = $result['code'];
            $entry['output'] = $result['output'];
            $this->auditSafely((int) $admin['id'], 'terminal.run', implode(' ', $parts) . ' (exit ' . $result['code'] . ')');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $entry['output'] = $exception->getMessage() . "\n";
        }
        $history = (array) ($_SESSION['_admin_terminal'] ?? []);
        $history[] = $entry;
        $_SESSION['_admin_terminal'] = array_slice($history, -30);
        redirect('/admin?section=terminal#terminal-end');
    }

    /** The Terminal opens with the Admin PIN and stays open for 30 minutes of this session. */
    public static function terminalUnlocked(): bool
    {
        return (int) ($_SESSION['_terminal_unlocked_until'] ?? 0) > time();
    }

    public function unlockTerminal(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $_SESSION['_terminal_unlocked_until'] = time() + 1800;
            $this->auditSafely((int) $admin['id'], 'terminal.unlock', 'Terminal unlocked for 30 minutes');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=terminal#terminal-end');
    }

    public function lockTerminal(): void
    {
        if ($this->requireAdmin() === null || !$this->validateCsrf()) {
            return;
        }
        unset($_SESSION['_terminal_unlocked_until']);
        redirect('/admin?section=terminal');
    }

    public function clearTerminal(): void
    {
        if ($this->requireAdmin() === null || !$this->validateCsrf()) {
            return;
        }
        $_SESSION['_admin_terminal'] = [];
        redirect('/admin?section=terminal');
    }

    public function setPin(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        $back = (string) ($_POST['return'] ?? 'terminal');
        $settingsReturn = $back === 'security';
        $back = array_key_exists($back, self::SECTIONS) ? $back : 'terminal';
        try {
            $pin = (string) ($_POST['new_pin'] ?? '');
            if (!hash_equals($pin, (string) ($_POST['new_pin_confirm'] ?? ''))) {
                throw new InvalidArgumentException('The two PINs did not match.');
            }
            $service = new \App\Services\AdminPinService(app_db());
            $service->set($pin, isset($_POST['current_pin']) ? (string) $_POST['current_pin'] : null);
            $this->auditSafely((int) $admin['id'], 'admin.pin', 'Admin PIN set');
            set_flash_message('success', 'Your Admin PIN is set.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect($settingsReturn ? '/admin/settings?tab=security' : '/admin?section=' . $back);
    }

    private function auditSafely(int $adminId, string $action, string $detail): void
    {
        try {
            app_db()->prepare(
                'INSERT INTO admin_audit_log (admin_user_id, action, target_user_id, detail, created_at) VALUES (:admin, :action, NULL, :detail, :now)'
            )->execute(['admin' => $adminId, 'action' => $action, 'detail' => mb_substr($detail, 0, 2000), 'now' => gmdate('Y-m-d H:i:s')]);
        } catch (\PDOException) {
            // The admin log table arrives with a later database update.
        }
    }

    public function settings(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null) {
            return;
        }

        $tab = (string) ($_GET['tab'] ?? 'launch');
        if (!array_key_exists($tab, self::SETTINGS_TABS)) {
            $tab = 'launch';
        }

        $configs = $this->integrationConfigs();
        $launch = $this->launchService($configs);
        render('admin/settings', [
            'title' => 'Admin settings',
            'user' => $admin,
            'tab' => $tab,
            'requirements' => $launch->requirements(),
            'serverChecks' => $launch->serverChecks(),
            'providerDefinitions' => IntegrationConfigService::definitions(),
            'providerStatuses' => $this->indexByProvider($configs->statuses()),
            'isLaunched' => $launch->isLaunched(),
            'demoUserCount' => $this->demoUsers()->count(),
            'demoUsers' => $tab === 'demo-users' ? $this->demoUsers()->list() : [],
            'demoAppCount' => $tab === 'demo-users' ? (new \App\Services\DemoAppService(app_db()))->count() : 0,
            'membershipPlans' => $tab === 'plans' ? (new MembershipPlanService(app_db()))->all() : [],
            'planMemberCounts' => $tab === 'plans' ? array_map(
                static fn (array $plan): int => (new MembershipPlanService(app_db()))->memberCount($plan['plan_key']),
                array_column((new MembershipPlanService(app_db()))->all(), null, 'plan_key')
            ) : [],
            'editPlanKey' => $tab === 'plans' && is_string($_GET['edit'] ?? null) ? $_GET['edit'] : null,
            'seatPacks' => $tab === 'plans' ? (new \App\Services\AddonPackService(app_db()))->packs(\App\Services\AddonPackService::SEATS) : [],
            'aiCreditPacks' => $tab === 'plans' ? (new \App\Services\AddonPackService(app_db()))->packs(\App\Services\AddonPackService::AI_CREDITS) : [],
            'editPack' => $tab === 'plans' && is_string($_GET['pack'] ?? null) ? $_GET['pack'] : null,
            'settingsTabs' => self::SETTINGS_TABS,
            'groupInfo' => $this->settingsGroupInfo($tab),
            'pinIsSet' => (new \App\Services\AdminPinService(app_db()))->isSet(),
            'flashMessage' => take_flash_message(),
        ]);
    }

    /** Read-only details shown on the grouped Settings tabs. @return array<string, mixed> */
    private function settingsGroupInfo(string $tab): array
    {
        $pdo = app_db();
        $count = static function (string $sql) use ($pdo): int {
            try {
                return (int) $pdo->query($sql)->fetchColumn();
            } catch (\PDOException) {
                return 0;
            }
        };

        return match ($tab) {
            'storage' => (function () use ($pdo): array {
                $driver = strtolower(trim((string) \App\Support\Env::get('APP_STORAGE_DRIVER', 'local'))) ?: 'local';

                return [
                    'driver' => $driver,
                    'readiness' => (new StorageProvisioner(dirname(__DIR__, 3)))->readiness($pdo),
                    'bucket' => (string) \App\Support\Env::get('R2_BUCKET', ''),
                    'plans' => (new MembershipPlanService($pdo))->all(true),
                    'packages' => \App\Services\StoragePackageService::all(),
                ];
            })(),
            'legal' => [
                'terms' => (new \App\Services\LegalPageService($pdo))->get('terms'),
                'privacy' => (new \App\Services\LegalPageService($pdo))->get('privacy'),
            ],
            'calendars' => [
                'personal' => $count('SELECT COUNT(*) FROM user_calendars WHERE team_id IS NULL'),
                'team' => $count('SELECT COUNT(*) FROM user_calendars WHERE team_id IS NOT NULL'),
                'events' => $count('SELECT COUNT(*) FROM calendar_events'),
                'upcoming' => $count("SELECT COUNT(*) FROM calendar_events WHERE starts_at >= '" . gmdate('Y-m-d H:i:s') . "'"),
            ],
            'apps' => [
                'total' => $count('SELECT COUNT(*) FROM appzone_items'),
                'published' => $count('SELECT COUNT(*) FROM appzone_items WHERE is_published = 1'),
                'paid' => $count('SELECT COUNT(*) FROM appzone_items WHERE price_cents > 0'),
                'premium' => $count('SELECT COUNT(*) FROM appzone_items WHERE is_premium = 1'),
                'developer_apps' => $count('SELECT COUNT(*) FROM appzone_items WHERE owner_user_id IS NOT NULL'),
                'installs' => $count('SELECT COUNT(*) FROM appzone_installs'),
                'demo' => (new \App\Services\DemoAppService($pdo))->count(),
            ],
            'security' => [
                'admins' => $pdo->query(
                    "SELECT u.user_id, u.first_name, u.last_name, u.email, a.role_key, a.created_at
                     FROM admin_users a JOIN users u ON u.id = a.user_id ORDER BY a.created_at"
                )->fetchAll(\PDO::FETCH_ASSOC),
                'log' => (function () use ($pdo): array {
                    try {
                        return $pdo->query(
                            'SELECT l.created_at, l.action, l.target_user_id, l.detail, u.first_name
                             FROM admin_audit_log l LEFT JOIN users u ON u.id = l.admin_user_id ORDER BY l.id DESC LIMIT 40'
                        )->fetchAll(\PDO::FETCH_ASSOC);
                    } catch (\PDOException) {
                        return [];
                    }
                })(),
            ],
            'website' => (function () use ($pdo): array {
                $status = new \App\Services\SiteStatusService($pdo, dirname(__DIR__, 3));

                return [
                    'offline' => $status->isOffline(),
                    'offline_since' => $status->offlineSince(),
                    'last_update' => $status->lastUpdate(),
                    'can_update' => $status->canUpdate(),
                    'app_url' => (string) \App\Support\Env::get('APP_URL', ''),
                    'debug' => \App\Support\Env::bool('APP_DEBUG'),
                ];
            })(),
            'updates' => (function () use ($pdo): array {
                $status = new \App\Services\SiteStatusService($pdo, dirname(__DIR__, 3));

                return [
                    'last_update' => $status->lastUpdate(),
                    'can_update' => $status->canUpdate(),
                    'zip_available' => \App\Services\UpdatePackageService::available(),
                    'upload_limit' => \App\Services\UpdatePackageService::uploadLimit(),
                    'pending' => (new \App\Services\UpdatePackageService(dirname(__DIR__, 3)))->pending(),
                ];
            })(),
            default => [],
        };
    }

    public function saveLegal(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        $page = (string) ($_POST['page'] ?? '');
        $action = (string) ($_POST['action'] ?? 'save');
        try {
            if ($action === 'publish' || $action === 'unpublish') {
                (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            }
            (new \App\Services\LegalPageService(app_db()))->save($page, (string) ($_POST['text'] ?? ''), $action === 'publish', $action === 'unpublish');
            $title = \App\Services\LegalPageService::PAGES[$page];
            $this->auditSafely((int) $admin['id'], 'legal.' . $action, $title);
            set_flash_message('success', match ($action) {
                'publish' => $title . ' published at /' . $page . '.',
                'unpublish' => $title . ' taken down.',
                default => $title . ' draft saved.',
            });
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin/settings?tab=legal#legal-' . preg_replace('/[^a-z]/', '', $page));
    }

    public function saveMembershipPlan(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        $planKey = is_string($_POST['plan_key'] ?? null) ? $_POST['plan_key'] : '';
        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $input = $this->planFormInput();
            (new MembershipPlanService(app_db()))->save($planKey, $input);
            $this->auditSafely((int) $admin['id'], 'plan.update', 'Saved plan ' . $input['display_name'] . ' (' . $planKey . ')');
            set_flash_message('success', $input['display_name'] . ' plan saved.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }

        redirect('/admin/settings?tab=plans');
    }

    public function createMembershipPlan(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $input = $this->planFormInput();
            $planKey = (new MembershipPlanService(app_db()))->create($input);
            $this->auditSafely((int) $admin['id'], 'plan.create', 'Created plan ' . $input['display_name'] . ' (' . $planKey . ')');
            set_flash_message('success', $input['display_name'] . ' plan created.'
                . ($input['enabled'] ? ' Members can choose it on their Billing page now.' : ' It stays hidden until you tick "Available to members".'));
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }

        redirect('/admin/settings?tab=plans');
    }

    public function setPlanAvailability(): void
    {
        $this->planAction(function (MembershipPlanService $plans, string $planKey, array $admin): string {
            $available = ($_POST['enabled'] ?? '') === '1';
            $plans->setAvailable($planKey, $available);
            $this->auditSafely((int) $admin['id'], 'plan.availability', $planKey . ($available ? ' available' : ' hidden'));

            return $plans->get($planKey)['display_name'] . ($available ? ' is now available to members.' : ' is hidden from members.');
        });
    }

    public function setBestValuePlan(): void
    {
        $this->planAction(function (MembershipPlanService $plans, string $planKey, array $admin): string {
            $on = ($_POST['best_value'] ?? '') === '1';
            $plans->setBestValue($on ? $planKey : null);
            $this->auditSafely((int) $admin['id'], 'plan.best_value', $on ? $planKey : 'cleared');

            return $on ? $plans->get($planKey)['display_name'] . ' is now marked Best Value.' : 'No plan is marked Best Value.';
        });
    }

    public function duplicatePlan(): void
    {
        $newKey = null;
        $this->planAction(function (MembershipPlanService $plans, string $planKey, array $admin) use (&$newKey): string {
            $newKey = $plans->duplicate($planKey);
            $this->auditSafely((int) $admin['id'], 'plan.duplicate', $planKey . ' → ' . $newKey);

            return 'Copy created and hidden from members. Edit it below, then tick Available.';
        }, static fn (): string => $newKey !== null ? '/admin/settings?tab=plans&edit=' . rawurlencode($newKey) : '/admin/settings?tab=plans');
    }

    public function deletePlan(): void
    {
        $this->planAction(function (MembershipPlanService $plans, string $planKey, array $admin): string {
            $name = $plans->get($planKey)['display_name'];
            $plans->delete($planKey);
            $this->auditSafely((int) $admin['id'], 'plan.delete', $name . ' (' . $planKey . ')');

            return $name . ' deleted.';
        });
    }

    /** Create or edit a Team Member Seat Pack or AI Credit Pack. */
    public function savePack(): void
    {
        $this->packAction(function (\App\Services\AddonPackService $packs, array $admin): string {
            $dollars = static function (string $field): ?int {
                $value = trim((string) ($_POST[$field] ?? ''));
                if ($value === '') {
                    return null;
                }
                if (!preg_match('/\A\d{1,7}(?:\.\d{1,2})?\z/', $value)) {
                    throw new InvalidArgumentException('Enter prices like 49.99.');
                }

                return (int) round((float) $value * 100);
            };
            $quantity = trim((string) ($_POST['quantity'] ?? ''));
            if (!preg_match('/\A\d{1,9}\z/', $quantity)) {
                throw new InvalidArgumentException('Enter a whole number.');
            }
            $monthly = $dollars('monthly_price') ?? 0;
            $yearly = $dollars('yearly_price');
            $enabled = ($_POST['enabled'] ?? '') === '1';
            $id = filter_var($_POST['pack_id'] ?? null, FILTER_VALIDATE_INT);
            if ($id !== false && $id !== null && $id > 0) {
                $packs->save((int) $id, (int) $quantity, $monthly, $yearly, $enabled);
                $kind = $packs->get((int) $id)['kind'];
                $this->auditSafely((int) $admin['id'], 'pack.update', $kind . ' #' . $id);
            } else {
                $kind = (string) ($_POST['kind'] ?? '');
                $id = $packs->create($kind, (int) $quantity, $monthly, $yearly, $enabled);
                $this->auditSafely((int) $admin['id'], 'pack.create', $kind . ' #' . $id);
            }

            return \App\Services\AddonPackService::label($kind, (int) $quantity) . ' pack saved.';
        });
    }

    public function setPackAvailability(): void
    {
        $this->packAction(function (\App\Services\AddonPackService $packs, array $admin): string {
            $id = (int) ($_POST['pack_id'] ?? 0);
            $available = ($_POST['enabled'] ?? '') === '1';
            $packs->setAvailable($id, $available);
            $this->auditSafely((int) $admin['id'], 'pack.availability', '#' . $id . ($available ? ' available' : ' hidden'));

            return $available ? 'Pack is now available to members.' : 'Pack is hidden from members.';
        });
    }

    public function deletePack(): void
    {
        $this->packAction(function (\App\Services\AddonPackService $packs, array $admin): string {
            $id = (int) ($_POST['pack_id'] ?? 0);
            $packs->delete($id);
            $this->auditSafely((int) $admin['id'], 'pack.delete', '#' . $id);

            return 'Pack deleted. Members who already bought it keep it.';
        });
    }

    private function packAction(callable $action): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            set_flash_message('success', $action(new \App\Services\AddonPackService(app_db()), $admin));
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin/settings?tab=plans#packs');
    }

    /** Admin → Storage → Cloudflare R2: real round trips against both buckets. */
    public function r2LiveCheck(): void
    {
        $this->r2Action(function (\PDO $pdo): string {
            $results = (new \App\Services\R2BucketService($pdo))->liveCheck();
            $passed = $results !== [] && !in_array(false, array_column($results, 'ok'), true);
            $value = json_encode(['at' => gmdate('Y-m-d H:i:s'), 'passed' => $passed, 'steps' => $results], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $update = $pdo->prepare("UPDATE platform_settings SET value_text = :value, updated_at = :now WHERE setting_key = 'r2_live_check'");
            $update->execute(['value' => $value, 'now' => gmdate('Y-m-d H:i:s')]);
            if ($update->rowCount() === 0) {
                $pdo->prepare("INSERT INTO platform_settings (setting_key, value_text, updated_at) VALUES ('r2_live_check', :value, :now)")
                    ->execute(['value' => $value, 'now' => gmdate('Y-m-d H:i:s')]);
            }
            if (!$passed) {
                throw new RuntimeException('The R2 check found a problem. See the steps below.');
            }

            return 'Cloudflare R2 works: both buckets passed every step.';
        }, false);
    }

    /** Copies files from the old bucket into the storage bucket (copy, verify, never delete). Needs the Admin PIN. */
    public function r2MoveFiles(): void
    {
        $this->r2Action(static fn (\PDO $pdo): string => (new \App\Services\R2BucketService($pdo))->moveFromOldBucket(20)['message'], true);
    }

    /** Empty drives in the new storage bucket for every member (nothing copied from the old bucket). Needs the Admin PIN. */
    public function r2StartFresh(): void
    {
        $this->r2Action(static fn (\PDO $pdo): string => 'Fresh start done: ' . (new \App\Services\R2BucketService($pdo))->startFresh() . ' drives now have empty folders in R2, and space used was reset.', true);
    }

    public function r2Recount(): void
    {
        $this->r2Action(static fn (\PDO $pdo): string => 'Counted the files on ' . (new \App\Services\R2BucketService($pdo))->recount() . ' drives.', false);
    }

    public function r2ClearFailures(): void
    {
        $this->r2Action(static function (\PDO $pdo): string {
            \App\Services\StorageActivityService::resolveFailures($pdo);

            return 'Failed operations marked as handled.';
        }, false);
    }

    private function r2Action(callable $action, bool $needsPin): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            if ($needsPin) {
                (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            }
            set_flash_message('success', $action(app_db()));
        } catch (InvalidArgumentException | RuntimeException | \PDOException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin?section=storage#r2');
    }

    /** PIN-checked plan actions from the Plans list. */
    private function planAction(callable $action, ?callable $redirectTo = null): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null || !$this->validateCsrf()) {
            return;
        }
        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            set_flash_message('success', $action(new MembershipPlanService(app_db()), (string) ($_POST['plan_key'] ?? ''), $admin));
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect($redirectTo !== null ? $redirectTo() : '/admin/settings?tab=plans');
    }

    /** Reads the Create / Edit plan form. Prices arrive as dollars ("49.99"). @return array<string, mixed> */
    private function planFormInput(): array
    {
        $dollars = static function (string $field): ?int {
            $value = trim((string) ($_POST[$field] ?? ''));
            if ($value === '') {
                return null;
            }
            if (!preg_match('/\A\d{1,7}(?:\.\d{1,2})?\z/', $value)) {
                throw new InvalidArgumentException('Enter prices like 49.99.');
            }

            return (int) round((float) $value * 100);
        };
        $whole = static function (string $field): int {
            $value = trim((string) ($_POST[$field] ?? ''));
            if (!preg_match('/\A\d{1,9}\z/', $value)) {
                throw new InvalidArgumentException('Enter whole numbers for tokens, storage and team seats.');
            }

            return (int) $value;
        };
        $isFree = ($_POST['is_free'] ?? '') === '1';

        return [
            'display_name' => (string) ($_POST['display_name'] ?? ''),
            'description' => (string) ($_POST['description'] ?? ''),
            'is_free' => $isFree,
            'monthly_price_cents' => $isFree ? 0 : ($dollars('monthly_price') ?? 0),
            'yearly_price_cents' => $isFree ? null : $dollars('yearly_price'),
            'ai_tokens' => $whole('ai_tokens'),
            'storage_gb' => $whole('storage_gb'),
            'team_seats' => $whole('team_seats'),
            'free_app_downloads' => ($_POST['free_app_downloads'] ?? '') === '1',
            'paid_app_downloads' => ($_POST['paid_app_downloads'] ?? '') === '1',
            'support_level' => (string) ($_POST['support_level'] ?? ''),
            'team_messaging' => ($_POST['team_messaging'] ?? '') === '1',
            'enabled' => ($_POST['enabled'] ?? '') === '1',
        ];
    }

    public function saveIntegration(): void
    {
        if ($this->requireAdmin() === null || !$this->validateCsrf()) {
            return;
        }

        $provider = (string) ($_POST['provider'] ?? '');
        $configs = $this->integrationConfigs();

        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $configs->save($provider, $_POST);
            if (($_POST['action'] ?? '') === 'test') {
                $credentials = $configs->requiredCredentials($provider);
                $result = (new IntegrationVerifier())->verify($provider, $credentials);
                $configs->recordTest($provider, $result['success'], $result['message']);
                set_flash_message($result['success'] ? 'success' : 'error', $result['message']);
            } else {
                set_flash_message('success', 'Credentials saved encrypted. Test the connection before launch.');
            }
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }

        redirect('/admin/settings?tab=launch');
    }

    public function testIntegration(): void
    {
        $this->saveIntegration();
    }

    public function launch(): void
    {
        if ($this->requireAdmin() === null || !$this->validateCsrf()) {
            return;
        }

        try {
            (new \App\Services\AdminPinService(app_db()))->require((string) ($_POST['pin'] ?? ''));
            $this->launchService($this->integrationConfigs())->markLaunchReady();
            set_flash_message(
                'success',
                'ONSLO AI is marked launch-ready in this application. This action does not deploy code or activate unfinished product modules.'
            );
        } catch (RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }

        redirect('/admin');
    }

    public function dismissLaunchChecklist(): void
    {
        if ($this->requireAdmin() === null || !$this->validateCsrf()) {
            return;
        }

        $_SESSION['_launch_checklist_dismissed'] = true;
        redirect('/admin');
    }

    public function createDemoUsers(): void
    {
        if ($this->requireAdmin() === null || !$this->validateCsrf()) {
            return;
        }

        $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_INT);
        try {
            if ($amount === false) {
                throw new InvalidArgumentException('Enter a whole number between 1 and 100.');
            }
            if (function_exists('set_time_limit')) {
                @set_time_limit(600);
            }
            $stats = $this->demoUsers()->createRealistic($amount);
            set_flash_message('success', sprintf(
                'Created %d demo users: %d paid Host Members, %d Team Members, %d free members, and %d who cancelled a paid plan.',
                $stats['created'],
                $stats['hosts'],
                $stats['members'],
                $stats['free'],
                $stats['cancelled']
            ));
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }

        redirect('/admin/settings?tab=demo-users');
    }

    /** One step of a demo add/remove, called repeatedly by the progress bar. Returns JSON. */
    public function demoBatch(): void
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        $user = current_user();
        if ($user === null || !$user['is_admin']) {
            http_response_code(403);
            echo json_encode(['error' => 'Admins only.']);

            return;
        }
        if (!Csrf::isValid(isset($_POST['_token']) ? (string) $_POST['_token'] : null)) {
            http_response_code(419);
            echo json_encode(['error' => 'This page expired. Refresh and try again.']);

            return;
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        try {
            $result = match ((string) ($_POST['job'] ?? '')) {
                'users-add' => $this->demoUsers()->createRealistic(max(1, min(20, (int) ($_POST['size'] ?? 10)))),
                'users-remove' => ['removed' => $this->demoUsers()->removeBatch(max(1, min(50, (int) ($_POST['size'] ?? 10))))],
                'apps-add' => (new \App\Services\DemoAppService(app_db()))->create(max(1, min(25, (int) ($_POST['size'] ?? 5)))),
                'apps-remove' => ['removed' => (new \App\Services\DemoAppService(app_db()))->removeAll()],
                default => throw new InvalidArgumentException('Unknown demo job.'),
            };
            $result['remaining_users'] = $this->demoUsers()->count();
            $result['remaining_apps'] = (new \App\Services\DemoAppService(app_db()))->count();
            echo json_encode(['ok' => true] + $result, JSON_THROW_ON_ERROR);
        } catch (\Throwable $exception) {
            http_response_code(500);
            echo json_encode(['error' => $exception->getMessage()]);
        }
    }

    public function createDemoApps(): void
    {
        if ($this->requireAdmin() === null || !$this->validateCsrf()) {
            return;
        }
        try {
            $stats = (new \App\Services\DemoAppService(app_db()))->create(max(1, min(50, (int) ($_POST['amount'] ?? 50))));
            set_flash_message('success', sprintf(
                'Added %d demo apps: %d free, %d paid (%d premium), %d owned by demo users.',
                $stats['created'], $stats['free'], $stats['paid'], $stats['premium'], $stats['owned_by_demo_users']
            ));
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/admin/settings?tab=demo-users');
    }

    public function removeDemoApps(): void
    {
        if ($this->requireAdmin() === null || !$this->validateCsrf()) {
            return;
        }
        $removed = (new \App\Services\DemoAppService(app_db()))->removeAll();
        set_flash_message('success', "Removed {$removed} demo apps with their ratings and installs.");
        redirect('/admin/settings?tab=demo-users');
    }

    public function removeDemoUsers(): void
    {
        if ($this->requireAdmin() === null || !$this->validateCsrf()) {
            return;
        }
        if (($_POST['confirm_remove'] ?? '') !== 'yes') {
            set_flash_message('error', 'Confirm demo-user deletion before continuing.');
            redirect('/admin/settings?tab=demo-users');
        }

        try {
            $removed = $this->demoUsers()->removeAll();
            set_flash_message('success', "Removed {$removed} demo user accounts and their private storage.");
        } catch (RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }

        redirect('/admin/settings?tab=demo-users');
    }

    private function requireAdmin(): ?array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }
        if (\App\Auth\Gate::denies($user, 'admin.access')) {
            http_response_code(403);
            render('error', [
                'title' => 'Access denied',
                'message' => 'This area is restricted to Super Admin accounts.',
            ], 403);

            return null;
        }

        return $user;
    }

    private function validateCsrf(): bool
    {
        if (Csrf::isValid(isset($_POST['_token']) ? (string) $_POST['_token'] : null)) {
            return true;
        }

        render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);

        return false;
    }

    private function integrationConfigs(): IntegrationConfigService
    {
        return new IntegrationConfigService(app_db(), new ApiSecretCipher());
    }

    private function launchService(IntegrationConfigService $configs): PlatformLaunchService
    {
        return new PlatformLaunchService(
            app_db(),
            $configs,
            new ApiSecretCipher(),
            new StorageProvisioner(dirname(__DIR__, 3))
        );
    }

    private function demoUsers(): DemoUserService
    {
        $pdo = app_db();
        $storage = new StorageProvisioner(dirname(__DIR__, 3));
        $registration = new RegistrationService($pdo, new UserIdGenerator($pdo), $storage);

        return new DemoUserService($pdo, $registration, $storage);
    }

    private function indexByProvider(array $statuses): array
    {
        $indexed = [];
        foreach ($statuses as $status) {
            $indexed[$status['key']] = $status;
        }

        return $indexed;
    }
}
