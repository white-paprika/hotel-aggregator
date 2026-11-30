<?php

declare(strict_types=1);

namespace Supplier1Sim\Middleware;

use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;

interface Middleware
{
    /**
     * @param callable(Request): Response $next
     */
    public function process(Request $request, callable $next): Response;
}
