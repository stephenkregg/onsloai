<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AiBudgetService;
use App\Services\AiTokenPackageService;
use App\Services\IntegrationConfigService;
use App\Services\MembershipPlanService;
use App\Services\StoragePackageService;
use App\Services\StripeBillingService;
use App\Support\Csrf;
use PDO;
use RuntimeException;

final class BillingController
{
    public function index(): void
    {
        $user = $this->requireWorkspaceUser();
        $pdo = app_db();
        $billing = $this->billingService($pdo);
        $membership = $billing->membership((int) $user['id']);
        $planService = new MembershipPlanService($pdo);
        $plans = $planService->available();
        try {
            $currentPlan = $planService->get($membership['plan_key']);
        } catch (RuntimeException) {
            $currentPlan = $planService->get('free');
        }
        $tokenStatus = (new AiBudgetService($pdo))->status((int) $user['id']);
        $storageQuota = $pdo->prepare('SELECT quota_bytes FROM storage_accounts WHERE user_id = :user_id');
        $storageQuota->execute(['user_id' => $user['id']]);
        $canPurchaseStorage = $billing->hasPaidMembership($membership)
            && in_array($membership['status'], ['active', 'trialing'], true);

        render('billing/index', [
            'title' => 'Billing & membership',
            'user' => $user,
            'membership' => $membership,
            'plans' => $plans,
            'currentPlan' => $currentPlan,
            'hasActiveSubscription' => $membership['stripe_subscription_id'] !== null
                && in_array($membership['status'], ['active', 'trialing', 'past_due'], true),
            'tokenStatus' => $tokenStatus,
            'tokenPackages' => AiTokenPackageService::all(),
            'aiCreditPacks' => (new \App\Services\AddonPackService($pdo))->packs(\App\Services\AddonPackService::AI_CREDITS, true),
            'aiCreditSubscriptions' => (new \App\Services\AddonPackService($pdo))->subscriptionsForUser((int) $user['id'], \App\Services\AddonPackService::AI_CREDITS),
            'storagePackages' => StoragePackageService::all(),
            'storageAddons' => (new StoragePackageService($pdo))->subscriptionsForUser((int) $user['id']),
            'storageQuotaBytes' => (int) $storageQuota->fetchColumn(),
            'canPurchaseStorage' => $canPurchaseStorage,
            'checkoutState' => is_string($_GET['checkout'] ?? null) ? $_GET['checkout'] : '',
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function checkout(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        try {
            $url = $this->billingService(app_db())->createCheckoutSession(
                (int) $user['id'],
                (string) $user['email'],
                (string) ($user['first_name'] . ' ' . $user['last_name']),
                is_string($_POST['plan_key'] ?? null) ? $_POST['plan_key'] : 'pro',
                ($_POST['period'] ?? '') === 'year' ? 'year' : 'month'
            );
            redirect($url);
        } catch (RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/billing');
        }
    }

    /** Main menu → Upgrade: only plans above the member's current plan, plus extra storage and tokens. */
    public function upgrade(): void
    {
        $user = $this->requireWorkspaceUser();
        $pdo = app_db();
        $billing = $this->billingService($pdo);
        $membership = $billing->membership((int) $user['id']);
        $planService = new MembershipPlanService($pdo);
        try {
            $currentPlan = $planService->get($membership['plan_key']);
        } catch (RuntimeException) {
            $currentPlan = $planService->get('free');
        }
        $higher = array_values(array_filter(
            $planService->available(),
            static fn (array $plan): bool => MembershipPlanService::isPaid($plan) && $plan['price_cents'] > $currentPlan['price_cents']
        ));

        render('upgrade/index', [
            'title' => 'Upgrade',
            'user' => $user,
            'plans' => $higher,
            'currentPlan' => $currentPlan,
            'membership' => $membership,
            'hasActiveSubscription' => $membership['stripe_subscription_id'] !== null
                && in_array($membership['status'], ['active', 'trialing', 'past_due'], true),
            'usage' => (new \App\Services\UsageLimitService($pdo))->status((int) $user['id']),
            'seatPacks' => (new \App\Services\AddonPackService($pdo))->packs(\App\Services\AddonPackService::SEATS, true),
            'seatSubscriptions' => (new \App\Services\AddonPackService($pdo))->subscriptionsForUser((int) $user['id'], \App\Services\AddonPackService::SEATS),
            'aiCreditPacks' => (new \App\Services\AddonPackService($pdo))->packs(\App\Services\AddonPackService::AI_CREDITS, true),
            'aiCreditSubscriptions' => (new \App\Services\AddonPackService($pdo))->subscriptionsForUser((int) $user['id'], \App\Services\AddonPackService::AI_CREDITS),
            'isPaidHost' => (new \App\Services\TeamService($pdo))->isPaidHost((int) $user['id']),
            'checkoutState' => is_string($_GET['checkout'] ?? null) ? $_GET['checkout'] : '',
            'flashMessage' => take_flash_message(),
        ]);
    }

    /** Subscribe to a Team Member Seat Pack or AI Credit Pack. */
    public function buyPack(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $packId = filter_var($_POST['pack_id'] ?? null, FILTER_VALIDATE_INT);
        try {
            if ($packId === false || $packId === null) {
                throw new RuntimeException('Choose a pack.');
            }
            redirect($this->billingService(app_db())->createAddonCheckoutSession(
                (int) $user['id'],
                (string) $user['email'],
                (string) ($user['first_name'] . ' ' . $user['last_name']),
                (int) $packId,
                ($_POST['period'] ?? '') === 'year' ? 'year' : 'month'
            ));
        } catch (RuntimeException | \InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/upgrade');
    }

    public function changePlan(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        try {
            $this->billingService(app_db())->changeSubscriptionPlan((int) $user['id'], (string) ($_POST['plan_key'] ?? ''));
            set_flash_message('success', 'Upgrade sent to Stripe. The prorated difference is charged now, and your new limits appear as soon as Stripe confirms (usually within a minute).');
        } catch (RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/upgrade');
    }

    /** Moves the account to another free plan. Paid plans go through Stripe Checkout instead. */
    public function chooseFreePlan(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $pdo = app_db();
        $planKey = is_string($_POST['plan_key'] ?? null) ? $_POST['plan_key'] : '';
        try {
            $plans = new MembershipPlanService($pdo);
            $plan = $plans->get($planKey);
            if (!$plan['enabled'] || MembershipPlanService::isPaid($plan) || $planKey === 'admin') {
                throw new RuntimeException('That plan is not available.');
            }
            $membership = $this->billingService($pdo)->membership((int) $user['id']);
            if ($membership['stripe_subscription_id'] !== null && in_array($membership['status'], ['active', 'trialing', 'past_due'], true)) {
                throw new RuntimeException('Cancel your paid membership under Manage subscription first. You can switch when it ends.');
            }
            $pdo->prepare('UPDATE memberships SET plan_key = :plan_key, updated_at = :now WHERE user_id = :user_id')
                ->execute(['plan_key' => $planKey, 'now' => gmdate('Y-m-d H:i:s'), 'user_id' => $user['id']]);
            $plans->synchronizeStorageQuota((int) $user['id'], (int) $plan['storage_quota_bytes']);
            $pdo->prepare('UPDATE ai_budgets SET budget_tokens = :tokens, updated_at = :now WHERE user_id = :user_id')
                ->execute(['tokens' => $plan['ai_budget_tokens'], 'now' => gmdate('Y-m-d H:i:s'), 'user_id' => $user['id']]);
            set_flash_message('success', 'You are now on the ' . $plan['display_name'] . ' plan.');
        } catch (RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/billing');
    }

    public function portal(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        try {
            $url = $this->billingService(app_db())->createPortalSession((int) $user['id']);
            redirect($url);
        } catch (RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/billing');
        }
    }

    public function purchaseAiTokens(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        $packageKey = $_POST['package_key'] ?? null;
        if (!is_string($packageKey)) {
            set_flash_message('error', 'Choose a valid AI token package.');
            redirect('/billing#ai-token-packages');
        }

        try {
            $url = $this->billingService(app_db())->createAiTokenCheckoutSession(
                (int) $user['id'],
                (string) $user['email'],
                $packageKey
            );
            redirect($url);
        } catch (\InvalidArgumentException|RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/billing#ai-token-packages');
        }
    }

    public function purchaseStoragePackage(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        $packageKey = $_POST['package_key'] ?? null;
        if (!is_string($packageKey)) {
            set_flash_message('error', 'Choose a valid storage package.');
            redirect('/billing#storage-packages');
        }

        try {
            $url = $this->billingService(app_db())->createStorageAddonCheckoutSession(
                (int) $user['id'],
                $packageKey
            );
            redirect($url);
        } catch (\InvalidArgumentException|RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/billing#storage-packages');
        }
    }

    public function webhook(): void
    {
        $payload = file_get_contents('php://input');
        if (!is_string($payload) || $payload === '') {
            http_response_code(400);
            echo 'Invalid Stripe event.';

            return;
        }

        try {
            $this->billingService(app_db())->processWebhook(
                $payload,
                (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '')
            );
        } catch (\InvalidArgumentException $exception) {
            http_response_code(400);
            echo 'Invalid Stripe event.';

            return;
        }

        http_response_code(200);
        header('Content-Type: application/json');
        echo '{"received":true}';
    }

    private function requireWorkspaceUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }
        if ($user['is_admin']) {
            redirect('/admin');
        }

        return $user;
    }

    private function validateCsrf(): bool
    {
        $token = $_POST['_token'] ?? null;
        if (Csrf::isValid(is_string($token) ? $token : null)) {
            return true;
        }
        render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);

        return false;
    }

    private function billingService(PDO $pdo): StripeBillingService
    {
        return new StripeBillingService($pdo, new IntegrationConfigService($pdo, new \App\Services\ApiSecretCipher()));
    }
}
