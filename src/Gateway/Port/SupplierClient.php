<?php

declare(strict_types=1);

namespace App\Gateway\Port;

/**
 * Outbound port: books a room at a supplier. The gateway is folded into the
 * aggregator as this in-process seam; per-supplier adapters implement it in
 * Phase 4, so it can be extracted later without touching the domain.
 */
interface SupplierClient
{
}
