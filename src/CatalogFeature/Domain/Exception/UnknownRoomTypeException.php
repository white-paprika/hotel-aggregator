<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Exception;

/**
 * The supplier-declared vocabulary has no entry for this room type. Terminal:
 * retrying cannot fix agreed data — see TerminalIngestionFailureInterface.
 */
final class UnknownRoomTypeException extends \DomainException implements TerminalIngestionFailureInterface
{
    public function __construct(string $supplierCode, string $roomTypeName)
    {
        parent::__construct(sprintf(
            'Room type "%s" of supplier "%s" is not in the declared vocabulary.',
            $roomTypeName,
            $supplierCode,
        ));
    }
}
