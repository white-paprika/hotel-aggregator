<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\Shared\Infrastructure\Messenger\PoisonedMessageQuarantine;

final class PoisonedMessageQuarantineTest extends IngestionFunctionalTestCase
{
    public function testRecordsPoisonedBodyDurably(): void
    {
        /** @var PoisonedMessageQuarantine $quarantine */
        $quarantine = static::getContainer()->get(PoisonedMessageQuarantine::class);

        $id = $quarantine->record('garbage-body', '{"k":"v"}', 'type could not be determined', 'abc123hash');

        $row = $this->entityManager->getConnection()->executeQuery(
            'SELECT body, headers, failure_reason, body_hash FROM poisoned_messages WHERE id = :id',
            ['id' => $id],
            ['id' => 'guid'],
        )->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame('garbage-body', $row['body']);
        self::assertSame('{"k":"v"}', $row['headers']);
        self::assertSame('type could not be determined', $row['failure_reason']);
        self::assertSame('abc123hash', $row['body_hash']);
        self::assertSame(1, $this->countRows('poisoned_messages'));
    }
}
