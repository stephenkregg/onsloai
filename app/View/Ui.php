<?php

declare(strict_types=1);

namespace App\View;

/**
 * ONSLO design-system components for PHP views. Every method returns escaped HTML that works in
 * both themes (styles live in public/assets/css/onslo.css, behaviour in public/assets/js/ui.js).
 *
 * The CSP forbids inline styles and scripts, so nothing here writes style="" or <script>:
 * sizes come from classes, progress uses <progress>, rings use SVG attributes and charts read
 * their data from a data-ui-chart attribute. See docs/design-system.md for examples.
 */
final class Ui
{
    public const ACCENTS = ['blue', 'green', 'orange', 'purple', 'red'];

    public static function icon(string $name, string $class = ''): string
    {
        return '<svg class="ui-icon' . ($class !== '' ? ' ' . e($class) : '') . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
            . icon_paths($name) . '</svg>';
    }

    /**
     * @param array{href?: string, variant?: string, size?: string, icon?: string, iconAfter?: string, iconOnly?: bool,
     *              type?: string, attrs?: array<string, string|bool>, tooltip?: string, class?: string, block?: bool} $o
     */
    public static function button(string $label, array $o = []): string
    {
        $classes = ['ui-btn'];
        if (isset($o['variant']) && in_array($o['variant'], ['primary', 'secondary', 'ghost', 'danger'], true)) {
            $classes[] = 'ui-btn--' . $o['variant'];
        }
        if (isset($o['size']) && in_array($o['size'], ['sm', 'lg'], true)) {
            $classes[] = 'ui-btn--' . $o['size'];
        }
        $iconOnly = !empty($o['iconOnly']);
        if ($iconOnly) {
            $classes[] = 'ui-btn--icon';
        }
        if (!empty($o['block'])) {
            $classes[] = 'ui-btn--block';
        }
        if (isset($o['class'])) {
            $classes[] = $o['class'];
        }
        $attrs = $o['attrs'] ?? [];
        if ($iconOnly) {
            $attrs['aria-label'] = $label;
        }
        if (isset($o['tooltip'])) {
            $attrs['data-tooltip'] = $o['tooltip'];
        }
        $inner = (isset($o['icon']) ? self::icon($o['icon']) : '')
            . ($iconOnly ? '' : '<span>' . e($label) . '</span>')
            . (isset($o['iconAfter']) ? self::icon($o['iconAfter']) : '');

        if (isset($o['href'])) {
            return '<a class="' . e(implode(' ', $classes)) . '" href="' . e($o['href']) . '"' . self::attrs($attrs) . '>' . $inner . '</a>';
        }

        return '<button class="' . e(implode(' ', $classes)) . '" type="' . e($o['type'] ?? 'button') . '"' . self::attrs($attrs) . '>' . $inner . '</button>';
    }

    public static function badge(string $label, ?string $accent = null, bool $dot = false): string
    {
        $class = 'ui-badge' . ($accent === null ? ' ui-badge--neutral' : ' ' . self::accent($accent)) . ($dot ? ' ui-badge--dot' : '');

        return '<span class="' . $class . '">' . e($label) . '</span>';
    }

    public static function tile(string $icon, string $accent = 'blue', string $size = ''): string
    {
        return '<span class="ui-tile ' . self::accent($accent) . ($size === 'sm' ? ' ui-tile--sm' : '') . '" aria-hidden="true">' . self::icon($icon) . '</span>';
    }

