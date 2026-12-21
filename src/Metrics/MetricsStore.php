<?php

namespace ControleOnline\Healthcheck\Metrics;

/**
 * Snapshot of the server metrics in a JSON file, so the health endpoint never collects per request.
 *
 * - refresh() collects (SystemMetrics) and writes the file atomically (temporary file + rename). It runs at
 *   most once per interval and only one at a time (non-blocking lock). Call it from cron, the Symfony
 *   scheduler or the command (bin/console healthcheck:metrics, vendor/bin/healthcheck-metrics).
 * - read() only reads the file. When the file is missing or older than the interval and $refreshOnRequest is
 *   on, it may trigger one refresh — still locked and limited to one attempt per interval, so 500 requests
 *   never mean 500 collections. When collection stops, the stale data keeps being served with its
 *   collected_at, so the monitor sees the age. read(false) never collects (used when the refresh runs after
 *   the response: Symfony kernel.terminate, fastcgi_finish_request).
 * - refreshIfDue() is the cheap after-response entry point: it only stats files unless a refresh is due.
 *
 * Collecting touches the disk (disk_free_space on the measured volume, log scans). On shared hosting that
 * storage can stall for tens of seconds, so collection must never sit in the path of the health response.
 *
 * File: {"collected_at": "2026-12-10T12:00:00+00:00", "time": 1765368000.1, "duration_ms": 12, "metrics": {...}, "raw": {...}}
 * ("raw" holds the counters used for rates in the next collection; it is never returned by the endpoint).
 */
class MetricsStore
{
    public const DEFAULT_INTERVAL = 60;

    public function __construct(
        private readonly SystemMetrics $collector = new SystemMetrics(),
        private readonly ?string $file = null,
        private readonly int $interval = self::DEFAULT_INTERVAL,
        private readonly bool $refreshOnRequest = true,
    ) {
    }

    /**
     * Plain PHP: reads healthcheck.json (defaults: its folder as disk, var/log as "app" logs) and keeps the
     * snapshot in var/healthcheck-metrics.json next to it, unless $file is given.
     */
    public static function fromConfigFile(string $configFile, ?string $file = null, int $interval = self::DEFAULT_INTERVAL, bool $refreshOnRequest = true): self
    {
        $root = dirname($configFile);
        $config = MetricsConfig::fromFile($configFile, $root, ['app' => $root . '/var/log']);

        return new self(SystemMetrics::fromConfig($config), $file ?? $root . '/var/healthcheck-metrics.json', $interval, $refreshOnRequest);
    }

    public function file(): string
    {
        return $this->file ?? sys_get_temp_dir() . '/controleonline-healthcheck-metrics-'
            . substr(md5((string) ($this->collector->diskPath() ?? getcwd())), 0, 12) . '.json';
    }

    public function refreshesOnRequest(): bool
    {
        return $this->refreshOnRequest;
    }

    /**
     * Metrics for the report plus collected_at/collected_age_seconds/collect_duration_ms; null values when never
     * collected.
     *
     * @param bool|null $refresh null follows $refreshOnRequest; false never collects (only reads the file)
     *
     * @return array{collected_at: string|null, collected_age_seconds: int|null, collect_duration_ms: int|null, metrics: array<string, mixed>}
     */
    public function read(?bool $refresh = null): array
    {
        $snapshot = $this->load();
        if (($refresh ?? $this->refreshOnRequest) && (null === $snapshot || $this->age($snapshot) >= $this->interval)) {
            if ($this->refresh()) {
                $snapshot = $this->load();
            }
        }

        if (null === $snapshot) {
            return self::none();
        }

        return [
            'collected_at' => $snapshot['collected_at'],
            'collected_age_seconds' => max(0, (int) floor($this->age($snapshot))),
            'collect_duration_ms' => is_int($snapshot['duration_ms'] ?? null) ? max(0, $snapshot['duration_ms']) : null,
            'metrics' => self::complete($snapshot['metrics']),
        ];
    }

    /**
     * refresh() guarded by file mtimes only: while the snapshot is fresh or the last attempt is recent this costs
     * two stat calls (no read, no lock). Meant to run after the response was sent. Never throws.
     */
    public function refreshIfDue(): bool
    {
        $file = $this->file();
        $lockFile = $file . '.lock';
        clearstatcache(true, $file);
        clearstatcache(true, $lockFile);
        $now = time();
        $written = @filemtime($file);
        if (false !== $written && $now - $written < $this->interval) {
            return false;
        }
        $attempt = @filemtime($lockFile);
        if (false !== $attempt && (int) @filesize($lockFile) > 0 && $now - $attempt < $this->interval) {
            return false;
        }

        return $this->refresh();
    }

