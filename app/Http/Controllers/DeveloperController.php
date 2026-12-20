<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\ApiSecretCipher;
use App\Services\IntegrationConfigService;
use App\Services\NavigationService;
use App\Services\StripeBillingService;
use App\Support\Csrf;
use PDO;
use RuntimeException;

final class DeveloperController
{
    public function index(): void
    {
        $user = $this->requireDeveloper();
        $listSql = 'SELECT i.id, i.name, i.description, i.launch_url, i.image_path, i.price_cents, i.is_published,
                    %s AS package_version,
                    CASE WHEN i.is_premium = TRUE THEN 1 ELSE 0 END AS is_premium,
                    (SELECT s.status FROM appzone_premium_subscriptions s
                     WHERE s.app_id = i.id ORDER BY s.created_at DESC LIMIT 1) AS premium_status
             FROM appzone_items i WHERE i.owner_user_id = :user_id ORDER BY i.created_at DESC, i.id DESC';
        try {
            $statement = app_db()->prepare(sprintf($listSql, '(SELECT p.version FROM appzone_packages p WHERE p.app_id = i.id)'));
            $statement->execute(['user_id' => $user['id']]);
        } catch (\PDOException) {
            // Before the appzone_packages update has run.
            $statement = app_db()->prepare(sprintf($listSql, 'NULL'));
            $statement->execute(['user_id' => $user['id']]);
        }
        $apps = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($apps as &$app) {
            $app['premium_fee_cents'] = (int) $app['price_cents'] > 0
                ? StripeBillingService::appZonePremiumPrice((int) $app['price_cents'])
                : 0;
        }
        unset($app);

        $guidePath = dirname(__DIR__, 3) . '/resources/docs/appzone-developers.md';
        $markdown = file_get_contents($guidePath);
        if (!is_string($markdown)) {
            throw new RuntimeException('Developer documentation could not be loaded.');
        }

        render('developer/index', [
            'title' => 'Developer',
            'user' => $user,
            'guideHtml' => $this->renderMarkdown($markdown),
            'apps' => $apps,
            'flashMessage' => take_flash_message(),
            'premiumState' => is_string($_GET['premium'] ?? null) ? $_GET['premium'] : '',
        ]);
    }

    public function createApp(): void
    {
        $user = $this->requireDeveloper();
        if (!$this->validateCsrf()) {
            return;
        }

        $nameInput = $_POST['name'] ?? '';
        $descriptionInput = $_POST['description'] ?? '';
        $launchUrlInput = $_POST['launch_url'] ?? '';
        $imagePathInput = $_POST['image_path'] ?? '';
        $priceValue = $_POST['price'] ?? '0';
        if (!is_string($nameInput) || !is_string($descriptionInput) || !is_string($launchUrlInput)
            || !is_string($imagePathInput) || !is_string($priceValue)) {
            set_flash_message('error', 'Enter a valid app name, destination, local preview image, and monthly price.');
            redirect('/developer');
        }

        $name = trim($nameInput);
        $description = trim($descriptionInput);
        $launchUrl = trim($launchUrlInput);
        $imagePath = trim($imagePathInput);
        $priceInput = trim($priceValue);
        $priceCents = preg_match('/\A\d{1,5}(?:\.\d{1,2})?\z/', $priceInput)
            ? (int) round((float) $priceInput * 100)
            : false;
        $wantsPremium = isset($_POST['premium']);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || mb_strlen($description) > 2000
            || !$this->isValidLaunchUrl($launchUrl) || !$this->isValidImagePath($imagePath)
            || $priceCents === false || ($wantsPremium && $priceCents < 1)) {
            set_flash_message(
                'error',
                $wantsPremium && $priceCents === 0
                    ? 'Premium placement requires a paid app with a monthly price above $0.'
                    : 'Enter a valid app name, destination, local preview image, and monthly price.'
            );
            redirect('/developer');
        }

