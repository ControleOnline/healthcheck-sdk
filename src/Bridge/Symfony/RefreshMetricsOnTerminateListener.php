<?php

namespace ControleOnline\Healthcheck\Bridge\Symfony;

use ControleOnline\Healthcheck\Metrics\MetricsStore;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/**
 * Refreshes the metrics snapshot after the /health response was sent (kernel.terminate), so a slow disk on the
 * host (disk_free_space, log scans) never delays the monitor. Only runs for the health route; while the snapshot
 * is fresh it costs two stat calls. Failures never reach the application.
 */
final class RefreshMetricsOnTerminateListener
{
    public const ROUTE = 'controleonline_healthcheck';

    public function __construct(private readonly MetricsStore $store)
    {
    }

    public function __invoke(TerminateEvent $event): void
    {
        $attributes = $event->getRequest()->attributes;
        $isHealth = self::ROUTE === $attributes->get('_route') || HealthController::class === $attributes->get('_controller');
        if (!$event->isMainRequest() || !$isHealth) {
            return;
        }
        try {
            $this->store->refreshIfDue();
        } catch (\Throwable) {
            // Metrics must never affect the application.
        }
    }
}
