<?php

declare(strict_types=1);

namespace Quebracho\X402\Tests;

use PHPUnit\Framework\TestCase;
use Quebracho\X402\A2aTaskStore;
use Quebracho\X402\CacheTaskStore;
use Quebracho\X402\LedgerUnavailableException;

/**
 * A2A tasks kept in any PSR-6 pool: what the seller offered for a task, the buyer's original request, the task.
 */
final class CacheTaskStoreTest extends TestCase
{
    private int $now = 1_900_000_000;

    private function store(?ArrayCache $pool = null): CacheTaskStore
    {
        return new CacheTaskStore($pool ?? new ArrayCache(), fn (): int => $this->now);
    }

    public function testItIsATaskStore(): void
    {
        self::assertInstanceOf(A2aTaskStore::class, $this->store());
    }

    public function testARecordReadsBack(): void
    {
        $store = $this->store();
        $store->put('task-1', ['task' => ['id' => 'task-1'], 'x402' => ['accepts' => [['amount' => '10']]]], 900);
        self::assertSame(['task' => ['id' => 'task-1'], 'x402' => ['accepts' => [['amount' => '10']]]], $store->get('task-1'));
    }

    public function testAnUnknownTaskIsNull(): void
    {
        self::assertNull($this->store()->get('nope'));
    }

    public function testARecordExpiresByTheClockNotByThePool(): void
    {
        // ArrayCache never expires anything: the store must check its own deadline.
        $store = $this->store();
        $store->put('task-1', ['task' => ['id' => 'task-1']], 900);
        $this->now += 900;
        self::assertNotNull($store->get('task-1'));
        ++$this->now;
        self::assertNull($store->get('task-1'));
    }

    public function testAPutReplacesAndRenewsTheDeadline(): void
    {
        $store = $this->store();
        $store->put('task-1', ['task' => ['v' => 1]], 10);
        $this->now += 9;
        $store->put('task-1', ['task' => ['v' => 2]], 10);
        $this->now += 9;
        self::assertSame(['task' => ['v' => 2]], $store->get('task-1'));
    }

    public function testKeysAreHashedSoAnyIdIsALegalPsr6Key(): void
    {
        $pool = new ArrayCache();
        $this->store($pool)->put('a:b/c{d}', ['task' => []], 10);
        foreach (array_keys($pool->values) as $key) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_.]+$/', $key);
            self::assertStringNotContainsString('a:b/c{d}', $key);
        }
    }

    public function testTwoIdsNeverShareARecord(): void
    {
        $store = $this->store();
        $store->put('task-1', ['task' => ['n' => 1]], 10);
        $store->put('task-2', ['task' => ['n' => 2]], 10);
        self::assertSame(['task' => ['n' => 1]], $store->get('task-1'));
    }

    public function testANonPositiveTtlIsTheCallersMistake(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->store()->put('task-1', ['task' => []], 0);
    }

    public function testAPoolThatCannotSaveIsUnavailableNotSilent(): void
    {
        // Fail closed: a task the seller could not keep must not be offered for payment.
        $pool = new class extends \ArrayObject implements \Psr\Cache\CacheItemPoolInterface {
            public function getItem(string $key): \Psr\Cache\CacheItemInterface
            {
                return (new ArrayCache())->getItem($key);
            }

            public function getItems(array $keys = []): iterable
            {
                return [];
            }

            public function hasItem(string $key): bool
            {
                return false;
            }

            public function clear(): bool
            {
                return true;
            }

            public function deleteItem(string $key): bool
            {
                return true;
            }

            public function deleteItems(array $keys): bool
            {
                return true;
            }

            public function save(\Psr\Cache\CacheItemInterface $item): bool
            {
                return false;
            }

            public function saveDeferred(\Psr\Cache\CacheItemInterface $item): bool
            {
                return false;
            }

            public function commit(): bool
            {
                return false;
            }
        };
        $this->expectException(LedgerUnavailableException::class);
        (new CacheTaskStore($pool, fn (): int => $this->now))->put('task-1', ['task' => []], 10);
    }

    public function testACorruptRecordReadsAsUnknown(): void
    {
        $pool = new ArrayCache();
        $store = $this->store($pool);
        $store->put('task-1', ['task' => []], 10);
        foreach (array_keys($pool->values) as $key) {
            $pool->values[$key] = 'not a record';
        }
        self::assertNull($store->get('task-1'));
    }
}
