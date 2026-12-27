<?php

namespace ControleOnline\Healthcheck\Tests;

require_once __DIR__ . '/SchemaAssertions.php';

use ControleOnline\Healthcheck\Errors\ErrorLog;
use ControleOnline\Healthcheck\Healthcheck;
use PHPUnit\Framework\TestCase;

final class ErrorLogTest extends TestCase
{
    use SchemaAssertions;

    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/hc-errors-' . uniqid() . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function testOffByDefault(): void
    {
        self::assertNull(ErrorLog::fromEnv($this->file, []));
        self::assertNull(ErrorLog::fromEnv($this->file, ['HEALTHCHECK_ERRORS_500' => '0']));
        $report = (new Healthcheck('1', null, null))->report();
        self::assertArrayNotHasKey('errors_500', $report);
        $this->assertMatchesSchema('health', $report);
    }

    public function testEnvTurnsOnAndSetsLimits(): void
    {
        $log = ErrorLog::fromEnv($this->file, ['HEALTHCHECK_ERRORS_500' => '1', 'HEALTHCHECK_ERRORS_500_MAX' => '5', 'HEALTHCHECK_ERRORS_500_HOURS' => 'x']);
        self::assertNotNull($log);
        self::assertSame(5, $log->max());
        self::assertSame(24, $log->hours());
    }

    public function testKeepsOnlyLastNAndDropsOld(): void
    {
        $log = new ErrorLog($this->file, 3, 24);
        $now = 1_800_000_000;
        $log->record($now - 30 * 3600); // too old once the next is recorded
        foreach ([60, 50, 40, 30, 20] as $ago) {
            $log->record($now - $ago);
        }
        $report = $log->report($now);
        self::assertSame(3, $report['count']);
        self::assertSame([gmdate('Y-m-d\TH:i:s\Z', $now - 20), gmdate('Y-m-d\TH:i:s\Z', $now - 30), gmdate('Y-m-d\TH:i:s\Z', $now - 40)], $report['last']);
        self::assertSame(0, (new ErrorLog($this->file, 3, 1))->report($now + 7200)['count']);
    }

    public function testReportHasOnlyDatesAndMatchesSchema(): void
    {
        $log = new ErrorLog($this->file);
        $log->record();
        $report = (new Healthcheck('1', null, $log))->report();
        self::assertSame(1, $report['errors_500']['count']);
        self::assertSame(['count', 'last'], array_keys($report['errors_500']));
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $report['errors_500']['last'][0]);
        $this->assertMatchesSchema('health', $report);
        // The file itself holds nothing but timestamps.
        $stored = json_decode((string) file_get_contents($this->file), true);
        self::assertSame(['errors'], array_keys($stored));
    }

    public function testFailureToWriteOrReadNeverThrows(): void
    {
        $log = new ErrorLog('/proc/nope/never/errors.json');
        $log->record();
        self::assertSame(['count' => 0, 'last' => []], $log->report());
        file_put_contents($this->file, 'not json');
        self::assertSame(0, (new ErrorLog($this->file))->report()['count']);
    }
}
