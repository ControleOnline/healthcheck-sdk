<?php

use ControleOnline\Healthcheck\Bridge\Symfony\HealthController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->add('controleonline_healthcheck', '/health')
        ->controller(HealthController::class)
        ->methods(['GET', 'HEAD']);
};
