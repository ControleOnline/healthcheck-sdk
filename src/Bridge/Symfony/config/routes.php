<?php

use ControleOnline\Healthcheck\Bridge\Symfony\HealthController;
use ControleOnline\Healthcheck\Bridge\Symfony\RefreshMetricsOnTerminateListener;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->add(RefreshMetricsOnTerminateListener::ROUTE, '/health')
        ->controller(HealthController::class)
        ->methods(['GET', 'HEAD']);
};
