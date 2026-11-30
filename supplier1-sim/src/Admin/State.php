<?php

declare(strict_types=1);

namespace Supplier1Sim\Admin;

use Supplier1Sim\Db\BookingRepository;
use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;
use Supplier1Sim\State\IdempotencyStore;
use Supplier1Sim\State\OfferStore;
use Supplier1Sim\State\Store;

final class State
{
    public function __construct(
        private readonly Store $store,
        private readonly OfferStore $offers,
        private readonly IdempotencyStore $idempotency,
        private readonly BookingRepository $bookings,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $this->offers->purge();

        return Response::json(200, [
            'mode' => $this->store->mode,
            'latency_ms' => $this->store->latencyMs,
            'error_rate' => $this->store->errorRate,
            'cancel_reject' => $this->store->cancelReject,
            'mutate_dump' => $this->store->mutateDump,
            'counters' => $this->store->counters,
            'active_idempotency_keys' => $this->idempotency->activeCount(),
            'active_offers' => $this->offers->activeCount(),
            'active_bookings' => $this->bookings->confirmedCount(),
        ]);
    }
}
