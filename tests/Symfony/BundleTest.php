<?php

namespace ControleOnline\Healthcheck\Tests\Symfony;

// Carregado direto: quem roda os testes a partir de vendor/ não tem o autoload-dev do pacote.
require_once __DIR__ . '/../SchemaAssertions.php';

use ControleOnline\Healthcheck\Tests\SchemaAssertions;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class BundleTest extends WebTestCase
{
    use SchemaAssertions;

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    public function testHealthRouteAnswersContractWithCustomCheck(): void
    {
        $client = static::createClient();
        $client->request('GET', '/health');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $body = (string) $client->getResponse()->getContent();
        $report = json_decode($body, true);
        self::assertSame('3.1.4', $report['version']);
        self::assertSame('ok', $report['checks']['always']['status']);
        $this->assertJsonMatchesSchema('health', $body);
    }

    public function testUnsetVersionEnvFallsBackToUnknown(): void
    {
        $client = static::createClient(['environment' => 'noversion']);
        $client->request('GET', '/health');

        self::assertResponseIsSuccessful();
        self::assertSame('unknown', json_decode((string) $client->getResponse()->getContent(), true)['version']);
    }

    public function testCommandIsRegistered(): void
    {
        self::bootKernel();
        $application = new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel);

        self::assertTrue($application->has('healthcheck:register'));
        self::assertTrue($application->has('healthcheck:metrics'));
    }

    public function testMetricsCommandWritesTheSnapshotReadByHealth(): void
    {
        self::bootKernel();
        $application = new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($application->find('healthcheck:metrics'));
        $tester->execute(['--force' => true]);
        self::assertStringContainsString('Metrics collected.', $tester->getDisplay());
        self::assertFileExists(self::$kernel->getProjectDir() . '/var/healthcheck-metrics.json');
        self::ensureKernelShutdown();

        $client = static::createClient();
        $client->request('GET', '/health');
        $body = (string) $client->getResponse()->getContent();
        $report = json_decode($body, true);
        self::assertSame('1.1', $report['contract']);
        self::assertNotNull($report['collected_at']);
        self::assertArrayHasKey('app', $report['logs']['items']);
        $this->assertJsonMatchesSchema('health', $body);
    }

    public function testHealthOnlyReadsTheSnapshotAndRefreshesItAfterTheResponse(): void
    {
        $file = sys_get_temp_dir() . '/healthcheck-sdk-kernel/var/healthcheck-metrics.json';
        @unlink($file);
        @unlink($file . '.lock');

        $client = static::createClient();
        $client->request('GET', '/health');
        $body = (string) $client->getResponse()->getContent();
        $report = json_decode($body, true);
        // The response was built without collecting (kernel.terminate runs after it, CON-1256)...
        self::assertNull($report['collected_at']);
        self::assertIsInt($report['duration_ms']);
        self::assertArrayHasKey('request_duration_ms', $report);
        $this->assertJsonMatchesSchema('health', $body);
        // ...and the terminate listener wrote the snapshot for the next request.
        self::assertFileExists($file);

        $client->request('GET', '/health');
        $body = (string) $client->getResponse()->getContent();
        $next = json_decode($body, true);
        self::assertNotNull($next['collected_at']);
        self::assertIsInt($next['collect_duration_ms']);
        $this->assertJsonMatchesSchema('health', $body);
    }

    public function testErrors500AreOffByDefaultAndRecordedWhenEnabled(): void
    {
        $client = static::createClient();
        $client->request('GET', '/health');
        self::assertArrayNotHasKey('errors_500', json_decode((string) $client->getResponse()->getContent(), true));
        static::ensureKernelShutdown();

        $file = sys_get_temp_dir() . '/healthcheck-sdk-kernel/var/healthcheck-errors.json';
        @unlink($file);
        putenv('HEALTHCHECK_ERRORS_500=1');
        try {
            $client = static::createClient();
            $kernel = static::getContainer()->get('kernel');
            $dispatcher = static::getContainer()->get('event_dispatcher');
            foreach ([500, 404, 503] as $code) {
                $dispatcher->dispatch(new \Symfony\Component\HttpKernel\Event\ResponseEvent(
                    $kernel,
                    \Symfony\Component\HttpFoundation\Request::create('/secret/route?token=abc'),
                    \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST,
                    new \Symfony\Component\HttpFoundation\Response('boom password', $code),
                ), 'kernel.response');
            }
            $client->request('GET', '/health');
            $body = (string) $client->getResponse()->getContent();
            $report = json_decode($body, true);
            self::assertSame(1, $report['errors_500']['count']);
            self::assertStringNotContainsString('secret', $body);
            self::assertStringNotContainsString('password', $body);
            $this->assertJsonMatchesSchema('health', $body);
        } finally {
            putenv('HEALTHCHECK_ERRORS_500');
            @unlink($file);
        }
    }
}
