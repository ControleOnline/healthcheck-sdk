<?php

namespace ControleOnline\Healthcheck\Tests;

// Carregado direto: quem roda os testes a partir de vendor/ não tem o autoload-dev do pacote.
require_once __DIR__ . '/SchemaAssertions.php';

use ControleOnline\Healthcheck\Healthcheck;
use ControleOnline\Healthcheck\Metrics\MetricsStore;
use ControleOnline\Healthcheck\Metrics\SystemMetrics;
use PHPUnit\Framework\TestCase;

final class HealthcheckTest extends TestCase
{
    use SchemaAssertions;

    public function testDefaultReportMatchesSchema(): void
    {
        $report = (new Healthcheck('1.2.3'))->report();

        self::assertSame('ok', $report['status']);
        self::assertSame('1.2.3', $report['version']);
        $this->assertMatchesSchema('health', $report);
        self::assertSame(200, Healthcheck::httpStatus($report));
    }

    public function testCriticalFailureIsDownAndNonCriticalIsDegraded(): void
    {
        $degraded = (new Healthcheck('1', null))
            ->addCheck('database', fn () => true)
            ->addCheck('cache', fn () => false, critical: false)
            ->report();
        self::assertSame('degraded', $degraded['status']);
        self::assertSame('down', $degraded['checks']['cache']['status']);
        $this->assertMatchesSchema('health', $degraded);

        $down = (new Healthcheck('1', null))->addCheck('database', fn () => throw new \RuntimeException('mysql://root:secret@db'))->report();
        self::assertSame('down', $down['status']);
        self::assertSame(503, Healthcheck::httpStatus($down));
        self::assertStringNotContainsString('secret', json_encode($down));
        $this->assertMatchesSchema('health', $down);
    }

    public function testCheckCanReturnStatusString(): void
    {
        $report = (new Healthcheck('1', null))->addCheck('queue', fn () => 'degraded')->report();

        self::assertSame('degraded', $report['status']);
    }

    public function testUnavailableMetricsAreNullNeverErrors(): void
    {
        $metrics = new class extends SystemMetrics {
            protected function memory(): ?array { return null; }
            protected function cpu(): ?array { throw new \RuntimeException('blocked'); }
            protected function disk(): ?array { return null; }
        };
        $file = sys_get_temp_dir() . '/hc-test-' . uniqid() . '.json';
        $report = (new Healthcheck('1', new MetricsStore($metrics, $file)))->report();
        @unlink($file);
        @unlink($file . '.lock');

        self::assertSame('1.1', $report['contract']);
        self::assertNull($report['cpu']['load_1m']);
        self::assertNull($report['memory']['process_bytes']);
        self::assertNull($report['disk']['total_bytes']);
        self::assertNotNull($report['collected_at']);
        self::assertSame(0, $report['collected_age_seconds']);
        $this->assertMatchesSchema('health', $report);
    }

    public function testNoPathsInReport(): void
    {
        $dir = sys_get_temp_dir() . '/hc-secret-folder-' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/app.log', str_repeat('x', 10));
        $file = $dir . '/metrics.json';
        $collector = new SystemMetrics(__DIR__, ['app' => $dir]);
        $json = (string) json_encode((new Healthcheck('1', new MetricsStore($collector, $file)))->report());
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);

        self::assertStringNotContainsString('hc-secret-folder', $json);
        self::assertStringNotContainsString('app.log', $json);
        self::assertStringNotContainsString(str_replace('\\', '/', __DIR__), str_replace('\\\\', '/', $json));
        self::assertStringNotContainsString(PHP_VERSION, $json);
        self::assertStringNotContainsString('"raw"', $json);
    }

    public function testWithoutMetricsTheBlocksAreLeftOut(): void
    {
        $report = (new Healthcheck('1', null))->report();

        self::assertSame(['status', 'version', 'timestamp', 'contract', 'duration_ms', 'request_duration_ms'], array_keys($report));
        self::assertIsInt($report['duration_ms']);
        self::assertNull($report['request_duration_ms']); // CLI: no web request
    }

    public function testInvalidCheckNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Healthcheck('1'))->addCheck('Bad Name!', fn () => true);
    }
}
