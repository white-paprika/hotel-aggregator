<?php

declare(strict_types=1);

namespace Supplier1Sim\Middleware;

use Supplier1Sim\Http\HttpException;
use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;

final class AuthMiddleware implements Middleware
{
    public function __construct(private readonly string $token)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        if ($request->isAdmin()) {
            return $next($request);
        }

        $header = $request->header('authorization') ?? '';
        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $matches) || !hash_equals($this->token, $matches[1])) {
            throw new HttpException(401, 'UNAUTHORIZED', 'Unauthorized');
        }

        return $next($request);
    }
}