    public static function avatar(int|string $seed, string $name, string $size = ''): string
    {
        $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = $parts === [] ? '?' : mb_strtoupper(mb_substr($parts[0], 0, 1));
        if (count($parts) > 1) {
            $initials .= mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1));
        }
        $color = hexdec(substr(hash('sha256', (string) $seed), 0, 6)) % 6;
        $sizeClass = in_array($size, ['sm', 'lg'], true) ? ' ui-avatar--' . $size : '';

        return '<span class="ui-avatar ui-avatar--c' . $color . $sizeClass . '" title="' . e($name) . '" aria-hidden="true">' . e($initials) . '</span>';
    }

    /**
     * A dashboard number. Pass null as the value when there is nothing to count yet; the caption
     * then explains how to get started instead of showing a made-up figure.
     *
     * @param array{icon?: string, accent?: string, caption?: string, href?: string, suffix?: string, badge?: string, id?: string} $o
     */
    public static function metric(string $label, ?string $value, array $o = []): string
    {
        $tag = isset($o['href']) ? 'a' : 'article';
        $href = isset($o['href']) ? ' href="' . e($o['href']) . '"' : '';
        $id = isset($o['id']) ? ' id="' . e($o['id']) . '"' : '';
        $html = '<' . $tag . ' class="ui-card ui-metric ' . self::accent($o['accent'] ?? 'blue') . '"' . $href . $id . '>'
            . '<div class="ui-metric__top"><p class="ui-metric__label">' . e($label) . '</p>'
            . (isset($o['icon']) ? self::tile($o['icon'], $o['accent'] ?? 'blue') : '') . '</div>'
            . '<p class="ui-metric__value">' . ($value === null ? '—' : e($value))
            . (isset($o['suffix']) ? ' <small>' . e($o['suffix']) . '</small>' : '') . '</p>';
        if (isset($o['caption']) || isset($o['badge'])) {
            $html .= '<p class="ui-metric__caption">' . ($o['badge'] ?? '') . (isset($o['caption']) ? e($o['caption']) : '') . '</p>';
        }

        return $html . '</' . $tag . '>';
    }

    /**
     * A card. $body is HTML, or a closure that echoes the body (handy inside templates).
     *
     * @param array{title?: string, subtitle?: string, icon?: string, accent?: string, action?: string, footer?: string,
     *              class?: string, id?: string, elevated?: bool, tag?: string, labelledby?: bool} $o
     */
    public static function card(array $o, string|\Closure $body): string
    {
        if ($body instanceof \Closure) {
            ob_start();
            $body();
            $body = (string) ob_get_clean();
        }
        $tag = in_array($o['tag'] ?? 'section', ['section', 'article', 'div', 'aside'], true) ? ($o['tag'] ?? 'section') : 'section';
        $id = $o['id'] ?? null;
        $titleId = $id !== null ? $id . '-title' : null;
        $html = '<' . $tag . ' class="ui-card' . (!empty($o['elevated']) ? ' ui-card--elevated' : '') . (isset($o['class']) ? ' ' . e($o['class']) : '') . '"'
            . ($id !== null ? ' id="' . e($id) . '"' : '')
            . ($titleId !== null && isset($o['title']) ? ' aria-labelledby="' . e($titleId) . '"' : '') . '>';
        if (isset($o['title'])) {
            $html .= '<header class="ui-card__header"><div class="ui-card__heading"><h2 class="ui-card__title"' . ($titleId !== null ? ' id="' . e($titleId) . '"' : '') . '>'
                . (isset($o['icon']) ? self::tile($o['icon'], $o['accent'] ?? 'blue', 'sm') : '') . '<span>' . e($o['title']) . '</span></h2>'
                . (isset($o['subtitle']) ? '<p class="ui-card__subtitle">' . e($o['subtitle']) . '</p>' : '') . '</div>'
                . ($o['action'] ?? '') . '</header>';
        }
        $html .= '<div class="ui-card__body">' . $body . '</div>';
        if (isset($o['footer'])) {
            $html .= '<footer class="ui-card__footer">' . $o['footer'] . '</footer>';
        }

        return $html . '</' . $tag . '>';
    }

    /** @param array{label?: string, size?: string, accent?: string} $o */
    public static function progress(float $value, float $max = 100, array $o = []): string
    {
        $max = $max > 0 ? $max : 1;
        $value = max(0, min($max, $value));
        $ratio = $value / $max;
        $state = $ratio >= .95 ? ' is-danger' : ($ratio >= .8 ? ' is-warning' : '');
        $accent = isset($o['accent']) ? ' ' . self::accent($o['accent']) : '';

        return '<progress class="ui-progress' . (($o['size'] ?? '') === 'sm' ? ' ui-progress--sm' : '') . $accent . $state . '" max="' . e(self::number($max)) . '" value="' . e(self::number($value)) . '"'
            . ' aria-label="' . e($o['label'] ?? 'Progress') . '"></progress>';
    }

    /** A ring chart drawn with SVG attributes (no inline styles), e.g. storage used. */
    public static function ring(float $percent, string $label, string $sub = '', string $accent = 'blue'): string
    {
        $percent = max(0, min(100, $percent));
        $radius = 52;
        $circumference = 2 * M_PI * $radius;
        $dash = $percent <= 0 ? 0 : max(1.5, $circumference * $percent / 100);

        return '<div class="ui-ring ' . self::accent($accent) . '" role="img" aria-label="' . e($label . ($sub !== '' ? ' ' . $sub : '')) . '">'
            . '<svg viewBox="0 0 120 120" aria-hidden="true"><circle class="ui-ring__track" cx="60" cy="60" r="' . $radius . '"/>'
            . ($dash > 0 ? '<circle class="ui-ring__value" cx="60" cy="60" r="' . $radius . '" stroke-dasharray="' . self::number($dash) . ' ' . self::number($circumference) . '"/>' : '')
            . '</svg><div class="ui-ring__label" aria-hidden="true"><strong>' . e($label) . '</strong>' . ($sub !== '' ? '<span>' . e($sub) . '</span>' : '') . '</div></div>';
    }

    /** @param array{icon?: string, accent?: string, action?: string, compact?: bool} $o */
    public static function emptyState(string $title, string $text = '', array $o = []): string
    {
        return '<div class="ui-empty' . (!empty($o['compact']) ? ' ui-empty--compact' : '') . '">'
            . (isset($o['icon']) ? self::tile($o['icon'], $o['accent'] ?? 'blue') : '')
            . '<p class="ui-empty__title">' . e($title) . '</p>'
            . ($text !== '' ? '<p class="ui-empty__text">' . e($text) . '</p>' : '')
            . ($o['action'] ?? '') . '</div>';
    }

    /** Placeholder shown while content loads. $variant: text (lines), list, metric or block. */
    public static function skeleton(string $variant = 'text', int $lines = 3): string
    {
        $html = '<div class="ui-skeleton-group" aria-hidden="true">';
        if ($variant === 'metric') {
            return $html . '<span class="ui-skeleton ui-skeleton--text ui-skeleton--w40"></span><span class="ui-skeleton ui-skeleton--title"></span><span class="ui-skeleton ui-skeleton--text ui-skeleton--w60"></span></div>';
        }
        if ($variant === 'block') {
            return $html . '<span class="ui-skeleton ui-skeleton--block"></span></div>';
        }
        $widths = ['ui-skeleton--w80', '', 'ui-skeleton--w60', 'ui-skeleton--w40'];
        for ($i = 0; $i < max(1, $lines); $i++) {
            $html .= $variant === 'list'
                ? '<div class="ui-list__item"><span class="ui-skeleton ui-skeleton--circle"></span><span class="ui-list__main"><span class="ui-skeleton ui-skeleton--text ui-skeleton--w60"></span><span class="ui-skeleton ui-skeleton--text ui-skeleton--w40"></span></span></div>'
                : '<span class="ui-skeleton ui-skeleton--text ' . $widths[$i % 4] . '"></span>';
        }

        return $html . '</div>';
    }

    /**
     * A Chart.js chart. Colours are tokens ("blue", "green"...) so the chart follows the theme.
     *
     * @param array{type: string, labels: list<string>, datasets: list<array{label: string, data: list<int|float>, color?: string}>} $config
     * @param array{label: string, size?: string, id?: string} $o
     */
    public static function chart(array $config, array $o): string
    {
        $summary = [];
        foreach ($config['datasets'] as $dataset) {
            $summary[] = $dataset['label'] . ': ' . self::number((float) array_sum($dataset['data'])) . ' total';
        }

        return '<div class="ui-chart' . (($o['size'] ?? '') === 'sm' ? ' ui-chart--sm' : '') . '"' . (isset($o['id']) ? ' id="' . e($o['id']) . '"' : '') . '>'
            . '<canvas role="img" aria-label="' . e($o['label'] . '. ' . implode('; ', $summary)) . '" data-ui-chart="' . e(json_encode($config, JSON_THROW_ON_ERROR)) . '"></canvas>'
            . '</div>';
    }

    /** @param array{name?: string, value?: string, placeholder?: string, action?: string, label?: string, shortcut?: bool} $o */
    public static function search(array $o = []): string
    {
        $inputId = 'search-' . substr(hash('crc32b', (string) ($o['action'] ?? '') . ($o['name'] ?? 'q')), 0, 6);
        $field = '<label class="sr-only" for="' . $inputId . '">' . e($o['label'] ?? 'Search') . '</label>'
            . '<div class="ui-search">' . self::icon('search')
            . '<input class="ui-input" id="' . $inputId . '" type="search" name="' . e($o['name'] ?? 'q') . '" value="' . e($o['value'] ?? '') . '" placeholder="' . e($o['placeholder'] ?? 'Search') . '" autocomplete="off"'
            . (!empty($o['shortcut']) ? ' data-ui-search-shortcut' : '') . '>'
            . (!empty($o['shortcut']) ? '<kbd aria-hidden="true">/</kbd>' : '') . '</div>';

        return isset($o['action'])
            ? '<form class="ui-search-form" method="get" action="' . e($o['action']) . '" role="search">' . $field . '</form>'
            : $field;
    }

    /**
     * A labelled form field. $type: text, email, password, number, date, select, textarea.
     *
     * @param array{type?: string, value?: string, placeholder?: string, hint?: string, error?: string, required?: bool,
     *              options?: array<string, string>, id?: string, attrs?: array<string, string|bool>} $o
     */
    public static function field(string $name, string $label, array $o = []): string
    {
        $id = $o['id'] ?? 'field-' . preg_replace('/[^a-z0-9-]/', '-', strtolower($name));
        $type = $o['type'] ?? 'text';
        $attrs = $o['attrs'] ?? [];
        $attrs['id'] = $id;
        $attrs['name'] = $name;
        if (!empty($o['required'])) {
            $attrs['required'] = true;
        }
        if (isset($o['placeholder'])) {
            $attrs['placeholder'] = $o['placeholder'];
        }
        $described = [];
        if (isset($o['hint'])) {
            $described[] = $id . '-hint';
        }
        if (isset($o['error'])) {
            $described[] = $id . '-error';
            $attrs['aria-invalid'] = 'true';
        }
        if ($described !== []) {
            $attrs['aria-describedby'] = implode(' ', $described);
        }
        $value = (string) ($o['value'] ?? '');
        if ($type === 'select') {
            $control = '<select class="ui-select"' . self::attrs($attrs) . '>';
            foreach ($o['options'] ?? [] as $optionValue => $optionLabel) {
                $control .= '<option value="' . e((string) $optionValue) . '"' . ((string) $optionValue === $value ? ' selected' : '') . '>' . e($optionLabel) . '</option>';
            }
            $control .= '</select>';
        } elseif ($type === 'textarea') {
            $control = '<textarea class="ui-textarea"' . self::attrs($attrs) . '>' . e($value) . '</textarea>';
        } else {
            $attrs['type'] = $type;
            $attrs['value'] = $value;
            $control = '<input class="ui-input"' . self::attrs($attrs) . '>';
        }

        return '<div class="ui-field"><label class="ui-label" for="' . e($id) . '">' . e($label) . '</label>' . $control
            . (isset($o['hint']) ? '<p class="ui-hint" id="' . e($id) . '-hint">' . e($o['hint']) . '</p>' : '')
            . (isset($o['error']) ? '<p class="ui-error-text" id="' . e($id) . '-error">' . e($o['error']) . '</p>' : '') . '</div>';
    }

    public static function switch(string $name, string $label, bool $checked = false, array $attrs = []): string
    {
        $attrs['type'] = 'checkbox';
        $attrs['name'] = $name;
        $attrs['role'] = 'switch';
        if ($checked) {
            $attrs['checked'] = true;
        }

        return '<label class="ui-switch"><input' . self::attrs($attrs) . '><span class="ui-switch__track" aria-hidden="true"></span><span>' . e($label) . '</span></label>';
    }

    /**
     * Accessible tabs (arrow keys move between tabs; see ui.js).
     *
     * @param array<string, array{0: string, 1: string}> $tabs key => [label, panel HTML]
     */
    public static function tabs(string $id, array $tabs, ?string $selected = null): string
    {
        $selected ??= (string) array_key_first($tabs);
        $list = '<div class="ui-tabs__list" role="tablist">';
        $panels = '';
        foreach ($tabs as $key => [$label, $panel]) {
            $isSelected = (string) $key === $selected;
            $tabId = $id . '-tab-' . $key;
            $panelId = $id . '-panel-' . $key;
            $list .= '<button class="ui-tabs__tab" type="button" role="tab" id="' . e($tabId) . '" aria-controls="' . e($panelId) . '" aria-selected="' . ($isSelected ? 'true' : 'false') . '"' . ($isSelected ? '' : ' tabindex="-1"') . '>' . e($label) . '</button>';
            $panels .= '<div class="ui-tabs__panel" role="tabpanel" id="' . e($panelId) . '" aria-labelledby="' . e($tabId) . '" tabindex="0"' . ($isSelected ? '' : ' hidden') . '>' . $panel . '</div>';
        }

        return '<div class="ui-tabs" data-ui-tabs id="' . e($id) . '">' . $list . '</div>' . $panels . '</div>';
    }

    /**
     * A menu button. Items: ['label' => ..., 'href' => ...] or ['label' => ..., 'attrs' => [...]] for buttons,
     * optional 'icon' and 'danger'; ['divider' => true] draws a line.
     *
     * @param list<array<string, mixed>> $items
     */
    public static function dropdown(string $label, array $items, array $o = []): string
    {
        $id = $o['id'] ?? 'menu-' . substr(hash('crc32b', $label . json_encode($items)), 0, 8);
        $trigger = self::button($label, [
            'icon' => $o['icon'] ?? null,
            'iconOnly' => !empty($o['iconOnly']),
            'variant' => $o['variant'] ?? 'ghost',
            'size' => $o['size'] ?? 'sm',
            'iconAfter' => !empty($o['iconOnly']) ? null : 'down',
            'attrs' => ['aria-haspopup' => 'menu', 'aria-expanded' => 'false', 'aria-controls' => $id, 'data-ui-dropdown-trigger' => true],
        ]);
        $menu = '<div class="ui-dropdown__menu" id="' . e($id) . '" role="menu" hidden>';
        foreach ($items as $item) {
            if (!empty($item['divider'])) {
                $menu .= '<div class="ui-dropdown__divider" role="separator"></div>';
                continue;
            }
            $class = 'ui-dropdown__item' . (!empty($item['danger']) ? ' ui-dropdown__item--danger' : '');
            $inner = (isset($item['icon']) ? self::icon((string) $item['icon']) : '') . '<span>' . e((string) $item['label']) . '</span>';
            $menu .= isset($item['href'])
                ? '<a class="' . $class . '" role="menuitem" href="' . e((string) $item['href']) . '">' . $inner . '</a>'
                : '<button class="' . $class . '" role="menuitem" type="button"' . self::attrs($item['attrs'] ?? []) . '>' . $inner . '</button>';
        }

        return '<div class="ui-dropdown' . (($o['align'] ?? 'end') === 'start' ? ' ui-dropdown--start' : '') . '" data-ui-dropdown>' . $trigger . $menu . '</div></div>';
    }

    /**
     * A modal or drawer (<dialog>). Open it with any element that has data-ui-open="<id>".
     *
     * @param array{footer?: string, drawer?: bool, size?: string} $o
     */
    public static function modal(string $id, string $title, string $body, array $o = []): string
    {
        $class = !empty($o['drawer']) ? 'ui-drawer' : 'ui-modal' . (($o['size'] ?? '') === 'sm' ? ' ui-modal--sm' : '');

        return '<dialog class="' . $class . '" id="' . e($id) . '" aria-labelledby="' . e($id) . '-title">'
            . '<header class="ui-modal__header"><h2 class="ui-modal__title" id="' . e($id) . '-title">' . e($title) . '</h2>'
            . '<button class="ui-close" type="button" data-ui-close aria-label="Close">' . self::icon('close') . '</button></header>'
            . '<div class="ui-modal__body">' . $body . '</div>'
            . (isset($o['footer']) ? '<footer class="ui-modal__footer">' . $o['footer'] . '</footer>' : '')
            . '</dialog>';
    }

    /** Relative time for lists, e.g. "5 min ago", "Yesterday", "Mar 4". $utc is Y-m-d H:i:s in UTC. */
    public static function ago(string $utc, ?int $now = null): string
    {
        $time = strtotime($utc . ' UTC');
        if ($time === false) {
            return '';
        }
        $diff = ($now ?? time()) - $time;
        return match (true) {
            $diff < 60 => 'Just now',
            $diff < 3600 => (int) floor($diff / 60) . ' min ago',
            $diff < 86400 => (int) floor($diff / 3600) . ' h ago',
            $diff < 172800 => 'Yesterday',
            $diff < 604800 => (int) floor($diff / 86400) . ' days ago',
            default => gmdate('M j', $time),
        };
    }

    public static function bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1099511627776 => self::trim($bytes / 1099511627776) . ' TB',
            $bytes >= 1073741824 => self::trim($bytes / 1073741824) . ' GB',
            $bytes >= 1048576 => number_format($bytes / 1048576, 1) . ' MB',
            $bytes >= 1024 => number_format($bytes / 1024) . ' KB',
            default => $bytes . ' B',
        };
    }

    public static function accent(string $accent): string
    {
        return 'ui-accent-' . (in_array($accent, self::ACCENTS, true) ? $accent : 'blue');
    }

    /** @param array<string, string|bool|null> $attrs */
    private static function attrs(array $attrs): string
    {
        $html = '';
        foreach ($attrs as $name => $value) {
            if ($value === null || $value === false || !preg_match('/^[a-z][a-z0-9:_-]*$/i', (string) $name)) {
                continue;
            }
            $html .= $value === true ? ' ' . $name : ' ' . $name . '="' . e((string) $value) . '"';
        }

        return $html;
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private static function trim(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }
}
