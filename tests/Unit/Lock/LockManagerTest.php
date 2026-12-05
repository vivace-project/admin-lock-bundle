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
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Vivace\AdminBundle\Admin\AdminInterface;
use Vivace\AdminBundle\Model\ModelManagerInterface;
use Vivace\AdminBundle\Model\ProxyResolverInterface;
use Vivace\AdminLockBundle\Lock\CacheLockStore;
use Vivace\AdminLockBundle\Lock\Lock;
use Vivace\AdminLockBundle\Lock\LockHolder;
use Vivace\AdminLockBundle\Lock\LockManager;

/**
 * "A page" is an edit page that holds the lock with its id: it asks resume() with that id (heartbeat, saving). The
 * requests have no session unless a test opens a browser (inBrowser()): each user then counts as one browser.
 */
final class LockManagerTest extends TestCase
{
    private TokenStorage $tokenStorage;

    private RequestStack $requestStack;

    /**
     * @var array<string, Session>
     */
    private array $browsers = [];

    private MockClock $clock;

    private LockManager $locks;

    private object $record;

    protected function setUp(): void
    {
        $this->tokenStorage = new TokenStorage();
        $this->requestStack = new RequestStack();
        // the time of the cache pool is the real one, so the mock starts now and only moves forward
        $this->clock  = new MockClock();
        $this->locks  = new LockManager(new CacheLockStore(new ArrayAdapter()), new LockHolder($this->tokenStorage, $this->requestStack), $this->clock, 300);
        $this->record = new \stdClass();
    }

    public function testTheFirstUserGetsTheLock(): void
    {
        $lock = $this->open('alice');

        self::assertSame('alice', $lock->owner);
        self::assertEquals($this->clock->now(), $lock->since);
        self::assertEquals($this->clock->now()->modify('+300 seconds'), $lock->expiresAt);
        self::assertTrue($this->locks->isOwn($lock));
    }

    public function testOpeningTheEditPageAgainExtendsTheLockAndKeepsItsIdAndStart(): void
    {
        $first = $this->open('alice');
        $this->clock->sleep(60);
        $second = $this->open('alice');

        self::assertSame($first->id, $second->id);
        self::assertEquals($first->since, $second->since);
        self::assertEquals($this->clock->now()->modify('+300 seconds'), $second->expiresAt);
    }

    public function testAnotherUserGetsTheLockOfTheFirstOne(): void
    {
        $this->open('alice');

        $lock = $this->open('bob');

        self::assertSame('alice', $lock->owner);
        self::assertFalse($this->locks->isOwn($lock));
        self::assertSame($lock->id, $this->locks->foreignLock($this->admin(), $this->record)?->id);
    }

    public function testAnExpiredLockGoesToTheNextUserWithANewId(): void
    {
        $alices = $this->open('alice');
        $this->clock->sleep(301);

        $this->login('bob');
        self::assertNull($this->locks->foreignLock($this->admin(), $this->record));

        $bobs = $this->open('bob');
        self::assertSame('bob', $bobs->owner);
        self::assertNotSame($alices->id, $bobs->id);
    }

    public function testAReleasedLockGoesToTheNextUserWithANewId(): void
    {
        $alices = $this->open('alice');
        $this->locks->release($this->admin(), $this->record);

        $this->login('bob');
        self::assertNull($this->locks->foreignLock($this->admin(), $this->record));

        $bobs = $this->open('bob');
        self::assertSame('bob', $bobs->owner);
        self::assertNotSame($alices->id, $bobs->id);
    }

    public function testOpeningTheEditPageResumesTheUsersReleasedLock(): void
    {
        $first = $this->open('alice');
        $this->locks->release($this->admin(), $this->record);
        $this->clock->sleep(60);

        $second = $this->open('alice');

        self::assertSame($first->id, $second->id, 'her other pages keep their lock');
        self::assertEquals($this->clock->now(), $second->since, 'held anew');
        self::assertTrue($second->isHeld($this->clock->now()));
    }

    public function testTheSameUserInAnotherBrowserIsKeptOut(): void
    {
        $this->inBrowser('office');
        $office = $this->open('alice');

        $this->inBrowser('laptop');
        $lock = $this->locks->acquire($this->admin(), $this->record);

        self::assertSame($office->id, $lock?->id);
        self::assertFalse($this->locks->isOwn($lock));
        self::assertTrue($this->locks->isOwnElsewhere($lock));
        self::assertSame($office->id, $this->locks->foreignLock($this->admin(), $this->record)?->id);
    }

