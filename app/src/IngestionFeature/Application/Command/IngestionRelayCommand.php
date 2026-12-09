<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application\Command;

use App\IngestionFeature\Infrastructure\Messenger\Outbox\OutboxRelay;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Resident relay: moves outbox rows to RabbitMQ. One drain = short claim
 * transaction → publishes outside any transaction (lease renewed mid-batch) →
 * short mark transaction. Batch size, lease and renewal parameters come from
 * env (RELAY_*).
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

    private const IDLE_MICROSECONDS = 1_000_000;

    /**
     * The worst-case claim footprint (batch × payload) must stay below 75%
     * of the PHP memory tripwire (256 MiB in the image): the claim
     * materializes every payload at once and the recycle check only runs
     * BETWEEN drains, so an over-budget batch cannot be interrupted by it.
     */
    private const MAX_CLAIM_BYTES = 192 * 1024 * 1024;

    private bool $shouldStop = false;

    public function __construct(
        private readonly OutboxRelay $relay,
        private readonly int $batchSize,
        private readonly int $claimExpirySeconds,
        private readonly float $renewalIntervalSeconds,
        private readonly int $connectTimeoutSeconds,
        private readonly int $writeTimeoutSeconds,
        private readonly int $maxMemoryBytes,
        private readonly int $maxPayloadBytes,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // pcntl is guaranteed by the image (build-time guard in the Dockerfile):
        // signal handling is not optional, so there is no function_exists check
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, fn () => $this->shouldStop = true);
        pcntl_signal(SIGTERM, fn () => $this->shouldStop = true);

        $this->guardLeaseInvariant($output);
        $this->guardMemoryInvariant($output);

        $output->writeln(self::STARTED_MARKER, OutputInterface::VERBOSITY_VERBOSE);

        while (!$this->shouldStop) {
            $result = $this->relay->drain($this->batchSize, fn (): bool => $this->shouldStop);

            if ($result->isEmpty()) {
                usleep(self::IDLE_MICROSECONDS);
            }

            // long-lived PHP processes leak slowly; recycle BEFORE the ini
            // memory_limit turns a leak into a crash — exit 0 lets the restart
            // policy bring a fresh relay up gracefully
            if ($this->reachedMemoryLimit()) {
                $output->writeln('<info>Relay memory limit reached; exiting for recycle.</info>');

                return self::SUCCESS;
            }
        }

        return self::SUCCESS;
    }

    private function reachedMemoryLimit(): bool
    {
        return memory_get_usage(true) > $this->maxMemoryBytes;
    }

    /**
     * The lease gap must stay below the claim expiry: a row's claimed_at ages
     * by at most renewal_interval + one slow send between renewals. If the
     * config violates it, a row could expire while still being published —
     * another relay would re-claim and double-send (absorbed by the inbox, but
     * still a config bug worth making visible).
     *
     * The per-send worst case is connect_timeout + write_timeout of the AMQP
     * transport — injected from MESSENGER_CONNECT_TIMEOUT /
     * MESSENGER_WRITE_TIMEOUT, the SAME env vars the compose DSNs interpolate,
     * so this guard can never drift from the real transport config.
     */
    private function guardLeaseInvariant(OutputInterface $output): void
    {
        $sendWorstCaseSeconds = $this->connectTimeoutSeconds + $this->writeTimeoutSeconds;
        $worstGap = (int) ceil($this->renewalIntervalSeconds) + $sendWorstCaseSeconds;

        if ($worstGap >= $this->claimExpirySeconds) {
            $output->writeln(sprintf(
                '<error>Lease invariant violated: renewal_interval (%ds) + send worst case (%ds) >= claim_expiry (%ds). A lease can expire mid-batch.</error>',
                (int) $this->renewalIntervalSeconds,
                $sendWorstCaseSeconds,
                $this->claimExpirySeconds,
            ));
        }
    }

    /**
     * The claim footprint must stay below the claim budget: the claim
     * materializes every payload at once (fetchAllAssociative) and the
     * recycle check only runs BETWEEN drains — a worst-case batch must fit
     * memory by construction, not by luck. The SAME env vars feed the
     * payload decoder's guard, so this check can never drift from the real
     * per-row limit.
     */
    private function guardMemoryInvariant(OutputInterface $output): void
    {
        $worstClaim = $this->batchSize * $this->maxPayloadBytes;

        if ($worstClaim > self::MAX_CLAIM_BYTES) {
            $output->writeln(sprintf(
                '<error>Relay memory invariant violated: batch_size (%d) x max_payload_bytes (%d) = %d bytes exceeds the %d-byte claim budget. A worst-case claim can trip the PHP memory limit mid-drain.</error>',
                $this->batchSize,
                $this->maxPayloadBytes,
                $worstClaim,
                self::MAX_CLAIM_BYTES,
            ));
        }
    }
}
