<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Tests\Unit\Lock;

use PHPUnit\Framework\TestCase;
use Vivace\AdminLockBundle\Lock\Lock;

final class LockTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-11-20 10:00:00');
    }

    public function testATakenLockHasAnIdOfItsOwn(): void
    {
        $first  = $this->take();
        $second = $this->take();

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first->id);
        self::assertNotSame($first->id, $second->id);
        self::assertSame('alice', $first->owner);
        self::assertEquals($this->now, $first->since);
        self::assertFalse($first->released);
    }

    public function testItIsHeldUntilItExpires(): void
    {
        $lock = $this->take();

        self::assertTrue($lock->isHeld($this->now));
        self::assertTrue($lock->isHeld($this->now->modify('+299 seconds')));
        self::assertFalse($lock->isHeld($this->now->modify('+300 seconds')));
    }

    public function testAReleasedLockIsNotHeld(): void
    {
        $lock = $this->take()->released();

        self::assertTrue($lock->released);
        self::assertFalse($lock->isHeld($this->now));
    }

    public function testAHeartbeatKeepsItsIdAndItsStart(): void
    {
        $lock     = $this->take();
        $later    = $this->now->modify('+60 seconds');
        $extended = $lock->heldUntil($later, $later->modify('+300 seconds'));

        self::assertSame($lock->id, $extended->id);
        self::assertEquals($this->now, $extended->since);
        self::assertEquals($later->modify('+300 seconds'), $extended->expiresAt);
        self::assertTrue($extended->isHeld($later));
    }

    public function testAReleasedLockIsResumedWithItsIdAndStartsAnew(): void
    {
        $lock    = $this->take()->released();
        $later   = $this->now->modify('+60 seconds');
        $resumed = $lock->heldUntil($later, $later->modify('+300 seconds'));

        self::assertSame($lock->id, $resumed->id);
        self::assertEquals($later, $resumed->since);
        self::assertFalse($resumed->released);
        self::assertTrue($resumed->isHeld($later));
    }

    public function testAnExpiredLockIsResumedWithItsIdAndStartsAnew(): void
    {
        $lock    = $this->take();
        $later   = $this->now->modify('+1 hour');
        $resumed = $lock->heldUntil($later, $later->modify('+300 seconds'));

        self::assertSame($lock->id, $resumed->id);
        self::assertEquals($later, $resumed->since);
        self::assertTrue($resumed->isHeld($later));
    }

    public function testOnlyThePageThatTookOrResumedItLastReleasesIt(): void
    {
        $lock = Lock::take('App\Entity\Article#42', 'alice', null, $this->now, $this->now->modify('+300 seconds'), 'first');

        self::assertTrue($lock->isReleasableBy('first'));
        self::assertFalse($lock->isReleasableBy('second'));
        self::assertTrue($lock->isReleasableBy(null), 'the server releases it in any case');

        $later = $this->now->modify('+60 seconds');
        self::assertSame('first', $lock->heldUntil($later, $later->modify('+300 seconds'))->page, 'a heartbeat keeps the page');
        self::assertSame('second', $lock->heldUntil($later, $later->modify('+300 seconds'), 'second')->page);
        self::assertSame('first', $lock->released()->page);
        self::assertTrue($this->take()->isReleasableBy('any'), 'a lock without page is released by any');
    }

    public function testItIsKeptForADayAfterItExpires(): void
    {
        self::assertEquals($this->now->modify('+300 seconds')->modify('+1 day'), $this->take()->keptUntil());
        self::assertEquals($this->now->modify('+300 seconds')->modify('+1 day'), $this->take()->released()->keptUntil());
    }

    private function take(): Lock
    {
        return Lock::take('App\Entity\Article#42', 'alice', null, $this->now, $this->now->modify('+300 seconds'));
    }
}
