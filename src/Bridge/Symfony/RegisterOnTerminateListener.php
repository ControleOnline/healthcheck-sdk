<?php

namespace ControleOnline\Healthcheck\Bridge\Symfony;

use ControleOnline\Healthcheck\Config;
use ControleOnline\Healthcheck\Registration\RegistrationScheduler;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/**
 * Self-registration without workers: after the response was sent (kernel.terminate), register in the
 * monitors that are due. Most requests only read a small state file; failures never reach the user.
 */
final class RegisterOnTerminateListener
{
    public function __construct(private readonly RegistrationScheduler $scheduler)
    {
    }

    public function __invoke(TerminateEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        try {
            $this->scheduler->registerIfDue(Config::fromEnv());
        } catch (\Throwable) {
            // Registration must never affect the application.
        }
    }
}