        $now = gmdate('Y-m-d H:i:s');
        $pdo = app_db();
        $statement = $pdo->prepare(
            'INSERT INTO appzone_items
             (name, description, launch_url, image_path, price_cents, is_published, owner_user_id, is_premium, created_at, updated_at)
             VALUES (:name, :description, :launch_url, :image_path, :price_cents, 1, :owner_user_id, 0, :created_at, :updated_at)'
        );
        $statement->execute([
            'name' => $name,
            'description' => $description,
            'launch_url' => $launchUrl,
            'image_path' => $imagePath === '' ? null : $imagePath,
            'price_cents' => $priceCents,
            'owner_user_id' => $user['id'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $appId = (int) $pdo->lastInsertId();

        if ($wantsPremium) {
            $this->startPremiumCheckout($user, $appId);
        }
        set_flash_message('success', 'Your app is now listed in AppZone.');
        redirect('/developer');
    }

    /** Upload an .app package (Package Format 1.0): validate it, store it and list it in AppZone. */
    public function uploadPackage(): void
    {
        $user = $this->requireDeveloper();
        if (!$this->validateCsrf()) {
            return;
        }
        $upload = $_FILES['package'] ?? null;
        if (!is_array($upload) || !is_int($upload['error'] ?? null)) {
            set_flash_message('error', 'Choose an .app file to upload.');
            redirect('/developer#upload-app');
        }
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            $message = match ($upload['error']) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'That .app file is bigger than this server accepts (' . ini_get('upload_max_filesize') . '). Make it smaller.',
                UPLOAD_ERR_NO_FILE => 'Choose an .app file to upload.',
                default => 'The upload did not finish. Try again.',
            };
            set_flash_message('error', $message);
            redirect('/developer#upload-app');
        }
        if (!is_uploaded_file((string) $upload['tmp_name'])) {
            set_flash_message('error', 'The upload could not be verified. Try again.');
            redirect('/developer#upload-app');
        }
        try {
            $result = (new \App\Services\AppPackageService(app_db(), dirname(__DIR__, 3)))
                ->install((int) $user['id'], (string) $upload['tmp_name'], (string) ($upload['name'] ?? 'package.app'));
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', 'Package rejected: ' . $exception->getMessage());
            redirect('/developer#upload-app');
        } catch (\PDOException) {
            set_flash_message('error', 'AppZone packages need a database update first. Run "migrate" in Super Admin → Terminal.');
            redirect('/developer#upload-app');
        } catch (\Throwable $exception) {
            error_log('AppZone package upload failed: ' . $exception->getMessage());
            set_flash_message('error', 'The package could not be installed right now. Try again.');
            redirect('/developer#upload-app');
        }
        set_flash_message('success', ($result['updated'] ? 'Updated ' : 'Published ') . $result['name'] . ' version ' . $result['version'] . ' in AppZone.');
        redirect('/developer#upload-app');
    }

    public function upgradeAppToPremium(): void
    {
        $user = $this->requireDeveloper();
        if (!$this->validateCsrf()) {
            return;
        }
        $appId = filter_var($_POST['app_id'] ?? null, FILTER_VALIDATE_INT);
        if ($appId === false || $appId < 1) {
            set_flash_message('error', 'Choose a valid app for premium placement.');
            redirect('/developer');
        }

        $this->startPremiumCheckout($user, $appId);
    }

    private function startPremiumCheckout(array $user, int $appId): void
    {
        try {
            $pdo = app_db();
            $checkoutUrl = (new StripeBillingService(
                $pdo,
                new IntegrationConfigService($pdo, new ApiSecretCipher())
            ))->createAppZonePremiumCheckoutSession(
                (int) $user['id'],
                (string) $user['email'],
                (string) ($user['first_name'] . ' ' . $user['last_name']),
                $appId
            );
            redirect($checkoutUrl);
        } catch (RuntimeException|\InvalidArgumentException $exception) {
            set_flash_message('error', 'Your listing is saved, but premium checkout could not be started: ' . $exception->getMessage());
            redirect('/developer');
        }
    }

    private function requireDeveloper(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }
        if (\App\Auth\Gate::denies($user, 'developer.access')) {
            set_flash_message('error', (new \App\Services\RoleService(app_db()))->developerApprovalRequired()
                ? 'Developer tools are for Authorized Developers. Ask ONSLO support to approve your account.'
                : 'Install ONSLO Developer from AppZone to open it.');
            redirect('/appzone');
        }

