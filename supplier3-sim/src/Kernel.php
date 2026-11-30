<?php

declare(strict_types=1);

namespace Supplier3Sim;

use PDO;
use Supplier3Sim\Admin\Reset;
use Supplier3Sim\Admin\Simulate;
use Supplier3Sim\Admin\State;
use Supplier3Sim\Db\BookingRepository;
use Supplier3Sim\Db\Connection;
use Supplier3Sim\Db\HotelRepository;
use Supplier3Sim\Endpoints\Booking;
use Supplier3Sim\Endpoints\BookingStatus;
use Supplier3Sim\Endpoints\CancelBooking;
use Supplier3Sim\Endpoints\ScrollHotels;
use Supplier3Sim\Http\HttpException;
use Supplier3Sim\Http\Request;
use Supplier3Sim\Http\Response;
use Supplier3Sim\Http\Router;
use Supplier3Sim\Middleware\AuthMiddleware;
use Supplier3Sim\Middleware\DeadlineMiddleware;
use Supplier3Sim\Middleware\ErrorMiddleware;
use Supplier3Sim\Middleware\ErrorSimMiddleware;
use Supplier3Sim\Middleware\Middleware;
use Supplier3Sim\Middleware\RateLimitMiddleware;
use Supplier3Sim\State\IdempotencyStore;
use Supplier3Sim\State\RateLimiter;
use Supplier3Sim\State\Store;
use Supplier3Sim\Support\Clock;
use Supplier3Sim\Support\Env;
use Supplier3Sim\Support\Logger;
use Supplier3Sim\Support\NullLogger;
use Supplier3Sim\Support\Penalty;
use Supplier3Sim\Support\RedisFactory;
use Supplier3Sim\Support\RedisStore;
use Supplier3Sim\Support\Sleeper;
use Supplier3Sim\Support\StderrLogger;
use Supplier3Sim\Support\SystemClock;
use Supplier3Sim\Support\UsleepSleeper;
use Throwable;

final class Kernel
{
    private Router $router;

    /** @var callable(Request): Response */
    private $pipeline;

    public function __construct(
        HotelRepository $hotels,
        BookingRepository $bookings,
        private readonly Store $store,
        Clock $clock,
        private readonly RateLimiter $rates,
        string $token,
        private readonly Logger $logger,
        Sleeper $sleeper,
        IdempotencyStore $idempotency,
    ) {
        $this->router = new Router();
        $this->router->add('GET', '/api/hotels', new ScrollHotels($hotels, $store));
        $this->router->add('POST', '/api/booking', new Booking($hotels, $bookings, $store, $clock, $idempotency));
        $this->router->add('GET', '/api/booking/{booking_ref}/status', new BookingStatus($store, $clock, $bookings));
        $this->router->add('POST', '/api/cancellations', new CancelBooking($store, $clock, $idempotency, new Penalty(), $bookings));
        $this->router->add('POST', '/admin/simulate', new Simulate($store));
        $this->router->add('GET', '/admin/state', new State($store, $idempotency, $hotels, $bookings));
        $this->router->add('POST', '/admin/reset', new Reset($store, $rates, $bookings, $idempotency));

        $this->pipeline = $this->pipeline($token, $sleeper);
    }

    public static function fromEnvironment(): self
    {
        $databaseUrl = Env::string('DATABASE_URL');
        if ($databaseUrl === null) {
            throw new \RuntimeException('DATABASE_URL is required.');
        }
        $redisUrl = Env::string('SUPPLIER3_REDIS_URL', 'tcp://127.0.0.1:6379') ?? 'tcp://127.0.0.1:6379';

        return self::create(
            Connection::fromUrl($databaseUrl),
            new Store(),
            new SystemClock(),
            Env::string('SUPPLIER3_TOKEN', 'supplier3-dev-token') ?? 'supplier3-dev-token',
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
            new BookingRepository($pdo),
            $store,
            $clock,
            new RateLimiter($redis, $clock),
            $token,
            $logger,
            $sleeper,
            new IdempotencyStore($redis, $clock),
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
            'supplier_id' => 'supplier3',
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
