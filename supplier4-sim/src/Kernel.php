<?php

declare(strict_types=1);

namespace Supplier4Sim;

use PDO;
use Supplier4Sim\Admin\Reset;
use Supplier4Sim\Admin\Simulate;
use Supplier4Sim\Admin\State;
use Supplier4Sim\Db\Connection;
use Supplier4Sim\Db\HotelRepository;
use Supplier4Sim\Endpoints\DumpHotelsJsonl;
use Supplier4Sim\Http\HttpException;
use Supplier4Sim\Http\Request;
use Supplier4Sim\Http\Response;
use Supplier4Sim\Http\Router;
use Supplier4Sim\Middleware\AuthMiddleware;
use Supplier4Sim\Middleware\DeadlineMiddleware;
use Supplier4Sim\Middleware\ErrorMiddleware;
use Supplier4Sim\Middleware\ErrorSimMiddleware;
use Supplier4Sim\Middleware\Middleware;
use Supplier4Sim\Middleware\RateLimitMiddleware;
use Supplier4Sim\State\RateLimiter;
use Supplier4Sim\State\Store;
use Supplier4Sim\Support\Clock;
use Supplier4Sim\Support\Env;
use Supplier4Sim\Support\Logger;
use Supplier4Sim\Support\NullLogger;
use Supplier4Sim\Support\RedisFactory;
use Supplier4Sim\Support\RedisStore;
use Supplier4Sim\Support\Sleeper;
use Supplier4Sim\Support\StderrLogger;
use Supplier4Sim\Support\SystemClock;
use Supplier4Sim\Support\UsleepSleeper;
use Throwable;

/**
 * S4 is ingestion-only for Phase B: the jsonl dump, the failure-injection
 * admin, and nothing else. Booking/offers endpoints are a documented
 * follow-up (see docs/raw-payload-policy-and-tiering-plan.md).
 */
final class Kernel
{
    private Router $router;

    /** @var callable(Request): Response */
    private $pipeline;

    public function __construct(
        HotelRepository $hotels,
        private readonly Store $store,
        Clock $clock,
        private readonly RateLimiter $rates,
        string $token,
        private readonly Logger $logger,
        Sleeper $sleeper,
    ) {
        $this->router = new Router();
        $this->router->add('GET', '/dump/hotels.jsonl', new DumpHotelsJsonl($hotels, $store, $clock));
        $this->router->add('POST', '/admin/simulate', new Simulate($store));
        $this->router->add('GET', '/admin/state', new State($store, $hotels));
        $this->router->add('POST', '/admin/reset', new Reset($store, $rates));

        $this->pipeline = $this->pipeline($token, $sleeper);
    }

    public static function fromEnvironment(): self
    {
        $databaseUrl = Env::string('DATABASE_URL');
        if ($databaseUrl === null) {
            throw new \RuntimeException('DATABASE_URL is required.');
        }
        $redisUrl = Env::string('SUPPLIER4_REDIS_URL', 'tcp://127.0.0.1:6379') ?? 'tcp://127.0.0.1:6379';

        return self::create(
            Connection::fromUrl($databaseUrl),
            new Store(),
            new SystemClock(),
            Env::string('SUPPLIER4_TOKEN', 'supplier4-dev-token') ?? 'supplier4-dev-token',
            RedisFactory::fromUrl($redisUrl),
            new StderrLogger(),
        );
    }

    public static function create(
        PDO $pdo,
        Store $store,
        Clock $clock,
        string $token,
        RedisStore $redis,
        ?Logger $logger = null,
        ?Sleeper $sleeper = null,
    ): self {
        $logger ??= new NullLogger();
        $sleeper ??= new UsleepSleeper();

        return new self(
            new HotelRepository($pdo),
            $store,
            $clock,
            new RateLimiter($redis, $clock),
            $token,
            $logger,
            $sleeper,
        );
    }

    public function handle(Request $request): Response
    {
        $requestId = $this->requestId($request);
        $match = $this->router->match($request->method, $request->path);
        $request->attributes['request_id'] = $requestId;
        $request->attributes['started_at'] = microtime(true);
        $request->attributes['route'] = $match;
        $request->attributes['route_pattern'] = $match['pattern'] ?? $request->path;

        $response = ($this->pipeline)($request);
        $response->headers['X-Request-Id'] = $requestId;

        $this->logger->log([
            'request_id' => $requestId,
            'endpoint' => $request->method . ' ' . $request->attributes['route_pattern'],
            'supplier_id' => 'supplier4',
            'outcome' => $this->outcome($response),
        ]);

        return $response;
    }

    /**
     * @return callable(Request): Response
     */
    private function pipeline(string $token, Sleeper $sleeper): callable
    {
        $handler = function (Request $request): Response {
            $route = $request->attributes['route'];
            if (!is_array($route)) {
                throw new HttpException(404, 'NOT_FOUND', 'Not found');
            }

            return ($route['handler'])($request, $route['params']);
        };

        /** @var list<Middleware> $middlewares */
        $middlewares = [
            new ErrorMiddleware(),
            new AuthMiddleware($token),
            new ErrorSimMiddleware($this->store, $sleeper),
            new DeadlineMiddleware(),
            new RateLimitMiddleware($this->rates),
        ];

        $next = $handler;
        foreach (array_reverse($middlewares) as $middleware) {
            $next = static function (Request $request) use ($middleware, $next): Response {
                return $middleware->process($request, $next);
            };
        }

        return $next;
    }

    private function requestId(Request $request): string
    {
        $incoming = $request->header('x-request-id');
        if ($incoming !== null && preg_match('/^[A-Za-z0-9._-]{1,128}$/', $incoming) === 1) {
            return $incoming;
        }

        return bin2hex(random_bytes(8));
    }

    private function outcome(Response $response): string
    {
        if ($response->status < 400) {
            return 'ok';
        }

        try {
            $decoded = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return 'error';
        }

        if (!is_array($decoded) || !isset($decoded['code'])) {
            return 'error';
        }

        return (string) $decoded['code'];
    }
}
