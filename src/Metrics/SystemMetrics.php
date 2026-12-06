<?php

namespace ControleOnline\Healthcheck\Metrics;

/**
 * Best-effort host metrics. Every block is omitted when it cannot be read (shared hosting often blocks
 * /proc or sys_getloadavg()); nothing here ever throws. No paths or versions are exposed.
 */
class SystemMetrics
{
    public function __construct(
        private readonly ?string $diskPath = null,
        private readonly string $meminfoPath = '/proc/meminfo',
        private readonly string $cpuinfoPath = '/proc/cpuinfo',
    ) {
    }

    /** @return array<string, array<string, int|float>> */
    public function collect(): array
    {
        $metrics = [];
        foreach (['memory' => $this->memory(...), 'cpu' => $this->cpu(...), 'disk' => $this->disk(...)] as $key => $reader) {
            try {
                $value = $reader();
            } catch (\Throwable) {
                $value = null;
            }
            if ($value) {
                $metrics[$key] = $value;
            }
        }

        return $metrics;
    }

    /** @return array<string, int>|null */
    protected function memory(): ?array
    {
        $memory = [
            'process_bytes' => memory_get_usage(true),
            'process_peak_bytes' => memory_get_peak_usage(true),
        ];
        $limit = $this->toBytes((string) ini_get('memory_limit'));
        if (null !== $limit) {
            $memory['process_limit_bytes'] = $limit;
        }

        $info = @is_readable($this->meminfoPath) ? @file_get_contents($this->meminfoPath) : false;
        if (is_string($info)
            && preg_match('/^MemTotal:\s+(\d+) kB/m', $info, $total)
            && preg_match('/^MemAvailable:\s+(\d+) kB/m', $info, $available)) {
            $memory['system_total_bytes'] = (int) $total[1] * 1024;
            $memory['system_available_bytes'] = (int) $available[1] * 1024;
        }

        return $memory;
    }

    /** @return array<string, int|float>|null */
    protected function cpu(): ?array
    {
        if (!function_exists('sys_getloadavg')) {
            return null;
        }
        $load = @sys_getloadavg();
        if (!is_array($load) || 3 !== count($load)) {
            return null;
        }
        $cpu = ['load_1m' => round($load[0], 2), 'load_5m' => round($load[1], 2), 'load_15m' => round($load[2], 2)];

        $info = @is_readable($this->cpuinfoPath) ? @file_get_contents($this->cpuinfoPath) : false;
        if (is_string($info) && ($cores = preg_match_all('/^processor\s*:/m', $info)) > 0) {
            $cpu['cores'] = $cores;
        }

        return $cpu;
    }

    /** @return array<string, int|float>|null */
    protected function disk(): ?array
    {
        $path = $this->diskPath ?? (getcwd() ?: null);
        if (null === $path) {
            return null;
        }
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if (false === $free || false === $total || $total <= 0) {
            return null;
        }

        return [
            'free_bytes' => (int) $free,
            'total_bytes' => (int) $total,
            'used_percent' => round(100 * (1 - $free / $total), 1),
        ];
    }

    private function toBytes(string $value): ?int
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
