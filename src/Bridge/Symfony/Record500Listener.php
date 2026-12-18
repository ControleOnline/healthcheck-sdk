<?php

namespace ControleOnline\Healthcheck\Bridge\Symfony;

use ControleOnline\Healthcheck\Errors\ErrorLog;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Adapter: when the main response is a 500, records only its date/time (ErrorLog). Does nothing unless
 * HEALTHCHECK_ERRORS_500 is on. Never affects the response.
 */
final class Record500Listener
{
    public function __construct(private readonly string $file)
    {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && 500 === $event->getResponse()->getStatusCode()) {
            // Env is read at runtime (not at container compile time), so a cached container follows the .env.
            ErrorLog::fromEnv($this->file)?->record();
        }
    }
}