    /** What read() returns when nothing was collected yet (or the store failed). */
    public static function none(): array
    {
        return ['collected_at' => null, 'collected_age_seconds' => null, 'collect_duration_ms' => null, 'metrics' => self::empty()];
    }

    /**
     * Collects and writes the snapshot. Without $force it does nothing when the snapshot is still fresh or
     * another refresh was attempted less than one interval ago. Never throws.
     */
    public function refresh(bool $force = false): bool
    {
        $file = $this->file();
        $lockFile = $file . '.lock';
        $dir = dirname($file);
        if (!@is_dir($dir) && !@mkdir($dir, 0775, true) && !@is_dir($dir)) {
            return false;
        }
        $lock = @fopen($lockFile, 'c');
        if (false === $lock) {
            return false;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return false; // someone else is collecting right now
            }
            $snapshot = $this->load();
            if (!$force) {
                if (null !== $snapshot && $this->age($snapshot) < $this->interval) {
                    return false;
                }
                clearstatcache(true, $lockFile);
                $attempt = @filemtime($lockFile);
                $size = @filesize($lockFile);
                if (false !== $attempt && $size > 0 && time() - $attempt < $this->interval) {
                    return false; // last attempt (maybe failed) was too recent
                }
            }
            // Marks the attempt (mtime) before collecting, so a failing collection is not retried per request.
            ftruncate($lock, 0);
            fwrite($lock, (string) time());
            fflush($lock);

            $started = microtime(true);
            $metrics = $this->collector->collect(is_array($snapshot['raw'] ?? null) ? $snapshot['raw'] : []);
            $now = microtime(true);
            $data = [
                'collected_at' => gmdate('Y-m-d\TH:i:s', (int) $now) . '+00:00',
                'time' => $now,
                'duration_ms' => (int) round(($now - $started) * 1000),
                'metrics' => $metrics,
                'raw' => $this->collector->raw(),
            ];

            return $this->write($file, (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
        } catch (\Throwable) {
            return false;
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /** Blocks with every key null (nothing collected yet). @return array<string, mixed> */
    public static function empty(): array
    {
        $metrics = [];
        foreach (SystemMetrics::template() as $block => $keys) {
            $metrics[$block] = array_fill_keys($keys, null);
        }
        $metrics['logs'] = ['total_bytes' => null, 'items' => new \stdClass()];

        return $metrics;
    }

    /**
     * Every block with all of its keys, also for snapshots written by older versions (a block decoded from an
     * empty JSON object comes back as [] and would be sent as a list).
     *
     * @param array<string, mixed> $metrics
     *
     * @return array<string, mixed>
     */
    private static function complete(array $metrics): array
    {
        $empty = self::empty();
        foreach ($empty as $block => $keys) {
            $metrics[$block] = is_array($metrics[$block] ?? null) ? $metrics[$block] + $keys : $keys;
        }
        if (!isset($metrics['logs']['items']) || [] === $metrics['logs']['items'] || !is_array($metrics['logs']['items']) && !$metrics['logs']['items'] instanceof \stdClass) {
            $metrics['logs']['items'] = new \stdClass();
        }

        return $metrics;
    }

    /** @return array{collected_at: string, time: float, duration_ms?: int, metrics: array<string, mixed>, raw?: array<string, mixed>}|null */
    private function load(): ?array
    {
        $file = $this->file();
        clearstatcache(true, $file);
        $content = @is_file($file) ? @file_get_contents($file) : false;
        $data = is_string($content) ? json_decode($content, true) : null;
        if (!is_array($data) || !is_string($data['collected_at'] ?? null) || !is_numeric($data['time'] ?? null) || !is_array($data['metrics'] ?? null)) {
            return null;
        }
        $data['time'] = (float) $data['time'];
        if (isset($data['metrics']['logs']['items']) && [] === $data['metrics']['logs']['items']) {
            $data['metrics']['logs']['items'] = new \stdClass();
        }

        return $data;
    }

    private function age(array $snapshot): float
    {
        return microtime(true) - $snapshot['time'];
    }

    private function write(string $file, string $json): bool
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (false === @file_put_contents($tmp, $json)) {
            return false;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }
}
