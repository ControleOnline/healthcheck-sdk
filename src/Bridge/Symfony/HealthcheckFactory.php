<?php

namespace ControleOnline\Healthcheck\Bridge\Symfony;

use ControleOnline\Healthcheck\Check\CheckInterface;
use ControleOnline\Healthcheck\Healthcheck;
use ControleOnline\Healthcheck\Metrics\SystemMetrics;

final class HealthcheckFactory
{
    /** @param iterable<CheckInterface> $checks */
    public function __construct(
        // null when HEALTHCHECK_VERSION is not set (%env(default::...)% resolves to null).
        private readonly ?string $version,
        private readonly ?SystemMetrics $metrics,
        private readonly iterable $checks,
    ) {
    }

    public function create(): Healthcheck
    {
        $healthcheck = new Healthcheck(null !== $this->version && '' !== $this->version ? $this->version : 'unknown', $this->metrics);
        foreach ($this->checks as $check) {
            $healthcheck->addCheck($check->name(), $check->check(...), $check->critical());
        }

        return $healthcheck;
    }
}
