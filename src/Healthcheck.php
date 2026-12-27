<?php

namespace ControleOnline\Healthcheck;

use ControleOnline\Healthcheck\Errors\ErrorLog;
use ControleOnline\Healthcheck\Metrics\MetricsStore;
use ControleOnline\Healthcheck\Metrics\SystemMetrics;

/**
 * Builds the standard Controle Online health report (schema/health.schema.json).
 *
 * Checks are callables returning true/false or a status string ("ok", "degraded", "down").
 * A failing critical check makes the service "down"; a failing non-critical one makes it "degraded".
 * Exceptions thrown by checks are caught and never exposed (messages may contain secrets or paths).
 *
 * Server metrics come from a MetricsStore snapshot (collected at most once a minute, never per request);
 * the report carries collected_at and collected_age_seconds so the monitor can tell stale data.
 */
final class Healthcheck
{
    public const OK = 'ok';
    public const DEGRADED = 'degraded';
    public const DOWN = 'down';

    /** @var array<string, array{0: callable(): (bool|string), 1: bool}> */
    private array $checks = [];

    private readonly ?MetricsStore $metrics;

    /** @param MetricsStore|SystemMetrics|null $metrics null leaves the server metrics out of the report */
    public function __construct(
        private readonly string $version,
        MetricsStore|SystemMetrics|null $metrics = new MetricsStore(),
        private readonly ?ErrorLog $errors = null,
    ) {
        $this->metrics = $metrics instanceof SystemMetrics ? new MetricsStore($metrics) : $metrics;
    }

    /** @param callable(): (bool|string) $check */
    public function addCheck(string $name, callable $check, bool $critical = true): self
    {
        if (!preg_match('/^[a-z0-9_.-]{1,40}$/', $name)) {
            throw new \InvalidArgumentException('Check names must match [a-z0-9_.-]{1,40}.');
        }
        $this->checks[$name] = [$check, $critical];

        return $this;
    }

    /** @return array<string, mixed> */
    public function report(): array
    {
        $status = self::OK;
        $checks = [];
        foreach ($this->checks as $name => [$check, $critical]) {
            $started = microtime(true);
            try {
                $result = $check();
                $checkStatus = match (true) {
                    true === $result, self::OK === $result => self::OK,
                    self::DEGRADED === $result => self::DEGRADED,
                    default => self::DOWN,
                };
            } catch (\Throwable) {
                $checkStatus = self::DOWN;
            }
            $checks[$name] = ['status' => $checkStatus, 'duration_ms' => (int) round((microtime(true) - $started) * 1000)];

            if (self::DOWN === $checkStatus && $critical) {
                $status = self::DOWN;
            } elseif (self::OK !== $checkStatus && self::DOWN !== $status) {
                $status = self::DEGRADED;
            }
        }

        $report = [
            'status' => $status,
            'version' => $this->version,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'contract' => Version::CONTRACT,
        ];
        if ($checks) {
            $report['checks'] = $checks;
        }
        if (null !== $this->metrics) {
            try {
                $snapshot = $this->metrics->read();
            } catch (\Throwable) {
                $snapshot = ['collected_at' => null, 'collected_age_seconds' => null, 'metrics' => MetricsStore::empty()];
            }
            $report['collected_at'] = $snapshot['collected_at'];
            $report['collected_age_seconds'] = $snapshot['collected_age_seconds'];
            foreach ($snapshot['metrics'] as $key => $value) {
                $report[$key] = $value;
            }
        }

        if (null !== $this->errors) {
            // Only dates/times of the latest 500s; see ErrorLog. Absent when the feature is off.
            $report['errors_500'] = $this->errors->report();
        }

        return $report;
    }

    /** HTTP status for a report: 503 only when down, so "degraded" still counts as reachable. */
    public static function httpStatus(array $report): int
    {
        return self::DOWN === ($report['status'] ?? self::DOWN) ? 503 : 200;
    }

    /** Plain PHP endpoint: sends headers and the JSON body. */
    public function respond(): void
    {
        $report = $this->report();
        if (!headers_sent()) {
            http_response_code(self::httpStatus($report));
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
        }
        echo json_encode($report, JSON_UNESCAPED_SLASHES);
    }
}
