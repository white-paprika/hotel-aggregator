<?php

declare(strict_types=1);

namespace App\Presentation\Controller;

use App\Shared\Infrastructure\Health\HealthCheckRegistry;
use App\Shared\Infrastructure\Health\HealthCheckRunner;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * System-level health surface: aggregates the role-filtered probes the
 * features contribute (docs/healthchecks.md). The HTTP status code is the
 * machine contract (200 = healthy, 503 = a critical check failed); the body
 * is for humans and dashboards.
 */
#[Route('/health', name: 'health', methods: ['GET'])]
final class HealthController extends AbstractController
{
    public function __construct(
        private readonly HealthCheckRegistry $registry,
        private readonly HealthCheckRunner $runner,
    ) {
    }

    public function __invoke(): JsonResponse
    {
        $report = $this->runner->run($this->registry->checks());

        return $this->json([
            'status' => $report->healthy ? 'ok' : 'degraded',
            'checks' => $report->checks,
        ], $report->healthy ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE);
    }
}
