<?php

declare(strict_types=1);

namespace Supplier1Sim;

use PDO;
use Supplier1Sim\Admin\Reset;
use Supplier1Sim\Admin\Simulate;
use Supplier1Sim\Admin\State;
use Supplier1Sim\Db\BookingRepository;
use Supplier1Sim\Db\Connection;
use Supplier1Sim\Db\HotelRepository;
use Supplier1Sim\Endpoints\Bookings;
use Supplier1Sim\Endpoints\CancelBooking;
use Supplier1Sim\Endpoints\DumpHotelsJsonl;
use Supplier1Sim\Endpoints\Offers;
use Supplier1Sim\Endpoints\ScrollHotel;
use Supplier1Sim\Http\HttpException;
use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;
use Supplier1Sim\Http\Router;
use Supplier1Sim\Middleware\AuthMiddleware;
use Supplier1Sim\Middleware\DeadlineMiddleware;
use Supplier1Sim\Middleware\ErrorMiddleware;
use Supplier1Sim\Middleware\ErrorSimMiddleware;
use Supplier1Sim\Middleware\Middleware;
use Supplier1Sim\Middleware\RateLimitMiddleware;
use Supplier1Sim\State\IdempotencyStore;
use Supplier1Sim\State\OfferStore;
use Supplier1Sim\State\RateLimiter;
use Supplier1Sim\State\Store;
use Supplier1Sim\Support\Clock;
use Supplier1Sim\Support\Env;
use Supplier1Sim\Support\Logger;
use Supplier1Sim\Support\NullLogger;
use Supplier1Sim\Support\Penalty;
use Supplier1Sim\Support\RedisFactory;
use Supplier1Sim\Support\RedisStore;
use Supplier1Sim\Support\Sleeper;
use Supplier1Sim\Support\StderrLogger;
use Supplier1Sim\Support\SystemClock;
use Supplier1Sim\Support\UsleepSleeper;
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
        OfferStore $offers,
        IdempotencyStore $idempotency,
    ) {
        $this->router = new Router();
        $this->router->add('GET', '/dump/hotels.jsonl', new DumpHotelsJsonl($hotels, $store, $clock));
        $this->router->add('POST', '/api/offers', new Offers($hotels, $bookings, $store, $clock, $offers));
        $this->router->add('POST', '/api/bookings', new Bookings($store, $clock, $offers, $idempotency, $bookings));
        $this->router->add('POST', '/api/bookings/{booking_ref}/cancel', new CancelBooking($store, $clock, $idempotency, new Penalty(), $bookings));
        $this->router->add('GET', '/api/hotels/{supplier_hotel_id}', new ScrollHotel($hotels));
        $this->router->add('POST', '/admin/simulate', new Simulate($store));
        $this->router->add('GET', '/admin/state', new State($store, $offers, $idempotency, $bookings));
        $this->router->add('POST', '/admin/reset', new Reset($store, $rates, $bookings, $offers, $idempotency));

        $this->pipeline = $this->pipeline($token, $sleeper);
    }

    public static function fromEnvironment(): self
    {
        $databaseUrl = Env::string('DATABASE_URL');
        if ($databaseUrl === null) {
            throw new \RuntimeException('DATABASE_URL is required.');
        }
        $redisUrl = Env::string('SUPPLIER1_REDIS_URL', 'tcp://127.0.0.1:6379') ?? 'tcp://127.0.0.1:6379';

        return self::create(
            Connection::fromUrl($databaseUrl),
            new Store(),
            new SystemClock(),
            Env::string('SUPPLIER1_TOKEN', 'supplier1-dev-token') ?? 'supplier1-dev-token',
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
            new OfferStore($redis, $clock),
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
            'supplier_id' => 'supplier1',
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
