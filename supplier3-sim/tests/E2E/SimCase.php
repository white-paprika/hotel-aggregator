<?php

declare(strict_types=1);

namespace Supplier3Sim\Tests\E2E;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Supplier3Sim\Db\Connection;
use Supplier3Sim\Db\HotelRepository;
use Supplier3Sim\Fixture\FixtureGenerator;
use Supplier3Sim\Http\Response;
use Supplier3Sim\Kernel;
use Supplier3Sim\State\Store;
use Supplier3Sim\Support\Env;
use Supplier3Sim\Support\FrozenClock;
use Supplier3Sim\Support\PredisRedisStore;
use Supplier3Sim\Tests\Support\Harness;
use Throwable;

abstract class SimCase extends TestCase
{
    protected Harness $h;

    protected HotelRepository $hotels;

    protected function setUp(): void
    {
        $databaseUrl = Env::string('DATABASE_URL');
        if ($databaseUrl === null) {
            self::markTestSkipped('DATABASE_URL is not set; skipping supplier3 end-to-end tests.');
        }
        $redisUrl = Env::string('SUPPLIER3_REDIS_URL');
        if ($redisUrl === null) {
            self::markTestSkipped('SUPPLIER3_REDIS_URL is not set; skipping supplier3 end-to-end tests.');
        }

        try {
            $pdo = Connection::fromUrl($databaseUrl);
        } catch (Throwable $error) {
            self::markTestSkipped('Postgres is unavailable: ' . $error->getMessage());
        }

        try {
            $redis = new PredisRedisStore(new Client($redisUrl));
            $redis->set('s3:ping', '1');
            $redis->del('s3:ping');
        } catch (Throwable $error) {
            self::markTestSkipped('Redis is unavailable: ' . $error->getMessage());
        }

        $this->migrate($pdo);
        $this->clearState($pdo, $redis);

        $clock = new FrozenClock((new DateTimeImmutable('2026-06-01T12:00:00Z'))->getTimestamp());
        $store = new Store();
        $this->hotels = new HotelRepository($pdo);
        $fixtures = new FixtureGenerator($pdo);
        $fixtures->seed(20, 2);

        $this->h = new Harness(
            Kernel::create($pdo, $store, $clock, 'test-token', $redis),
            $clock,
            $store,
            $fixtures,
        );
    }

    /**
     * @param list<mixed>|null $guests
     */
    protected function book(
        string $roomType = 'Classic Room',
        string $hotelId = 'S3-H-00001',
        int $nights = 4,
        ?string $key = null,
        ?array $guests = null,
    ): Response {
        return $this->h->call('POST', '/api/booking', [
            'headers' => ['Idempotency-Key' => $key ?? bin2hex(random_bytes(8))],
            'json' => [
                'hotel_id' => $hotelId,
                'room_type' => $roomType,
                'nights' => $nights,
                'guests' => $guests ?? [$this->guest()],
            ],
        ]);
    }

    protected function bookingStatus(string $bookingRef): Response
    {
        return $this->h->call('GET', '/api/booking/' . rawurlencode($bookingRef) . '/status');
    }

    protected function cancel(string $bookingRef, ?string $key = null, string $reason = 'client_requested'): Response
    {
        return $this->h->call('POST', '/api/cancellations', [
            'headers' => ['Idempotency-Key' => $key ?? bin2hex(random_bytes(8))],
            'json' => ['booking_ref' => $bookingRef, 'reason' => $reason],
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

    private function clearState(PDO $pdo, PredisRedisStore $redis): void
    {
        $pdo->exec('TRUNCATE supplier3_bookings, supplier3_reservations');
        foreach ($redis->keys('s3:*') as $key) {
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
