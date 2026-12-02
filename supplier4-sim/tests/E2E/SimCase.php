<?php

declare(strict_types=1);

namespace Supplier4Sim\Tests\E2E;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Supplier4Sim\Db\Connection;
use Supplier4Sim\Fixture\FixtureGenerator;
use Supplier4Sim\Http\Response;
use Supplier4Sim\Kernel;
use Supplier4Sim\State\Store;
use Supplier4Sim\Support\Env;
use Supplier4Sim\Support\FrozenClock;
use Supplier4Sim\Support\PredisRedisStore;
use Supplier4Sim\Tests\Support\Harness;
use Throwable;

abstract class SimCase extends TestCase
{
    protected Harness $h;

    protected function setUp(): void
    {
        $databaseUrl = Env::string('DATABASE_URL');
        if ($databaseUrl === null) {
            self::markTestSkipped('DATABASE_URL is not set; skipping supplier4 end-to-end tests.');
        }
        $redisUrl = Env::string('SUPPLIER4_REDIS_URL');
        if ($redisUrl === null) {
            self::markTestSkipped('SUPPLIER4_REDIS_URL is not set; skipping supplier4 end-to-end tests.');
        }

        try {
            $pdo = Connection::fromUrl($databaseUrl);
        } catch (Throwable $error) {
            self::markTestSkipped('Postgres is unavailable: ' . $error->getMessage());
        }

        try {
            $redis = new PredisRedisStore(new Client($redisUrl));
            $redis->set('s4:ping', '1');
            $redis->del('s4:ping');
        } catch (Throwable $error) {
            self::markTestSkipped('Redis is unavailable: ' . $error->getMessage());
        }

        $this->migrate($pdo);
        $this->clearState($pdo, $redis);

        $clock = new FrozenClock((new DateTimeImmutable('2026-06-01T12:00:00Z'))->getTimestamp());
        $store = new Store();
        $fixtures = new FixtureGenerator($pdo);
        $fixtures->seed(30, 3); // 3 rich hotels (indices 10, 20, 30), ~5-10 MiB each

        $this->h = new Harness(
            Kernel::create($pdo, $store, $clock, 'test-token', $redis),
            $clock,
            $store,
            $fixtures,
        );
    }

    protected function dump(array $query = []): Response
    {
        return $this->h->call('GET', '/dump/hotels.jsonl', ['query' => $query]);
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
        $pdo->exec('TRUNCATE supplier4_hotels');
        foreach ($redis->keys('s4:*') as $key) {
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
