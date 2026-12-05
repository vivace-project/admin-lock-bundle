<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Tests\Unit\Lock;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Vivace\AdminLockBundle\Lock\CacheLockStore;
use Vivace\AdminLockBundle\Lock\Lock;

/**
 * The cache pool expires its items by the real time, so the locks here are dated relative to now.
 */
final class CacheLockStoreTest extends TestCase
{
    private const KEY = 'App\Entity\Article#42';

    private ArrayAdapter $pool;

    private CacheLockStore $store;

    protected function setUp(): void
    {
        $this->pool  = new ArrayAdapter();
        $this->store = new CacheLockStore($this->pool);
    }

    public function testStoresAndRemovesLocks(): void
    {
        $lock = $this->lock('+5 minutes');

        self::assertNull($this->store->find(self::KEY));

        $this->store->save($lock);
        self::assertEquals($lock, $this->store->find(self::KEY));
        self::assertNull($this->store->find('App\Entity\Article#43'));

        $this->store->remove(self::KEY);
        self::assertNull($this->store->find(self::KEY));
    }

    public function testALockComesBackAsItWasSaved(): void
    {
        $since = new \DateTimeImmutable('-1 minute 123456 microseconds', new \DateTimeZone('Europe/Zurich'));
        $lock  = new Lock(self::KEY, 'abc', 'alice', 'firefox', $since, new \DateTimeImmutable('+5 minutes'), true, 'page');

        $this->store->save($lock);
        $found = $this->store->find(self::KEY);

        self::assertNotNull($found);
        self::assertSame(['abc', 'alice', true, 'page'], [$found->id, $found->owner, $found->released, $found->page]);
        self::assertSame($since->format('Y-m-d H:i:s.u P'), $found->since->format('Y-m-d H:i:s.u P'), 'microseconds and the offset stay');
        self::assertEquals($lock->expiresAt, $found->expiresAt);
    }

    public function testAnExpiredOrReleasedLockIsKeptForItsPages(): void
    {
        $this->store->save($this->lock('-1 hour'));
        self::assertNotNull($this->store->find(self::KEY), 'expired an hour ago');

        $this->store->save($this->lock('+5 minutes')->released());
        self::assertTrue($this->store->find(self::KEY)?->released);
    }

    public function testALockIsGoneADayAfterItExpired(): void
    {
        $this->store->save($this->lock('-1 day -1 minute'));

        self::assertNull($this->store->find(self::KEY));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unreadable(): iterable
    {
        $lock = [
            'id'         => 'abc',
            'owner'      => 'alice',
            'since'      => '2026-11-20T10:00:00.000000+01:00',
            'expires_at' => '2026-11-20T10:05:00.000000+01:00',
            'released'   => false,
            'page'       => null,
        ];

        yield 'a string' => ['alice'];
        yield 'an object, as earlier versions stored it' => [new \stdClass()];
        yield 'without an id' => [array_diff_key($lock, ['id' => true])];
        yield 'an owner that is no string' => [['owner' => 42] + $lock];
        yield 'released that is no boolean' => [['released' => 'no'] + $lock];
        yield 'a date in another format' => [['since' => '2026-11-20 10:00'] + $lock];
        yield 'without a page' => [array_diff_key($lock, ['page' => true])];
        yield 'a page that is no string' => [['page' => 42] + $lock];
    }

    #[DataProvider('unreadable')]
    public function testAnEntryItCannotReadIsNoLock(mixed $entry): void
    {
        $this->store->save($this->lock('+5 minutes'));
        $keys = array_keys($this->pool->getValues());
        self::assertCount(1, $keys);

        $item = $this->pool->getItem($keys[0]);
        $item->set($entry);
        $this->pool->save($item);

        self::assertNull($this->store->find(self::KEY));
    }

    private function lock(string $expiresAt): Lock
    {
        $expires = new \DateTimeImmutable($expiresAt);

        return Lock::take(self::KEY, 'alice', null, $expires->modify('-5 minutes'), $expires);
    }
}
