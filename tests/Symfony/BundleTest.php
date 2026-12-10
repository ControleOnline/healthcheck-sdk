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
        $report = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame('3.1.4', $report['version']);
        self::assertSame('ok', $report['checks']['always']['status']);
        $this->assertMatchesSchema('health', $report);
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
        $report = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame('1.1', $report['contract']);
        self::assertNotNull($report['collected_at']);
        self::assertArrayHasKey('app', $report['logs']['items']);
        $this->assertMatchesSchema('health', $report);
    }
}
