<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Terms of Service and Privacy Policy pages. The text is edited in Super Admin → Settings → Terms & Privacy
 * and shown at /terms and /privacy once published. Starter drafts are provided to edit, not as legal advice.
 */
final class LegalPageService
{
    public const PAGES = [
        'terms' => 'Terms of Service',
        'privacy' => 'Privacy Policy',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{key: string, title: string, text: string, published_at: ?string, is_draft_template: bool} */
    public function get(string $page): array
    {
        if (!array_key_exists($page, self::PAGES)) {
            throw new \InvalidArgumentException('Unknown page.');
        }
        $text = $this->setting('legal_' . $page . '_text');
        $published = $this->setting('legal_' . $page . '_published_at');

        return [
            'key' => $page,
            'title' => self::PAGES[$page],
            'text' => $text ?? self::starterText($page),
            'published_at' => $published !== null && $published !== '' ? $published : null,
            'is_draft_template' => $text === null,
        ];
    }

    public function isPublished(string $page): bool
    {
        try {
            return $this->get($page)['published_at'] !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Saves the text; publishes it when $publish is true, or takes it down when $publish is false and $unpublish is set. */
    public function save(string $page, string $text, bool $publish, bool $unpublish = false): void
    {
        if (!array_key_exists($page, self::PAGES)) {
            throw new \InvalidArgumentException('Unknown page.');
        }
        $text = trim(str_replace("\r\n", "\n", $text));
        if (mb_strlen($text) < 200) {
            throw new \InvalidArgumentException('The ' . self::PAGES[$page] . ' looks too short. Write the full text before saving.');
        }
        if (mb_strlen($text) > 100000) {
            throw new \InvalidArgumentException('The text is too long (100,000 characters at most).');
        }
        if ($publish && str_contains($text, '[')) {
            throw new \InvalidArgumentException('Fill in every [square-bracket] placeholder before publishing.');
        }
        $this->saveSetting('legal_' . $page . '_text', $text);
        if ($publish) {
            $this->saveSetting('legal_' . $page . '_published_at', gmdate('Y-m-d H:i:s'));
        } elseif ($unpublish) {
            $this->saveSetting('legal_' . $page . '_published_at', '');
        }
    }

    /**
     * Turns the plain text into safe blocks: lines starting with "# " are headings, "- " are list items,
     * everything else becomes paragraphs.
     *
     * @return list<array{type: string, text: string|list<string>}>
     */
    public static function blocks(string $text): array
    {
        $blocks = [];
        foreach (preg_split('/\n\s*\n/', trim($text)) ?: [] as $chunk) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $chunk)), static fn (string $l): bool => $l !== ''));
            if ($lines === []) {
                continue;
            }
            if (str_starts_with($lines[0], '# ')) {
                $blocks[] = ['type' => 'heading', 'text' => substr(array_shift($lines), 2)];
            }
            $items = [];
            $paragraph = [];
            foreach ($lines as $line) {
                if (str_starts_with($line, '- ')) {
                    $items[] = substr($line, 2);
                } else {
                    $paragraph[] = $line;
                }
            }
            if ($paragraph !== []) {
                $blocks[] = ['type' => 'paragraph', 'text' => implode(' ', $paragraph)];
            }
            if ($items !== []) {
                $blocks[] = ['type' => 'list', 'text' => $items];
            }
        }

        return $blocks;
    }

    public static function starterText(string $page): string
    {
        $file = dirname(__DIR__, 2) . '/resources/legal/' . $page . '.txt';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    private function setting(string $key): ?string
    {
        $statement = $this->pdo->prepare('SELECT value_text FROM platform_settings WHERE setting_key = :key');
        $statement->execute(['key' => $key]);
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }

    private function saveSetting(string $key, string $value): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $update = $this->pdo->prepare('UPDATE platform_settings SET value_text = :value, updated_at = :now WHERE setting_key = :key');
        $update->execute(['value' => $value, 'now' => $now, 'key' => $key]);
        if ($update->rowCount() === 0) {
            $this->pdo->prepare('INSERT INTO platform_settings (setting_key, value_text, updated_at) VALUES (:key, :value, :now)')
                ->execute(['key' => $key, 'value' => $value, 'now' => $now]);
        }
    }
}
