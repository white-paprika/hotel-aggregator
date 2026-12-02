<?php

declare(strict_types=1);

namespace Supplier4Sim\Admin;

use Supplier4Sim\Http\Request;
use Supplier4Sim\Http\Response;
use Supplier4Sim\State\RateLimiter;
use Supplier4Sim\State\Store;

final class Reset
{
    public function __construct(
        private readonly Store $store,
        private readonly RateLimiter $limiter,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $this->store->resetRuntime();
        $this->limiter->reset();

        return Response::json(200, ['ok' => true]);
    }
}
