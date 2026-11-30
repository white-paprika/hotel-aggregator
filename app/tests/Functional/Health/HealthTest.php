<?php

declare(strict_types=1);

namespace App\Tests\Functional\Health;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HealthTest extends WebTestCase
{
    public function testHealthReturnsOkAgainstARealDatabase(): void
    {
        $client = static::createClient();
        $client->request('GET', '/health');

        self::assertResponseIsSuccessful();
        self::assertResponseStatusCodeSame(200);
        self::assertJsonStringEqualsJsonString(
            '{"status":"ok","checks":[{"name":"db","status":"ok","detail":null}]}',
            $client->getResponse()->getContent(),
        );
    }

    public function testUnknownRouteReturnsJsonProblem(): void
    {
        $client = static::createClient();
        $client->request('GET', '/does-not-exist');

        self::assertResponseStatusCodeSame(404);

        $body = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('about:blank', $body['type']);
        self::assertSame('Not Found', $body['title']);
        self::assertSame(404, $body['status']);
    }
}
