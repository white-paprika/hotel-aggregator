<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Messenger;

use App\Shared\Infrastructure\Messenger\PoisonMessage;
use App\Shared\Infrastructure\Messenger\PoisonTolerantSerializer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

final class PoisonTolerantSerializerTest extends TestCase
{
    public function testSubstitutesPoisonMessageInsteadOfThrowing(): void
    {
        $inner = new class implements SerializerInterface {
            public function decode(array $encodedEnvelope): Envelope
            {
                throw new MessageDecodingFailedException('type could not be determined');
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => ''];
            }
        };

        $serializer = new PoisonTolerantSerializer($inner, new NullLogger());

        $envelope = $serializer->decode(['body' => 'garbage', 'headers' => []]);

        $message = $envelope->getMessage();
        self::assertInstanceOf(PoisonMessage::class, $message);
        self::assertSame(16, strlen($message->bodyHash));
    }

    public function testPassesThroughValidMessages(): void
    {
        $validEnvelope = new Envelope(new \stdClass());

        $inner = new class($validEnvelope) implements SerializerInterface {
            public function __construct(private readonly Envelope $envelope)
            {
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                return $this->envelope;
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'ok'];
            }
        };

        $serializer = new PoisonTolerantSerializer($inner, new NullLogger());

        self::assertSame($validEnvelope, $serializer->decode(['body' => 'ok']));
        self::assertSame(['body' => 'ok'], $serializer->encode($validEnvelope));
    }
}
