<?php
declare(strict_types=1);

/** CLI-only delivery handler for encrypted password recovery queue jobs. */
final class PasswordRecoveryQueueWorker
{
    public function __construct(
        private readonly PasswordRecoveryQueue $queue,
        private readonly PasswordRecoveryService $recovery
    ) {}

    public function run(int $limit = 50): int
    {
        return $this->queue->run(fn(array $job) => $this->recovery->deliverQueuedRequest($job), $limit);
    }
}
