<?php

namespace ControleOnline\Healthcheck\Bridge\Symfony;

use ControleOnline\Healthcheck\Check\CheckInterface;
use ControleOnline\Healthcheck\Check\DbalConnectionCheck;
use ControleOnline\Healthcheck\Errors\ErrorLog;
use ControleOnline\Healthcheck\Metrics\MetricsConfig;
use ControleOnline\Healthcheck\Metrics\MetricsStore;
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
 *   # healthcheck.json in the project root (optional): disk and log folders shown by /health
 *   # metrics are refreshed after the /health response (kernel.terminate); optional cron, every minute:
 *   #   bin/console healthcheck:metrics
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
                ->booleanNode('metrics')->defaultTrue()->info('Include server metrics (host, memory, CPU, disk, logs).')->end()
                ->scalarNode('config_file')->defaultValue('%kernel.project_dir%/healthcheck.json')->info('JSON with the disk and log folders to measure (schema/config.schema.json).')->end()
                ->scalarNode('disk_path')->defaultValue('%kernel.project_dir%')->info('Disk measured when config_file does not set "disk".')->end()
                ->arrayNode('logs')->useAttributeAsKey('name')->scalarPrototype()->end()->defaultValue(['app' => '%kernel.logs_dir%'])->info('Logs (name => folder or file) when config_file does not set "logs".')->end()
                ->scalarNode('metrics_file')->defaultValue('%kernel.project_dir%/var/healthcheck-metrics.json')->info('Snapshot written by healthcheck:metrics and read by /health.')->end()
                ->integerNode('metrics_interval')->defaultValue(MetricsStore::DEFAULT_INTERVAL)->min(10)->info('Minimum seconds between collections.')->end()
                ->booleanNode('refresh_on_terminate')->defaultTrue()->info('Refresh a stale snapshot after the /health response was sent (kernel.terminate). /health itself never collects.')->end()
                ->booleanNode('refresh_on_request')->defaultFalse()->info('Legacy: collect inside the /health request when the snapshot is stale (only when refresh_on_terminate is off). A slow disk then delays the response.')->end()
                ->arrayNode('doctrine_connections')->scalarPrototype()->end()->info('DBAL connections checked with SELECT 1 (critical).')->end()
                ->booleanNode('register_on_terminate')->defaultTrue()->info('Self-register in the monitors after responses, when due.')->end()
                ->scalarNode('errors_file')->defaultValue('%kernel.project_dir%/var/healthcheck-errors.json')->info('Local list of 500 dates/times (only used when HEALTHCHECK_ERRORS_500=1).')->end()
                ->scalarNode('state_file')->defaultValue('%kernel.project_dir%/var/healthcheck-registration.json')->end()
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->registerForAutoconfiguration(CheckInterface::class)->addTag('controleonline.healthcheck.check');

        $services = $container->services();
        $services->set('controleonline.healthcheck.metrics_config', MetricsConfig::class)
            ->factory([MetricsConfig::class, 'fromFile'])
            ->args([$config['config_file'], $config['disk_path'], $config['logs']]);
        $services->set('controleonline.healthcheck.collector', SystemMetrics::class)
            ->factory([SystemMetrics::class, 'fromConfig'])
            ->args([service('controleonline.healthcheck.metrics_config')]);
        $services->set('controleonline.healthcheck.metrics', MetricsStore::class)
            ->args([service('controleonline.healthcheck.collector'), $config['metrics_file'], $config['metrics_interval'], $config['refresh_on_request']]);
        // Opt-in via env HEALTHCHECK_ERRORS_500=1 (off by default, read at runtime): records only the date/time of each 500.
        $services->set(Record500Listener::class)
            ->args([$config['errors_file']])
            ->tag('kernel.event_listener', ['event' => 'kernel.response']);
        $services->set('controleonline.healthcheck.factory', HealthcheckFactory::class)
            ->args([
                $config['version'],
                $config['metrics'] ? service('controleonline.healthcheck.metrics') : null,
                tagged_iterator('controleonline.healthcheck.check'),
                $config['errors_file'],
                $config['refresh_on_terminate'],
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
            $services->set(MetricsCommand::class)
                ->args([service('controleonline.healthcheck.metrics')])
                ->tag('console.command');
        }
        if ($config['metrics'] && $config['refresh_on_terminate']) {
            $services->set(RefreshMetricsOnTerminateListener::class)
                ->args([service('controleonline.healthcheck.metrics')])
                ->tag('kernel.event_listener', ['event' => 'kernel.terminate']);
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
