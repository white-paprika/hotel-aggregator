<?php

declare(strict_types=1);

namespace Supplier3Sim\Middleware;

use Supplier3Sim\Http\Request;
use Supplier3Sim\Http\Response;

interface Middleware
{
    /**
     * @param callable(Request): Response $next
     */
    public function process(Request $request, callable $next): Response;
}
