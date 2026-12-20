<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/**
 * Counts page views for System Overview: one counter per page per hour. Nothing about the visitor is
 * stored (no IP address, cookie or account). Admin pages, files, API calls, redirects, errors and
 * obvious bots are not counted.
 */
final class PageViewService
{
    public const RANGES = [
        'hour' => 'By hour',
        'day' => 'By day',
        'week' => 'By week',
        'month' => 'By month',
        'year' => 'By year',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Should this request count as a page view? */
    public static function shouldCount(string $method, string $path, int $status, array $server): bool
    {
        if ($method !== 'GET' || $status < 200 || $status >= 300) {
            return false;
        }
        foreach (['/admin', '/assets/', '/uploads/', '/downloads/', '/webhooks/', '/api', '/favicon', '/robots', '/site.webmanifest'] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return false;
            }
        }
        if (str_ends_with($path, '/api') || str_contains($path, '/api/') || str_contains($path, '/download')) {
            return false;
        }
        if (strtolower((string) ($server['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
            return false;
        }
        $accept = (string) ($server['HTTP_ACCEPT'] ?? '');
        if ($accept !== '' && !str_contains($accept, 'text/html') && !str_contains($accept, '*/*')) {
            return false;
        }
        $agent = (string) ($server['HTTP_USER_AGENT'] ?? '');

        return $agent !== '' && preg_match('/bot|crawl|spider|slurp|preview|monitor|uptime|curl|wget|python|httpclient|headless|lighthouse|scan/i', $agent) !== 1;
    }

    /** /storage/123/edit → /storage/:id/edit, so pages group together. */
    public static function normalize(string $path): string
    {
        $path = '/' . trim((string) parse_url($path, PHP_URL_PATH), '/');
        $parts = array_map(
            static fn (string $part): string => preg_match('/\A(\d+|[0-9a-f]{12,}|[0-9a-f-]{32,36}|[A-Za-z0-9_-]{24,})\z/i', $part) === 1 ? ':id' : $part,
            explode('/', $path)
        );

        return substr(implode('/', $parts), 0, 190);
    }

    public function record(string $path, ?int $time = null): void
    {
        $hour = gmdate('Y-m-d H:00:00', $time ?? time());
        $path = self::normalize($path);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'mysql'
            ? 'INSERT INTO page_view_hours (hour_start, path, views) VALUES (:hour, :path, 1) ON DUPLICATE KEY UPDATE views = views + 1'
            : 'INSERT INTO page_view_hours (hour_start, path, views) VALUES (:hour, :path, 1)
               ON CONFLICT (hour_start, path) DO UPDATE SET views = page_view_hours.views + 1';
        $this->pdo->prepare($sql)->execute(['hour' => $hour, 'path' => $path]);
    }

    /** Records the current request at the end of the response, if it should count. Never breaks a page. */
    public static function recordCurrentRequest(PDO $pdo): void
    {
        try {
            $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            $status = http_response_code();
            if (!self::shouldCount((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path, is_int($status) ? $status : 200, $_SERVER)) {
                return;
            }
            (new self($pdo))->record($path);
        } catch (Throwable) {
        }
    }

    /**
     * Everything the Total Views widget needs, for every range: chart labels and values, total, top 5 pages.
     *
     * @return array<string, array{labels: list<string>, data: list<int>, total: int, top: list<array{path: string, views: int}>}>
     */
    public function overview(?int $now = null): array
    {
        $now ??= time();
        $result = [];
        foreach (array_keys(self::RANGES) as $range) {
            [$buckets, $from] = $this->buckets($range, $now);
            $totals = array_fill_keys(array_keys($buckets), 0);
            $statement = $this->pdo->prepare('SELECT hour_start, SUM(views) AS views FROM page_view_hours WHERE hour_start >= :from GROUP BY hour_start');
            $statement->execute(['from' => gmdate('Y-m-d H:i:s', $from)]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = $this->bucketKey($range, (int) strtotime((string) $row['hour_start'] . ' UTC'));
                if (isset($totals[$key])) {
                    $totals[$key] += (int) $row['views'];
                }
            }
            $top = $this->pdo->prepare(
                'SELECT path, SUM(views) AS views FROM page_view_hours WHERE hour_start >= :from GROUP BY path ORDER BY SUM(views) DESC, path LIMIT 5'
            );
            $top->execute(['from' => gmdate('Y-m-d H:i:s', $from)]);
            $result[$range] = [
                'labels' => array_values($buckets),
                'data' => array_values($totals),
                'total' => array_sum($totals),
                'top' => array_map(static fn (array $row): array => ['path' => (string) $row['path'], 'views' => (int) $row['views']], $top->fetchAll(PDO::FETCH_ASSOC)),
            ];
        }

        return $result;
    }

    /** @return array{0: array<string, string>, 1: int} bucket key => label, and the first moment counted */
    private function buckets(string $range, int $now): array
    {
        $buckets = [];
        switch ($range) {
            case 'hour': // last 24 hours
                $start = (int) floor($now / 3600) * 3600 - 23 * 3600;
                for ($t = $start; $t <= $now; $t += 3600) {
                    $buckets[$this->bucketKey('hour', $t)] = date('ga', $t);
                }
                break;
            case 'day': // last 30 days
                $start = strtotime(date('Y-m-d 00:00:00', $now - 29 * 86400));
                for ($i = 0; $i < 30; $i++) {
                    $t = strtotime(date('Y-m-d', $start) . " +{$i} days");
                    $buckets[$this->bucketKey('day', $t)] = date('M j', $t);
                }
                break;
            case 'week': // last 12 weeks, Monday to Sunday
                $monday = strtotime('monday this week', strtotime(date('Y-m-d', $now)));
                $start = strtotime('-11 weeks', $monday);
                for ($i = 0; $i < 12; $i++) {
                    $t = strtotime("+{$i} weeks", $start);
                    $buckets[$this->bucketKey('week', $t)] = date('M j', $t);
                }
                break;
            case 'month': // last 12 months
                $start = strtotime(date('Y-m-01', $now) . ' -11 months');
                for ($i = 0; $i < 12; $i++) {
                    $t = strtotime(date('Y-m-01', $start) . " +{$i} months");
                    $buckets[$this->bucketKey('month', $t)] = date('M Y', $t);
                }
                break;
            default: // last 5 years
                $start = strtotime((date('Y', $now) - 4) . '-01-01');
                for ($i = 0; $i < 5; $i++) {
                    $t = strtotime((date('Y', $now) - 4 + $i) . '-01-01');
                    $buckets[$this->bucketKey('year', $t)] = date('Y', $t);
                }
        }

        return [$buckets, (int) $start];
    }

    private function bucketKey(string $range, int $time): string
    {
        return match ($range) {
            'hour' => date('Y-m-d H', $time),
            'day' => date('Y-m-d', $time),
            'week' => date('o-W', $time),
            'month' => date('Y-m', $time),
            default => date('Y', $time),
        };
    }
}
