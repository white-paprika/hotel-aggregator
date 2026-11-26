<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Health;

use App\Shared\Domain\Port\HealthCheckInterface;
use App\Shared\Domain\Port\HealthCheckResult;
use App\Shared\Infrastructure\Health\HealthCheckRegistry;
use PHPUnit\Framework\TestCase;

final class HealthCheckRegistryTest extends TestCase
{
    public function testKeepsOnlyChecksForTheCurrentRole(): void
    {
        $dbCheck = $this->check(roles: ['web', 'worker', 'relay']);
        $brokerCheck = $this->check(roles: ['worker', 'relay']);

        $registry = new HealthCheckRegistry([$dbCheck, $brokerCheck], 'worker');

        self::assertSame([$dbCheck, $brokerCheck], $registry->checks());
    }

    public function testDropsChecksThatDoNotBelongToTheRuntime(): void
    {
        $dbCheck = $this->check(roles: ['web', 'worker', 'relay']);
        $brokerCheck = $this->check(roles: ['worker', 'relay']);

        $registry = new HealthCheckRegistry([$dbCheck, $brokerCheck], 'web');

        self::assertSame([$dbCheck], $registry->checks());
    }

    private function check(array $roles): HealthCheckInterface
    {
        return new class($roles) implements HealthCheckInterface {
            public function __construct(private readonly array $roles)
            {
            }

            public function roles(): array
            {
                return $this->roles;
            }

            public function isCritical(): bool
            {
                return true;
            }

            public function check(): HealthCheckResult
            {
                return HealthCheckResult::healthy('x');
            }
        };
    }
}
