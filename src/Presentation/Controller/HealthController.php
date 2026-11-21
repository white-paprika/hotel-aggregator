<?php

declare(strict_types=1);

namespace App\Presentation\Controller;

use App\CatalogFeature\API\Service\HotelCatalogInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Thin HTTP adapter. Demonstrates the full dependency direction of the
 * skeleton: Presentation -> API port -> Application -> Domain -> Infrastructure.
 */
#[Route('/health', name: 'health', methods: ['GET'])]
final class HealthController extends AbstractController
{
    public function __construct(private readonly HotelCatalogInterface $catalog)
    {
    }

    public function __invoke(): JsonResponse
    {
        $dbOk = $this->catalog->ping();

        return $this->json([
            'status' => $dbOk ? 'ok' : 'degraded',
            'checks' => ['db' => $dbOk ? 'ok' : 'down'],
        ], $dbOk ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE);
    }
}
