<?php

namespace ControleOnline\Healthcheck\Tests;

// Carregado direto: quem roda os testes a partir de vendor/ não tem o autoload-dev do pacote.
require_once __DIR__ . '/SchemaAssertions.php';

use ControleOnline\Healthcheck\Config;
use ControleOnline\Healthcheck\Registration\Registrar;
use ControleOnline\Healthcheck\Registration\RegistrationScheduler;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class RegistrationTest extends TestCase
{
    use SchemaAssertions;

    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    public function testConfigFromEnv(): void
    {
        $config = Config::fromEnv([
            'HEALTHCHECK_MONITORS' => 'https://c3po.controleonline.com/, https://r2d2.controleonline.com ,not-a-url',
            'HEALTHCHECK_TOKEN' => 'token',
            'HEALTHCHECK_URL' => 'https://api.example.com/health',
            'HEALTHCHECK_CLIENT' => 'controleonline',
        ]);

        self::assertSame(['https://c3po.controleonline.com', 'https://r2d2.controleonline.com'], $config->monitors);
        self::assertTrue($config->canRegister());
        self::assertSame('api.example.com', $config->payload()['name']);
        self::assertArrayNotHasKey('token', $config->payload());
        $this->assertMatchesSchema('registration', $config->payload());
    }

    public function testRegistersInBothMonitorsAndOneDownDoesNotBreak(): void
    {
        $registrar = $this->registrar([
            new Response(201, [], '{"status":"registered","id":"svc-1"}'),
            new ConnectException('Connection refused to secret host', new Request('POST', 'https://r2d2.test')),
            new ConnectException('Connection refused', new Request('POST', 'https://r2d2.test')),
        ]);

        $results = $registrar->register($this->config());

        self::assertTrue($results['https://c3po.test']->ok);
        self::assertSame('svc-1', $results['https://c3po.test']->serviceId);
        self::assertFalse($results['https://r2d2.test']->ok);
        self::assertSame('ConnectException', $results['https://r2d2.test']->error);
        self::assertCount(3, $this->history, 'one retry for the monitor that is down');

        $request = $this->history[0]['request'];
        self::assertSame('https://c3po.test/monitor/register', (string) $request->getUri());
        self::assertSame('Bearer client-token', $request->getHeaderLine('Authorization'));
        $payload = json_decode((string) $request->getBody(), true);
        $this->assertMatchesSchema('registration', $payload);
    }

    public function testClientErrorIsNotRetried(): void
    {
        $registrar = $this->registrar([new Response(401), new Response(201)]);
        $results = $registrar->register(new Config(['https://c3po.test'], 'bad', 'https://app.test/health', 'App', 'acme'));

        self::assertSame('HTTP 401', $results['https://c3po.test']->error);
        self::assertCount(1, $this->history);
    }

    public function testSchedulerRegistersOnlyWhenDueAndBacksOff(): void
    {
        $state = sys_get_temp_dir() . '/hc-' . bin2hex(random_bytes(4)) . '/state.json';
        $registrar = $this->registrar([
            new Response(200, [], '{}'),
            new Response(503), new Response(503),
        ]);
        $scheduler = new RegistrationScheduler($registrar, $state);

        $first = $scheduler->registerIfDue($this->config());
        self::assertCount(2, $first);

        // Nothing due right after: no HTTP call (the mock queue is empty and would throw).
        self::assertSame([], $scheduler->registerIfDue($this->config()));

        $saved = json_decode((string) file_get_contents($state), true);
        self::assertGreaterThan(time() + 3600, $saved['https://c3po.test']['next']);
        self::assertLessThanOrEqual(time() + 300, $saved['https://r2d2.test']['next']);
        self::assertSame(1, $saved['https://r2d2.test']['failures']);
        self::assertStringNotContainsString('client-token', (string) file_get_contents($state));

        @unlink($state);
        @rmdir(dirname($state));
    }

    public function testIncompleteConfigNeverCallsMonitors(): void
    {
        $scheduler = new RegistrationScheduler($this->registrar([]), sys_get_temp_dir() . '/unused.json');

        self::assertSame([], $scheduler->registerIfDue(new Config(['https://c3po.test'], '', 'https://app.test/health', 'App', 'acme')));
        self::assertCount(0, $this->history);
    }

    private function config(): Config
    {
        return new Config(['https://c3po.test', 'https://r2d2.test'], 'client-token', 'https://app.test/health', 'App', 'acme', '2.0.0', 'production');
    }

    /** @param list<Response|\Throwable> $responses */
    private function registrar(array $responses): Registrar
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new Registrar(new Client(['handler' => $stack, 'http_errors' => false]));
    }
}
