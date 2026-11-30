<?php

declare(strict_types=1);

namespace Supplier2Sim\State;

use Supplier2Sim\Db\BookingRepository;
use Supplier2Sim\Db\WebhookRepository;
use Supplier2Sim\Support\WebhookClient;
use Throwable;

/**
 * Sends terminal booking/cancellation results to the client's callback_url.
 * Webhooks are durable (Postgres) and flushed lazily: due webhooks are
 * delivered at the start of any subsequent request. Failed deliveries stay
 * queued and retry later.
 */
final class WebhookDispatcher
{
    public function __construct(
        private readonly WebhookRepository $webhooks,
        private readonly BookingRepository $bookings,
        private readonly WebhookClient $client,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function enqueue(string $bookingRef, string $url, array $payload, int $dueAt): void
    {
        $this->webhooks->upsert($bookingRef, $url, $payload, $dueAt, false);
    }

    /**
     * Drop the webhook of a booking that was cancelled while still pending.
     */
    public function cancel(string $bookingRef): void
    {
        $this->webhooks->delete($bookingRef);
    }

    public function flushDue(int $now): void
    {
        foreach ($this->webhooks->due($now) as $webhook) {
            try {
                $this->client->deliver($webhook['url'], $webhook['payload']);
            } catch (Throwable) {
                continue;
            }

            $this->webhooks->markDelivered($webhook['booking_ref']);

            $booking = $this->bookings->find($webhook['booking_ref']);
            if ($booking === null) {
                continue;
            }

            $payload = $webhook['payload'];
            $booking['status'] = (string) $payload['status'];
            if (isset($payload['penalty'])) {
                $booking['penalty'] = (string) $payload['penalty'];
            }
            if (isset($payload['cancelled_at_ts'])) {
                $booking['cancelled_at'] = (int) $payload['cancelled_at_ts'];
            }
            $this->bookings->save($booking);

            if (in_array($booking['status'], ['rejected', 'cancelled', 'cancelled_with_penalty'], true)) {
                $this->bookings->release($webhook['booking_ref']);
            }
        }
    }

    public function pendingCount(): int
    {
        return $this->webhooks->pendingCount();
    }

    public function clear(): void
    {
        $this->webhooks->truncate();
    }
}
