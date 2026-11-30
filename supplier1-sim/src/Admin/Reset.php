<?php

declare(strict_types=1);

namespace Supplier1Sim\Admin;

use Supplier1Sim\Db\BookingRepository;
use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;
use Supplier1Sim\State\IdempotencyStore;
use Supplier1Sim\State\OfferStore;
use Supplier1Sim\State\RateLimiter;
use Supplier1Sim\State\Store;

final class Reset
{
    public function __construct(
        private readonly Store $store,
        private readonly RateLimiter $limiter,
        private readonly BookingRepository $bookings,
        private readonly OfferStore $offers,
        private readonly IdempotencyStore $idempotency,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $this->store->resetRuntime();
        $this->limiter->reset();
        $this->bookings->truncate();
        $this->offers->clear();
        $this->idempotency->clear();

        return Response::json(200, ['ok' => true]);
    }
}
