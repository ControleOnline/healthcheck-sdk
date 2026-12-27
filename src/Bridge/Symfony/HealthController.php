<?php

namespace ControleOnline\Healthcheck\Bridge\Symfony;

use ControleOnline\Healthcheck\Healthcheck;
use Symfony\Component\HttpFoundation\JsonResponse;

final class HealthController
{
    public function __construct(private readonly HealthcheckFactory $factory)
    {
    }

    public function __invoke(): JsonResponse
    {
        $report = $this->factory->create()->report();
        $response = new JsonResponse($report, Healthcheck::httpStatus($report));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
