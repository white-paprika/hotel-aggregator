<?php

declare(strict_types=1);

namespace App\Gateway\Port;

/**
 * Outbound port: cancels a booking at a supplier. Sibling of
 * {@see SupplierClient}; three async contract shapes are absorbed behind it
 * (Phase 4/5).
 */
interface CancellationClient
{
}
