<?php

namespace ControleOnline\Healthcheck\Registration;

final class RegistrationResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly ?int $httpStatus,
        public readonly ?string $serviceId,
        public readonly ?string $error,
    ) {
    }

    public static function ok(int $httpStatus, ?string $serviceId): self
    {
        return new self(true, $httpStatus, $serviceId, null);
    }

    /** $error is a short, safe reason (never a response body or exception message). */
    public static function failed(string $error, ?int $httpStatus = null): self
    {
        return new self(false, $httpStatus, null, $error);
    }
}
