<?php

namespace ControleOnline\Healthcheck\Registration;

use ControleOnline\Healthcheck\Config;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Registers this application's health endpoint in every configured monitor:
 * POST {monitor}/monitor/register, "Authorization: Bearer <token>", JSON payload (schema/registration.schema.json).
 *
 * Idempotent on the monitor side (same client + URL = same service). Never throws and never blocks for long:
 * short timeouts, one retry per monitor; a monitor that is down does not affect the others.
 */
final class Registrar
{
    public const PATH = '/monitor/register';

    private readonly ClientInterface $http;

    public function __construct(?ClientInterface $http = null, private readonly int $attempts = 2)
    {
        $this->http = $http ?? new Client(['timeout' => 4, 'connect_timeout' => 2, 'http_errors' => false]);
    }

    /** @return array<string, RegistrationResult> per monitor URL */
    public function register(Config $config): array
    {
        $results = [];
        if (!$config->canRegister()) {
            foreach ($config->monitors as $monitor) {
                $results[$monitor] = RegistrationResult::failed('incomplete configuration');
            }

            return $results;
        }

        foreach ($config->monitors as $monitor) {
            $results[$monitor] = $this->registerOne($monitor, $config);
        }

        return $results;
    }

    private function registerOne(string $monitor, Config $config): RegistrationResult
    {
        $last = RegistrationResult::failed('not attempted');
        for ($attempt = 1; $attempt <= max(1, $this->attempts); ++$attempt) {
            try {
                $response = $this->http->request('POST', $monitor . self::PATH, [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $config->token,
                        'Accept' => 'application/json',
                        'User-Agent' => 'controleonline-healthcheck-sdk',
                    ],
                    'json' => $config->payload(),
                    'http_errors' => false,
                ]);
                $status = $response->getStatusCode();
                if ($status >= 200 && $status < 300) {
                    $body = json_decode((string) $response->getBody(), true);

                    return RegistrationResult::ok($status, is_array($body) && isset($body['id']) ? (string) $body['id'] : null);
                }
                $last = RegistrationResult::failed('HTTP ' . $status, $status);
                if ($status >= 400 && $status < 500 && 429 !== $status) {
                    return $last; // client error: retrying will not help
                }
            } catch (GuzzleException $e) {
                $last = RegistrationResult::failed((new \ReflectionClass($e))->getShortName());
            }
        }

        return $last;
    }
}
