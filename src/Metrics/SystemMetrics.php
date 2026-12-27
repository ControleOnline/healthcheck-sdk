<?php

namespace ControleOnline\Healthcheck\Metrics;

/**
 * Best-effort host metrics (contract 1.1, schema/health.schema.json).
 *
 * Every block always has all of its keys; a value that cannot be read (shared hosting often blocks /proc or
 * sys_getloadavg(), Windows has no /proc) is null. Nothing here ever throws. No paths, names of files,
 * environment variables or versions are exposed.
 *
 * This class does the (relatively expensive) collection. It is never called per request: MetricsStore runs it
 * at most once a minute (cron, command or a locked fallback) and the endpoint only reads the stored snapshot.
 * Rates (CPU usage, disk read/write per second) are averages since the previous collection: pass its raw()
 * counters to collect(). The first collection has them null.
 */
class SystemMetrics
{
    /** Maximum time spent sizing log folders in one report, in seconds. */
    public const LOGS_TIME_BUDGET = 1.0;
    /** Older samples are not used for rates. */
    private const MAX_SAMPLE_AGE = 3600;
    private const WHOLE_DISK = '/^(sd[a-z]+|vd[a-z]+|xvd[a-z]+|hd[a-z]+|nvme\d+n\d+|mmcblk\d+)$/';

    /** @var array<string, mixed> previous collection (given to collect()) */
    private array $previous = [];
    /** @var array<string, mixed> current collection (raw()) */
    private array $current = [];

    /**
     * @param string|null           $diskPath     disk to measure (default: current working directory)
     * @param array<string, string> $logs         name => folder or file whose size is reported
     * @param string                $procDir      Linux /proc (tests point it to fixtures)
     */
    public function __construct(
        private readonly ?string $diskPath = null,
        private readonly array $logs = [],
        private readonly int $logsMaxFiles = MetricsConfig::DEFAULT_MAX_FILES,
        private readonly string $procDir = '/proc',
    ) {
    }

    public static function fromConfig(MetricsConfig $config, string $procDir = '/proc'): self
    {
        return new self($config->disk, $config->logs, $config->logsMaxFiles, $procDir);
    }

    /** Disk measured (used to name the default snapshot file; never returned). */
    public function diskPath(): ?string
    {
        return $this->diskPath;
    }

    /** Raw counters of the last collect(), to be given back to the next one for rates. @return array<string, mixed> */
    public function raw(): array
    {
        return $this->current;
    }

    /** Block keys and their order; every key is present in the report (null when unavailable). */
    public static function template(): array
    {
        return [
            'host' => ['os', 'uptime_seconds'],
            'memory' => ['process_bytes', 'process_peak_bytes', 'process_limit_bytes', 'system_total_bytes', 'system_available_bytes',
                'system_used_bytes', 'system_used_percent', 'swap_total_bytes', 'swap_used_bytes'],
            'cpu' => ['cores', 'load_1m', 'load_5m', 'load_15m', 'load_percent', 'usage_percent', 'iowait_percent'],
            'disk' => ['total_bytes', 'used_bytes', 'free_bytes', 'used_percent', 'read_bytes', 'write_bytes',
                'read_bytes_per_second', 'write_bytes_per_second', 'busy_percent'],
        ];
    }

    /**
     * @param array<string, mixed> $previous raw() of the previous collection
     *
     * @return array<string, array<string, mixed>>
     */
    public function collect(array $previous = []): array
    {
        $this->previous = $previous;
        $this->current = ['time' => microtime(true)];

        $metrics = [];
        $readers = ['host' => $this->host(...), 'memory' => $this->memory(...), 'cpu' => $this->cpu(...), 'disk' => $this->disk(...)];
        foreach (self::template() as $block => $keys) {
            try {
                $values = $readers[$block]() ?? [];
            } catch (\Throwable) {
                $values = [];
            }
            foreach ($keys as $key) {
                $metrics[$block][$key] = $values[$key] ?? null;
            }
        }

        try {
            $metrics['logs'] = $this->logs();
        } catch (\Throwable) {
            $metrics['logs'] = ['total_bytes' => null, 'items' => new \stdClass()];
        }

        return $metrics;
    }

    /** @return array<string, mixed>|null */
    protected function host(): ?array
    {
        $uptime = $this->read('uptime');

        return [
            'os' => PHP_OS_FAMILY,
            'uptime_seconds' => null !== $uptime && preg_match('/^(\d+)/', $uptime, $m) ? (int) $m[1] : null,
        ];
    }

