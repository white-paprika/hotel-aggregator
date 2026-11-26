<?php

declare(strict_types=1);

namespace App\Shared\Domain\Port;

/**
 * One health probe, contributed by the feature that owns the dependency.
 * Registered as a tagged service (health.check); the system-level /health
 * endpoint aggregates them (docs/healthchecks.md).
 *
 * Contract: check() must NEVER throw — report a failure as
 * HealthCheckResult::down(name, detail) instead. Probes must be cheap and
 * timeout-bounded: a hung dependency may not stall the endpoint.
 */
interface HealthCheckInterface
{
    /**
     * The runtimes this dependency matters for. The registry filters by
     * APP_ROLE (web | worker | relay): e.g. the broker check belongs only to
     * the runtimes that touch RabbitMQ.
     *
     * @return list<string>
     */
    public function roles(): array;

    /**
     * A critical failure degrades the endpoint to 503; a non-critical one
     * (e.g. a supplier sim down) only reports degraded with 200.
     */
    public function isCritical(): bool;

    public function check(): HealthCheckResult;
}
