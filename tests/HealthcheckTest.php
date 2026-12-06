<?php

namespace ControleOnline\Healthcheck\Tests;

use ControleOnline\Healthcheck\Healthcheck;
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

    public function testMetricsAreOmittedWhenUnavailable(): void
    {
        $metrics = new class extends SystemMetrics {
            protected function memory(): ?array { return null; }
            protected function cpu(): ?array { throw new \RuntimeException('blocked'); }
            protected function disk(): ?array { return null; }
        };
        $report = (new Healthcheck('1', $metrics))->report();

        self::assertSame(['status', 'version', 'timestamp'], array_keys($report));
        $this->assertMatchesSchema('health', $report);
    }

    public function testNoPathsInReport(): void
    {
        $json = json_encode((new Healthcheck('1', new SystemMetrics(__DIR__)))->report());

        self::assertStringNotContainsString(str_replace('\\', '/', __DIR__), str_replace('\\\\', '/', (string) $json));
        self::assertStringNotContainsString('PHP_VERSION', (string) $json);
        self::assertStringNotContainsString(PHP_VERSION, (string) $json);
    }

    public function testMeminfoIsParsedWhenReadable(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'meminfo');
        file_put_contents($file, "MemTotal:        2048 kB\nMemFree:         100 kB\nMemAvailable:    1024 kB\n");
        $report = (new Healthcheck('1', new SystemMetrics(null, $file)))->report();
        unlink($file);

        self::assertSame(2048 * 1024, $report['memory']['system_total_bytes']);
        self::assertSame(1024 * 1024, $report['memory']['system_available_bytes']);
    }

    public function testInvalidCheckNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Healthcheck('1'))->addCheck('Bad Name!', fn () => true);
    }
}
