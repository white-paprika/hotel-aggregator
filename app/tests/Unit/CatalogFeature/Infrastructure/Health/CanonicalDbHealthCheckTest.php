<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Infrastructure\Health;

use App\CatalogFeature\Infrastructure\Health\CanonicalDbHealthCheck;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class CanonicalDbHealthCheckTest extends TestCase
{
    public function testReportsMetadata(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);

        $check = new CanonicalDbHealthCheck($em);

        self::assertSame(['web', 'worker', 'relay'], $check->roles());
        self::assertTrue($check->isCritical());
    }

    public function testReportsDownWithDetailWhenTheConnectionFails(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willThrowException(new \RuntimeException('connection refused'));

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        $result = (new CanonicalDbHealthCheck($em))->check();

        self::assertFalse($result->healthy);
        self::assertSame('db', $result->name);
        self::assertStringContainsString('connection refused', $result->detail ?? '');
    }
}
