<?php

declare(strict_types=1);

namespace Supplier3Sim\Admin;

use Supplier3Sim\Db\BookingRepository;
use Supplier3Sim\Http\Request;
use Supplier3Sim\Http\Response;
use Supplier3Sim\State\IdempotencyStore;
use Supplier3Sim\State\RateLimiter;
use Supplier3Sim\State\Store;

final class Reset
{
    public function __construct(
        private readonly Store $store,
        private readonly RateLimiter $limiter,
        private readonly BookingRepository $bookings,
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
        $this->idempotency->clear();

        return Response::json(200, ['ok' => true]);
    }
}
