<?php

declare(strict_types=1);

namespace Supplier1Sim\Tests\E2E;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Supplier1Sim\Db\Connection;
use Supplier1Sim\Fixture\FixtureGenerator;
use Supplier1Sim\Http\Response;
use Supplier1Sim\Kernel;
use Supplier1Sim\State\Store;
use Supplier1Sim\Support\Env;
use Supplier1Sim\Support\FrozenClock;
use Supplier1Sim\Support\PredisRedisStore;
use Supplier1Sim\Tests\Support\Harness;
use Throwable;

abstract class SimCase extends TestCase
{
    protected Harness $h;

    protected function setUp(): void
    {
        $databaseUrl = Env::string('DATABASE_URL');
        if ($databaseUrl === null) {
            self::markTestSkipped('DATABASE_URL is not set; skipping supplier1 end-to-end tests.');
        }
        $redisUrl = Env::string('SUPPLIER1_REDIS_URL');
        if ($redisUrl === null) {
            self::markTestSkipped('SUPPLIER1_REDIS_URL is not set; skipping supplier1 end-to-end tests.');
        }

        try {
            $pdo = Connection::fromUrl($databaseUrl);
        } catch (Throwable $error) {
            self::markTestSkipped('Postgres is unavailable: ' . $error->getMessage());
        }

        try {
            $redis = new PredisRedisStore(new Client($redisUrl));
            $redis->set('s1:ping', '1');
            $redis->del('s1:ping');
        } catch (Throwable $error) {
            self::markTestSkipped('Redis is unavailable: ' . $error->getMessage());
        }

        $this->migrate($pdo);
        $this->clearState($pdo, $redis);

        $clock = new FrozenClock((new DateTimeImmutable('2026-06-01T12:00:00Z'))->getTimestamp());
        $store = new Store();
        $fixtures = new FixtureGenerator($pdo);
        $fixtures->seed(20, 3);

        $this->h = new Harness(
            Kernel::create($pdo, $store, $clock, 'test-token', $redis),
            $clock,
            $store,
            $fixtures,
        );
    }

    protected function offers(int $guests = 1, string $hotelId = 'S1-H-000001'): Response
    {
        return $this->h->call('POST', '/api/offers', [
            'json' => [
                'hotel_id' => $hotelId,
                'check_in' => '2026-12-01',
                'check_out' => '2026-12-05',
                'guests' => $guests,
            ],
        ]);
    }

    /**
     * @param list<array{first_name: string, last_name: string, passport: string}>|null $guests
     */
    protected function book(string $offerId, ?string $key = null, ?array $guests = null): Response
    {
        return $this->h->call('POST', '/api/bookings', [
            'headers' => ['Idempotency-Key' => $key ?? bin2hex(random_bytes(8))],
            'json' => [
                'offer_id' => $offerId,
                'guests' => $guests ?? [$this->guest()],
            ],
        ]);
    }

    protected function cancel(string $bookingRef, ?string $key = null, string $reason = 'client_requested'): Response
    {
        return $this->h->call('POST', '/api/bookings/' . rawurlencode($bookingRef) . '/cancel', [
            'headers' => ['Idempotency-Key' => $key ?? bin2hex(random_bytes(8))],
            'json' => ['reason' => $reason],
        ]);
    }

    /**
     * @return array{first_name: string, last_name: string, passport: string}
     */
    protected function guest(string $first = 'Ada'): array
    {
        return [
            'first_name' => $first,
            'last_name' => 'Lovelace',
            'passport' => 'P123456',
        ];
    }

    protected function assertError(Response $response, int $status, string $code): void
    {
        $json = $response->decoded();
        self::assertSame($status, $response->status, $response->body());
        self::assertSame($code, $json['code'] ?? null, $response->body());
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function ndjson(Response $response): array
    {
        $body = $response->body();
        if ($body === '') {
            return [];
        }

        $rows = [];
        foreach (explode("\n", rtrim($body, "\n")) as $line) {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            $rows[] = $decoded;
        }

        return $rows;
    }

    private function clearState(PDO $pdo, PredisRedisStore $redis): void
    {
        $pdo->exec('TRUNCATE supplier1_bookings, supplier1_reservations');
        foreach ($redis->keys('s1:*') as $key) {
            $redis->del($key);
        }
    }

    private function migrate(PDO $pdo): void
    {
        $schema = file_get_contents(dirname(__DIR__, 2) . '/db/schema.sql');
        self::assertNotFalse($schema);
        $parts = preg_split('/;\s*(?:\R|$)/', $schema) ?: [];
        foreach ($parts as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $pdo->exec($statement);
            }
        }
    }
}
