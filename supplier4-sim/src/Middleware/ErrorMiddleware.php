<?php

declare(strict_types=1);

namespace Supplier4Sim\Middleware;

use Supplier4Sim\Http\HttpException;
use Supplier4Sim\Http\Request;
use Supplier4Sim\Http\Response;
use Supplier4Sim\Support\Env;
use Throwable;

final class ErrorMiddleware implements Middleware
{
    public function process(Request $request, callable $next): Response
    {
        try {
            return $next($request);
        } catch (HttpException $error) {
            return $error->toResponse();
        } catch (Throwable $error) {
            $debug = Env::string('SUPPLIER1_DEBUG');
            $message = ($debug === '1' || $debug === 'true') ? $error->getMessage() : 'Internal error';

            return Response::error(500, 'INTERNAL_ERROR', $message);
        }
    }
}