        return $user;
    }

    private function isValidLaunchUrl(string $launchUrl): bool
    {
        $trimmed = trim($launchUrl);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1 || str_contains($trimmed, ' ')) {
            return false;
        }
        if (str_starts_with($trimmed, '/')) {
            return !in_array($trimmed, ['/dashboard', '/settings', '/wordbase', '/spreadsheets', '/wordbase?view=notes', '/developer'], true)
                && !str_starts_with($trimmed, '//')
                && preg_match('/\A\/[^\s<>"\']*\z/', $trimmed) === 1
                && preg_match('/(?:^|\/)\.\.(?:\/|$)/', $trimmed) !== 1;
        }

        return in_array(strtolower((string) parse_url($trimmed, PHP_URL_SCHEME)), ['http', 'https'], true)
            && is_string(parse_url($trimmed, PHP_URL_HOST))
            && filter_var($trimmed, FILTER_VALIDATE_URL) !== false;
    }

    private function isValidImagePath(string $imagePath): bool
    {
        if ($imagePath === '') {
            return true;
        }
        if (preg_match('#\A/assets/images/appzone/[A-Za-z0-9][A-Za-z0-9._/-]*\.svg\z#', $imagePath) !== 1
            || preg_match('#(?:^|/)\.\.(?:/|$)#', $imagePath) === 1) {
            return false;
        }

        return is_file(dirname(__DIR__, 3) . '/public' . $imagePath);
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

    /** Turn a simple Markdown document (headings, lists, code blocks, bold, code) into safe HTML. */
    public static function markdownToHtml(string $markdown): string
    {
        return (new self())->renderMarkdown($markdown);
    }

    private function renderMarkdown(string $markdown): string
    {
        $html = '';
        $paragraph = [];
        $inList = false;
        $inCode = false;
        $codeLines = [];

        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (str_starts_with($line, '```')) {
                if ($inCode) {
                    $html .= '<pre><code>' . e(implode("\n", $codeLines)) . '</code></pre>';
                    $codeLines = [];
                    $inCode = false;
                } else {
                    $this->flushParagraph($html, $paragraph);
                    if ($inList) {
                        $html .= '</ul>';
                        $inList = false;
                    }
                    $inCode = true;
                }
                continue;
            }

            if ($inCode) {
                $codeLines[] = $line;
                continue;
            }

            if (preg_match('/\A(#{1,3})\s+(.+)\z/', $line, $heading) === 1) {
                $this->flushParagraph($html, $paragraph);
                if ($inList) {
                    $html .= '</ul>';
                    $inList = false;
                }
                $level = strlen($heading[1]);
                $html .= '<h' . $level . '>' . $this->renderInline($heading[2]) . '</h' . $level . '>';
                continue;
            }

            if (preg_match('/\A-\s+(.+)\z/', $line, $listItem) === 1) {
                $this->flushParagraph($html, $paragraph);
                if (!$inList) {
                    $html .= '<ul>';
                    $inList = true;
                }
                $html .= '<li>' . $this->renderInline($listItem[1]) . '</li>';
                continue;
            }

            if (trim($line) === '') {
                $this->flushParagraph($html, $paragraph);
                if ($inList) {
                    $html .= '</ul>';
                    $inList = false;
                }
                continue;
            }

            $paragraph[] = trim($line);
        }

        if ($inCode) {
            $html .= '<pre><code>' . e(implode("\n", $codeLines)) . '</code></pre>';
        }
        $this->flushParagraph($html, $paragraph);
        if ($inList) {
            $html .= '</ul>';
        }

        return $html;
    }

    /** @param list<string> $paragraph */
    private function flushParagraph(string &$html, array &$paragraph): void
    {
        if ($paragraph !== []) {
            $html .= '<p>' . $this->renderInline(implode(' ', $paragraph)) . '</p>';
            $paragraph = [];
        }
    }

    private function renderInline(string $text): string
    {
        $parts = preg_split('/(`[^`]+`|\*\*[^*]+\*\*)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $html = '';
        foreach ($parts as $part) {
            if (str_starts_with($part, '`') && str_ends_with($part, '`')) {
                $html .= '<code>' . e(substr($part, 1, -1)) . '</code>';
            } elseif (str_starts_with($part, '**') && str_ends_with($part, '**')) {
                $html .= '<strong>' . e(substr($part, 2, -2)) . '</strong>';
            } else {
                $html .= e($part);
            }
        }

        return $html;
    }
}
