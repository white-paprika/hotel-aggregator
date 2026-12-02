<?php

declare(strict_types=1);

namespace Supplier4Sim\Middleware;

use Supplier4Sim\Http\Request;
use Supplier4Sim\Http\Response;

interface Middleware
{
    /**
     * @param callable(Request): Response $next
     */
    public function process(Request $request, callable $next): Response;
}