    public function testTheTabsOfOneBrowserShareTheLock(): void
    {
        $this->inBrowser('office');
        $first  = $this->open('alice');
        $second = $this->open('alice');

        self::assertSame($first->id, $second->id);
        self::assertTrue($this->locks->isOwn($second));
        self::assertFalse($this->locks->isOwnElsewhere($second));
    }

    public function testTheUserTakesTheRecordOverFromTheirOtherBrowser(): void
    {
        $this->inBrowser('office');
        $office = $this->open('alice');

        $this->inBrowser('laptop');
        $laptop = $this->locks->acquire($this->admin(), $this->record, takeOver: true);

        self::assertNotNull($laptop);
        self::assertNotSame($office->id, $laptop->id, 'a new lock');
        self::assertTrue($this->locks->isOwn($laptop));

        // the office page gets the laptop's lock: it can no longer save
        $this->inBrowser('office');
        $lock = $this->resume($office->id);
        self::assertSame($laptop->id, $lock?->id);
        self::assertTrue($this->locks->isOwnElsewhere($lock));
    }

    public function testAnotherUserCannotTakeTheRecordOver(): void
    {
        $this->inBrowser('alice');
        $alices = $this->open('alice');

        $this->inBrowser('bob');
        $this->login('bob');
        $lock = $this->locks->acquire($this->admin(), $this->record, takeOver: true);

        self::assertSame($alices->id, $lock?->id);
        self::assertFalse($this->locks->isOwnElsewhere($lock));
    }

    public function testThePageInAnotherBrowserLosesItsReleasedLock(): void
    {
        // alice leaves the page in the office and opens the record on her laptop: a new lock
        $this->inBrowser('office');
        $office = $this->open('alice');
        $this->locks->release($this->admin(), $this->record, $office->id);

        $this->inBrowser('laptop');
        $laptop = $this->open('alice');
        self::assertNotSame($office->id, $laptop->id);
        $this->locks->release($this->admin(), $this->record, $laptop->id);

        // the office page was loaded before what she changed on the laptop
        $this->inBrowser('office');
        self::assertNull($this->resume($office->id));
    }

    public function testAPageReleasesTheLockOnlyInItsOwnBrowser(): void
    {
        $this->inBrowser('office');
        $office = $this->open('alice');

        $this->inBrowser('laptop');
        $this->locks->release($this->admin(), $this->record, $office->id);

        self::assertNotNull($this->locks->foreignLock($this->admin(), $this->record));
    }

    public function testThePageKeepsItsLock(): void
    {
        $opened = $this->open('alice');
        $this->clock->sleep(60);

        $lock = $this->resume($opened->id);

        self::assertNotNull($lock);
        self::assertSame($opened->id, $lock->id);
        self::assertEquals($opened->since, $lock->since);
        self::assertEquals($this->clock->now()->modify('+300 seconds'), $lock->expiresAt);
    }

    public function testThePageResumesItsLockAfterItWasReleased(): void
    {
        $opened = $this->open('alice');
        $this->locks->release($this->admin(), $this->record, $opened->id);
        $this->clock->sleep(60);

        $lock = $this->resume($opened->id);

        self::assertNotNull($lock);
        self::assertSame($opened->id, $lock->id);
        self::assertTrue($lock->isHeld($this->clock->now()));

        $this->login('bob');
        self::assertSame('alice', $this->locks->foreignLock($this->admin(), $this->record)?->owner, 'others are kept out again');
    }

    public function testThePageResumesItsLockAfterItExpired(): void
    {
        $opened = $this->open('alice');
        $this->clock->sleep(3600);

        self::assertSame($opened->id, $this->resume($opened->id)?->id);
    }

    public function testThePageGetsTheLockOfAnotherUserWhoHoldsIt(): void
    {
        $opened = $this->open('alice');
        $this->locks->release($this->admin(), $this->record, $opened->id);
        $this->open('bob');

        $lock = $this->resume($opened->id, 'alice');

        self::assertNotNull($lock);
        self::assertSame('bob', $lock->owner);
        self::assertFalse($this->locks->isOwn($lock));
    }

