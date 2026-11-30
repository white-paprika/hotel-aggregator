<?php

declare(strict_types=1);

namespace Supplier3Sim\Middleware;

use Supplier3Sim\Http\HttpException;
use Supplier3Sim\Http\Request;
use Supplier3Sim\Http\Response;
use Supplier3Sim\State\Store;
use Supplier3Sim\Support\Sleeper;

final class ErrorSimMiddleware implements Middleware
{
    public function __construct(
        private readonly Store $store,
        private readonly Sleeper $sleeper,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        if ($request->isAdmin()) {
            return $next($request);
        }

        if ($this->store->mode === 'down') {
            throw new HttpException(503, 'SUPPLIER_DOWN', 'Supplier is down');
        }

        if ($this->store->mode === 'slow') {
            $this->sleeper->sleepMs($this->store->latencyMs);
        }

        if ($this->failedRoll()) {
            throw new HttpException(500, 'INTERNAL_ERROR', 'Internal error');
        }

        return $next($request);
    }

    private function failedRoll(): bool
    {
        $rate = $this->store->errorRate;
        if ($rate <= 0) {
            return false;
        }
        if ($rate >= 1) {
            return true;
        }

        return (random_int(0, 1_000_000) / 1_000_000) < $rate;
    }
}