    /** @return array<string, int|float|null>|null */
    protected function memory(): ?array
    {
        $memory = [
            'process_bytes' => memory_get_usage(true),
            'process_peak_bytes' => memory_get_peak_usage(true),
            'process_limit_bytes' => self::toBytes((string) ini_get('memory_limit')),
        ];

        $info = $this->read('meminfo');
        if (null === $info) {
            return $memory;
        }
        $kb = static fn (string $key): ?int => preg_match('/^' . $key . ':\s+(\d+) kB/m', $info, $m) ? (int) $m[1] * 1024 : null;
        $total = $kb('MemTotal');
        $available = $kb('MemAvailable');
        if (null === $available && null !== ($free = $kb('MemFree'))) {
            $available = $free + ($kb('Buffers') ?? 0) + ($kb('Cached') ?? 0);
        }
        if (null !== $total && $total > 0 && null !== $available) {
            $memory['system_total_bytes'] = $total;
            $memory['system_available_bytes'] = $available;
            $memory['system_used_bytes'] = max(0, $total - $available);
            $memory['system_used_percent'] = round(100 * max(0, $total - $available) / $total, 1);
        }
        $swapTotal = $kb('SwapTotal');
        $swapFree = $kb('SwapFree');
        if (null !== $swapTotal && null !== $swapFree) {
            $memory['swap_total_bytes'] = $swapTotal;
            $memory['swap_used_bytes'] = max(0, $swapTotal - $swapFree);
        }

        return $memory;
    }

    /** @return array<string, int|float|null>|null */
    protected function cpu(): ?array
    {
        $cpu = ['cores' => $this->cores()];

        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        if (is_array($load) && 3 === count($load)) {
            $cpu['load_1m'] = round((float) $load[0], 2);
            $cpu['load_5m'] = round((float) $load[1], 2);
            $cpu['load_15m'] = round((float) $load[2], 2);
            if (null !== $cpu['cores']) {
                $cpu['load_percent'] = round(100 * $cpu['load_1m'] / $cpu['cores'], 1);
            }
        }

        $stat = $this->read('stat');
        if (null !== $stat && preg_match('/^cpu\s+(\d+(?:\s+\d+){3,})/m', $stat, $m)) {
            $ticks = array_map('intval', preg_split('/\s+/', trim($m[1])));
            $ticks = array_pad(array_slice($ticks, 0, 8), 8, 0);
            $this->current['cpu'] = $ticks;
            $before = $this->previous['cpu'] ?? null;
            if ($this->previousIsUsable() && is_array($before) && 8 === count($before)) {
                $total = array_sum($ticks) - array_sum($before);
                $idle = ($ticks[3] + $ticks[4]) - ((int) $before[3] + (int) $before[4]);
                $iowait = $ticks[4] - (int) $before[4];
                if ($total > 0 && $idle >= 0 && $iowait >= 0) {
                    $cpu['usage_percent'] = round(100 * max(0, $total - $idle) / $total, 1);
                    $cpu['iowait_percent'] = round(100 * $iowait / $total, 1);
                }
            }
        }

        return $cpu;
    }

    /** @return array<string, int|float|null>|null */
    protected function disk(): ?array
    {
        $path = $this->diskPath ?? (getcwd() ?: null);
        if (null === $path) {
            return null;
        }
        $disk = [];
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if (false !== $free && false !== $total && $total > 0) {
            $disk['total_bytes'] = (int) $total;
            $disk['free_bytes'] = (int) $free;
            $disk['used_bytes'] = max(0, (int) $total - (int) $free);
            $disk['used_percent'] = round(100 * max(0, $total - $free) / $total, 1);
        }

        $io = $this->diskIo($path);
        if (null !== $io) {
            [$read, $write, $busyMs] = $io;
            $disk['read_bytes'] = $read;
            $disk['write_bytes'] = $write;
            $this->current['io'] = [$read, $write, $busyMs];
            $before = $this->previous['io'] ?? null;
            $elapsed = $this->elapsed();
            if ($this->previousIsUsable() && is_array($before) && 3 === count($before) && null !== $elapsed
                && $read >= $before[0] && $write >= $before[1] && $busyMs >= $before[2]) {
                $disk['read_bytes_per_second'] = (int) round(($read - $before[0]) / $elapsed);
                $disk['write_bytes_per_second'] = (int) round(($write - $before[1]) / $elapsed);
                $disk['busy_percent'] = round(min(100, 100 * ($busyMs - $before[2]) / 1000 / $elapsed), 1);
            }
        }

        return $disk;
    }

    /** @return array{total_bytes: int|null, items: array<string, array<string, mixed>>|\stdClass} */
    protected function logs(): array
    {
        $deadline = microtime(true) + self::LOGS_TIME_BUDGET;
        $items = [];
        $total = null;
        foreach ($this->logs as $name => $path) {
            $item = $this->sizeOf($path, $deadline);
            $items[$name] = $item;
            if (null !== $item['bytes']) {
                $total = ($total ?? 0) + $item['bytes'];
            }
        }

        return ['total_bytes' => $total, 'items' => $items ?: new \stdClass()];
    }

