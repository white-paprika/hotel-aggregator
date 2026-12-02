<?php

declare(strict_types=1);

namespace Supplier4Sim\Admin;

use Supplier4Sim\Db\HotelRepository;
use Supplier4Sim\Http\Request;
use Supplier4Sim\Http\Response;
use Supplier4Sim\State\Store;

final class State
{
    public function __construct(
        private readonly Store $store,
        private readonly HotelRepository $hotels,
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
            'truncate_dump_after_lines' => $this->store->truncateDumpAfterLines,
            'mutate_dump' => $this->store->mutateDump,
            'counters' => $this->store->counters,
            'hotel_count' => $this->hotels->count(),
        ]);
    }
}