    public function testThePageLosesItsLockIfSomeoneElseTookTheRecordInTheMeantime(): void
    {
        $opened = $this->open('alice');
        $this->locks->release($this->admin(), $this->record, $opened->id);

        // bob edits the record and leaves
        $bobs = $this->open('bob');
        $this->locks->release($this->admin(), $this->record, $bobs->id);

        self::assertNull($this->resume($opened->id, 'alice'));
    }

    public function testThePageLosesItsLockToANewerLockOfTheSameUser(): void
    {
        $opened = $this->open('alice');
        $this->locks->release($this->admin(), $this->record, $opened->id);
        $bobs = $this->open('bob');
        $this->locks->release($this->admin(), $this->record, $bobs->id);

        // alice opens the record again: a new lock, her old page was loaded before bob's changes
        $newer = $this->open('alice');

        self::assertNotSame($opened->id, $newer->id);
        self::assertNull($this->resume($opened->id));
        self::assertSame($newer->id, $this->resume($newer->id)?->id);
    }

    public function testAPageWithoutTheIdOfTheLockHasNone(): void
    {
        $this->open('alice');

        self::assertNull($this->resume('another'));
        self::assertNull($this->resume(''));
    }

    public function testThePageLosesItsLockIfItIsGone(): void
    {
        $opened = $this->open('alice');
        $this->locks->remove($this->admin(), $this->record);

        self::assertNull($this->resume($opened->id));
    }

    public function testAChangeElsewhereMakesThePagesOfAReleasedLockLoseIt(): void
    {
        $opened = $this->open('alice');
        $this->locks->release($this->admin(), $this->record, $opened->id);

        $this->login('bob');
        $this->locks->invalidate($this->admin(), $this->record);

        self::assertNull($this->resume($opened->id, 'alice'));
    }

    public function testAChangeElsewhereMakesThePagesOfAnExpiredLockLoseIt(): void
    {
        $opened = $this->open('alice');
        $this->clock->sleep(301);

        $this->login('bob');
        $this->locks->invalidate($this->admin(), $this->record);

        self::assertNull($this->resume($opened->id, 'alice'));
    }

    public function testAChangeElsewhereLeavesAHeldLock(): void
    {
        $opened = $this->open('alice');

        $this->locks->invalidate($this->admin(), $this->record);
        $this->login('bob');
        $this->locks->invalidate($this->admin(), $this->record);

        self::assertNotNull($this->locks->foreignLock($this->admin(), $this->record));
        self::assertSame($opened->id, $this->resume($opened->id, 'alice')?->id);
    }

    public function testOnlyThePageThatTookTheLockLastReleasesIt(): void
    {
        $this->login('alice');
        $lock = $this->locks->acquire($this->admin(), $this->record, 'old page');
        self::assertNotNull($lock);
        // the page is loaded again (a reload, another tab)
        $this->locks->acquire($this->admin(), $this->record, 'new page');

        $this->locks->release($this->admin(), $this->record, $lock->id, 'old page');
        $this->login('bob');
        self::assertNotNull($this->locks->foreignLock($this->admin(), $this->record), 'the release of the old page arrived late');

        $this->login('alice');
        $this->locks->release($this->admin(), $this->record, $lock->id, 'new page');
        $this->login('bob');
        self::assertNull($this->locks->foreignLock($this->admin(), $this->record));
    }

    public function testAHeartbeatKeepsThePageThatReleasesTheLock(): void
    {
        $this->login('alice');
        $lock = $this->locks->acquire($this->admin(), $this->record, 'new page');
        self::assertNotNull($lock);

        self::assertSame('new page', $this->locks->resume($this->admin(), $this->record, $lock->id, 'old page')?->page);
    }

    public function testThePageThatResumesTheLockReleasesIt(): void
    {
        $this->login('alice');
        $lock = $this->locks->acquire($this->admin(), $this->record, 'closed tab');
        self::assertNotNull($lock);
        $this->locks->release($this->admin(), $this->record, $lock->id, 'closed tab');

        self::assertSame('other tab', $this->locks->resume($this->admin(), $this->record, $lock->id, 'other tab')?->page);
    }

    public function testTheResponseToASubmittedFormReleasesTheLock(): void
    {
        $this->login('alice');
        $lock = $this->locks->acquire($this->admin(), $this->record, 'form');
        self::assertNotNull($lock);

        self::assertSame('response', $this->locks->resume($this->admin(), $this->record, $lock->id, 'response', newPage: true)?->page);
    }

