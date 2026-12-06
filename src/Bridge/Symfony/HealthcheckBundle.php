<?php

namespace ControleOnline\Healthcheck\Bridge\Symfony;

use ControleOnline\Healthcheck\Check\CheckInterface;
use ControleOnline\Healthcheck\Check\DbalConnectionCheck;
use ControleOnline\Healthcheck\Metrics\SystemMetrics;
use ControleOnline\Healthcheck\Registration\Registrar;
use ControleOnline\Healthcheck\Registration\RegistrationScheduler;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * Symfony integration:
 *   # config/bundles.php
 *   ControleOnline\Healthcheck\Bridge\Symfony\HealthcheckBundle::class => ['all' => true],
 *   # config/routes/healthcheck.yaml
 *   healthcheck: { resource: '@HealthcheckBundle/config/routes.php' }
 *   # config/packages/healthcheck.yaml (all optional)
 *   healthcheck: { version: '1.2.3', doctrine_connections: [default] }
 */
final class HealthcheckBundle extends AbstractBundle
{
    protected string $extensionAlias = 'healthcheck';

    /** Resources (config/routes.php) live next to this class. */
    public function getPath(): string
    {
        return __DIR__;
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('version')->defaultValue('%env(default::HEALTHCHECK_VERSION)%')->info('Application version shown in the report.')->end()
                ->booleanNode('metrics')->defaultTrue()->info('Include memory, CPU load and disk when readable.')->end()
                ->scalarNode('disk_path')->defaultValue('%kernel.project_dir%')->end()
                ->arrayNode('doctrine_connections')->scalarPrototype()->end()->info('DBAL connections checked with SELECT 1 (critical).')->end()
                ->booleanNode('register_on_terminate')->defaultTrue()->info('Self-register in the monitors after responses, when due.')->end()
                ->scalarNode('state_file')->defaultValue('%kernel.project_dir%/var/healthcheck-registration.json')->end()
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->registerForAutoconfiguration(CheckInterface::class)->addTag('controleonline.healthcheck.check');

        $services = $container->services();
        $services->set('controleonline.healthcheck.metrics', SystemMetrics::class)->args([$config['disk_path']]);
        $services->set('controleonline.healthcheck.factory', HealthcheckFactory::class)
            ->args([
                $config['version'],
                $config['metrics'] ? service('controleonline.healthcheck.metrics') : null,
                tagged_iterator('controleonline.healthcheck.check'),
            ]);
        $services->set(HealthController::class)
            ->args([service('controleonline.healthcheck.factory')])
            ->tag('controller.service_arguments')
            ->public();

        $services->set('controleonline.healthcheck.registrar', Registrar::class);
        $services->set('controleonline.healthcheck.scheduler', RegistrationScheduler::class)
            ->args([service('controleonline.healthcheck.registrar'), $config['state_file']]);
        if (class_exists(\Symfony\Component\Console\Command\Command::class)) {
            $services->set(RegisterCommand::class)
                ->args([service('controleonline.healthcheck.scheduler')])
                ->tag('console.command');
        }
        if ($config['register_on_terminate']) {
            $services->set(RegisterOnTerminateListener::class)
                ->args([service('controleonline.healthcheck.scheduler')])
                ->tag('kernel.event_listener', ['event' => 'kernel.terminate']);
        }

        foreach ($config['doctrine_connections'] as $name) {
            $services->set('controleonline.healthcheck.check.dbal.' . $name, DbalConnectionCheck::class)
                ->args([new Reference(sprintf('doctrine.dbal.%s_connection', $name)), 'default' === $name ? 'database' : 'database.' . $name])
                ->tag('controleonline.healthcheck.check');
        }
    }
}
