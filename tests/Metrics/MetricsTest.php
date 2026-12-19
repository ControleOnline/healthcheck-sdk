<?php

namespace ControleOnline\Healthcheck\Tests\Metrics;

// Carregado direto: quem roda os testes a partir de vendor/ não tem o autoload-dev do pacote.
require_once __DIR__ . '/../SchemaAssertions.php';

use ControleOnline\Healthcheck\Healthcheck;
use ControleOnline\Healthcheck\Metrics\MetricsConfig;
use ControleOnline\Healthcheck\Metrics\MetricsStore;
use ControleOnline\Healthcheck\Metrics\SystemMetrics;
use ControleOnline\Healthcheck\Tests\SchemaAssertions;
use PHPUnit\Framework\TestCase;

final class MetricsTest extends TestCase
{
    use SchemaAssertions;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/hc-metrics-' . uniqid();
        mkdir($this->dir . '/proc', 0777, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private function proc(int $user, int $idle, int $iowait, int $readSectors, int $writeSectors, int $busyMs): void
    {
        $p = $this->dir . '/proc';
        file_put_contents($p . '/meminfo', "MemTotal:        2048 kB\nMemFree:         100 kB\nMemAvailable:    1024 kB\nSwapTotal:       1000 kB\nSwapFree:         600 kB\n");
        file_put_contents($p . '/cpuinfo', "processor\t: 0\nprocessor\t: 1\n");
        file_put_contents($p . '/uptime', "12345.67 100.00\n");
        file_put_contents($p . '/stat', "cpu  $user 0 0 $idle $iowait 0 0 0 0 0\ncpu0 1 2 3 4\n");
        // Major 250 (no real device): the fixture folder's own device is not listed, so the physical disks are summed.
        file_put_contents($p . '/diskstats', " 250       0 loop0 1 0 8 0 0 0 0 0 0 0 0\n 250       16 sda 10 0 $readSectors 5 20 0 $writeSectors 9 0 $busyMs 0\n 250       17 sda1 1 0 2 0 0 0 0 0 0 0 0\n");
    }

    public function testCollectsFromProcAndComputesRatesSinceThePreviousCollection(): void
    {
        $this->proc(100, 800, 100, 1000, 2000, 1000);
        $collector = new SystemMetrics($this->dir, [], 2000, $this->dir . '/proc');
        $first = $collector->collect();
        $raw = $collector->raw();

        self::assertSame(2048 * 1024, $first['memory']['system_total_bytes']);
        self::assertSame(1024 * 1024, $first['memory']['system_used_bytes']);
        self::assertSame(50.0, $first['memory']['system_used_percent']);
        self::assertSame(400 * 1024, $first['memory']['swap_used_bytes']);
        self::assertSame(2, $first['cpu']['cores']);
        self::assertSame(12345, $first['host']['uptime_seconds']);
        self::assertNull($first['cpu']['usage_percent']);
        self::assertSame(1000 * 512, $first['disk']['read_bytes']); // physical disk sum (fixture dir is not on sda)
        self::assertNull($first['disk']['read_bytes_per_second']);

        $raw['time'] -= 10; // previous collection 10 s ago
        $this->proc(150, 830, 120, 3000, 2000, 6000);
        $second = $collector->collect($raw);

        self::assertSame(50.0, $second['cpu']['usage_percent']); // 100 ticks, 50 of them idle (30 idle + 20 iowait)
        self::assertSame(20.0, $second['cpu']['iowait_percent']);
        self::assertEqualsWithDelta(2000 * 512 / 10, $second['disk']['read_bytes_per_second'], 200);
        self::assertSame(0, $second['disk']['write_bytes_per_second']);
        self::assertEqualsWithDelta(50.0, $second['disk']['busy_percent'], 0.5);
    }

    public function testDiskIoPrefersTheDeviceOfTheMeasuredPath(): void
    {
        $dev = (int) stat($this->dir)['dev'];
        if ('Linux' !== PHP_OS_FAMILY || $dev <= 0) {
            self::markTestSkipped('Device numbers from stat() follow the Linux encoding only on Linux.');
        }
        $major = (($dev >> 8) & 0xfff) | (($dev >> 32) & ~0xfff);
        $minor = ($dev & 0xff) | (($dev >> 12) & ~0xff);
        $this->proc(1, 1, 1, 0, 0, 0);
        file_put_contents($this->dir . '/proc/diskstats', " 250 0 sda 1 0 100 0 1 0 100 0 0 0 0\n $major $minor dm-7 1 0 6 0 1 0 8 0 0 0 0\n");
        $disk = (new SystemMetrics($this->dir, [], 2000, $this->dir . '/proc'))->collect()['disk'];

        self::assertSame(6 * 512, $disk['read_bytes']);
        self::assertSame(8 * 512, $disk['write_bytes']);
    }

    public function testLogsAreSizedByNameWithoutPaths(): void
    {
        mkdir($this->dir . '/logs/sub', 0777, true);
        file_put_contents($this->dir . '/logs/a.log', str_repeat('a', 100));
        file_put_contents($this->dir . '/logs/sub/b.log', str_repeat('b', 300));
        file_put_contents($this->dir . '/single.log', str_repeat('c', 7));
        $collector = new SystemMetrics($this->dir, ['app' => $this->dir . '/logs', 'one' => $this->dir . '/single.log', 'gone' => $this->dir . '/missing'], 2000, $this->dir . '/proc');
        $logs = $collector->collect()['logs'];

        self::assertSame(['bytes' => 400, 'files' => 2, 'largest_file_bytes' => 300, 'truncated' => false], $logs['items']['app']);
        self::assertSame(7, $logs['items']['one']['bytes']);
        self::assertNull($logs['items']['gone']['bytes']);
        self::assertSame(407, $logs['total_bytes']);

        $limited = (new SystemMetrics($this->dir, ['app' => $this->dir . '/logs'], 1, $this->dir . '/proc'))->collect()['logs'];
        self::assertTrue($limited['items']['app']['truncated']);
        self::assertSame(1, $limited['items']['app']['files']);
    }

    public function testStoreCollectsAtMostOncePerIntervalAndWritesAtomically(): void
    {
        $this->proc(100, 800, 100, 1000, 2000, 1000);
        $collector = new class(null, [], 2000, '') extends SystemMetrics {
            public int $calls = 0;

            public function collect(array $previous = []): array
            {
                ++$this->calls;

                return parent::collect($previous);
            }
        };
        $file = $this->dir . '/var/healthcheck-metrics.json';
        $store = new MetricsStore($collector, $file);
        $health = new Healthcheck('1', $store);
        for ($i = 0; $i < 500; ++$i) {
            $report = $health->report();
        }

        self::assertSame(1, $collector->calls);
        self::assertFileExists($file);
        self::assertSame([], glob($this->dir . '/var/*.tmp'));
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $report['collected_at']);
        $this->assertMatchesSchema('health', $report);

        // Stale snapshot: one request refreshes it, but a failed/recent attempt is not retried per request.
        $data = json_decode((string) file_get_contents($file), true);
        $data['time'] -= 120;
        file_put_contents($file, json_encode($data));
        touch($file . '.lock', time() - 120);
        $stale = $health->report();
        self::assertSame(2, $collector->calls);
        self::assertSame(0, $stale['collected_age_seconds']);

        $data = json_decode((string) file_get_contents($file), true);
        $data['time'] -= 120;
        file_put_contents($file, json_encode($data));
        for ($i = 0; $i < 50; ++$i) {
            $old = $health->report();
        }
        self::assertSame(2, $collector->calls); // last attempt was < 60 s ago: serves the stale data
        self::assertGreaterThanOrEqual(120, $old['collected_age_seconds']);

        self::assertTrue($store->refresh(true));
        self::assertSame(3, $collector->calls);
    }

