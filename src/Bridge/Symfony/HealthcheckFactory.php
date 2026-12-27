<?php

namespace ControleOnline\Healthcheck\Bridge\Symfony;

use ControleOnline\Healthcheck\Check\CheckInterface;
use ControleOnline\Healthcheck\Errors\ErrorLog;
use ControleOnline\Healthcheck\Healthcheck;
use ControleOnline\Healthcheck\Metrics\MetricsStore;

final class HealthcheckFactory
{
    /** @param iterable<CheckInterface> $checks */
    public function __construct(
        // null when HEALTHCHECK_VERSION is not set (%env(default::...)% resolves to null).
        private readonly ?string $version,
        private readonly ?MetricsStore $metrics,
        private readonly iterable $checks,
        private readonly ?string $errorsFile = null,
    ) {
    }

    public function create(): Healthcheck
    {
        $healthcheck = new Healthcheck(null !== $this->version && '' !== $this->version ? $this->version : 'unknown', $this->metrics, null !== $this->errorsFile ? ErrorLog::fromEnv($this->errorsFile) : null);
        foreach ($this->checks as $check) {
            $healthcheck->addCheck($check->name(), $check->check(...), $check->critical());
        }

        return $healthcheck;
    }
}
