<?php

namespace ControleOnline\Healthcheck\Metrics;

/**
 * What the metrics read: the disk to measure and the log folders/files to size.
 *
 * Read from a small JSON file (schema/config.schema.json), usually healthcheck.json in the project root:
 *
 *   {
 *     "disk": ".",
 *     "logs": {"app": "var/log", "nginx": "/var/log/nginx"},
 *     "logs_max_files": 2000
 *   }
 *
 * Relative paths are resolved from the file's folder. Every key is optional; a missing, unreadable or
 * invalid file falls back to the defaults (never an error). "logs" in the file replaces the default logs
 * ({} turns log sizing off). Paths are only used to measure and are never returned in the report.
 */
final class MetricsConfig
{
    public const NAME_PATTERN = '/^[a-z0-9_.-]{1,40}$/';
    public const MAX_LOGS = 20;
    public const DEFAULT_MAX_FILES = 2000;

    /** @param array<string, string> $logs name => folder or file */
    public function __construct(
        public readonly ?string $disk = null,
        public readonly array $logs = [],
        public readonly int $logsMaxFiles = self::DEFAULT_MAX_FILES,
    ) {
    }

    /**
     * @param array<string, string> $defaultLogs used when the file does not define "logs"
     */
    public static function fromFile(?string $file, ?string $defaultDisk = null, array $defaultLogs = []): self
    {
        $data = [];
        if (null !== $file && '' !== $file && @is_file($file) && @is_readable($file)) {
            $decoded = json_decode((string) @file_get_contents($file), true);
            $data = is_array($decoded) ? $decoded : [];
        }

        return self::fromArray($data, null !== $file ? dirname($file) : null, $defaultDisk, $defaultLogs);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $defaultLogs
     */
    public static function fromArray(array $data, ?string $baseDir = null, ?string $defaultDisk = null, array $defaultLogs = []): self
    {
        $disk = is_string($data['disk'] ?? null) && '' !== trim($data['disk']) ? self::resolve(trim($data['disk']), $baseDir) : $defaultDisk;

        $logs = [];
        $source = array_key_exists('logs', $data) && is_array($data['logs']) ? $data['logs'] : $defaultLogs;
        foreach ($source as $name => $path) {
            if (is_string($name) && preg_match(self::NAME_PATTERN, $name) && is_string($path) && '' !== trim($path) && count($logs) < self::MAX_LOGS) {
                $logs[$name] = self::resolve(trim($path), $baseDir);
            }
        }

        $max = $data['logs_max_files'] ?? self::DEFAULT_MAX_FILES;
        $max = is_int($max) ? max(1, min($max, 100000)) : self::DEFAULT_MAX_FILES;

        return new self($disk, $logs, $max);
    }

    private static function resolve(string $path, ?string $baseDir): string
    {
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\') || 1 === preg_match('/^[a-zA-Z]:[\\\\\/]/', $path);
        if ($absolute || null === $baseDir) {
            return $path;
        }

        return rtrim($baseDir, '/\\') . '/' . ('.' === $path ? '' : $path);
    }
}
