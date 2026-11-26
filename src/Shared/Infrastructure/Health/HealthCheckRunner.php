<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use App\Shared\Domain\Port\HealthCheckInterface;
use App\Shared\Domain\Port\HealthReport;

/**
 * Runs the role-filtered checks and aggregates them: every critical failure
 * degrades the report, non-critical failures are reported but stay degraded-
 * with-200. Pure — unit-testable without a kernel.
 */
final class HealthCheckRunner
{
    /**
     * @param list<HealthCheckInterface> $checks
     */
    public function run(array $checks): HealthReport
    {
        $entries = [];
        $healthy = true;

        foreach ($checks as $check) {
            $result = $check->check();

            $entries[] = [
                'name' => $result->name,
                'status' => $result->healthy ? 'ok' : 'down',
                'detail' => $result->detail,
            ];

            if ($check->isCritical() && !$result->healthy) {
                $healthy = false;
            }
        }

        return new HealthReport($healthy, $entries);
    }
}
