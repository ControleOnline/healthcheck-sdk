<?php

namespace ControleOnline\Healthcheck\Registration;

use ControleOnline\Healthcheck\Config;

/**
 * Decides when to (re)register without any long-running process: a small JSON state file remembers, per
 * monitor, the last success and the next allowed attempt. Successful registrations are refreshed every
 * $refreshSeconds (default 24 h); failures back off exponentially (5 min, 10 min... up to 6 h).
 *
 * Call registerIfDue() from cheap places: after the response is sent (kernel.terminate), from a deploy
 * script or from the CLI. Only monitors that are due are contacted.
 */
final class RegistrationScheduler
{
    private const MIN_BACKOFF = 300;
    private const MAX_BACKOFF = 21600;

    public function __construct(
        private readonly Registrar $registrar,
        private readonly string $stateFile,
        private readonly int $refreshSeconds = 86400,
    ) {
    }

    /** @return array<string, RegistrationResult> results of the monitors contacted now (empty = nothing due) */
    public function registerIfDue(Config $config, bool $force = false): array
    {
        if (!$config->canRegister()) {
            return [];
        }
        $now = time();
        $state = $this->readState();
        $fingerprint = hash('sha256', json_encode($config->payload()) . '|' . hash('sha256', $config->token));

        $due = [];
        foreach ($config->monitors as $monitor) {
            $entry = $state[$monitor] ?? null;
            if ($force || null === $entry || ($entry['fingerprint'] ?? '') !== $fingerprint || $now >= (int) ($entry['next'] ?? 0)) {
                $due[] = $monitor;
            }
        }
        if (!$due) {
            return [];
        }

        // Reserve the slot first so concurrent requests do not all register at once.
        foreach ($due as $monitor) {
            $state[$monitor] = ['next' => $now + 60] + ($state[$monitor] ?? []);
        }
        $this->writeState($state);

        $subset = new Config($due, $config->token, $config->url, $config->name, $config->client, $config->version, $config->environment);
        $results = $this->registrar->register($subset);

        foreach ($results as $monitor => $result) {
            $failures = $result->ok ? 0 : (int) ($state[$monitor]['failures'] ?? 0) + 1;
            $state[$monitor] = [
                'fingerprint' => $fingerprint,
                'failures' => $failures,
                'last_success' => $result->ok ? $now : ($state[$monitor]['last_success'] ?? null),
                'next' => $now + ($result->ok ? $this->refreshSeconds : min(self::MAX_BACKOFF, self::MIN_BACKOFF * 2 ** ($failures - 1))),
                'error' => $result->error,
            ];
        }
        $this->writeState($state);

        return $results;
    }

    /** @return array<string, array<string, mixed>> */
    private function readState(): array
    {
        $raw = @file_get_contents($this->stateFile);
        $state = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($state) ? $state : [];
    }

    /** @param array<string, array<string, mixed>> $state */
    private function writeState(array $state): void
    {
        $dir = dirname($this->stateFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = $this->stateFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (false !== @file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))) {
            @rename($tmp, $this->stateFile);
        }
        @unlink($tmp);
    }
}
