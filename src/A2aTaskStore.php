<?php

declare(strict_types=1);

namespace Quebracho\X402;

/**
 * Where an A2A server keeps its tasks: one record per task id, `['task' => canonical task]` and, for a task that
 * is for sale, `'x402'` (what the seller offered, the buyer's original message). The record is the seller's own:
 * a caller never gets the `x402` part back.
 */
interface A2aTaskStore
{
    /**
     * @return ?array<string, mixed> the record, or NULL when there is none (or it expired)
     *
     * @throws LedgerUnavailableException when the store cannot be read
     */
    public function get(string $id): ?array;

    /**
     * Replaces the record and renews its deadline.
     *
     * @param array<string, mixed> $record
     * @param int                  $ttl    seconds the record lives, at least 1
     *
     * @throws LedgerUnavailableException when the store cannot keep it: a task that was not kept is not offered
     * @throws \InvalidArgumentException  for a $ttl under 1
     */
    public function put(string $id, array $record, int $ttl): void;
}
