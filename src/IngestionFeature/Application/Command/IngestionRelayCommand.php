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

        while (!$this->shouldStop) {
            $published = $this->relay->drain(self::BATCH_SIZE);

            if ($published === 0) {
                usleep(self::IDLE_MICROSECONDS);
            }
        }

        return self::SUCCESS;
    }
}
