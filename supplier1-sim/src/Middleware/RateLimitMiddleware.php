<?php

declare(strict_types=1);

namespace Supplier1Sim\Middleware;

use Supplier1Sim\Http\HttpException;
use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;
use Supplier1Sim\State\RateLimiter;

final class RateLimitMiddleware implements Middleware
{
    public function __construct(private readonly RateLimiter $limiter)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        if ($request->isAdmin()) {
            return $next($request);
        }

        $bucket = $this->bucket($request);
        if ($bucket === null) {
            return $next($request);
        }

        $retryAfter = $this->limiter->consume($this->token($request), $bucket);
        if ($retryAfter !== null) {
            throw new HttpException(
                429,
                'RATE_LIMITED',
                'Rate limit exceeded',
                [],
                ['Retry-After' => (string) $retryAfter],
            );
        }

        return $next($request);
    }

    private function bucket(Request $request): ?string
    {
        if ($request->method === 'GET' && $request->path === '/dump/hotels.jsonl') {
            return 'dump';
        }
        if ($request->method === 'POST' && $request->path === '/api/offers') {
            return 'offers';
        }
        if ($request->method === 'POST' && $request->path === '/api/bookings') {
            return 'bookings';
        }
        if ($request->method === 'POST' && preg_match('#^/api/bookings/[^/]+/cancel$#', $request->path)) {
            return 'cancel';
        }

        return null;
    }

    private function token(Request $request): string
    {
        $header = $request->header('authorization') ?? '';
        if (preg_match('/^Bearer\s+(\S+)/i', $header, $matches)) {
            return $matches[1];
        }

        return 'anonymous';
    }
}
