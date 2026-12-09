<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Exception\TerminalReason;
use Symfony\Component\Uid\Uuid;

/**
 * Validates the inbound event contract before the write path runs; a new
 * check touches only this class.
 */
final class EventContractValidator
{
    public function violation(NormalizedHotelEvent $event): ?EventContractViolation
    {
        return $this->messageIdGate($event)
            ?? $this->schemaVersionGate($event)
            ?? $this->supplierIdentityGate($event);
    }

    /**
     * The inbox gate and the failure record bind message_id as a UUID: a
     * malformed id would fail as a DB error and retry forever in `failed` —
     * classified here it is a terminal violation with a reason.
     */
    private function messageIdGate(NormalizedHotelEvent $event): ?EventContractViolation
    {
        if (!Uuid::isValid($event->messageId)) {
            return new EventContractViolation(TerminalReason::InvalidMessageId, sprintf(
                'Message id "%s" is not a valid UUID.',
                $event->messageId,
            ));
        }

        return null;
    }

    /**
     * Version-skew defense (two deployments sharing the queue). Must run
     * BEFORE any other field access: a shape change without a SCHEMA_VERSION
     * bump would otherwise fail deep in the writer as a retryable TypeError.
     */
    private function schemaVersionGate(NormalizedHotelEvent $event): ?EventContractViolation
    {
        if ($event->schemaVersion !== NormalizedHotelEvent::SCHEMA_VERSION) {
            return new EventContractViolation(TerminalReason::UnsupportedSchema, sprintf(
                'Unsupported event schema version %d (expected %d).',
                $event->schemaVersion,
                NormalizedHotelEvent::SCHEMA_VERSION,
            ));
        }

        return null;
    }

    /**
     * The link table constrains supplier_code (8) and supplier_hotel_id (64):
     * oversized keys would fail as "value too long" DB errors and retry
     * forever in `failed`.
     */
    private function supplierIdentityGate(NormalizedHotelEvent $event): ?EventContractViolation
    {
        $oversized = [];
        if (mb_strlen($event->supplierCode) > 8) {
            $oversized[] = sprintf('supplier_code "%s" (> 8 chars)', $event->supplierCode);
        }
        if (mb_strlen($event->supplierHotelId) > 64) {
            $oversized[] = 'supplier_hotel_id (> 64 chars)';
        }

        if ($oversized === []) {
            return null;
        }

        return new EventContractViolation(TerminalReason::InvalidData, sprintf(
            'Supplier identity exceeds column bounds: %s.',
            implode(', ', $oversized),
        ));
    }
}
