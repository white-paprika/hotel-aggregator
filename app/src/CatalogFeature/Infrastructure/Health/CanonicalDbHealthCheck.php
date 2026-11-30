<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Health;

use App\Shared\Domain\Port\HealthCheckInterface;
use App\Shared\Domain\Port\HealthCheckResult;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Postgres reachability probe for the canonical data store. Schema-less
 * SELECT 1 on purpose: the endpoint must pass even before migrations ran
 * (the worker applies them at container start).
 */
#[AutoconfigureTag('health.check')]
final class CanonicalDbHealthCheck implements HealthCheckInterface
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function roles(): array
    {
        return ['web', 'worker', 'relay'];
    }

    public function isCritical(): bool
    {
        return true;
    }

    public function check(): HealthCheckResult
    {
        try {
            $this->entityManager->getConnection()->executeQuery('SELECT 1');

            return HealthCheckResult::healthy('db');
        } catch (\Throwable $e) {
            return HealthCheckResult::down('db', $e->getMessage());
        }
    }
}
