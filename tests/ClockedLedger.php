<?php

declare(strict_types=1);

namespace Quebracho\X402\Tests;

use Quebracho\X402\PaymentLedger;

/**
 * A PaymentLedger in memory whose TTLs run on the test's clock, so a test can let a claim or a state expire.
 */
final class ClockedLedger implements PaymentLedger
{
    /** @var array<string, array{0: array<string, mixed>|true, 1: int}> key => value, expiry (Unix time) */
    private array $items = [];
    /** @var array<string, array{0: array<string, mixed>, 1: int}> */
    private array $open = [];

    /** @param \Closure(): int $now */
    public function __construct(private readonly \Closure $now)
    {
    }

    private function live(string $key): bool
    {
        if (isset($this->items[$key]) && $this->items[$key][1] < ($this->now)()) {
            unset($this->items[$key]);
        }

        return isset($this->items[$key]);
    }

    public function claim(string $key, int $ttl): bool
    {
        if ($this->live($key)) {
            return false;
        }
        $this->items[$key] = [true, ($this->now)() + $ttl];

        return true;
    }

    public function get(string $key): ?array
    {
        return $this->live($key) && \is_array($this->items[$key][0]) ? $this->items[$key][0] : null;
    }

    public function put(string $key, array $state, int $ttl): void
    {
        $this->items[$key] = [$state, ($this->now)() + $ttl];
    }

    public function release(string $key): void
    {
        unset($this->items[$key]);
    }

    public function open(string $key, array $ref, int $ttl): void
    {
        $this->open[$key] = [$ref, ($this->now)() + $ttl];
    }

    public function openKeys(int $limit): array
    {
        $live = array_filter($this->open, fn (array $entry): bool => $entry[1] >= ($this->now)());

        return \array_slice(array_map(static fn (array $entry): array => $entry[0], $live), 0, $limit, true);
    }

    public function close(string $key): void
    {
        unset($this->open[$key]);
    }
}
