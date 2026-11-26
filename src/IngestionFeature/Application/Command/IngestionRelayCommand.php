<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application\Command;

use App\IngestionFeature\Infrastructure\Messenger\OutboxRelay;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Resident relay: moves outbox rows to RabbitMQ. One drain = one short
 * transaction (claim FOR UPDATE SKIP LOCKED → publish → mark).
 */
#[AsCommand(
    name: 'ingestion:relay',
    description: 'Relay outbox messages to the RabbitMQ transport.',
)]
final class IngestionRelayCommand extends Command
{
    /**
     * Readiness marker, printed before the relay loop at -v. It exists for two
     * consumers: ops (a visible "relay is up" line in startup logs) and
     * GracefulShutdownTest (Process::waitUntil() waits for it before sending
     * SIGTERM — so the test never signals a process whose handler is not yet
     * registered). Printed AFTER pcntl_signal registration on purpose: seeing
     * it proves SIGTERM handling is live.
     */
    public const STARTED_MARKER = 'Relay started.';

    private const BATCH_SIZE = 50;
    private const IDLE_MICROSECONDS = 1_000_000;

    private bool $shouldStop = false;

    public function __construct(private readonly OutboxRelay $relay)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (\function_exists('pcntl_async_signals') && \function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, fn () => $this->shouldStop = true);
            pcntl_signal(SIGTERM, fn () => $this->shouldStop = true);
        }

        $output->writeln(self::STARTED_MARKER, OutputInterface::VERBOSITY_VERBOSE);

        while (!$this->shouldStop) {
            $published = $this->relay->drain(self::BATCH_SIZE);

            if ($published === 0) {
                usleep(self::IDLE_MICROSECONDS);
            }
        }

        return self::SUCCESS;
    }
}
