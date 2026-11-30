<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\IngestionFeature\Application\Command\IngestionRelayCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The relay is OUR long-running command, so its graceful SIGTERM handling is
 * our contract, not vendor's: a future refactor of the loop (swallowed
 * exceptions, busy wait, removed handlers) must fail here. The test waits for
 * the readiness marker — printed AFTER the signal handlers are registered —
 * before signaling, so the signal can only arrive in the handled state.
 *
 * (The consumer's handling is Symfony vendor code and intentionally NOT
 * re-tested here; our part there is the pcntl build-time guard in the
 * Dockerfile + the container-level exec/PID-1 wiring.)
 */
final class GracefulShutdownTest extends TestCase
{
    public function testRelayStopsGracefullyOnSigterm(): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markSkipped('pcntl/posix not available in this test runtime');
        }

        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__, 3) . '/bin/console',
            'ingestion:relay',
            '-vv',
            '--no-interaction',
            '--env=test',
        ]);

        try {
            $process->start();

            // readiness: the marker is written only after the SIGTERM handler
            // is registered, so once it appears a signal is handled gracefully
            $ready = $process->waitUntil(
                fn (string $type, string $buffer): bool => str_contains($buffer, IngestionRelayCommand::STARTED_MARKER),
            );

            self::assertTrue($ready, 'the relay never reached its readiness marker');

            $process->signal(SIGTERM);
            $process->wait();

            // exit 0 = the handler ran and the loop ended by cooperation;
            // 143 would mean SIGTERM's default action killed it ungracefully
            self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        } finally {
            if ($process->isRunning()) {
                $process->stop(0.1);
            }
        }
    }
}
