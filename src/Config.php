<?php

namespace ControleOnline\Healthcheck;

/**
 * SDK settings, usually read from the environment (.env):
 *
 * HEALTHCHECK_MONITORS     comma separated monitor base URLs (https://c3po.controleonline.com,https://r2d2...)
 * HEALTHCHECK_TOKEN        client registration token given by the monitor admin (secret)
 * HEALTHCHECK_URL          public URL of this application's health endpoint
 * HEALTHCHECK_NAME         service name shown in the monitors
 * HEALTHCHECK_CLIENT       client identifier in the monitors (company identifier)
 * HEALTHCHECK_VERSION      application version (optional)
 * HEALTHCHECK_ENVIRONMENT  production, staging... (optional)
 * HEALTHCHECK_ERRORS_500        1 = record only the date/time of each HTTP 500 and show it in /health as errors_500 (default off)
 * HEALTHCHECK_ERRORS_500_MAX    how many to keep (default 20)
 * HEALTHCHECK_ERRORS_500_HOURS  how long to keep them (default 24)
 */
final class Config
{
    /** @param list<string> $monitors */
    public function __construct(
        public readonly array $monitors,
        public readonly string $token,
        public readonly string $url,
        public readonly string $name,
        public readonly string $client,
        public readonly string $version = '',
        public readonly string $environment = '',
    ) {
    }

    /** @param array<string, mixed>|null $env defaults to $_ENV + $_SERVER + getenv() */
    public static function fromEnv(?array $env = null): self
    {
        $read = static function (string $key) use ($env): string {
            if (null !== $env) {
                return trim((string) ($env[$key] ?? ''));
            }
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

            return is_string($value) ? trim($value) : '';
        };

        return new self(
            self::parseMonitors($read('HEALTHCHECK_MONITORS')),
            $read('HEALTHCHECK_TOKEN'),
            $read('HEALTHCHECK_URL'),
            $read('HEALTHCHECK_NAME'),
            $read('HEALTHCHECK_CLIENT'),
            $read('HEALTHCHECK_VERSION'),
            $read('HEALTHCHECK_ENVIRONMENT'),
        );
    }

    /** @return list<string> */
    public static function parseMonitors(string $list): array
    {
        $monitors = [];
        foreach (preg_split('/[\s,;]+/', $list) ?: [] as $url) {
            $url = rtrim(trim($url), '/');
            if ('' !== $url && false !== filter_var($url, FILTER_VALIDATE_URL) && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
                $monitors[] = $url;
            }
        }

        return array_values(array_unique($monitors));
    }

    /** True when self-registration has everything it needs. */
    public function canRegister(): bool
    {
        return [] !== $this->monitors && '' !== $this->token && '' !== $this->client
            && false !== filter_var($this->url, FILTER_VALIDATE_URL);
    }

    /** Registration payload (schema/registration.schema.json). Never contains the token. */
    public function payload(): array
    {
        $payload = [
            'url' => $this->url,
            'name' => '' !== $this->name ? $this->name : (string) parse_url($this->url, PHP_URL_HOST),
            'client' => $this->client,
            'sdk' => ['name' => 'controleonline/healthcheck-sdk', 'version' => Version::SDK],
        ];
        if ('' !== $this->version) {
            $payload['version'] = $this->version;
        }
        if ('' !== $this->environment) {
            $payload['environment'] = $this->environment;
        }

        return $payload;
    }
}