    public function testOnlyTheOwnerReleasesTheLock(): void
    {
        $this->open('alice');

        $this->login('bob');
        $this->locks->release($this->admin(), $this->record);
        self::assertNotNull($this->locks->foreignLock($this->admin(), $this->record));

        $this->login('alice');
        $this->locks->release($this->admin(), $this->record);

        $this->login('bob');
        self::assertNull($this->locks->foreignLock($this->admin(), $this->record));
    }

    public function testAPageReleasesOnlyItsOwnLock(): void
    {
        $this->open('alice');

        $this->locks->release($this->admin(), $this->record, 'an older lock');

        $this->login('bob');
        self::assertNotNull($this->locks->foreignLock($this->admin(), $this->record));
    }

    public function testReleasingTwiceKeepsTheLockForItsPages(): void
    {
        $opened = $this->open('alice');
        $this->locks->release($this->admin(), $this->record, $opened->id);
        $this->locks->release($this->admin(), $this->record, $opened->id);

        self::assertSame($opened->id, $this->resume($opened->id)?->id);
    }

    public function testDeletingTheRecordRemovesItsLock(): void
    {
        $opened = $this->open('alice');

        $this->locks->remove($this->admin(), $this->record);

        self::assertNotSame($opened->id, $this->open('alice')->id);
    }

    public function testNothingIsLockedWithoutAUser(): void
    {
        self::assertFalse($this->locks->isLockable($this->admin(), $this->record));
        self::assertNull($this->locks->acquire($this->admin(), $this->record));
        self::assertNull($this->locks->resume($this->admin(), $this->record, ''));
    }

    public function testNothingIsLockedWithoutAnIdentifier(): void
    {
        $this->login('alice');

        self::assertFalse($this->locks->isLockable($this->admin(null), $this->record));
        self::assertTrue($this->locks->isLockable($this->admin(), $this->record));
        self::assertNull($this->locks->acquire($this->admin(null), $this->record));
    }

    public function testTheLockBelongsToTheRecordNotToTheAdmin(): void
    {
        $this->open('alice');

        $this->login('bob');

        self::assertNotNull($this->locks->foreignLock($this->admin(), $this->record));
        self::assertNotNull($this->locks->foreignLock($this->admin(), new \stdClass()), 'another admin, the same class and identifier');
        self::assertNull($this->locks->foreignLock($this->admin('43'), new \stdClass()), 'another identifier');
        self::assertNull($this->locks->foreignLock($this->admin(), new \ArrayObject()), 'another class');
    }

    public function testAProxyHasTheLockOfItsClass(): void
    {
        $modelManager = self::createStubForIntersectionOfInterfaces([ModelManagerInterface::class, ProxyResolverInterface::class]);
        $modelManager->method('getRealClass')->willReturn(\stdClass::class);

        $this->open('alice');

        $this->login('bob');

        self::assertNotNull($this->locks->foreignLock($this->admin('42', $modelManager), new \ArrayObject()));
    }

    /**
     * The user opens the edit page of the record.
     */
    private function open(string $user): Lock
    {
        $this->login($user);
        $lock = $this->locks->acquire($this->admin(), $this->record);
        self::assertNotNull($lock);

        return $lock;
    }

    /**
     * The page with the given lock asks for it, as the given user or the current one.
     */
    private function resume(string $id, ?string $user = null): ?Lock
    {
        if (null !== $user) {
            $this->login($user);
        }

        return $this->locks->resume($this->admin(), $this->record, $id);
    }

    /**
     * @return AdminInterface<object>
     */
    private function admin(?string $id = '42', ?ModelManagerInterface $modelManager = null): AdminInterface
    {
        $admin = self::createStub(AdminInterface::class);
        $admin->method('getNormalizedIdentifier')->willReturn($id);
        $admin->method('getModelManager')->willReturn($modelManager ?? self::createStub(ModelManagerInterface::class));

        return $admin;
    }

    private function login(string $user): void
    {
        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser($user, null), 'main'));
    }

    /**
     * The following requests come from the given browser, with its session.
     */
    private function inBrowser(string $browser): void
    {
        $request = Request::create('/');
        $request->setSession($this->browsers[$browser] ??= new Session(new MockArraySessionStorage()));
        $this->requestStack->push($request);
    }
}