    public function testStoreWithoutRefreshOnRequestOnlyReads(): void
    {
        $collector = new class extends SystemMetrics {
            public function collect(array $previous = []): array
            {
                throw new \LogicException('must not collect');
            }
        };
        $report = (new Healthcheck('1', new MetricsStore($collector, $this->dir . '/m.json', 60, false)))->report();

        self::assertNull($report['collected_at']);
        self::assertNull($report['collected_age_seconds']);
        self::assertNull($report['memory']['process_bytes']);
        $this->assertMatchesSchema('health', $report);
    }

    public function testDeferredRefreshNeverCollectsInsideTheReport(): void
    {
        $this->proc(100, 800, 100, 1000, 2000, 1000);
        $collector = new class(null, [], 2000, '') extends SystemMetrics {
            public int $calls = 0;

            public function collect(array $previous = []): array
            {
                ++$this->calls;

                return parent::collect($previous);
            }
        };
        $file = $this->dir . '/var/healthcheck-metrics.json';
        // refreshOnRequest stays on: the deferral alone must keep the report from collecting (CON-1256).
        $store = new MetricsStore($collector, $file);
        $health = new Healthcheck('1', $store, null, true);

        $empty = $health->report();
        self::assertSame(0, $collector->calls);
        self::assertNull($empty['collected_at']);
        self::assertNull($empty['collect_duration_ms']);
        $this->assertMatchesSchema('health', $empty);

        // After the response: collects once, then only stat calls while fresh.
        self::assertTrue($health->refreshMetrics());
        self::assertFalse($health->refreshMetrics());
        self::assertSame(1, $collector->calls);

        $report = $health->report();
        self::assertSame(1, $collector->calls);
        self::assertNotNull($report['collected_at']);
        self::assertIsInt($report['collect_duration_ms']);
        self::assertIsInt($report['duration_ms']);
        $this->assertMatchesSchema('health', $report);

        // Stale snapshot: the report serves it as is; refreshIfDue collects (unless an attempt is recent).
        $data = json_decode((string) file_get_contents($file), true);
        $data['time'] -= 120;
        file_put_contents($file, json_encode($data));
        touch($file, time() - 120);
        touch($file . '.lock', time() - 120);
        self::assertGreaterThanOrEqual(120, $health->report()['collected_age_seconds']);
        self::assertSame(1, $collector->calls);
        self::assertTrue($store->refreshIfDue());
        self::assertSame(2, $collector->calls);
        touch($file, time() - 120);
        self::assertFalse($store->refreshIfDue()); // last attempt < interval ago
        self::assertSame(2, $collector->calls);
    }

