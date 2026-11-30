<?php

declare(strict_types=1);

namespace Supplier2Sim\Admin;

use Supplier2Sim\Db\BookingRepository;
use Supplier2Sim\Db\HotelRepository;
use Supplier2Sim\Http\Request;
use Supplier2Sim\Http\Response;
use Supplier2Sim\State\IdempotencyStore;
use Supplier2Sim\State\Store;
use Supplier2Sim\State\WebhookDispatcher;

final class State
{
    public function __construct(
        private readonly Store $store,
        private readonly IdempotencyStore $idempotency,
        private readonly HotelRepository $hotels,
        private readonly WebhookDispatcher $webhooks,
        private readonly BookingRepository $bookings,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        return Response::json(200, [
            'mode' => $this->store->mode,
            'latency_ms' => $this->store->latencyMs,
            'error_rate' => $this->store->errorRate,
            'cancel_reject' => $this->store->cancelReject,
            'regenerate_dump' => $this->store->regenerateDump,
            'webhook_delay_seconds' => $this->store->webhookDelaySeconds,
            'booking_reject' => $this->store->bookingReject,
            'counters' => $this->store->counters,
            'active_idempotency_keys' => $this->idempotency->activeCount(),
            'active_bookings' => $this->bookings->countByStatus('confirmed'),
            'pending_bookings' => $this->bookings->countByStatus('pending'),
            'pending_webhooks' => $this->webhooks->pendingCount(),
            'generated_at' => $this->hotels->generatedAt() ?? '',
        ]);
    }
}
