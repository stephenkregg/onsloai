<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use Closure;
use PDO;
use PDOException;
use RuntimeException;

final class StripeBillingService
{
    private readonly StripeApiClient $stripe;

    /**
     * @param null|Closure(string, string, array<string, mixed>, string, ?string): array{status: int, body: string} $requester
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly IntegrationConfigService $integrations,
        ?Closure $requester = null
    ) {
        $this->stripe = new StripeApiClient($integrations, $requester);
    }

    /** Starts Stripe Checkout for any paid plan made in Admin → Settings → Plans. $period is "month" or "year". */
    public function createCheckoutSession(int $userId, string $email, string $name, string $planKey = 'pro', string $period = 'month'): string
    {
        $plans = new MembershipPlanService($this->pdo);
        try {
            $plan = $plans->get($planKey);
        } catch (RuntimeException) {
            throw new RuntimeException('That plan is not available.');
        }
        if (!$plan['enabled'] || !MembershipPlanService::isPaid($plan)) {
            throw new RuntimeException('That plan is not currently available.');
        }
        if (!in_array($period, ['month', 'year'], true)) {
            throw new RuntimeException('Choose monthly or yearly billing.');
        }
        $amount = $period === 'year' ? $plan['yearly_price_cents'] : $plan['price_cents'];
        if ($amount === null || $amount < 100) {
            throw new RuntimeException('That plan is not offered yearly.');
        }

        $membership = $this->membership($userId);
        if ($membership['stripe_subscription_id'] !== null && in_array($membership['status'], ['active', 'trialing', 'past_due'], true)) {
            throw new RuntimeException('You already have an active paid membership. To change plans, cancel it under Manage subscription, then choose the new plan when it ends.');
        }

        $customerId = $membership['stripe_customer_id'];
        if (!is_string($customerId) || $customerId === '' || !str_starts_with($customerId, 'cus_')) {
            $customer = $this->stripe->request('POST', 'customers', [
                'email' => $email,
                'name' => $name,
                'metadata' => ['garwin_user_id' => (string) $userId],
            ], 'garwin-customer-' . $userId);
            $customerId = $customer['id'] ?? null;
            if (!is_string($customerId) || !str_starts_with($customerId, 'cus_')) {
                throw new RuntimeException('Stripe did not return a valid billing customer.');
            }
            $saveCustomer = $this->pdo->prepare(
                'UPDATE memberships SET stripe_customer_id = :customer_id, updated_at = :updated_at
                 WHERE user_id = :user_id'
            );
            $saveCustomer->execute([
                'customer_id' => $customerId,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'user_id' => $userId,
            ]);
        }

        $baseUrl = $this->applicationUrl();
        $session = $this->stripe->request('POST', 'checkout/sessions', [
            'mode' => 'subscription',
            'customer' => $customerId,
            'client_reference_id' => (string) $userId,
            'success_url' => $baseUrl . '/billing?checkout=success',
            'cancel_url' => $baseUrl . '/billing?checkout=cancel',
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'usd',
                    'unit_amount' => $amount,
                    'recurring' => ['interval' => $period],
                    'product_data' => ['name' => 'ONSLO AI ' . $plan['display_name'] . ' membership'],
                ],
            ]],
            'metadata' => [
                'garwin_user_id' => (string) $userId,
                'plan_key' => $plan['plan_key'],
                'billing_period' => $period,
            ],
            'subscription_data' => [
                'metadata' => [
                    'garwin_user_id' => (string) $userId,
                    'plan_key' => $plan['plan_key'],
                    'billing_period' => $period,
                ],
            ],
        ], 'garwin-checkout-' . bin2hex(random_bytes(16)));
        $checkoutUrl = $session['url'] ?? null;
        if (!is_string($checkoutUrl) || parse_url($checkoutUrl, PHP_URL_SCHEME) !== 'https'
            || parse_url($checkoutUrl, PHP_URL_HOST) !== 'checkout.stripe.com') {
            throw new RuntimeException('Stripe did not return a valid checkout link.');
        }

        return $checkoutUrl;
    }

    /**
     * Upgrades an active subscription to a higher plan in place. Stripe charges the prorated difference
     * straight away, and the subscription webhook then moves the member onto the new plan.
     * Only upgrades: a cheaper plan still goes through cancelling under Manage subscription.
     */
    public function changeSubscriptionPlan(int $userId, string $planKey): void
    {
        $plans = new MembershipPlanService($this->pdo);
        $membership = $this->membership($userId);
        $subscriptionId = $membership['stripe_subscription_id'];
        if (!is_string($subscriptionId) || !in_array($membership['status'], ['active', 'trialing', 'past_due'], true)) {
            throw new RuntimeException('There is no active subscription to upgrade. Choose a plan to subscribe instead.');
        }
        try {
            $current = $plans->get($membership['plan_key']);
            $target = $plans->get($planKey);
        } catch (RuntimeException) {
            throw new RuntimeException('That plan is not available.');
        }
        if (!$target['enabled'] || !MembershipPlanService::isPaid($target) || $target['plan_key'] === $current['plan_key']
            || $target['price_cents'] <= $current['price_cents']) {
            throw new RuntimeException('Only a higher plan can be chosen here. To move to a smaller plan, cancel under Manage subscription.');
        }

        $subscription = $this->stripe->request('GET', 'subscriptions/' . rawurlencode($subscriptionId));
        $item = $subscription['items']['data'][0] ?? null;
        $itemId = is_array($item) ? ($item['id'] ?? null) : null;
        $interval = is_array($item) ? ($item['price']['recurring']['interval'] ?? 'month') : 'month';
        if (!is_string($itemId) || !str_starts_with($itemId, 'si_')) {
            throw new RuntimeException('Stripe did not return the subscription details. Try again in a minute.');
        }
        $period = $interval === 'year' ? 'year' : 'month';
        $amount = $period === 'year' ? $target['yearly_price_cents'] : $target['price_cents'];
        if ($amount === null || $amount < 100) {
            throw new RuntimeException('That plan is not offered yearly. Switch to monthly billing under Manage subscription first.');
        }

        $product = $this->stripe->request('POST', 'products', [
            'name' => 'ONSLO AI ' . $target['display_name'] . ' membership',
            'metadata' => ['plan_key' => $target['plan_key']],
        ], 'garwin-plan-product-' . $target['plan_key'] . '-' . $amount . '-' . $period);
        $productId = $product['id'] ?? null;
        if (!is_string($productId) || !str_starts_with($productId, 'prod_')) {
            throw new RuntimeException('Stripe did not create the plan product.');
        }

        $this->stripe->request('POST', 'subscriptions/' . rawurlencode($subscriptionId), [
            'items' => [[
                'id' => $itemId,
                'price_data' => [
                    'currency' => 'usd',
                    'product' => $productId,
                    'unit_amount' => $amount,
                    'recurring' => ['interval' => $period],
                ],
            ]],
            'proration_behavior' => 'always_invoice',
            'cancel_at_period_end' => 'false',
            'metadata' => [
                'garwin_user_id' => (string) $userId,
                'plan_key' => $target['plan_key'],
                'billing_period' => $period,
            ],
        ], 'garwin-upgrade-' . $userId . '-' . $target['plan_key'] . '-' . bin2hex(random_bytes(8)));
    }

    public function createPortalSession(int $userId): string
    {
        $membership = $this->membership($userId);
        $customerId = $membership['stripe_customer_id'];
        if (!is_string($customerId) || $customerId === '' || !str_starts_with($customerId, 'cus_')) {
            throw new RuntimeException('No Stripe billing account is linked to this membership.');
        }

        $session = $this->stripe->request('POST', 'billing_portal/sessions', [
            'customer' => $customerId,
            'return_url' => $this->applicationUrl() . '/billing',
        ]);
        $portalUrl = $session['url'] ?? null;
        if (!is_string($portalUrl) || parse_url($portalUrl, PHP_URL_SCHEME) !== 'https'
            || parse_url($portalUrl, PHP_URL_HOST) !== 'billing.stripe.com') {
            throw new RuntimeException('Stripe did not return a valid billing portal link.');
        }

        return $portalUrl;
    }

    public function createAppZoneCheckoutSession(
        int $userId,
        string $email,
        string $name,
        int $appId
    ): string {
        $item = $this->pdo->prepare(
            'SELECT name, launch_url, price_cents FROM appzone_items WHERE id = :id AND is_published = 1'
        );
        $item->execute(['id' => $appId]);
        $app = $item->fetch(PDO::FETCH_ASSOC);
        if ($app === false || in_array((string) $app['launch_url'], ['/dashboard', '/settings'], true)
            || (int) $app['price_cents'] < 1) {
            throw new RuntimeException('That paid AppZone item is not available.');
        }

        $installed = $this->pdo->prepare(
            'SELECT 1 FROM appzone_installs WHERE app_id = :app_id AND user_id = :user_id LIMIT 1'
        );
        $installed->execute(['app_id' => $appId, 'user_id' => $userId]);
        if ($installed->fetchColumn() !== false) {
            throw new RuntimeException('This app is already in your workspace.');
        }

        $baseUrl = $this->applicationUrl();
        $pendingStatement = $this->pdo->prepare(
            'SELECT purchase_id, checkout_url, expires_at, created_at
             FROM appzone_checkout_sessions
             WHERE app_id = :app_id AND user_id = :user_id AND status = :status
             ORDER BY created_at DESC LIMIT 1'
        );
        $pendingStatement->execute(['app_id' => $appId, 'user_id' => $userId, 'status' => 'pending']);
        $pending = $pendingStatement->fetch(PDO::FETCH_ASSOC);
        if ($pending !== false) {
            $expiresAt = filter_var($pending['expires_at'], FILTER_VALIDATE_INT);
            if ($expiresAt !== false && $expiresAt > time()
                && is_string($pending['checkout_url'])
                && parse_url($pending['checkout_url'], PHP_URL_SCHEME) === 'https'
                && parse_url($pending['checkout_url'], PHP_URL_HOST) === 'checkout.stripe.com') {
                return $pending['checkout_url'];
            }
            $createdAt = strtotime((string) $pending['created_at']);
            if ($expiresAt === false && $createdAt !== false && $createdAt > time() - 120) {
                throw new RuntimeException('Your AppZone checkout is being prepared. Try again shortly.');
            }
            $this->pdo->prepare(
                'UPDATE appzone_checkout_sessions SET status = :failed_status WHERE purchase_id = :purchase_id'
            )->execute(['failed_status' => 'failed', 'purchase_id' => $pending['purchase_id']]);
        }

        $purchaseId = bin2hex(random_bytes(16));
        $this->pdo->prepare(
            'INSERT INTO appzone_checkout_sessions
             (purchase_id, user_id, app_id, amount_cents, status, created_at)
             VALUES (:purchase_id, :user_id, :app_id, :amount_cents, :status, :created_at)'
        )->execute([
            'purchase_id' => $purchaseId,
            'user_id' => $userId,
            'app_id' => $appId,
            'amount_cents' => (int) $app['price_cents'],
            'status' => 'pending',
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        try {
            $session = $this->stripe->request('POST', 'checkout/sessions', [
                'mode' => 'subscription',
                'payment_method_types' => ['card'],
                'customer_email' => $email,
                'client_reference_id' => (string) $userId,
                'success_url' => $baseUrl . '/appzone?checkout=success',
                'cancel_url' => $baseUrl . '/appzone?checkout=cancel',
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'usd',
                        'unit_amount' => (int) $app['price_cents'],
                        'recurring' => ['interval' => 'month'],
                        'product_data' => ['name' => (string) $app['name']],
                    ],
                ]],
                'metadata' => ['appzone_purchase_id' => $purchaseId],
                'subscription_data' => [
                    'metadata' => ['appzone_purchase_id' => $purchaseId],
                ],
            ], 'garwin-appzone-' . $purchaseId);
        } catch (RuntimeException|\InvalidArgumentException $exception) {
            $this->pdo->prepare(
                'UPDATE appzone_checkout_sessions SET status = :failed_status WHERE purchase_id = :purchase_id'
            )->execute(['failed_status' => 'failed', 'purchase_id' => $purchaseId]);

            throw $exception;
        }
        $checkoutUrl = $session['url'] ?? null;
        $sessionId = $session['id'] ?? null;
        $expiresAt = filter_var($session['expires_at'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($checkoutUrl) || parse_url($checkoutUrl, PHP_URL_SCHEME) !== 'https'
            || parse_url($checkoutUrl, PHP_URL_HOST) !== 'checkout.stripe.com'
            || !is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || $expiresAt === false || $expiresAt <= time()) {
            $this->pdo->prepare(
                'UPDATE appzone_checkout_sessions SET status = :failed_status WHERE purchase_id = :purchase_id'
            )->execute(['failed_status' => 'failed', 'purchase_id' => $purchaseId]);
            throw new RuntimeException('Stripe did not return a valid AppZone checkout session.');
        }

        $this->pdo->prepare(
            'UPDATE appzone_checkout_sessions
             SET stripe_checkout_session_id = :session_id, checkout_url = :checkout_url, expires_at = :expires_at
             WHERE purchase_id = :purchase_id'
        )->execute([
            'session_id' => $sessionId,
            'checkout_url' => $checkoutUrl,
            'expires_at' => $expiresAt,
            'purchase_id' => $purchaseId,
        ]);

        return $checkoutUrl;
    }

    public function createAppZonePremiumCheckoutSession(
        int $userId,
        string $email,
        string $name,
        int $appId
    ): string {
        $item = $this->pdo->prepare(
            'SELECT name, price_cents, owner_user_id,
                    CASE WHEN is_premium = TRUE THEN 1 ELSE 0 END AS is_premium
             FROM appzone_items WHERE id = :id AND is_published = 1'
        );
        $item->execute(['id' => $appId]);
        $app = $item->fetch(PDO::FETCH_ASSOC);
        if ($app === false || (int) $app['owner_user_id'] !== $userId || (int) $app['price_cents'] < 1) {
            throw new RuntimeException('Premium placement is only available for your published paid apps.');
        }

        $premium = $this->pdo->prepare(
            'SELECT 1 FROM appzone_premium_subscriptions
             WHERE app_id = :app_id AND status IN (:active, :trialing, :past_due) LIMIT 1'
        );
        $premium->execute([
            'app_id' => $appId,
            'active' => 'active',
            'trialing' => 'trialing',
            'past_due' => 'past_due',
        ]);
        if ($premium->fetchColumn() !== false || (int) $app['is_premium'] === 1) {
            throw new RuntimeException('This app already has active Premium placement.');
        }

        $amountCents = self::appZonePremiumPrice((int) $app['price_cents']);
        $pendingStatement = $this->pdo->prepare(
            'SELECT purchase_id, checkout_url, expires_at, created_at
             FROM appzone_premium_subscriptions
             WHERE app_id = :app_id AND user_id = :user_id AND status = :status
             ORDER BY created_at DESC LIMIT 1'
        );
        $pendingStatement->execute(['app_id' => $appId, 'user_id' => $userId, 'status' => 'pending']);
        $pending = $pendingStatement->fetch(PDO::FETCH_ASSOC);
        if ($pending !== false) {
            $expiresAt = filter_var($pending['expires_at'], FILTER_VALIDATE_INT);
            if ($expiresAt !== false && $expiresAt > time()
                && is_string($pending['checkout_url'])
                && parse_url($pending['checkout_url'], PHP_URL_SCHEME) === 'https'
                && parse_url($pending['checkout_url'], PHP_URL_HOST) === 'checkout.stripe.com') {
                return $pending['checkout_url'];
            }
            $createdAt = strtotime((string) $pending['created_at']);
            if ($expiresAt === false && $createdAt !== false && $createdAt > time() - 120) {
                throw new RuntimeException('Your Premium placement checkout is being prepared. Try again shortly.');
            }
            $this->pdo->prepare(
                'UPDATE appzone_premium_subscriptions SET status = :failed WHERE purchase_id = :purchase_id'
            )->execute(['failed' => 'failed', 'purchase_id' => $pending['purchase_id']]);
        }

        $purchaseId = bin2hex(random_bytes(16));
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO appzone_premium_subscriptions
             (purchase_id, user_id, app_id, amount_cents, status, created_at, updated_at)
             VALUES (:purchase_id, :user_id, :app_id, :amount_cents, :status, :created_at, :updated_at)'
        )->execute([
            'purchase_id' => $purchaseId,
            'user_id' => $userId,
            'app_id' => $appId,
            'amount_cents' => $amountCents,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $baseUrl = $this->applicationUrl();
            $session = $this->stripe->request('POST', 'checkout/sessions', [
                'mode' => 'subscription',
                'payment_method_types' => ['card'],
                'customer_email' => $email,
                'client_reference_id' => (string) $userId,
                'success_url' => $baseUrl . '/developer?premium=success',
                'cancel_url' => $baseUrl . '/developer?premium=cancel',
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'usd',
                        'unit_amount' => $amountCents,
                        'recurring' => ['interval' => 'month'],
                        'product_data' => ['name' => (string) $app['name'] . ' Premium placement'],
                    ],
                ]],
                'metadata' => ['appzone_premium_purchase_id' => $purchaseId],
                'subscription_data' => [
                    'metadata' => ['appzone_premium_purchase_id' => $purchaseId],
                ],
            ], 'garwin-appzone-premium-' . $purchaseId);
        } catch (RuntimeException|\InvalidArgumentException $exception) {
            $this->pdo->prepare(
                'UPDATE appzone_premium_subscriptions SET status = :failed, updated_at = :updated_at
                 WHERE purchase_id = :purchase_id'
            )->execute([
                'failed' => 'failed',
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'purchase_id' => $purchaseId,
            ]);
            throw $exception;
        }

        $checkoutUrl = $session['url'] ?? null;
        $sessionId = $session['id'] ?? null;
        $expiresAt = filter_var($session['expires_at'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($checkoutUrl) || parse_url($checkoutUrl, PHP_URL_SCHEME) !== 'https'
            || parse_url($checkoutUrl, PHP_URL_HOST) !== 'checkout.stripe.com'
            || !is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || $expiresAt === false || $expiresAt <= time()) {
            $this->pdo->prepare(
                'UPDATE appzone_premium_subscriptions SET status = :failed, updated_at = :updated_at
                 WHERE purchase_id = :purchase_id'
            )->execute([
                'failed' => 'failed',
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'purchase_id' => $purchaseId,
            ]);
            throw new RuntimeException('Stripe did not return a valid Premium placement checkout session.');
        }

        $this->pdo->prepare(
            'UPDATE appzone_premium_subscriptions
             SET stripe_checkout_session_id = :session_id, checkout_url = :checkout_url,
                 expires_at = :expires_at, updated_at = :updated_at
             WHERE purchase_id = :purchase_id'
        )->execute([
            'session_id' => $sessionId,
            'checkout_url' => $checkoutUrl,
            'expires_at' => $expiresAt,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchaseId,
        ]);

        return $checkoutUrl;
    }

    public static function appZonePremiumPrice(int $appPriceCents): int
    {
        if ($appPriceCents < 1) {
            throw new \InvalidArgumentException('Premium placement requires a paid AppZone listing.');
        }

        return max(1, (int) round($appPriceCents * 0.2, 0, PHP_ROUND_HALF_UP));
    }

    public function createAiTokenCheckoutSession(int $userId, string $email, string $packageKey): string
    {
        $package = AiTokenPackageService::get($packageKey);
        $pendingStatement = $this->pdo->prepare(
            'SELECT purchase_id, checkout_url, expires_at, created_at
             FROM ai_token_purchases
             WHERE user_id = :user_id AND package_key = :package_key AND status = :status
             ORDER BY created_at DESC LIMIT 1'
        );
        $pendingStatement->execute([
            'user_id' => $userId,
            'package_key' => $packageKey,
            'status' => 'pending',
        ]);
        $pending = $pendingStatement->fetch(PDO::FETCH_ASSOC);
        if ($pending !== false) {
            $expiresAt = filter_var($pending['expires_at'], FILTER_VALIDATE_INT);
            if ($expiresAt !== false && $expiresAt > time()
                && is_string($pending['checkout_url'])
                && parse_url($pending['checkout_url'], PHP_URL_SCHEME) === 'https'
                && parse_url($pending['checkout_url'], PHP_URL_HOST) === 'checkout.stripe.com') {
                return $pending['checkout_url'];
            }
            $createdAt = strtotime((string) $pending['created_at']);
            if ($expiresAt === false && $createdAt !== false && $createdAt > time() - 120) {
                throw new RuntimeException('Your token package checkout is being prepared. Try again shortly.');
            }
            $this->pdo->prepare(
                'UPDATE ai_token_purchases SET status = :failed_status WHERE purchase_id = :purchase_id'
            )->execute(['failed_status' => 'failed', 'purchase_id' => $pending['purchase_id']]);
        }

        $purchaseId = bin2hex(random_bytes(16));
        $this->pdo->prepare(
            'INSERT INTO ai_token_purchases
             (purchase_id, user_id, package_key, tokens, amount_cents, status, created_at)
             VALUES (:purchase_id, :user_id, :package_key, :tokens, :amount_cents, :status, :created_at)'
        )->execute([
            'purchase_id' => $purchaseId,
            'user_id' => $userId,
            'package_key' => $package['package_key'],
            'tokens' => $package['tokens'],
            'amount_cents' => $package['price_cents'],
            'status' => 'pending',
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        try {
            $session = $this->stripe->request('POST', 'checkout/sessions', [
                'mode' => 'payment',
                'payment_method_types' => ['card'],
                'customer_email' => $email,
                'client_reference_id' => (string) $userId,
                'success_url' => $this->applicationUrl() . '/billing?checkout=ai-success',
                'cancel_url' => $this->applicationUrl() . '/billing?checkout=ai-cancel',
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'usd',
                        'unit_amount' => $package['price_cents'],
                        'product_data' => ['name' => 'ONSLO AI ' . $package['label']],
                    ],
                ]],
                'metadata' => ['ai_token_purchase_id' => $purchaseId],
                'payment_intent_data' => [
                    'metadata' => ['ai_token_purchase_id' => $purchaseId],
                ],
            ], 'garwin-ai-tokens-' . $purchaseId);
        } catch (RuntimeException|\InvalidArgumentException $exception) {
            $this->pdo->prepare(
                'UPDATE ai_token_purchases SET status = :failed_status WHERE purchase_id = :purchase_id'
            )->execute(['failed_status' => 'failed', 'purchase_id' => $purchaseId]);

            throw $exception;
        }

        $checkoutUrl = $session['url'] ?? null;
        $sessionId = $session['id'] ?? null;
        $expiresAt = filter_var($session['expires_at'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($checkoutUrl) || parse_url($checkoutUrl, PHP_URL_SCHEME) !== 'https'
            || parse_url($checkoutUrl, PHP_URL_HOST) !== 'checkout.stripe.com'
            || !is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || $expiresAt === false || $expiresAt <= time()) {
            $this->pdo->prepare(
                'UPDATE ai_token_purchases SET status = :failed_status WHERE purchase_id = :purchase_id'
            )->execute(['failed_status' => 'failed', 'purchase_id' => $purchaseId]);
            throw new RuntimeException('Stripe did not return a valid token package checkout session.');
        }

        $this->pdo->prepare(
            'UPDATE ai_token_purchases
             SET stripe_checkout_session_id = :session_id, checkout_url = :checkout_url, expires_at = :expires_at
             WHERE purchase_id = :purchase_id'
        )->execute([
            'session_id' => $sessionId,
            'checkout_url' => $checkoutUrl,
            'expires_at' => $expiresAt,
            'purchase_id' => $purchaseId,
        ]);

        return $checkoutUrl;
    }

    public function createStorageAddonCheckoutSession(int $userId, string $packageKey): string
    {
        $package = StoragePackageService::get($packageKey);
        $membership = $this->membership($userId);
        if (!$this->hasPaidMembership($membership) || !in_array($membership['status'], ['active', 'trialing'], true)) {
            throw new RuntimeException('An active Host Member subscription is required to purchase additional storage.');
        }
        $customerId = $membership['stripe_customer_id'];
        if (!is_string($customerId) || !str_starts_with($customerId, 'cus_')) {
            throw new RuntimeException('No Stripe billing account is linked to this Host membership.');
        }

        $pendingStatement = $this->pdo->prepare(
            'SELECT purchase_id, checkout_url, expires_at, created_at
             FROM storage_addon_subscriptions
             WHERE user_id = :user_id AND package_key = :package_key AND status = :status
             ORDER BY created_at DESC LIMIT 1'
        );
        $pendingStatement->execute([
            'user_id' => $userId,
            'package_key' => $packageKey,
            'status' => 'pending',
        ]);
        $pending = $pendingStatement->fetch(PDO::FETCH_ASSOC);
        if ($pending !== false) {
            $expiresAt = filter_var($pending['expires_at'], FILTER_VALIDATE_INT);
            if ($expiresAt !== false && $expiresAt > time()
                && is_string($pending['checkout_url'])
                && parse_url($pending['checkout_url'], PHP_URL_SCHEME) === 'https'
                && parse_url($pending['checkout_url'], PHP_URL_HOST) === 'checkout.stripe.com') {
                return $pending['checkout_url'];
            }
            $createdAt = strtotime((string) $pending['created_at']);
            if ($expiresAt === false && $createdAt !== false && $createdAt > time() - 120) {
                throw new RuntimeException('Your storage package checkout is being prepared. Try again shortly.');
            }
            $this->pdo->prepare(
                'UPDATE storage_addon_subscriptions SET status = :failed, updated_at = :updated_at
                 WHERE purchase_id = :purchase_id AND status = :pending'
            )->execute([
                'failed' => 'failed',
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'purchase_id' => $pending['purchase_id'],
                'pending' => 'pending',
            ]);
        }

        $purchaseId = bin2hex(random_bytes(16));
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO storage_addon_subscriptions
             (purchase_id, user_id, package_key, storage_gigabytes, amount_cents, status, created_at, updated_at)
             VALUES (:purchase_id, :user_id, :package_key, :storage_gigabytes, :amount_cents, :status, :created_at, :updated_at)'
        )->execute([
            'purchase_id' => $purchaseId,
            'user_id' => $userId,
            'package_key' => $package['package_key'],
            'storage_gigabytes' => $package['storage_gigabytes'],
            'amount_cents' => $package['price_cents'],
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $metadata = [
                'garwin_user_id' => (string) $userId,
                'storage_addon_purchase_id' => $purchaseId,
                'storage_package_key' => $package['package_key'],
            ];
            $session = $this->stripe->request('POST', 'checkout/sessions', [
                'mode' => 'subscription',
                'customer' => $customerId,
                'client_reference_id' => (string) $userId,
                'success_url' => $this->applicationUrl() . '/billing?checkout=storage-success',
                'cancel_url' => $this->applicationUrl() . '/billing?checkout=storage-cancel',
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'usd',
                        'unit_amount' => $package['price_cents'],
                        'recurring' => ['interval' => 'month'],
                        'product_data' => ['name' => 'ONSLO AI ' . $package['label'] . ' storage'],
                    ],
                ]],
                'metadata' => $metadata,
                'subscription_data' => ['metadata' => $metadata],
            ], 'garwin-storage-' . $purchaseId);
        } catch (RuntimeException|\InvalidArgumentException $exception) {
            $this->pdo->prepare(
                'UPDATE storage_addon_subscriptions SET status = :failed, updated_at = :updated_at
                 WHERE purchase_id = :purchase_id'
            )->execute([
                'failed' => 'failed',
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'purchase_id' => $purchaseId,
            ]);

            throw $exception;
        }

        $checkoutUrl = $session['url'] ?? null;
        $sessionId = $session['id'] ?? null;
        $expiresAt = filter_var($session['expires_at'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($checkoutUrl) || parse_url($checkoutUrl, PHP_URL_SCHEME) !== 'https'
            || parse_url($checkoutUrl, PHP_URL_HOST) !== 'checkout.stripe.com'
            || !is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || $expiresAt === false || $expiresAt <= time()) {
            $this->pdo->prepare(
                'UPDATE storage_addon_subscriptions SET status = :failed, updated_at = :updated_at
                 WHERE purchase_id = :purchase_id'
            )->execute([
                'failed' => 'failed',
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'purchase_id' => $purchaseId,
            ]);
            throw new RuntimeException('Stripe did not return a valid storage package checkout session.');
        }

        $this->pdo->prepare(
            'UPDATE storage_addon_subscriptions
             SET stripe_checkout_session_id = :session_id, checkout_url = :checkout_url,
                 expires_at = :expires_at, updated_at = :updated_at
             WHERE purchase_id = :purchase_id'
        )->execute([
            'session_id' => $sessionId,
            'checkout_url' => $checkoutUrl,
            'expires_at' => $expiresAt,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchaseId,
        ]);

        return $checkoutUrl;
    }

    /**
     * Stripe Checkout for a Team Member Seat Pack or AI Credit Pack, billed monthly or yearly.
     * Seat packs need an active paid Host membership; AI Credit Packs are open to every member.
     */
    public function createAddonCheckoutSession(int $userId, string $email, string $name, int $packId, string $period): string
    {
        $pack = (new AddonPackService($this->pdo))->get($packId);
        if (!$pack['enabled']) {
            throw new RuntimeException('That pack is not available right now.');
        }
        if (!in_array($period, ['month', 'year'], true)) {
            throw new RuntimeException('Choose monthly or yearly billing.');
        }
        $amount = $period === 'year' ? ($pack['yearly_price_cents'] ?? AddonPackService::yearlyFor($pack['price_cents'])) : $pack['price_cents'];
        $membership = $this->membership($userId);
        if ($pack['kind'] === AddonPackService::SEATS
            && (!$this->hasPaidMembership($membership) || !in_array($membership['status'], ['active', 'trialing'], true))) {
            throw new RuntimeException('Team Member Seat Packs need an active paid Host membership. Upgrade your plan first.');
        }
        $customerId = $this->ensureCustomer($userId, $email, $name, $membership);

        $purchaseId = bin2hex(random_bytes(16));
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO addon_subscriptions (purchase_id, user_id, pack_id, kind, quantity, billing_period, amount_cents, status, created_at, updated_at)
             VALUES (:purchase_id, :user_id, :pack_id, :kind, :quantity, :period, :amount, :status, :now, :now)'
        )->execute([
            'purchase_id' => $purchaseId, 'user_id' => $userId, 'pack_id' => $pack['id'], 'kind' => $pack['kind'],
            'quantity' => $pack['quantity'], 'period' => $period, 'amount' => $amount, 'status' => 'pending', 'now' => $now,
        ]);

        $metadata = ['garwin_user_id' => (string) $userId, 'addon_purchase_id' => $purchaseId, 'addon_kind' => $pack['kind']];
        $back = $pack['kind'] === AddonPackService::SEATS ? '/team' : '/upgrade';
        try {
            $session = $this->stripe->request('POST', 'checkout/sessions', [
                'mode' => 'subscription',
                'customer' => $customerId,
                'client_reference_id' => (string) $userId,
                'success_url' => $this->applicationUrl() . $back . '?checkout=addon-success',
                'cancel_url' => $this->applicationUrl() . $back . '?checkout=addon-cancel',
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'usd',
                        'unit_amount' => $amount,
                        'recurring' => ['interval' => $period],
                        'product_data' => ['name' => 'ONSLO AI ' . AddonPackService::label($pack['kind'], $pack['quantity'])],
                    ],
                ]],
                'metadata' => $metadata,
                'subscription_data' => ['metadata' => $metadata],
            ], 'garwin-addon-' . $purchaseId);
        } catch (RuntimeException | \InvalidArgumentException $exception) {
            $this->setAddonStatus($purchaseId, 'failed');
            throw $exception;
        }
        $checkoutUrl = $session['url'] ?? null;
        $sessionId = $session['id'] ?? null;
        if (!is_string($checkoutUrl) || parse_url($checkoutUrl, PHP_URL_SCHEME) !== 'https'
            || parse_url($checkoutUrl, PHP_URL_HOST) !== 'checkout.stripe.com' || !is_string($sessionId) || !str_starts_with($sessionId, 'cs_')) {
            $this->setAddonStatus($purchaseId, 'failed');
            throw new RuntimeException('Stripe did not return a valid checkout link.');
        }
        $this->pdo->prepare(
            'UPDATE addon_subscriptions SET stripe_checkout_session_id = :session_id, checkout_url = :url, expires_at = :expires, updated_at = :now
             WHERE purchase_id = :purchase_id'
        )->execute([
            'session_id' => $sessionId, 'url' => $checkoutUrl,
            'expires' => filter_var($session['expires_at'] ?? null, FILTER_VALIDATE_INT) ?: null,
            'now' => gmdate('Y-m-d H:i:s'), 'purchase_id' => $purchaseId,
        ]);

        return $checkoutUrl;
    }

    /** Links Checkout to the pending pack purchase once Stripe says it's paid. */
    private function synchronizeAddonCheckoutSession(array $session): void
    {
        $metadata = $session['metadata'] ?? [];
        $purchase = $this->addonPurchase((string) ($metadata['addon_purchase_id'] ?? ''));
        $sessionId = $session['id'] ?? null;
        $subscriptionId = $session['subscription'] ?? null;
        $customerId = $session['customer'] ?? null;
        $amount = filter_var($session['amount_total'] ?? null, FILTER_VALIDATE_INT);
        if (($session['mode'] ?? null) !== 'subscription' || !is_string($sessionId) || !is_string($subscriptionId)
            || !str_starts_with($subscriptionId, 'sub_') || !is_string($customerId)
            || (int) filter_var($session['client_reference_id'] ?? null, FILTER_VALIDATE_INT) !== (int) $purchase['user_id']
            || $amount !== (int) $purchase['amount_cents'] || strtolower((string) ($session['currency'] ?? '')) !== 'usd'
            || (is_string($purchase['stripe_checkout_session_id']) && !hash_equals($purchase['stripe_checkout_session_id'], $sessionId))) {
            throw new RuntimeException('The pack checkout does not match the pending purchase.');
        }
        $this->assertStorageAddonCustomer((int) $purchase['user_id'], $customerId);
        $this->pdo->prepare(
            'UPDATE addon_subscriptions SET stripe_checkout_session_id = :session_id, stripe_subscription_id = :subscription_id, updated_at = :now
             WHERE purchase_id = :purchase_id'
        )->execute(['session_id' => $sessionId, 'subscription_id' => $subscriptionId, 'now' => gmdate('Y-m-d H:i:s'), 'purchase_id' => $purchase['purchase_id']]);
    }

    /** Turns a pack on, keeps it on while paid, and off when the subscription ends. */
    private function synchronizeAddonSubscription(array $subscription, int $eventCreated, bool $deleted): void
    {
        $metadata = $subscription['metadata'] ?? [];
        $purchase = $this->addonPurchase((string) ($metadata['addon_purchase_id'] ?? ''));
        $subscriptionId = $subscription['id'] ?? null;
        $customerId = $subscription['customer'] ?? null;
        if (!is_string($subscriptionId) || !str_starts_with($subscriptionId, 'sub_') || !is_string($customerId)
            || (int) filter_var($metadata['garwin_user_id'] ?? null, FILTER_VALIDATE_INT) !== (int) $purchase['user_id']
            || (is_string($purchase['stripe_subscription_id']) && $purchase['stripe_subscription_id'] !== ''
                && !hash_equals($purchase['stripe_subscription_id'], $subscriptionId))) {
            throw new RuntimeException('The pack subscription does not match its purchase.');
        }
        $this->assertStorageAddonCustomer((int) $purchase['user_id'], $customerId);
        if ($purchase['stripe_event_created'] !== null && $eventCreated < (int) $purchase['stripe_event_created']) {
            return;
        }
        if (!$deleted) {
            $price = $subscription['items']['data'][0]['price'] ?? null;
            if (!is_array($price) || (int) ($price['unit_amount'] ?? -1) !== (int) $purchase['amount_cents']
                || ($price['recurring']['interval'] ?? null) !== $purchase['billing_period']) {
                throw new RuntimeException('The Stripe pack subscription does not match the price it was bought at.');
            }
        }
        $periodEnd = filter_var($subscription['current_period_end'] ?? null, FILTER_VALIDATE_INT);
        $this->pdo->prepare(
            'UPDATE addon_subscriptions SET stripe_subscription_id = :subscription_id, status = :status, current_period_end = :period_end,
                    stripe_event_created = :event_created, updated_at = :now WHERE purchase_id = :purchase_id'
        )->execute([
            'subscription_id' => $subscriptionId,
            'status' => $deleted ? 'canceled' : (string) ($subscription['status'] ?? 'incomplete'),
            'period_end' => $periodEnd !== false && $periodEnd > 0 ? gmdate('Y-m-d H:i:s', $periodEnd) : null,
            'event_created' => $eventCreated,
            'now' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchase['purchase_id'],
        ]);
    }

    private function expireAddonCheckoutSession(array $session): void
    {
        $purchaseId = (string) (($session['metadata'] ?? [])['addon_purchase_id'] ?? '');
        if (preg_match('/\A[a-f0-9]{32}\z/', $purchaseId) === 1) {
            $this->pdo->prepare("UPDATE addon_subscriptions SET status = 'failed', updated_at = :now WHERE purchase_id = :id AND status = 'pending'")
                ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $purchaseId]);
        }
    }

    /** @return array<string, mixed> */
    private function addonPurchase(string $purchaseId): array
    {
        if (preg_match('/\A[a-f0-9]{32}\z/', $purchaseId) !== 1) {
            throw new \InvalidArgumentException('The pack purchase event is incomplete.');
        }
        $statement = $this->pdo->prepare('SELECT * FROM addon_subscriptions WHERE purchase_id = :id');
        $statement->execute(['id' => $purchaseId]);
        $purchase = $statement->fetch(PDO::FETCH_ASSOC);
        if ($purchase === false) {
            throw new RuntimeException('The pack purchase is not recognized.');
        }

        return $purchase;
    }

    private function setAddonStatus(string $purchaseId, string $status): void
    {
        $this->pdo->prepare('UPDATE addon_subscriptions SET status = :status, updated_at = :now WHERE purchase_id = :id')
            ->execute(['status' => $status, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $purchaseId]);
    }

    /** The member's Stripe customer, created on first purchase. */
    private function ensureCustomer(int $userId, string $email, string $name, array $membership): string
    {
        $customerId = $membership['stripe_customer_id'];
        if (is_string($customerId) && str_starts_with($customerId, 'cus_')) {
            return $customerId;
        }
        $customer = $this->stripe->request('POST', 'customers', [
            'email' => $email,
            'name' => $name,
            'metadata' => ['garwin_user_id' => (string) $userId],
        ], 'garwin-customer-' . $userId);
        $customerId = $customer['id'] ?? null;
        if (!is_string($customerId) || !str_starts_with($customerId, 'cus_')) {
            throw new RuntimeException('Stripe did not return a valid billing customer.');
        }
        $this->pdo->prepare('UPDATE memberships SET stripe_customer_id = :customer_id, updated_at = :now WHERE user_id = :user_id')
            ->execute(['customer_id' => $customerId, 'now' => gmdate('Y-m-d H:i:s'), 'user_id' => $userId]);

        return $customerId;
    }

    public function processWebhook(string $payload, string $signature): bool
    {
        $credentials = $this->integrations->requiredCredentials('stripe');
        $this->verifySignature($payload, $signature, $credentials['webhook_secret']);

        try {
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('The Stripe event payload is invalid.');
        }
        if (!is_array($event) || !is_string($event['id'] ?? null)
            || !is_string($event['type'] ?? null) || !is_int($event['created'] ?? null)
            || !is_array($event['data']['object'] ?? null)) {
            throw new \InvalidArgumentException('The Stripe event payload is incomplete.');
        }

        $this->pdo->beginTransaction();
        try {
            $seen = $this->pdo->prepare(
                'SELECT 1 FROM stripe_webhook_events WHERE stripe_event_id = :event_id'
            );
            $seen->execute(['event_id' => $event['id']]);
            if ($seen->fetchColumn() !== false) {
                $this->pdo->commit();

                return false;
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO stripe_webhook_events (stripe_event_id, event_type, event_created, received_at)
                 VALUES (:event_id, :event_type, :event_created, :received_at)'
            );
            $insert->execute([
                'event_id' => $event['id'],
                'event_type' => $event['type'],
                'event_created' => $event['created'],
                'received_at' => gmdate('Y-m-d H:i:s'),
            ]);

            if (in_array($event['type'], [
                'customer.subscription.created',
                'customer.subscription.updated',
                'customer.subscription.deleted',
            ], true)) {
                $metadata = $event['data']['object']['metadata'] ?? null;
                if (is_array($metadata) && isset($metadata['addon_purchase_id'])) {
                    $this->synchronizeAddonSubscription(
                        $event['data']['object'],
                        $event['created'],
                        $event['type'] === 'customer.subscription.deleted'
                    );
                } elseif (is_array($metadata) && isset($metadata['storage_addon_purchase_id'])) {
                    $this->synchronizeStorageAddonSubscription(
                        $event['data']['object'],
                        $event['created'],
                        $event['type'] === 'customer.subscription.deleted'
                    );
                } elseif (is_array($metadata) && isset($metadata['appzone_premium_purchase_id'])) {
                    $this->synchronizeAppZonePremiumSubscription(
                        $event['data']['object'],
                        $event['created'],
                        $event['type'] === 'customer.subscription.deleted'
                    );
                } elseif (is_array($metadata) && isset($metadata['appzone_purchase_id'])) {
                    $this->synchronizeAppZoneSubscription(
                        $event['data']['object'],
                        $event['created'],
                        $event['type'] === 'customer.subscription.deleted'
                    );
                } else {
                    $this->synchronizeSubscription(
                        $event['data']['object'],
                        $event['created'],
                        $event['type'] === 'customer.subscription.deleted'
                    );
                }
            } elseif (in_array($event['type'], [
                'checkout.session.completed',
                'checkout.session.async_payment_succeeded',
            ], true)) {
                $metadata = $event['data']['object']['metadata'] ?? null;
                if (is_array($metadata) && isset($metadata['addon_purchase_id'])) {
                    $this->synchronizeAddonCheckoutSession($event['data']['object']);
                } elseif (is_array($metadata) && isset($metadata['ai_token_purchase_id'])) {
                    $this->synchronizeAiTokenPurchase($event['data']['object']);
                } elseif (is_array($metadata) && isset($metadata['storage_addon_purchase_id'])) {
                    $this->synchronizeStorageAddonCheckoutSession($event['data']['object']);
                } elseif (is_array($metadata) && isset($metadata['appzone_premium_purchase_id'])
                    && ($event['data']['object']['mode'] ?? null) === 'subscription') {
                    $this->synchronizeAppZonePremiumCheckoutSession(
                        $event['data']['object'],
                        $event['created']
                    );
                } elseif (is_array($metadata) && isset($metadata['appzone_purchase_id'])
                    && ($event['data']['object']['mode'] ?? null) === 'subscription') {
                    $this->synchronizeAppZoneSubscriptionCheckoutSession(
                        $event['data']['object'],
                        $event['created']
                    );
                } else {
                    $this->synchronizeAppZonePurchase($event['data']['object']);
                }
            } elseif ($event['type'] === 'invoice.paid') {
                // Every subscription payment, including monthly renewals, goes into the Financial ledger.
                (new FinancialLedgerService($this->pdo))->recordInvoice($event['data']['object']);
            } elseif ($event['type'] === 'checkout.session.expired') {
                $metadata = $event['data']['object']['metadata'] ?? null;
                if (is_array($metadata) && isset($metadata['addon_purchase_id'])) {
                    $this->expireAddonCheckoutSession($event['data']['object']);
                } elseif (is_array($metadata) && isset($metadata['storage_addon_purchase_id'])) {
                    $this->expireStorageAddonCheckoutSession($event['data']['object']);
                } elseif (is_array($metadata) && isset($metadata['appzone_premium_purchase_id'])) {
                    $this->expireAppZonePremiumCheckoutSession($event['data']['object']);
                } elseif (is_array($metadata) && isset($metadata['appzone_purchase_id'])) {
                    $this->expireAppZoneCheckoutSession($event['data']['object']);
                }
            }

            $this->pdo->commit();

            return true;
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $seen = $this->pdo->prepare(
                'SELECT 1 FROM stripe_webhook_events WHERE stripe_event_id = :event_id'
            );
            $seen->execute(['event_id' => $event['id']]);
            if ($seen->fetchColumn() !== false) {
                return false;
            }

            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    private function synchronizeStorageAddonCheckoutSession(array $session): void
    {
        $sessionId = $session['id'] ?? null;
        $subscriptionId = $session['subscription'] ?? null;
        $customerId = $session['customer'] ?? null;
        $clientReferenceId = filter_var($session['client_reference_id'] ?? null, FILTER_VALIDATE_INT);
        $metadata = $session['metadata'] ?? null;
        $purchaseId = is_array($metadata) ? ($metadata['storage_addon_purchase_id'] ?? null) : null;
        $packageKey = is_array($metadata) ? ($metadata['storage_package_key'] ?? null) : null;
        $amount = filter_var($session['amount_total'] ?? null, FILTER_VALIDATE_INT);
        $currency = $session['currency'] ?? null;
        if (($session['mode'] ?? null) !== 'subscription'
            || !is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || !is_string($subscriptionId) || !str_starts_with($subscriptionId, 'sub_')
            || !is_string($customerId) || !str_starts_with($customerId, 'cus_')
            || $clientReferenceId === false || $clientReferenceId < 1
            || !is_string($purchaseId) || !preg_match('/\A[a-f0-9]{32}\z/', $purchaseId)
            || !is_string($packageKey) || $amount === false || !is_string($currency)) {
            throw new \InvalidArgumentException('The storage package checkout event is incomplete.');
        }

        $purchase = $this->storageAddonPurchase($purchaseId);
        $package = StoragePackageService::get((string) $purchase['package_key']);
        if ((int) $purchase['user_id'] !== $clientReferenceId
            || $package['package_key'] !== $packageKey
            || (int) $purchase['storage_gigabytes'] !== $package['storage_gigabytes']
            || (int) $purchase['amount_cents'] !== $package['price_cents']
            || $amount !== $package['price_cents'] || strtolower($currency) !== 'usd') {
            throw new RuntimeException('The storage package checkout amount does not match the pending purchase.');
        }
        $this->assertStorageAddonCustomer((int) $purchase['user_id'], $customerId);
        if (is_string($purchase['stripe_checkout_session_id'])
            && $purchase['stripe_checkout_session_id'] !== ''
            && !hash_equals($purchase['stripe_checkout_session_id'], $sessionId)) {
            throw new RuntimeException('The storage package checkout session does not match the pending purchase.');
        }
        if (is_string($purchase['stripe_subscription_id'])
            && $purchase['stripe_subscription_id'] !== ''
            && !hash_equals($purchase['stripe_subscription_id'], $subscriptionId)) {
            throw new RuntimeException('The storage package subscription does not match the pending purchase.');
        }
        if (!in_array((string) $purchase['status'], ['pending', 'active', 'trialing', 'past_due', 'canceled'], true)) {
            throw new RuntimeException('The storage package checkout is no longer available for fulfillment.');
        }

        $this->pdo->prepare(
            'UPDATE storage_addon_subscriptions
             SET stripe_checkout_session_id = :session_id, stripe_subscription_id = :subscription_id,
                 updated_at = :updated_at
             WHERE purchase_id = :purchase_id'
        )->execute([
            'session_id' => $sessionId,
            'subscription_id' => $subscriptionId,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchaseId,
        ]);
    }

    private function expireStorageAddonCheckoutSession(array $session): void
    {
        $sessionId = $session['id'] ?? null;
        $metadata = $session['metadata'] ?? null;
        $purchaseId = is_array($metadata) ? ($metadata['storage_addon_purchase_id'] ?? null) : null;
        if (!is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || !is_string($purchaseId) || !preg_match('/\A[a-f0-9]{32}\z/', $purchaseId)) {
            throw new \InvalidArgumentException('The expired storage checkout event is incomplete.');
        }

        $this->pdo->prepare(
            'UPDATE storage_addon_subscriptions
             SET status = :failed, updated_at = :updated_at
             WHERE purchase_id = :purchase_id AND stripe_checkout_session_id = :session_id AND status = :pending'
        )->execute([
            'failed' => 'failed',
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchaseId,
            'session_id' => $sessionId,
            'pending' => 'pending',
        ]);
    }

    private function synchronizeStorageAddonSubscription(
        array $subscription,
        int $eventCreated,
        bool $deleted
    ): void {
        $subscriptionId = $subscription['id'] ?? null;
        $customerId = $subscription['customer'] ?? null;
        $metadata = $subscription['metadata'] ?? null;
        $purchaseId = is_array($metadata) ? ($metadata['storage_addon_purchase_id'] ?? null) : null;
        $userId = is_array($metadata) ? filter_var($metadata['garwin_user_id'] ?? null, FILTER_VALIDATE_INT) : false;
        $packageKey = is_array($metadata) ? ($metadata['storage_package_key'] ?? null) : null;
        if (!is_string($subscriptionId) || !str_starts_with($subscriptionId, 'sub_')
            || !is_string($customerId) || !str_starts_with($customerId, 'cus_')
            || !is_string($purchaseId) || !preg_match('/\A[a-f0-9]{32}\z/', $purchaseId)
            || $userId === false || $userId < 1 || !is_string($packageKey)) {
            throw new \InvalidArgumentException('The storage package subscription event is incomplete.');
        }

        $purchase = $this->storageAddonPurchase($purchaseId);
        $package = StoragePackageService::get((string) $purchase['package_key']);
        if ((int) $purchase['user_id'] !== $userId
            || $package['package_key'] !== $packageKey
            || (int) $purchase['storage_gigabytes'] !== $package['storage_gigabytes']
            || (int) $purchase['amount_cents'] !== $package['price_cents']) {
            throw new RuntimeException('The storage package subscription does not match its purchase.');
        }
        $this->assertStorageAddonCustomer($userId, $customerId);
        if (is_string($purchase['stripe_subscription_id'])
            && $purchase['stripe_subscription_id'] !== ''
            && !hash_equals($purchase['stripe_subscription_id'], $subscriptionId)) {
            throw new RuntimeException('The storage package subscription does not match the pending purchase.');
        }
        if ($purchase['stripe_event_created'] !== null
            && $eventCreated < (int) $purchase['stripe_event_created']) {
            return;
        }

        if (!$deleted) {
            $items = $subscription['items']['data'] ?? null;
            $lineItem = is_array($items) && count($items) === 1 ? reset($items) : false;
            $price = is_array($lineItem) ? ($lineItem['price'] ?? null) : null;
            $unitAmount = is_array($price) ? filter_var($price['unit_amount'] ?? null, FILTER_VALIDATE_INT) : false;
            $interval = is_array($price) && is_array($price['recurring'] ?? null)
                ? ($price['recurring']['interval'] ?? null)
                : null;
            $currency = is_array($price) ? ($price['currency'] ?? null) : null;
            $quantity = is_array($lineItem) ? filter_var($lineItem['quantity'] ?? null, FILTER_VALIDATE_INT) : false;
            if ($unitAmount !== $package['price_cents'] || $interval !== 'month'
                || !is_string($currency) || strtolower($currency) !== 'usd' || $quantity !== 1) {
                throw new RuntimeException('The Stripe storage subscription does not match the selected monthly package.');
            }
        }

        $status = $deleted ? 'canceled' : (string) ($subscription['status'] ?? 'incomplete');
        $periodEndTimestamp = filter_var($subscription['current_period_end'] ?? null, FILTER_VALIDATE_INT);
        $periodEnd = $periodEndTimestamp !== false && $periodEndTimestamp > 0
            ? gmdate('Y-m-d H:i:s', $periodEndTimestamp)
            : null;
        $this->pdo->prepare(
            'UPDATE storage_addon_subscriptions
             SET stripe_subscription_id = :subscription_id, status = :status,
                 current_period_end = :period_end, stripe_event_created = :event_created,
                 updated_at = :updated_at
             WHERE purchase_id = :purchase_id'
        )->execute([
            'subscription_id' => $subscriptionId,
            'status' => $status,
            'period_end' => $periodEnd,
            'event_created' => $eventCreated,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchaseId,
        ]);

        $membership = $this->membership($userId);
        $plan = (new MembershipPlanService($this->pdo))->get($membership['plan_key']);
        (new MembershipPlanService($this->pdo))->synchronizeStorageQuota($userId, $plan['storage_quota_bytes']);
    }

    /** @return array<string, mixed> */
    private function storageAddonPurchase(string $purchaseId): array
    {
        $sql = 'SELECT * FROM storage_addon_subscriptions WHERE purchase_id = :purchase_id';
        if (in_array($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'pgsql'], true)) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['purchase_id' => $purchaseId]);
        $purchase = $statement->fetch(PDO::FETCH_ASSOC);
        if ($purchase === false) {
            throw new RuntimeException('The storage package checkout is not recognized.');
        }

        return $purchase;
    }

    private function assertStorageAddonCustomer(int $userId, string $customerId): void
    {
        $statement = $this->pdo->prepare(
            'SELECT stripe_customer_id FROM memberships WHERE user_id = :user_id'
        );
        $statement->execute(['user_id' => $userId]);
        $linkedCustomerId = $statement->fetchColumn();
        if (!is_string($linkedCustomerId) || !hash_equals($linkedCustomerId, $customerId)) {
            throw new RuntimeException('The storage subscription customer does not match the Host membership.');
        }
    }

    private function synchronizeAppZoneSubscriptionCheckoutSession(array $session, int $eventCreated): void
    {
        if (($session['mode'] ?? null) !== 'subscription'
            || !in_array($session['payment_status'] ?? null, ['paid', 'no_payment_required'], true)) {
            return;
        }

        $sessionId = $session['id'] ?? null;
        $subscriptionId = $session['subscription'] ?? null;
        $metadata = $session['metadata'] ?? null;
        $purchaseId = is_array($metadata) ? ($metadata['appzone_purchase_id'] ?? null) : null;
        $amount = filter_var($session['amount_total'] ?? null, FILTER_VALIDATE_INT);
        $currency = $session['currency'] ?? null;
        $clientReferenceId = filter_var($session['client_reference_id'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || !is_string($subscriptionId) || !str_starts_with($subscriptionId, 'sub_')
            || !is_string($purchaseId) || !preg_match('/\A[a-f0-9]{32}\z/', $purchaseId)
            || $amount === false || !is_string($currency)
            || $clientReferenceId === false || $clientReferenceId < 1) {
            throw new \InvalidArgumentException('The AppZone subscription checkout event is incomplete.');
        }

        $sql = 'SELECT user_id, app_id, amount_cents, stripe_checkout_session_id,
                       stripe_subscription_id, stripe_event_created, status
                FROM appzone_checkout_sessions WHERE purchase_id = :purchase_id';
        if (in_array($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'pgsql'], true)) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['purchase_id' => $purchaseId]);
        $purchase = $statement->fetch(PDO::FETCH_ASSOC);
        if ($purchase === false) {
            throw new RuntimeException('The AppZone subscription checkout is not recognized.');
        }
        if ((int) $purchase['user_id'] !== $clientReferenceId
            || (int) $purchase['amount_cents'] !== $amount || strtolower($currency) !== 'usd') {
            throw new RuntimeException('The AppZone subscription amount does not match the pending checkout.');
        }
        if (is_string($purchase['stripe_checkout_session_id'])
            && $purchase['stripe_checkout_session_id'] !== ''
            && !hash_equals($purchase['stripe_checkout_session_id'], $sessionId)) {
            throw new RuntimeException('The AppZone checkout session does not match the pending subscription.');
        }
        if (is_string($purchase['stripe_subscription_id'])
            && $purchase['stripe_subscription_id'] !== ''
            && !hash_equals($purchase['stripe_subscription_id'], $subscriptionId)) {
            throw new RuntimeException('The AppZone subscription does not match the pending checkout.');
        }
        if ($purchase['status'] === 'paid') {
            return;
        }
        if (!in_array($purchase['status'], ['pending', 'failed', 'active', 'trialing', 'past_due', 'canceled'], true)) {
            throw new RuntimeException('The AppZone subscription checkout is not available for fulfillment.');
        }
        if ($purchase['stripe_event_created'] !== null && (int) $purchase['stripe_event_created'] > $eventCreated) {
            return;
        }

        $this->grantAppZoneInstall((int) $purchase['app_id'], (int) $purchase['user_id']);
        $this->pdo->prepare(
            'UPDATE appzone_checkout_sessions
             SET stripe_checkout_session_id = :session_id, stripe_subscription_id = :subscription_id,
                 stripe_event_created = :event_created, status = :status, paid_at = :paid_at
             WHERE purchase_id = :purchase_id'
        )->execute([
            'session_id' => $sessionId,
            'subscription_id' => $subscriptionId,
            'event_created' => $eventCreated,
            'status' => 'active',
            'paid_at' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchaseId,
        ]);
    }

    private function synchronizeAppZoneSubscription(array $subscription, int $eventCreated, bool $deleted): void
    {
        $subscriptionId = $subscription['id'] ?? null;
        $metadata = $subscription['metadata'] ?? null;
        $purchaseId = is_array($metadata) ? ($metadata['appzone_purchase_id'] ?? null) : null;
        $items = $subscription['items']['data'] ?? null;
        $price = is_array($items) && is_array($items[0] ?? null) ? ($items[0]['price'] ?? null) : null;
        $amount = is_array($price) ? filter_var($price['unit_amount'] ?? null, FILTER_VALIDATE_INT) : false;
        $currency = is_array($price) ? ($price['currency'] ?? null) : null;
        $interval = is_array($price) ? ($price['recurring']['interval'] ?? null) : null;
        if (!is_string($subscriptionId) || !str_starts_with($subscriptionId, 'sub_')
            || !is_string($purchaseId) || !preg_match('/\A[a-f0-9]{32}\z/', $purchaseId)
            || $amount === false || !is_string($currency) || $interval !== 'month') {
            throw new \InvalidArgumentException('The AppZone subscription event is incomplete.');
        }

        $sql = 'SELECT user_id, app_id, amount_cents, stripe_subscription_id, stripe_event_created
                FROM appzone_checkout_sessions WHERE purchase_id = :purchase_id';
        if (in_array($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'pgsql'], true)) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['purchase_id' => $purchaseId]);
        $purchase = $statement->fetch(PDO::FETCH_ASSOC);
        if ($purchase === false) {
            throw new RuntimeException('The AppZone subscription is not recognized.');
        }
        if ((int) $purchase['amount_cents'] !== $amount || strtolower($currency) !== 'usd') {
            throw new RuntimeException('The AppZone subscription price does not match the catalog.');
        }
        if (is_string($purchase['stripe_subscription_id'])
            && $purchase['stripe_subscription_id'] !== ''
            && !hash_equals($purchase['stripe_subscription_id'], $subscriptionId)) {
            throw new RuntimeException('The AppZone subscription does not match the pending checkout.');
        }
        if ($purchase['stripe_event_created'] !== null && (int) $purchase['stripe_event_created'] > $eventCreated) {
            return;
        }

        $stripeStatus = $subscription['status'] ?? null;
        $status = !$deleted && is_string($stripeStatus)
            && in_array($stripeStatus, ['active', 'trialing', 'past_due'], true)
            ? $stripeStatus
            : 'canceled';
        $this->pdo->prepare(
            'UPDATE appzone_checkout_sessions
             SET stripe_subscription_id = :subscription_id, stripe_event_created = :event_created,
                 status = :status
             WHERE purchase_id = :purchase_id'
        )->execute([
            'subscription_id' => $subscriptionId,
            'event_created' => $eventCreated,
            'status' => $status,
            'purchase_id' => $purchaseId,
        ]);

        if (in_array($status, ['active', 'trialing', 'past_due'], true)) {
            $this->grantAppZoneInstall((int) $purchase['app_id'], (int) $purchase['user_id']);
        } else {
            $this->pdo->prepare(
                'DELETE FROM appzone_installs WHERE app_id = :app_id AND user_id = :user_id'
            )->execute(['app_id' => $purchase['app_id'], 'user_id' => $purchase['user_id']]);
        }
    }

    private function synchronizeAppZonePremiumCheckoutSession(array $session, int $eventCreated): void
    {
        if (($session['mode'] ?? null) !== 'subscription'
            || !in_array($session['payment_status'] ?? null, ['paid', 'no_payment_required'], true)) {
            return;
        }

        $sessionId = $session['id'] ?? null;
        $subscriptionId = $session['subscription'] ?? null;
        $metadata = $session['metadata'] ?? null;
        $purchaseId = is_array($metadata) ? ($metadata['appzone_premium_purchase_id'] ?? null) : null;
        $amount = filter_var($session['amount_total'] ?? null, FILTER_VALIDATE_INT);
        $currency = $session['currency'] ?? null;
        $clientReferenceId = filter_var($session['client_reference_id'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || !is_string($subscriptionId) || !str_starts_with($subscriptionId, 'sub_')
            || !is_string($purchaseId) || !preg_match('/\A[a-f0-9]{32}\z/', $purchaseId)
            || $amount === false || !is_string($currency)
            || $clientReferenceId === false || $clientReferenceId < 1) {
            throw new \InvalidArgumentException('The AppZone Premium checkout event is incomplete.');
        }

        $purchase = $this->appZonePremiumPurchase($purchaseId);
        if ((int) $purchase['user_id'] !== $clientReferenceId || (int) $purchase['amount_cents'] !== $amount
            || strtolower($currency) !== 'usd') {
            throw new RuntimeException('The AppZone Premium checkout does not match the pending placement.');
        }
        $this->assertAppZonePremiumSession($purchase, $sessionId, $subscriptionId);
        if ($purchase['stripe_event_created'] !== null && (int) $purchase['stripe_event_created'] > $eventCreated) {
            return;
        }
        if (!in_array($purchase['status'], ['pending', 'failed', 'active', 'trialing', 'past_due', 'canceled'], true)) {
            throw new RuntimeException('The AppZone Premium checkout is not available for fulfillment.');
        }

        $this->pdo->prepare(
            'UPDATE appzone_premium_subscriptions
             SET stripe_checkout_session_id = :session_id, stripe_subscription_id = :subscription_id,
                 stripe_event_created = :event_created, status = :status, updated_at = :updated_at
             WHERE purchase_id = :purchase_id'
        )->execute([
            'session_id' => $sessionId,
            'subscription_id' => $subscriptionId,
            'event_created' => $eventCreated,
            'status' => 'active',
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchaseId,
        ]);
        $this->setAppZonePremium((int) $purchase['app_id'], true);
    }

    private function synchronizeAppZonePremiumSubscription(array $subscription, int $eventCreated, bool $deleted): void
    {
        $subscriptionId = $subscription['id'] ?? null;
        $metadata = $subscription['metadata'] ?? null;
        $purchaseId = is_array($metadata) ? ($metadata['appzone_premium_purchase_id'] ?? null) : null;
        $items = $subscription['items']['data'] ?? null;
        $price = is_array($items) && is_array($items[0] ?? null) ? ($items[0]['price'] ?? null) : null;
        $amount = is_array($price) ? filter_var($price['unit_amount'] ?? null, FILTER_VALIDATE_INT) : false;
        $currency = is_array($price) ? ($price['currency'] ?? null) : null;
        $interval = is_array($price) ? ($price['recurring']['interval'] ?? null) : null;
        if (!is_string($subscriptionId) || !str_starts_with($subscriptionId, 'sub_')
            || !is_string($purchaseId) || !preg_match('/\A[a-f0-9]{32}\z/', $purchaseId)
            || $amount === false || !is_string($currency) || $interval !== 'month') {
            throw new \InvalidArgumentException('The AppZone Premium subscription event is incomplete.');
        }

        $purchase = $this->appZonePremiumPurchase($purchaseId);
        if ((int) $purchase['amount_cents'] !== $amount || strtolower($currency) !== 'usd') {
            throw new RuntimeException('The AppZone Premium subscription price does not match the listing.');
        }
        $this->assertAppZonePremiumSubscription($purchase, $subscriptionId);
        if ($purchase['stripe_event_created'] !== null && (int) $purchase['stripe_event_created'] > $eventCreated) {
            return;
        }

        $stripeStatus = $subscription['status'] ?? null;
        $status = !$deleted && is_string($stripeStatus)
            && in_array($stripeStatus, ['active', 'trialing', 'past_due'], true)
            ? $stripeStatus
            : 'canceled';
        $this->pdo->prepare(
            'UPDATE appzone_premium_subscriptions
             SET stripe_subscription_id = :subscription_id, stripe_event_created = :event_created,
                 status = :status, updated_at = :updated_at
             WHERE purchase_id = :purchase_id'
        )->execute([
            'subscription_id' => $subscriptionId,
            'event_created' => $eventCreated,
            'status' => $status,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchaseId,
        ]);
        $this->setAppZonePremium(
            (int) $purchase['app_id'],
            in_array($status, ['active', 'trialing', 'past_due'], true)
        );
    }

    /** @return array<string, mixed> */
    private function appZonePremiumPurchase(string $purchaseId): array
    {
        $sql = 'SELECT s.user_id, s.app_id, s.amount_cents, s.status, s.stripe_subscription_id,
                       s.stripe_checkout_session_id, s.stripe_event_created,
                       i.owner_user_id, i.price_cents
                FROM appzone_premium_subscriptions s
                JOIN appzone_items i ON i.id = s.app_id
                WHERE s.purchase_id = :purchase_id';
        if (in_array($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'pgsql'], true)) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['purchase_id' => $purchaseId]);
        $purchase = $statement->fetch(PDO::FETCH_ASSOC);
        if ($purchase === false) {
            throw new RuntimeException('The AppZone Premium checkout is not recognized.');
        }

        if ((int) $purchase['owner_user_id'] !== (int) $purchase['user_id']
            || self::appZonePremiumPrice((int) $purchase['price_cents']) !== (int) $purchase['amount_cents']) {
            throw new RuntimeException('The AppZone Premium listing does not match its developer or price.');
        }

        return $purchase;
    }

    /** @param array<string, mixed> $purchase */
    private function assertAppZonePremiumSession(array $purchase, string $sessionId, string $subscriptionId): void
    {
        if (is_string($purchase['stripe_checkout_session_id'])
            && $purchase['stripe_checkout_session_id'] !== ''
            && !hash_equals($purchase['stripe_checkout_session_id'], $sessionId)) {
            throw new RuntimeException('The AppZone Premium checkout session does not match the placement.');
        }
        $this->assertAppZonePremiumSubscription($purchase, $subscriptionId);
    }

    /** @param array<string, mixed> $purchase */
    private function assertAppZonePremiumSubscription(array $purchase, string $subscriptionId): void
    {
        if (is_string($purchase['stripe_subscription_id'])
            && $purchase['stripe_subscription_id'] !== ''
            && !hash_equals($purchase['stripe_subscription_id'], $subscriptionId)) {
            throw new RuntimeException('The AppZone Premium subscription does not match the placement.');
        }
    }

    private function setAppZonePremium(int $appId, bool $isPremium): void
    {
        $value = $isPremium ? 'TRUE' : 'FALSE';
        $this->pdo->prepare(
            'UPDATE appzone_items SET is_premium = ' . $value . ' WHERE id = :app_id'
        )->execute(['app_id' => $appId]);
    }

    private function expireAppZonePremiumCheckoutSession(array $session): void
    {
        $sessionId = $session['id'] ?? null;
        $metadata = $session['metadata'] ?? null;
        $purchaseId = is_array($metadata) ? ($metadata['appzone_premium_purchase_id'] ?? null) : null;
        if (!is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || !is_string($purchaseId) || !preg_match('/\A[a-f0-9]{32}\z/', $purchaseId)) {
            throw new \InvalidArgumentException('The expired AppZone Premium checkout event is incomplete.');
        }

        $this->pdo->prepare(
            'UPDATE appzone_premium_subscriptions
             SET status = :failed, updated_at = :updated_at
             WHERE purchase_id = :purchase_id AND stripe_checkout_session_id = :session_id AND status = :pending'
        )->execute([
            'failed' => 'failed',
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchaseId,
            'session_id' => $sessionId,
            'pending' => 'pending',
        ]);
    }

    private function expireAppZoneCheckoutSession(array $session): void
    {
        $sessionId = $session['id'] ?? null;
        $metadata = $session['metadata'] ?? null;
        $purchaseId = is_array($metadata) ? ($metadata['appzone_purchase_id'] ?? null) : null;
        if (!is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || !is_string($purchaseId) || !preg_match('/\A[a-f0-9]{32}\z/', $purchaseId)) {
            throw new \InvalidArgumentException('The expired AppZone checkout event is incomplete.');
        }

        $this->pdo->prepare(
            'UPDATE appzone_checkout_sessions
             SET status = :failed
             WHERE purchase_id = :purchase_id AND stripe_checkout_session_id = :session_id AND status = :pending'
        )->execute([
            'failed' => 'failed',
            'purchase_id' => $purchaseId,
            'session_id' => $sessionId,
            'pending' => 'pending',
        ]);
    }

    private function grantAppZoneInstall(int $appId, int $userId): void
    {
        $install = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? $this->pdo->prepare(
                'INSERT IGNORE INTO appzone_installs (app_id, user_id, installed_at)
                 VALUES (:app_id, :user_id, :installed_at)'
            )
            : $this->pdo->prepare(
                'INSERT INTO appzone_installs (app_id, user_id, installed_at)
                 VALUES (:app_id, :user_id, :installed_at) ON CONFLICT (app_id, user_id) DO NOTHING'
            );
        $install->execute([
            'app_id' => $appId,
            'user_id' => $userId,
            'installed_at' => gmdate('Y-m-d H:i:s'),
        ]);
        if ($install->rowCount() > 0) {
            AppPackageService::addMenuLinkAfterInstall($this->pdo, (int) $userId, (int) $appId);
            $this->pdo->prepare(
                'UPDATE appzone_items SET purchase_count = purchase_count + 1 WHERE id = :app_id'
            )->execute(['app_id' => $appId]);
        }
    }

    private function synchronizeAppZonePurchase(array $session): void
    {
        if (($session['mode'] ?? null) !== 'payment' || ($session['payment_status'] ?? null) !== 'paid') {
            return;
        }

        $sessionId = $session['id'] ?? null;
        $metadata = $session['metadata'] ?? null;
        $purchaseId = is_array($metadata) ? ($metadata['appzone_purchase_id'] ?? null) : null;
        $amount = filter_var($session['amount_total'] ?? null, FILTER_VALIDATE_INT);
        $currency = $session['currency'] ?? null;
        if (!is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || !is_string($purchaseId) || !preg_match('/\A[a-f0-9]{32}\z/', $purchaseId)
            || $amount === false || !is_string($currency)) {
            throw new \InvalidArgumentException('The AppZone checkout event is incomplete.');
        }

        $statement = $this->pdo->prepare(
            'SELECT user_id, app_id, amount_cents, stripe_checkout_session_id, status
             FROM appzone_checkout_sessions WHERE purchase_id = :purchase_id'
        );
        $statement->execute(['purchase_id' => $purchaseId]);
        $purchase = $statement->fetch(PDO::FETCH_ASSOC);
        if ($purchase === false) {
            throw new RuntimeException('The AppZone checkout session is not recognized.');
        }
        if ((int) $purchase['amount_cents'] !== $amount || strtolower($currency) !== 'usd') {
            throw new RuntimeException('The AppZone checkout amount does not match the pending purchase.');
        }
        if (is_string($purchase['stripe_checkout_session_id'])
            && $purchase['stripe_checkout_session_id'] !== ''
            && !hash_equals($purchase['stripe_checkout_session_id'], $sessionId)) {
            throw new RuntimeException('The AppZone checkout session does not match the pending purchase.');
        }
        if ($purchase['status'] === 'paid') {
            return;
        }
        if (!in_array($purchase['status'], ['pending', 'failed'], true)) {
            throw new RuntimeException('The AppZone checkout session is not available for fulfillment.');
        }

        $install = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? $this->pdo->prepare(
                'INSERT IGNORE INTO appzone_installs (app_id, user_id, installed_at)
                 VALUES (:app_id, :user_id, :installed_at)'
            )
            : $this->pdo->prepare(
                'INSERT INTO appzone_installs (app_id, user_id, installed_at)
                 VALUES (:app_id, :user_id, :installed_at) ON CONFLICT (app_id, user_id) DO NOTHING'
            );
        $install->execute([
            'app_id' => $purchase['app_id'],
            'user_id' => $purchase['user_id'],
            'installed_at' => gmdate('Y-m-d H:i:s'),
        ]);
        if ($install->rowCount() > 0) {
            AppPackageService::addMenuLinkAfterInstall($this->pdo, (int) $purchase['user_id'], (int) $purchase['app_id']);
            $this->pdo->prepare(
                'UPDATE appzone_items SET purchase_count = purchase_count + 1 WHERE id = :app_id'
            )->execute(['app_id' => $purchase['app_id']]);
        }

        $this->pdo->prepare(
            'UPDATE appzone_checkout_sessions
             SET stripe_checkout_session_id = :session_id, status = :status, paid_at = :paid_at
             WHERE purchase_id = :purchase_id AND status IN (:pending_status, :failed_status)'
        )->execute([
            'session_id' => $sessionId,
            'status' => 'paid',
            'paid_at' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchaseId,
            'pending_status' => 'pending',
            'failed_status' => 'failed',
        ]);
        (new FinancialLedgerService($this->pdo))->recordAppSale(
            'app:' . $purchaseId,
            (int) $purchase['user_id'],
            (int) $purchase['app_id'],
            (int) ($purchase['amount_cents'] ?? 0),
            gmdate('Y-m-d H:i:s')
        );
    }

    private function synchronizeAiTokenPurchase(array $session): void
    {
        if (($session['mode'] ?? null) !== 'payment' || ($session['payment_status'] ?? null) !== 'paid') {
            return;
        }

        $sessionId = $session['id'] ?? null;
        $metadata = $session['metadata'] ?? null;
        $purchaseId = is_array($metadata) ? ($metadata['ai_token_purchase_id'] ?? null) : null;
        $amount = filter_var($session['amount_total'] ?? null, FILTER_VALIDATE_INT);
        $currency = $session['currency'] ?? null;
        $clientReferenceId = filter_var($session['client_reference_id'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($sessionId) || !str_starts_with($sessionId, 'cs_')
            || !is_string($purchaseId) || !preg_match('/\A[a-f0-9]{32}\z/', $purchaseId)
            || $amount === false || !is_string($currency)
            || $clientReferenceId === false || $clientReferenceId < 1) {
            throw new \InvalidArgumentException('The AI token checkout event is incomplete.');
        }

        $sql = 'SELECT user_id, package_key, tokens, amount_cents, stripe_checkout_session_id, status
                FROM ai_token_purchases WHERE purchase_id = :purchase_id';
        if (in_array($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'pgsql'], true)) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['purchase_id' => $purchaseId]);
        $purchase = $statement->fetch(PDO::FETCH_ASSOC);
        if ($purchase === false) {
            throw new RuntimeException('The AI token checkout session is not recognized.');
        }

        $package = AiTokenPackageService::get((string) $purchase['package_key']);
        if ((int) $purchase['tokens'] !== $package['tokens']
            || (int) $purchase['amount_cents'] !== $package['price_cents']
            || (int) $purchase['amount_cents'] !== $amount
            || strtolower($currency) !== 'usd'
            || (int) $purchase['user_id'] !== $clientReferenceId) {
            throw new RuntimeException('The AI token checkout amount does not match the pending purchase.');
        }
        if (is_string($purchase['stripe_checkout_session_id'])
            && $purchase['stripe_checkout_session_id'] !== ''
            && !hash_equals($purchase['stripe_checkout_session_id'], $sessionId)) {
            throw new RuntimeException('The AI token checkout session does not match the pending purchase.');
        }
        if ($purchase['status'] === 'paid') {
            return;
        }
        if (!in_array($purchase['status'], ['pending', 'failed'], true)) {
            throw new RuntimeException('The AI token checkout session is not available for fulfillment.');
        }

        $this->pdo->prepare(
            'UPDATE ai_budgets
             SET purchased_tokens = purchased_tokens + :tokens, updated_at = :updated_at
             WHERE user_id = :user_id'
        )->execute([
            'tokens' => $package['tokens'],
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'user_id' => $purchase['user_id'],
        ]);
        $updated = $this->pdo->prepare(
            'UPDATE ai_token_purchases
             SET stripe_checkout_session_id = :session_id, status = :paid_status, paid_at = :paid_at
             WHERE purchase_id = :purchase_id AND status IN (:pending_status, :failed_status)'
        );
        $updated->execute([
            'session_id' => $sessionId,
            'paid_status' => 'paid',
            'paid_at' => gmdate('Y-m-d H:i:s'),
            'purchase_id' => $purchaseId,
            'pending_status' => 'pending',
            'failed_status' => 'failed',
        ]);
        if ($updated->rowCount() !== 1) {
            throw new RuntimeException('The AI token purchase could not be fulfilled.');
        }
        (new FinancialLedgerService($this->pdo))->record(
            'ai:' . $purchaseId,
            'ai_tokens',
            $package['tokens'] . ' AI tokens',
            (int) $purchase['user_id'],
            null,
            (int) $purchase['amount_cents'],
            gmdate('Y-m-d H:i:s')
        );
    }

    /** @return array{plan_key: string, status: string, stripe_customer_id: ?string, stripe_subscription_id: ?string, current_period_end: ?string, cancel_at_period_end: bool} */
    public function membership(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT plan_key, status, stripe_customer_id, stripe_subscription_id,
                    current_period_end, cancel_at_period_end
             FROM memberships WHERE user_id = :user_id'
        );
        $statement->execute(['user_id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new RuntimeException('Membership details are not configured for this account.');
        }

        return [
            'plan_key' => (string) $row['plan_key'],
            'status' => (string) $row['status'],
            'stripe_customer_id' => is_string($row['stripe_customer_id']) && str_starts_with($row['stripe_customer_id'], 'cus_')
                ? $row['stripe_customer_id']
                : null,
            'stripe_subscription_id' => is_string($row['stripe_subscription_id']) && str_starts_with($row['stripe_subscription_id'], 'sub_')
                ? $row['stripe_subscription_id']
                : null,
            'current_period_end' => is_string($row['current_period_end']) ? $row['current_period_end'] : null,
            'cancel_at_period_end' => (bool) $row['cancel_at_period_end'],
        ];
    }

    private function synchronizeSubscription(array $subscription, int $eventCreated, bool $deleted): void
    {
        $subscriptionId = $subscription['id'] ?? null;
        $customerId = $subscription['customer'] ?? null;
        $metadata = $subscription['metadata'] ?? [];
        $userId = is_array($metadata) ? filter_var($metadata['garwin_user_id'] ?? null, FILTER_VALIDATE_INT) : false;
        if (!is_string($subscriptionId) || !str_starts_with($subscriptionId, 'sub_')
            || !is_string($customerId) || !str_starts_with($customerId, 'cus_')
            || $userId === false || $userId < 1) {
            return;
        }

        $current = $this->pdo->prepare(
            'SELECT stripe_customer_id, stripe_subscription_id, stripe_event_created
             FROM memberships WHERE user_id = :user_id'
        );
        $current->execute(['user_id' => $userId]);
        $membership = $current->fetch(PDO::FETCH_ASSOC);
        if ($membership === false || !is_string($membership['stripe_customer_id'])
            || !hash_equals($membership['stripe_customer_id'], $customerId)) {
            return;
        }
        if (is_string($membership['stripe_subscription_id'])
            && $membership['stripe_subscription_id'] !== ''
            && $membership['stripe_subscription_id'] !== $subscriptionId
            && $membership['stripe_event_created'] !== null
            && $eventCreated <= (int) $membership['stripe_event_created']) {
            return;
        }
        if ($membership['stripe_event_created'] !== null
            && $eventCreated < (int) $membership['stripe_event_created']) {
            return;
        }

        $status = $deleted ? 'canceled' : (string) ($subscription['status'] ?? 'incomplete');
        $periodEndTimestamp = filter_var($subscription['current_period_end'] ?? null, FILTER_VALIDATE_INT);
        $periodEnd = $periodEndTimestamp !== false && $periodEndTimestamp > 0
            ? gmdate('Y-m-d H:i:s', $periodEndTimestamp)
            : null;
        $cancelAtPeriodEnd = $this->normalizeBoolean($subscription['cancel_at_period_end'] ?? false);
        $isPro = !$deleted && (
            in_array($status, ['active', 'trialing'], true)
            || ($status === 'past_due' && $periodEndTimestamp !== false && $periodEndTimestamp > time())
        );
        // The plan comes from the subscription's metadata; subscriptions made before the plan builder say "pro".
        $plans = new MembershipPlanService($this->pdo);
        $paidPlanKey = is_array($metadata) && is_string($metadata['plan_key'] ?? null) ? $metadata['plan_key'] : 'pro';
        try {
            $paidPlan = $plans->get($paidPlanKey);
            if (!MembershipPlanService::isPaid($paidPlan)) {
                $paidPlan = $plans->get('pro');
            }
        } catch (RuntimeException) {
            $paidPlan = $plans->get('pro');
        }
        $plan = $isPro ? $paidPlan : $plans->get('free');
        $statement = $this->pdo->prepare(
            'UPDATE memberships
             SET plan_key = :plan_key,
                 status = :status,
                 stripe_subscription_id = :subscription_id,
                 current_period_end = :period_end,
                 cancel_at_period_end = :cancel_at_period_end,
                 stripe_event_created = :event_created,
                 updated_at = :updated_at
             WHERE user_id = :user_id'
        );
        $statement->execute([
            'plan_key' => $plan['plan_key'],
            'status' => $status,
            'subscription_id' => $subscriptionId,
            'period_end' => $periodEnd,
            'cancel_at_period_end' => !$deleted && $cancelAtPeriodEnd ? 1 : 0,
            'event_created' => $eventCreated,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'user_id' => $userId,
        ]);
        (new MembershipPlanService($this->pdo))->synchronizeStorageQuota($userId, $plan['storage_quota_bytes']);
        $this->pdo->prepare(
            'UPDATE ai_budgets SET budget_tokens = :budget_tokens, updated_at = :updated_at WHERE user_id = :user_id'
        )->execute([
            'budget_tokens' => $plan['ai_budget_tokens'],
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'user_id' => $userId,
        ]);
        $period = is_array($metadata) && ($metadata['billing_period'] ?? '') === 'year' ? 'year' : 'month';
        try {
            $this->pdo->prepare('UPDATE memberships SET billing_period = :period WHERE user_id = :user_id')
                ->execute(['period' => $period, 'user_id' => $userId]);
        } catch (\PDOException) {
            // billing_period arrives with the plan-builder migration.
        }
    }

    /** True for any paid plan, including ones created in the plan builder. */
    public function hasPaidMembership(array $membership): bool
    {
        try {
            return MembershipPlanService::isPaid((new MembershipPlanService($this->pdo))->get((string) $membership['plan_key']));
        } catch (RuntimeException) {
            return false;
        }
    }

    private function verifySignature(string $payload, string $signature, string $secret): void
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signature) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && preg_match('/\A[a-f0-9]{64}\z/i', $value)) {
                $signatures[] = strtolower($value);
            }
        }
        if ($timestamp === null || abs(time() - $timestamp) > 300 || $signatures === []) {
            throw new \InvalidArgumentException('The Stripe webhook signature is invalid or expired.');
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        foreach ($signatures as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return;
            }
        }

        throw new \InvalidArgumentException('The Stripe webhook signature is invalid or expired.');
    }

    private function normalizeBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'y'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'n', ''], true)) {
                return false;
            }
        }

        return false;
    }

    private function applicationUrl(): string
    {
        $url = Env::get('APP_URL', '');
        $parsed = is_string($url) ? parse_url($url) : false;
        if (!is_array($parsed) || !in_array($parsed['scheme'] ?? '', ['https', 'http'], true)
            || !isset($parsed['host']) || isset($parsed['user']) || isset($parsed['pass'])
            || isset($parsed['query']) || isset($parsed['fragment'])) {
            throw new RuntimeException('Set APP_URL to the application base URL before using Stripe billing.');
        }

        return rtrim($url, '/');
    }
}