    /** @return array{bytes: int|null, files: int|null, largest_file_bytes: int|null, truncated: bool} */
    private function sizeOf(string $path, float $deadline): array
    {
        $result = ['bytes' => null, 'files' => null, 'largest_file_bytes' => null, 'truncated' => false];
        if (@is_file($path)) {
            $size = @filesize($path);
            if (false !== $size) {
                $result = ['bytes' => $size, 'files' => 1, 'largest_file_bytes' => $size, 'truncated' => false];
            }

            return $result;
        }
        if (!@is_dir($path) || !@is_readable($path)) {
            return $result;
        }

        $bytes = $files = $largest = 0;
        $stack = [$path];
        while ($stack) {
            $dir = array_pop($stack);
            $handle = @opendir($dir);
            if (false === $handle) {
                continue;
            }
            while (false !== ($entry = readdir($handle))) {
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }
                if ($files >= $this->logsMaxFiles || microtime(true) > $deadline) {
                    $result['truncated'] = true;
                    break 2;
                }
                $full = $dir . DIRECTORY_SEPARATOR . $entry;
                if (@is_link($full)) {
                    continue;
                }
                if (@is_dir($full)) {
                    $stack[] = $full;
                } elseif (false !== ($size = @filesize($full))) {
                    ++$files;
                    $bytes += $size;
                    $largest = max($largest, $size);
                }
            }
            closedir($handle);
        }
        if (isset($handle) && is_resource($handle)) {
            closedir($handle);
        }

        return ['bytes' => $bytes, 'files' => $files, 'largest_file_bytes' => $largest, 'truncated' => $result['truncated']];
    }

    /**
     * Cumulative bytes read/written and ms spent doing I/O for the device holding $path (/proc/diskstats).
     * When the device is not listed (overlay, network or virtual filesystems), the sum of the physical disks.
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function diskIo(string $path): ?array
    {
        $stats = $this->read('diskstats');
        if (null === $stats) {
            return null;
        }
        $device = null;
        $stat = @stat($path);
        if (is_array($stat) && $stat['dev'] > 0) {
            $dev = $stat['dev'];
            $device = [(($dev >> 8) & 0xfff) | (($dev >> 32) & ~0xfff), ($dev & 0xff) | (($dev >> 12) & ~0xff)];
        }

        $own = null;
        $all = null;
        foreach (preg_split('/\R/', $stats) ?: [] as $line) {
            $f = preg_split('/\s+/', trim($line));
            if (!is_array($f) || count($f) < 13) {
                continue;
            }
            $values = [(int) $f[5] * 512, (int) $f[9] * 512, (int) $f[12]];
            if (null !== $device && (int) $f[0] === $device[0] && (int) $f[1] === $device[1]) {
                $own = $values;
            }
            if (preg_match(self::WHOLE_DISK, $f[2])) {
                $all = null === $all ? $values : [$all[0] + $values[0], $all[1] + $values[1], max($all[2], $values[2])];
            }
        }

        return $own ?? $all;
    }

    private function cores(): ?int
    {
        $info = $this->read('cpuinfo');
        if (null !== $info && ($cores = preg_match_all('/^processor\s*:/m', $info)) > 0) {
            return $cores;
        }
        $windows = getenv('NUMBER_OF_PROCESSORS');

        return is_string($windows) && ctype_digit($windows) && (int) $windows > 0 ? (int) $windows : null;
    }

    private function read(string $file): ?string
    {
        $path = rtrim($this->procDir, '/') . '/' . $file;
        $content = @is_readable($path) ? @file_get_contents($path) : false;

        return is_string($content) && '' !== $content ? $content : null;
    }

    private function elapsed(): ?float
    {
        $before = $this->previous['time'] ?? null;
        if (!is_float($before) && !is_int($before)) {
            return null;
        }
        $elapsed = $this->current['time'] - $before;

        return $elapsed > 0.5 && $elapsed <= self::MAX_SAMPLE_AGE ? $elapsed : null;
    }

    private function previousIsUsable(): bool
    {
        return null !== $this->elapsed();
    }

    public static function toBytes(string $value): ?int
    {
        $value = trim($value);
        if ('' === $value || '-1' === $value || !preg_match('/^(\d+)\s*([KMG]?)$/i', $value, $m)) {
            return null;
        }

        return (int) $m[1] * match (strtoupper($m[2])) {
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            default => 1,
        };
    }
}
