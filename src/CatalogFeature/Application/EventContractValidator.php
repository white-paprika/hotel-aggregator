<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Exception\TerminalReason;
use Symfony\Component\Uid\Uuid;

/**
 * Validates the inbound event contract before the write path runs. A single
 * collaborator owns the ordered checks, so the writer stays pure orchestration
 * and a new check touches only this class.
 */
final class EventContractValidator
{
    public function violation(NormalizedHotelEvent $event): ?ContractViolation
    {
        return $this->messageIdGate($event)
            ?? $this->schemaVersionGate($event)
            ?? $this->supplierIdentityGate($event);
    }

    /**
     * The message id is the identity of the whole delivery: the inbox gate and
     * the failure record both bind it as a UUID. A malformed id would fail as
     * a "invalid UUID" DB error and retry forever in the failed queue;
     * classified here it is a plain terminal violation with a reason.
     */
    private function messageIdGate(NormalizedHotelEvent $event): ?ContractViolation
    {
        if (!Uuid::isValid($event->messageId)) {
            return new ContractViolation(TerminalReason::InvalidMessageId, sprintf(
                'Message id "%s" is not a valid UUID.',
                $event->messageId,
            ));
        }

        return null;
    }

    /**
     * Event contract gate: an event whose schema we don't understand must
     * never reach the write path. This is the version-skew defense (two
     * deployments sharing the queue): it must stay BEFORE any field access on
     * differently-shaped messages. A shape change without a SCHEMA_VERSION
     * bump would skip this gate and fail deeper in the writer as a retryable
     * TypeError instead.
     */
    private function schemaVersionGate(NormalizedHotelEvent $event): ?ContractViolation
    {
        if ($event->schemaVersion !== NormalizedHotelEvent::SCHEMA_VERSION) {
            return new ContractViolation(TerminalReason::UnsupportedSchema, sprintf(
                'Unsupported event schema version %d (expected %d).',
                $event->schemaVersion,
                NormalizedHotelEvent::SCHEMA_VERSION,
            ));
        }

        return null;
    }

    /**
     * The link table constrains supplier_code (8) and supplier_hotel_id (64).
     * Without this check, oversized keys would fail as "value too long" DB
     * errors and retry forever in the failed queue; classified here they are
     * plain terminal data failures with a reason.
     */
    private function supplierIdentityGate(NormalizedHotelEvent $event): ?ContractViolation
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

        return new ContractViolation(TerminalReason::InvalidData, sprintf(
            'Supplier identity exceeds column bounds: %s.',
            implode(', ', $oversized),
        ));
    }
}
