<?php

declare(strict_types=1);

namespace Supplier2Sim\Admin;

use Supplier2Sim\Db\BookingRepository;
use Supplier2Sim\Http\Request;
use Supplier2Sim\Http\Response;
use Supplier2Sim\State\IdempotencyStore;
use Supplier2Sim\State\RateLimiter;
use Supplier2Sim\State\Store;
use Supplier2Sim\State\WebhookDispatcher;

final class Reset
{
    public function __construct(
        private readonly Store $store,
        private readonly RateLimiter $limiter,
        private readonly BookingRepository $bookings,
        private readonly IdempotencyStore $idempotency,
        private readonly WebhookDispatcher $webhooks,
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
        $this->webhooks->clear();

        return Response::json(200, ['ok' => true]);
    }
}
