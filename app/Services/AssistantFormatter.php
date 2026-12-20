<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Turns an Assistant answer into parts the page shows differently:
 *   text      an ordinary reply (Markdown)
 *   paste     copy-ready text, e.g. an email or a post:   <paste title="...">...</paste>
 *   document  a longer piece to keep:                     <document title="...">...</document>
 *   image     a picture the Assistant made:               <image id="12" prompt="..."/>
 *             (before it is made the model writes         <image prompt="..."/>)
 * All text is escaped; only the small Markdown subset below becomes HTML.
 */
final class AssistantFormatter
{
    public const INSTRUCTIONS = <<<'TXT'
Format your answer to fit what the member asked for:
- An ordinary answer: just reply, using Markdown (headings, lists, **bold**, `code`, ``` code blocks).
- Text they will copy and paste somewhere else (an email, a text message, a social post, a caption, a bio, a short script or snippet): put that text inside <paste title="Short title">…</paste>. Keep any explanation outside the tag.
- A longer piece to keep, download or share (an essay, report, letter, plan, article, resume, story): put it inside <document title="Title">…Markdown…</document>, with at most one short sentence outside it.
- When they ask you to create, draw or design a picture: write <image prompt="a detailed description of the picture"/> and one short sentence. Never use this for real people.
Use each tag only when it fits; most answers need none.
TXT;

    /** @return list<array{type: string, title?: string, body?: string, prompt?: string, id?: int}> */
    public static function parts(string $content): array
    {
        $parts = [];
        $pattern = '/<(paste|document)(?:\s+title="([^"]{0,200})")?\s*>(.*?)<\/\1>|<image(?:\s+id="(\d+)")?\s+prompt="([^"]{0,2000})"\s*\/?>|<action\s+id="(\d+)"\s*\/>|<builder\s+key="([a-z0-9-]{4,60})"\s*\/>/s';
        $offset = 0;
        if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches as $match) {
                $start = $match[0][1];
                $before = trim(substr($content, $offset, $start - $offset));
                if ($before !== '') {
                    $parts[] = ['type' => 'text', 'body' => $before];
                }
                if (isset($match[7]) && $match[7][1] !== -1 && $match[7][0] !== '') {
                    $parts[] = ['type' => 'builder', 'key' => $match[7][0]];
                } elseif (isset($match[6]) && $match[6][1] !== -1 && $match[6][0] !== '') {
                    $parts[] = ['type' => 'action', 'id' => (int) $match[6][0]];
                } elseif (($match[1][0] ?? '') !== '' && $match[1][1] !== -1) {
                    $parts[] = [
                        'type' => $match[1][0],
                        'title' => html_entity_decode(trim($match[2][0] ?? ''), ENT_QUOTES) ?: ($match[1][0] === 'paste' ? 'Ready to paste' : 'Document'),
                        'body' => trim($match[3][0]),
                    ];
                } else {
                    $parts[] = [
                        'type' => 'image',
                        'id' => (int) ($match[4][0] ?? 0),
                        'prompt' => html_entity_decode($match[5][0], ENT_QUOTES),
                    ];
                }
                $offset = $start + strlen($match[0][0]);
            }
        }
        $rest = trim(substr($content, $offset));
        if ($rest !== '') {
            $parts[] = ['type' => 'text', 'body' => $rest];
        }

        return $parts;
    }

    /** Plain text of an answer, for downloads and share text. */
    public static function plainText(string $content): string
    {
        $out = [];
        foreach (self::parts($content) as $part) {
            $out[] = match ($part['type']) {
                'paste', 'document' => ($part['title'] !== '' ? $part['title'] . "\n\n" : '') . $part['body'],
                'image' => '[Picture: ' . $part['prompt'] . ']',
                'action', 'builder' => '',
                default => $part['body'],
            };
        }

        return trim(implode("\n\n", $out));
    }

    public static function markdown(string $markdown): string
    {
        $html = '';
        $paragraph = [];
        $list = null;
        $code = null;
        $flush = static function () use (&$html, &$paragraph): void {
            if ($paragraph !== []) {
                $html .= '<p>' . implode('<br>', array_map([self::class, 'inline'], $paragraph)) . '</p>';
                $paragraph = [];
            }
        };
        $closeList = static function () use (&$html, &$list): void {
            if ($list !== null) {
                $html .= '</' . $list . '>';
                $list = null;
            }
        };
        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (preg_match('/\A\s*```\s*([\w+-]*)\s*\z/', $line, $fence) === 1) {
                if ($code !== null) {
                    $html .= '<div class="ai-code"><button class="ai-copy-code" type="button" data-copy-code>Copy</button><pre><code>' . e(implode("\n", $code)) . '</code></pre></div>';
                    $code = null;
                } else {
                    $flush();
                    $closeList();
                    $code = [];
                }
                continue;
            }
            if ($code !== null) {
                $code[] = $line;
                continue;
            }
            if (preg_match('/\A(#{1,4})\s+(.+)\z/', $line, $heading) === 1) {
                $flush();
                $closeList();
                $level = min(4, strlen($heading[1]) + 1);
                $html .= '<h' . $level . '>' . self::inline($heading[2]) . '</h' . $level . '>';
                continue;
            }
            if (preg_match('/\A\s*([-*•]|\d+[.)])\s+(.+)\z/u', $line, $item) === 1) {
                $flush();
                $type = ctype_digit(rtrim($item[1], '.)')) ? 'ol' : 'ul';
                if ($list !== $type) {
                    $closeList();
                    $html .= '<' . $type . '>';
                    $list = $type;
                }
                $html .= '<li>' . self::inline($item[2]) . '</li>';
                continue;
            }
            if (preg_match('/\A\s*>\s?(.*)\z/', $line, $quote) === 1) {
                $flush();
                $closeList();
                $html .= '<blockquote>' . self::inline($quote[1]) . '</blockquote>';
                continue;
            }
            if (trim($line) === '') {
                $flush();
                $closeList();
                continue;
            }
            $closeList();
            $paragraph[] = $line;
        }
        if ($code !== null) {
            $html .= '<div class="ai-code"><button class="ai-copy-code" type="button" data-copy-code>Copy</button><pre><code>' . e(implode("\n", $code)) . '</code></pre></div>';
        }
        $flush();
        $closeList();

        return $html;
    }

    private static function inline(string $text): string
    {
        $codes = [];
        $text = preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$codes): string {
            $codes[] = '<code>' . e($m[1]) . '</code>';

            return "\x01" . (count($codes) - 1) . "\x01";
        }, $text) ?? $text;
        $html = e($text);
        $html = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $html) ?? $html;
        $html = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/s', '<em>$1</em>', $html) ?? $html;
        $html = preg_replace_callback('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/', static fn (array $m): string => '<a href="' . $m[2] . '" target="_blank" rel="noopener noreferrer nofollow">' . $m[1] . '</a>', $html) ?? $html;

        return preg_replace_callback("/\x01(\d+)\x01/", static fn (array $m): string => $codes[(int) $m[1]] ?? '', $html) ?? $html;
    }
}
