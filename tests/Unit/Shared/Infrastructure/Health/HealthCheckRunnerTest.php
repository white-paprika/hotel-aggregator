<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Health;

use App\Shared\Domain\Port\HealthCheckInterface;
use App\Shared\Domain\Port\HealthCheckResult;
use App\Shared\Infrastructure\Health\HealthCheckRunner;
use PHPUnit\Framework\TestCase;

final class HealthCheckRunnerTest extends TestCase
{
    public function testAllCriticalPassingIsHealthy(): void
    {
        $report = (new HealthCheckRunner())->run([
            $this->check('db', true, critical: true),
            $this->check('broker', true, critical: true),
        ]);

        self::assertTrue($report->healthy);
        self::assertSame([
            ['name' => 'db', 'status' => 'ok', 'detail' => null],
            ['name' => 'broker', 'status' => 'ok', 'detail' => null],
        ], $report->checks);
    }

    public function testCriticalFailureDegradesTheReport(): void
    {
        $report = (new HealthCheckRunner())->run([
            $this->check('db', false, critical: true),
        ]);

        self::assertFalse($report->healthy);
        self::assertSame('down', $report->checks[0]['status']);
        self::assertSame('connection refused', $report->checks[0]['detail']);
    }

    public function testNonCriticalFailureIsReportedButStaysHealthy(): void
    {
        $report = (new HealthCheckRunner())->run([
            $this->check('db', true, critical: true),
            $this->check('supplier1', false, critical: false),
        ]);

        self::assertTrue($report->healthy);
        self::assertSame('ok', $report->checks[0]['status']);
        self::assertSame('down', $report->checks[1]['status']);
    }

    private function check(string $name, bool $healthy, bool $critical): HealthCheckInterface
    {
        return new class($name, $healthy, $critical) implements HealthCheckInterface {
            public function __construct(
                private readonly string $name,
                private readonly bool $healthy,
                private readonly bool $critical,
            ) {
            }

            public function roles(): array
            {
                return ['web', 'worker', 'relay'];
            }

            public function isCritical(): bool
            {
                return $this->critical;
            }

            public function check(): HealthCheckResult
            {
                return $this->healthy
                    ? HealthCheckResult::healthy($this->name)
                    : HealthCheckResult::down($this->name, 'connection refused');
            }
        };
    }
}
