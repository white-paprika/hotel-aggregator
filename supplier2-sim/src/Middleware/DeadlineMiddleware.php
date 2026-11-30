<?php

declare(strict_types=1);

namespace Supplier2Sim\Middleware;

use Supplier2Sim\Http\HttpException;
use Supplier2Sim\Http\Request;
use Supplier2Sim\Http\Response;

final class DeadlineMiddleware implements Middleware
{
    public function process(Request $request, callable $next): Response
    {
        if ($request->isAdmin()) {
            return $next($request);
        }

        $raw = $request->header('x-deadline-ms');
        if ($raw === null || $raw === '') {
            return $next($request);
        }
        if (!preg_match('/^\d+$/', $raw)) {
            throw new HttpException(400, 'INVALID_REQUEST', 'X-Deadline-Ms must be a non-negative integer');
        }

        $deadlineMs = (int) $raw;
        $started = (float) ($request->attributes['started_at'] ?? microtime(true));
        if ($this->exceeded($started, $deadlineMs)) {
            throw new HttpException(504, 'DEADLINE_EXCEEDED', 'Deadline exceeded');
        }

        $response = $next($request);
        if ($this->exceeded($started, $deadlineMs)) {
            throw new HttpException(504, 'DEADLINE_EXCEEDED', 'Deadline exceeded');
        }

        return $response;
    }

    private function exceeded(float $started, int $deadlineMs): bool
    {
        return ((microtime(true) - $started) * 1000) > $deadlineMs;
    }
}
