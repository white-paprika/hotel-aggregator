<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application\MessageHandler;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stage B entry point. The doctrine_transaction middleware wraps the call;
 * transient failures throw and are retried by the transport's retry strategy.
 */
#[AsMessageHandler]
final class NormalizedHotelEventHandler
{
    public function __construct(private readonly CanonicalHotelWriter $writer)
    {
    }

    public function __invoke(NormalizedHotelEvent $event): void
    {
        $this->writer->write($event);
    }
}
