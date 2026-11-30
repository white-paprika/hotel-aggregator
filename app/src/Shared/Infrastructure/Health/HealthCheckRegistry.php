<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use App\Shared\Domain\Port\HealthCheckInterface;

/**
 * The role-filtered set of health checks: every feature registers its probes
 * as tagged services, and this registry keeps only the ones that matter for
 * the current runtime (APP_ROLE = web | worker | relay). A broker check, for
 * example, exists only where RabbitMQ is actually used.
 */
final class HealthCheckRegistry
{
    /** @var list<HealthCheckInterface> */
    private array $checks;

    /**
     * @param iterable<HealthCheckInterface> $checks
     */
    public function __construct(iterable $checks, string $appRole)
    {
        $this->checks = array_values(array_filter(
            is_array($checks) ? $checks : iterator_to_array($checks),
            static fn (HealthCheckInterface $check): bool => in_array($appRole, $check->roles(), true),
        ));
    }

    /**
     * @return list<HealthCheckInterface>
     */
    public function checks(): array
    {
        return $this->checks;
    }
}
