<?php

declare(strict_types=1);

namespace Quebracho\X402;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;

/**
 * An A2aTaskStore over any PSR-6 pool. A record keeps its own deadline, read against the clock: it does not rely
 * on the pool to expire anything. Keys are hashed, so any task id is a legal PSR-6 key.
 */
final class CacheTaskStore implements A2aTaskStore
{
    /** The prefix of every key this store writes. */
    private const string PREFIX = 'x402_a2a_';

    /**
     * @param ClockInterface|\Closure|null $clock Returns the current Unix time; NULL: the system clock
     */
    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        private readonly ClockInterface|\Closure|null $clock = null,
    ) {
    }

    public function get(string $id): ?array
    {
        try {
            $item = $this->pool->getItem(self::key($id));
            $hit = $item->isHit();
            $value = $item->get();
        } catch (\Throwable $e) {
            throw new LedgerUnavailableException('The task store cannot be read.', 0, $e);
        }
        if (!$hit || !is_string($value)) {
            return null;
        }
        try {
            $stored = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // A record that cannot be read is no record: the task is unknown, so nothing is offered or paid for it.
            return null;
        }
        if (!is_array($stored) || !is_int($stored['until'] ?? null) || !is_array($stored['record'] ?? null) || Clock::now($this->clock) > $stored['until']) {
            return null;
        }

        return $stored['record'];
    }

    public function put(string $id, array $record, int $ttl): void
    {
        if ($ttl < 1) {
            throw new \InvalidArgumentException('A task lives at least one second.');
        }
        try {
            $value = json_encode(['until' => Clock::now($this->clock) + $ttl, 'record' => $record], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $item = $this->pool->getItem(self::key($id))->set($value)->expiresAfter($ttl);
            $saved = $this->pool->save($item);
        } catch (\Throwable $e) {
            throw new LedgerUnavailableException('The task store cannot keep the task.', 0, $e);
        }
        if (!$saved) {
            throw new LedgerUnavailableException('The task store cannot keep the task.');
        }
    }

    private static function key(string $id): string
    {
        return self::PREFIX.substr(hash('sha256', $id), 0, 48);
    }
}
