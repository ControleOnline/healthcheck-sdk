<?php

namespace ControleOnline\Healthcheck\Check;

/**
 * A named health check. In Symfony, services implementing this interface are added automatically.
 */
interface CheckInterface
{
    /** Short name, [a-z0-9_.-]{1,40}. */
    public function name(): string;

    /** A failing critical check makes the service "down"; a non-critical one only "degraded". */
    public function critical(): bool;

    /** @return bool|string true/false or "ok", "degraded", "down" */
    public function check(): bool|string;
}
