<?php

declare(strict_types=1);

namespace Supplier2Sim\Middleware;

use Supplier2Sim\Http\Request;
use Supplier2Sim\Http\Response;

interface Middleware
{
    /**
     * @param callable(Request): Response $next
     */
    public function process(Request $request, callable $next): Response;
}
