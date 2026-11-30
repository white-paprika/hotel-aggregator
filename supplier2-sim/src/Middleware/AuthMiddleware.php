<?php

declare(strict_types=1);

namespace Supplier2Sim\Middleware;

use Supplier2Sim\Http\HttpException;
use Supplier2Sim\Http\Request;
use Supplier2Sim\Http\Response;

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
