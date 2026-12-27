<?php

namespace ControleOnline\Healthcheck\Errors;

/**
 * Local log of HTTP 500 occurrences: ONLY the UTC date/time of each one, nothing else (no message, route,
 * stack, user, IP, company or parameters). Nothing is sent anywhere: the monitor reads the list in the
 * health response (field "errors_500"), which keeps pull semantics.
 *
 * Off by default; turn on with HEALTHCHECK_ERRORS_500=1. The list is bounded by count (HEALTHCHECK_ERRORS_500_MAX,
 * default 20) and by age (HEALTHCHECK_ERRORS_500_HOURS, default 24). Failing to read or write never throws.
 *
 * File: {"errors": ["2026-12-18T10:00:00Z", ...]} (oldest first).
 */
final class ErrorLog
{
    public const DEFAULT_MAX = 20;
    public const DEFAULT_HOURS = 24;
    private const HARD_MAX = 200;

    public function __construct(
        private readonly ?string $file = null,
        private readonly int $max = self::DEFAULT_MAX,
        private readonly int $hours = self::DEFAULT_HOURS,
    ) {
    }

    /** @param array<string, mixed>|null $env defaults to $_ENV + $_SERVER + getenv(); null result = disabled */
    public static function fromEnv(?string $file = null, ?array $env = null): ?self
    {
        $read = static function (string $key) use ($env): string {
            if (null !== $env) {
                return trim((string) ($env[$key] ?? ''));
            }
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

            return is_string($value) ? trim($value) : '';
        };
        if (!in_array(strtolower($read('HEALTHCHECK_ERRORS_500')), ['1', 'true', 'on', 'yes'], true)) {
            return null;
        }
        $int = static fn (string $v, int $default): int => ctype_digit($v) && (int) $v > 0 ? (int) $v : $default;

        return new self(
            $file,
            min($int($read('HEALTHCHECK_ERRORS_500_MAX'), self::DEFAULT_MAX), self::HARD_MAX),
            min($int($read('HEALTHCHECK_ERRORS_500_HOURS'), self::DEFAULT_HOURS), 24 * 30),
        );
    }

    public function max(): int
    {
        return $this->max;
    }

    public function hours(): int
    {
        return $this->hours;
    }

    public function file(): string
    {
        return $this->file ?? sys_get_temp_dir() . '/controleonline-healthcheck-errors-' . substr(md5((string) getcwd()), 0, 12) . '.json';
    }

    /** Records one 500 (current UTC time). Never throws. */
    public function record(?int $now = null): void
    {
        try {
            $now ??= time();
            $file = $this->file();
            $dir = dirname($file);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $handle = @fopen($file, 'c+');
            if (false === $handle) {
                return;
            }
            try {
                if (!flock($handle, LOCK_EX)) {
                    return;
                }
                $times = $this->parse((string) stream_get_contents($handle), $now);
                $times[] = $now;
                $times = array_slice($times, -$this->max);
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string) json_encode(['errors' => array_map(static fn (int $t) => gmdate('Y-m-d\TH:i:s\Z', $t), $times)]));
                fflush($handle);
                flock($handle, LOCK_UN);
            } finally {
                fclose($handle);
            }
        } catch (\Throwable) {
            // Recording must never affect the application.
        }
    }

    /**
     * Report block: {"count": n, "last": [newest first, ISO-8601 UTC]}. Never throws.
     *
     * @return array{count: int, last: list<string>}
     */
    public function report(?int $now = null): array
    {
        try {
            $raw = @file_get_contents($this->file());
            $times = $this->parse(false === $raw ? '' : $raw, $now ?? time());
        } catch (\Throwable) {
            $times = [];
        }
        $last = array_map(static fn (int $t) => gmdate('Y-m-d\TH:i:s\Z', $t), array_reverse(array_slice($times, -$this->max)));

        return ['count' => count($last), 'last' => $last];
    }

    /** @return list<int> timestamps inside the window, oldest first */
    private function parse(string $json, int $now): array
    {
        $data = json_decode($json, true);
        $times = [];
        foreach (is_array($data) && is_array($data['errors'] ?? null) ? $data['errors'] : [] as $value) {
            $t = is_string($value) ? strtotime($value) : false;
            if (false !== $t && $t >= $now - $this->hours * 3600 && $t <= $now + 60) {
                $times[] = $t;
            }
        }
        sort($times);

        return $times;
    }
}
