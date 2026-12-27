<?php

namespace ControleOnline\Healthcheck\Tests\Symfony;

use ControleOnline\Healthcheck\Bridge\Symfony\HealthcheckBundle;
use ControleOnline\Healthcheck\Check\CheckInterface;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new HealthcheckBundle()];
    }

    public function getProjectDir(): string
    {
        return sys_get_temp_dir() . '/healthcheck-sdk-kernel';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true, 'secret' => 'test', 'http_method_override' => false]);
        // Environment "noversion" keeps the default version (%env(default::HEALTHCHECK_VERSION)%), unset in tests.
        $config = 'noversion' === $this->environment ? [] : ['version' => '3.1.4'];
        $container->extension('healthcheck', $config + ['register_on_terminate' => false]);
        $container->services()->set(AlwaysOkCheck::class)->autoconfigure();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@HealthcheckBundle/config/routes.php');
    }
}

final class AlwaysOkCheck implements CheckInterface
{
    public function name(): string
    {
        return 'always';
    }

    public function critical(): bool
    {
        return true;
    }

    public function check(): bool
    {
        return true;
    }
}