    public function testSnapshotsFromOlderVersionsStillMatchTheSchema(): void
    {
        $file = $this->dir . '/old.json';
        file_put_contents($file, json_encode(['collected_at' => gmdate('Y-m-d\\TH:i:s') . '+00:00', 'time' => microtime(true), 'metrics' => ['disk' => new \stdClass(), 'logs' => ['total_bytes' => 0, 'items' => new \stdClass()]]]));
        $report = (new Healthcheck('1', new MetricsStore(new SystemMetrics(), $file, 60, false)))->report();

        self::assertNull($report['collect_duration_ms']);
        self::assertArrayHasKey('free_bytes', $report['disk']);
        $this->assertMatchesSchema('health', $report);
    }

    public function testConfigFileFormatAndDefaults(): void
    {
        file_put_contents($this->dir . '/healthcheck.json', json_encode([
            'disk' => '.',
            'logs' => ['app' => 'var/log', 'nginx' => '/var/log/nginx', 'Bad Name' => 'x', 'empty' => ''],
            'logs_max_files' => 50,
        ]));
        $config = MetricsConfig::fromFile($this->dir . '/healthcheck.json', '/default', ['default' => '/d']);

        self::assertSame($this->dir . '/', $config->disk);
        self::assertSame(['app' => $this->dir . '/var/log', 'nginx' => '/var/log/nginx'], $config->logs);
        self::assertSame(50, $config->logsMaxFiles);

        $missing = MetricsConfig::fromFile($this->dir . '/none.json', '/default', ['default' => '/d']);
        self::assertSame('/default', $missing->disk);
        self::assertSame(['default' => '/d'], $missing->logs);

        file_put_contents($this->dir . '/broken.json', '{not json');
        self::assertSame(['default' => '/d'], MetricsConfig::fromFile($this->dir . '/broken.json', null, ['default' => '/d'])->logs);

        file_put_contents($this->dir . '/off.json', '{"logs": {}}');
        self::assertSame([], MetricsConfig::fromFile($this->dir . '/off.json', null, ['default' => '/d'])->logs);
    }

    public function testConfigExampleMatchesItsSchema(): void
    {
        $object = json_decode('{"disk": ".", "logs": {"app": "var/log", "nginx": "/var/log/nginx"}, "logs_max_files": 2000}', true);
        $this->assertMatchesSchema('config', $object);
    }
}
