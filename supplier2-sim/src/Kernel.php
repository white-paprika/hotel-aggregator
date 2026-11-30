<?php

declare(strict_types=1);

namespace Supplier2Sim;

use PDO;
use Supplier2Sim\Admin\Reset;
use Supplier2Sim\Admin\Simulate;
use Supplier2Sim\Admin\State;
use Supplier2Sim\Db\BookingRepository;
use Supplier2Sim\Db\Connection;
use Supplier2Sim\Db\HotelRepository;
use Supplier2Sim\Db\WebhookRepository;
use Supplier2Sim\Endpoints\Booking;
use Supplier2Sim\Endpoints\CancelBooking;
use Supplier2Sim\Endpoints\DumpHotelsXml;
use Supplier2Sim\Http\HttpException;
use Supplier2Sim\Http\Request;
use Supplier2Sim\Http\Response;
use Supplier2Sim\Http\Router;
use Supplier2Sim\Middleware\AuthMiddleware;
use Supplier2Sim\Middleware\DeadlineMiddleware;
use Supplier2Sim\Middleware\ErrorMiddleware;
use Supplier2Sim\Middleware\ErrorSimMiddleware;
use Supplier2Sim\Middleware\Middleware;
use Supplier2Sim\Middleware\RateLimitMiddleware;
use Supplier2Sim\State\IdempotencyStore;
use Supplier2Sim\State\RateLimiter;
use Supplier2Sim\State\Store;
use Supplier2Sim\State\WebhookDispatcher;
use Supplier2Sim\Support\Clock;
use Supplier2Sim\Support\Env;
use Supplier2Sim\Support\HttpWebhookClient;
use Supplier2Sim\Support\Logger;
use Supplier2Sim\Support\NullLogger;
use Supplier2Sim\Support\Penalty;
use Supplier2Sim\Support\RedisFactory;
use Supplier2Sim\Support\RedisStore;
use Supplier2Sim\Support\Sleeper;
use Supplier2Sim\Support\StderrLogger;
use Supplier2Sim\Support\SystemClock;
use Supplier2Sim\Support\UsleepSleeper;
use Supplier2Sim\Support\WebhookClient;
use Throwable;

final class Kernel
{
    private Router $router;

    private readonly Clock $clock;

    private readonly WebhookDispatcher $webhooks;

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
        WebhookDispatcher $webhooks,
        IdempotencyStore $idempotency,
    ) {
        $this->clock = $clock;
        $this->webhooks = $webhooks;

        $this->router = new Router();
        $this->router->add('GET', '/dump/hotels.xml', new DumpHotelsXml($hotels, $store, $clock));
        $this->router->add('POST', '/api/booking', new Booking($hotels, $bookings, $store, $clock, $idempotency, $webhooks));
        $this->router->add('DELETE', '/api/booking/{booking_ref}', new CancelBooking($store, $clock, $idempotency, new Penalty(), $webhooks, $bookings));
        $this->router->add('POST', '/admin/simulate', new Simulate($store));
        $this->router->add('GET', '/admin/state', new State($store, $idempotency, $hotels, $webhooks, $bookings));
        $this->router->add('POST', '/admin/reset', new Reset($store, $rates, $bookings, $idempotency, $webhooks));

        $this->pipeline = $this->pipeline($token, $sleeper);
    }

    public static function fromEnvironment(): self
    {
        $databaseUrl = Env::string('DATABASE_URL');
        if ($databaseUrl === null) {
            throw new \RuntimeException('DATABASE_URL is required.');
        }
        $redisUrl = Env::string('SUPPLIER2_REDIS_URL', 'tcp://127.0.0.1:6379') ?? 'tcp://127.0.0.1:6379';

        return self::create(
            Connection::fromUrl($databaseUrl),
            new Store(),
            new SystemClock(),
            Env::string('SUPPLIER2_TOKEN', 'supplier2-dev-token') ?? 'supplier2-dev-token',
            RedisFactory::fromUrl($redisUrl),
            new StderrLogger(),
            null,
            new HttpWebhookClient(),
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
        ?WebhookClient $webhookClient = null,
    ): self {
        $logger ??= new NullLogger();
        $sleeper ??= new UsleepSleeper();

        $hotels = new HotelRepository($pdo);
        $bookings = new BookingRepository($pdo);
        $webhooks = new WebhookDispatcher(
            new WebhookRepository($pdo),
            $bookings,
            $webhookClient ?? new HttpWebhookClient(),
        );

        return new self(
            $hotels,
            $bookings,
            $store,
            $clock,
            new RateLimiter($redis, $clock),
            $token,
            $logger,
            $sleeper,
            $webhooks,
            new IdempotencyStore($redis, $clock),
        );
    }

    public function handle(Request $request): Response
    {
        $this->webhooks->flushDue($this->clock->now());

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
            'supplier_id' => 'supplier2',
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
