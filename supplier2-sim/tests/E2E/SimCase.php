<?php

declare(strict_types=1);

namespace Supplier2Sim\Tests\E2E;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Supplier2Sim\Db\Connection;
use Supplier2Sim\Db\HotelRepository;
use Supplier2Sim\Fixture\FixtureGenerator;
use Supplier2Sim\Http\Response;
use Supplier2Sim\Kernel;
use Supplier2Sim\State\Store;
use Supplier2Sim\Support\Env;
use Supplier2Sim\Support\FrozenClock;
use Supplier2Sim\Support\PredisRedisStore;
use Supplier2Sim\Tests\Support\Harness;
use Supplier2Sim\Tests\Support\RecordingWebhookClient;
use Throwable;

abstract class SimCase extends TestCase
{
    protected Harness $h;

    protected HotelRepository $hotels;

    protected RecordingWebhookClient $webhooks;

    protected function setUp(): void
    {
        $databaseUrl = Env::string('DATABASE_URL');
        if ($databaseUrl === null) {
            self::markTestSkipped('DATABASE_URL is not set; skipping supplier2 end-to-end tests.');
        }
        $redisUrl = Env::string('SUPPLIER2_REDIS_URL');
        if ($redisUrl === null) {
            self::markTestSkipped('SUPPLIER2_REDIS_URL is not set; skipping supplier2 end-to-end tests.');
        }

        try {
            $pdo = Connection::fromUrl($databaseUrl);
        } catch (Throwable $error) {
            self::markTestSkipped('Postgres is unavailable: ' . $error->getMessage());
        }

        try {
            $redis = new PredisRedisStore(new Client($redisUrl));
            $redis->set('s2:ping', '1');
            $redis->del('s2:ping');
        } catch (Throwable $error) {
            self::markTestSkipped('Redis is unavailable: ' . $error->getMessage());
        }

        $this->migrate($pdo);
        $this->clearState($pdo, $redis);

        $clock = new FrozenClock((new DateTimeImmutable('2026-06-01T12:00:00Z'))->getTimestamp());
        $store = new Store();
        $this->hotels = new HotelRepository($pdo);
        $fixtures = new FixtureGenerator($pdo);
        $fixtures->seed(20, 2, '2026-06-01T12:00:00Z');
        $this->webhooks = new RecordingWebhookClient();

        $this->h = new Harness(
            Kernel::create($pdo, $store, $clock, 'test-token', $redis, null, null, $this->webhooks),
            $clock,
            $store,
            $fixtures,
        );
    }

    /**
     * Any subsequent request to the sim triggers the lazy webhook flush.
     */
    protected function flushWebhooks(): void
    {
        $this->h->call('GET', '/admin/state', ['auth' => false]);
    }

    /**
     * @param list<mixed>|null $guests
     */
    protected function book(
        string $roomType = 'Standard Twin',
        string $hotelId = 'S2-H-00001',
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
                'callback_url' => 'http://aggregator.test/internal/suppliers/supplier2/booking-status',
            ],
        ]);
    }

    protected function cancel(string $bookingRef, ?string $key = null, string $reason = 'client_requested'): Response
    {
        return $this->h->call('DELETE', '/api/booking/' . rawurlencode($bookingRef), [
            'headers' => ['Idempotency-Key' => $key ?? bin2hex(random_bytes(8))],
            'query' => [
                'reason' => $reason,
                'callback_url' => 'http://aggregator.test/internal/suppliers/supplier2/booking-status',
            ],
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

    protected function generatedAtFromXml(string $xml): string
    {
        preg_match('/<hotels generated_at="([^"]*)"/', $xml, $matches);
        self::assertArrayHasKey(1, $matches, 'XML is missing the hotels generated_at attribute');

        return $matches[1];
    }

    protected function typePriceFromXml(string $xml, string $hotelId, string $roomType): string
    {
        $doc = simplexml_load_string($xml);
        self::assertNotFalse($doc);
        $hotels = $doc->xpath("//hotel[@id='{$hotelId}']");
        self::assertCount(1, $hotels, "hotel {$hotelId} not found in dump");
        $rooms = $hotels[0]->xpath("rooms/room[type='{$roomType}']");
        self::assertCount(1, $rooms, "room type {$roomType} not found in dump");

        return (string) $rooms[0]->price_per_night;
    }

    private function clearState(PDO $pdo, PredisRedisStore $redis): void
    {
        $pdo->exec('TRUNCATE supplier2_bookings, supplier2_reservations, supplier2_webhooks');
        foreach ($redis->keys('s2:*') as $key) {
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
