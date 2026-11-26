<?php

declare(strict_types=1);

namespace App\Shared\Domain\Port;

/**
 * Outcome of one health check: the check's name, whether it passed, and the
 * failure detail (null when healthy). Appears in the /health payload as
 * {"name": ..., "status": "ok|down", "detail": ...}.
 */
final class HealthCheckResult
{
    private function __construct(
        public readonly string $name,
        public readonly bool $healthy,
        public readonly ?string $detail,
    ) {
    }

    public static function healthy(string $name): self
    {
        return new self($name, true, null);
    }

    public static function down(string $name, string $detail): self
    {
        return new self($name, false, $detail);
    }
}
