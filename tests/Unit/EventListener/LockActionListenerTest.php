<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Tests\Unit\EventListener;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Translation\IdentityTranslator;
use Vivace\AdminBundle\Admin\AdminInterface;
use Vivace\AdminBundle\Controller\CRUDController;
use Vivace\AdminBundle\Model\ModelManagerInterface;
use Vivace\AdminBundle\Request\AdminFetcherInterface;
use Vivace\AdminLockBundle\Admin\LockAdminExtension;
use Vivace\AdminLockBundle\Attribute\RefuseWhileLocked;
use Vivace\AdminLockBundle\EventListener\LockActionListener;
use Vivace\AdminLockBundle\Lock\CacheLockStore;
use Vivace\AdminLockBundle\Lock\LockHolder;
use Vivace\AdminLockBundle\Lock\LockManager;
use Vivace\AdminLockBundle\Lock\LockMessages;
use Vivace\AdminLockBundle\Tests\App\Controller\ArticleController;

/**
 * What the test app does not cover: actions the user may not run, records that do not exist, admins without the
 * extension, and controllers given as closures. The requests are bob's.
 */
final class LockActionListenerTest extends TestCase
{
    private TokenStorage $tokenStorage;

    private LockManager $locks;

    private RequestStack $requestStack;

    private CRUDController $controller;

    private object $record;

    private ?Session $alicesSession = null;

    protected function setUp(): void
    {
        $this->tokenStorage = new TokenStorage();
        $this->requestStack = new RequestStack();
        $this->locks        = new LockManager(new CacheLockStore(new ArrayAdapter()), new LockHolder($this->tokenStorage, $this->requestStack), new MockClock(), 300);
        $this->controller   = new CRUDController();
        $this->record       = new \stdClass();
        $this->login('bob');
    }

    public function testTheEditPageTakesTheLock(): void
    {
        $event = $this->event([$this->controller, 'editAction']);
        $this->listener($this->admin())->onKernelController($event);

        self::assertSame('bob', $this->lockOfTheRecord());
        self::assertSame([$this->controller, 'editAction'], $event->getController());
    }

    public function testAResponseOfTheExtensionReplacesTheAction(): void
    {
        $this->login('alice');
        $this->locks->acquire($this->admin(), $this->record);
        $this->login('bob');

        $event = $this->event([$this->controller, 'deleteAction']);
        $this->listener($this->admin())->onKernelController($event);

        $response = ($event->getController())();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/article/list', $response->getTargetUrl());
    }

    public function testAUserWhoMayNotEditTakesNoLock(): void
    {
        $admin = $this->admin(withAccess: false, mock: true);
        \assert($admin instanceof MockObject);
        $admin->expects(self::once())->method('hasAccess')->with('edit', $this->record);

        $event = $this->event([$this->controller, 'editAction']);
        $this->listener($admin)->onKernelController($event);

        self::assertNull($this->lockOfTheRecord());
        self::assertSame([$this->controller, 'editAction'], $event->getController());
    }

    public function testARecordThatDoesNotExistIsLeftToTheController(): void
    {
        $event = $this->event([$this->controller, 'editAction']);
        $this->listener($this->admin(withRecord: false))->onKernelController($event);

        self::assertNull($this->lockOfTheRecord());
        self::assertSame([$this->controller, 'editAction'], $event->getController());
    }

    public function testAnAdminWithoutTheExtensionTakesNoLock(): void
    {
        $this->listener($this->admin(withExtension: false))->onKernelController($this->event([$this->controller, 'editAction']));

        self::assertNull($this->lockOfTheRecord());
    }

    public function testOtherActionsAndControllersTakeNoLock(): void
    {
        $this->listener($this->admin())->onKernelController($this->event([$this->controller, 'showAction']));
        $this->listener($this->admin())->onKernelController($this->event(static fn (): RedirectResponse => new RedirectResponse('/')));

        self::assertNull($this->lockOfTheRecord());
    }

    public function testAnEditPageWithoutTheRoutesOfTheExtensionFailsWithTheReason(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Clear the cache.');

        $this->listener($this->admin(withRoutes: false))->onKernelController($this->event([$this->controller, 'editAction']));
    }

    public function testACustomActionWithTheAttributeIsRefusedWhileSomeoneElseEditsTheRecord(): void
    {
        $this->login('alice');
        $this->locks->acquire($this->admin(), $this->record);
        $this->login('bob');

        $event = $this->event([new ArticleController(), 'publishAction'], 'POST');
        $this->listener($this->admin())->onKernelController($event);

        $response = ($event->getController())();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/article/list', $response->getTargetUrl());
    }

    public function testACustomActionWithoutTheAttributeIsLeftToItsController(): void
    {
        $this->login('alice');
        $this->locks->acquire($this->admin(), $this->record);
        $this->login('bob');

        $controller = [new ArticleController(), 'archiveAction'];
        $event      = $this->event($controller, 'POST');
        $this->listener($this->admin())->onKernelController($event);

        self::assertSame($controller, $event->getController());
    }

    public function testACustomActionIsCheckedWithThePermissionOfItsAttribute(): void
    {
        $controller = new class extends CRUDController {
            #[RefuseWhileLocked(access: 'publish')]
            public function publishAction(): RedirectResponse
            {
                return new RedirectResponse('/');
            }
        };
        $admin = $this->admin(withAccess: false, mock: true);
        \assert($admin instanceof MockObject);
        $admin->expects(self::once())->method('hasAccess')->with('publish', $this->record);

        $event = $this->event([$controller, 'publishAction'], 'POST');
        $this->listener($admin)->onKernelController($event);

        self::assertSame([$controller, 'publishAction'], $event->getController(), 'without the permission the controller answers');
    }

    public function testASubmittedCustomActionMakesThePagesOfAReleasedLockLoseIt(): void
    {
        $alices = $this->releasedLockOfAlice();

        $this->login('bob');
        $this->listener($this->admin())->onKernelController($this->event([new ArticleController(), 'publishAction'], 'POST'));

        $this->inAlicesBrowser();
        self::assertNull($this->locks->resume($this->admin(), $this->record, $alices));
    }

    public function testACustomActionShownWithGetChangesNothingYet(): void
    {
        $alices = $this->releasedLockOfAlice();

        $this->login('bob');
        $this->listener($this->admin())->onKernelController($this->event([new ArticleController(), 'publishAction']));

        $this->inAlicesBrowser();
        self::assertSame($alices, $this->locks->resume($this->admin(), $this->record, $alices)?->id);
    }

    public function testAControllerGivenAsAClosureIsRecognized(): void
    {
        $this->listener($this->admin())->onKernelController($this->event($this->controller->editAction(...)));

        self::assertSame('bob', $this->lockOfTheRecord());
    }

    /**
     * @param AdminInterface<object> $admin
     */
    private function listener(AdminInterface $admin): LockActionListener
    {
        $fetcher = self::createStub(AdminFetcherInterface::class);
        $fetcher->method('get')->willReturn($admin);

        return new LockActionListener($fetcher);
    }

    private function event(callable $controller, string $method = 'GET'): ControllerEvent
    {
        $request = Request::create('/article/42/edit', $method);
        $request->attributes->set('_vivace_admin', 'admin.article');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->requestStack->push($request);

        return new ControllerEvent(self::createStub(HttpKernelInterface::class), $controller, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    /**
     * The admin of the record, with the extension unless a test says otherwise; a mock if the test checks a call.
     *
     * @return AdminInterface<object>&Stub
     */
    private function admin(bool $withAccess = true, bool $withRecord = true, bool $withExtension = true, bool $mock = false, bool $withRoutes = true): AdminInterface
    {
        $extension = new LockAdminExtension(
            $this->locks,
            new LockMessages(new IdentityTranslator(), new LockHolder($this->tokenStorage, $this->requestStack)),
            $this->requestStack,
            self::createStub(CsrfTokenManagerInterface::class),
            LockAdminExtension::ON_CONFLICT_READ_ONLY,
            60,
            true,
        );
        $record = $this->record;

        $admin = $mock ? $this->createMock(AdminInterface::class) : self::createStub(AdminInterface::class);
        $admin->method('getExtensions')->willReturn($withExtension ? [$extension] : []);
        $admin->method('hasSubject')->willReturn($withRecord);
        $admin->method('getSubject')->willReturn($record);
        $admin->method('hasAccess')->willReturn($withAccess);
        $admin->method('getNormalizedIdentifier')->willReturnCallback(static fn (object $object): ?string => $object === $record ? '42' : null);
        $admin->method('getModelManager')->willReturn(self::createStub(ModelManagerInterface::class));
        $admin->method('hasRoute')->willReturnCallback(static fn (string $name): bool => 'list' === $name || ($withRoutes && 'lock_heartbeat' === $name));
        $admin->method('generateUrl')->willReturnCallback(static fn (string $name): string => '/article/' . $name);

        return $admin;
    }

    /**
     * The owner of the record's lock, as alice sees it.
     */
    private function lockOfTheRecord(): ?string
    {
        $user = $this->tokenStorage->getToken();
        $this->login('alice');
        $owner = $this->locks->foreignLock($this->admin(), $this->record)?->owner;
        $this->tokenStorage->setToken($user);

        return $owner;
    }

    private function login(string $user): void
    {
        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser($user, null), 'main'));
    }

    /**
     * alice left her edit page: her lock is released, her page could resume it. Returns its id.
     */
    private function releasedLockOfAlice(): string
    {
        $this->inAlicesBrowser();
        $lock = $this->locks->acquire($this->admin(), $this->record);
        self::assertNotNull($lock);
        $this->locks->release($this->admin(), $this->record, $lock->id);

        return $lock->id;
    }

    /**
     * The following requests are alice's, in her browser (the same session each time).
     */
    private function inAlicesBrowser(): void
    {
        $this->login('alice');
        $request = Request::create('/article/42/edit');
        $request->setSession($this->alicesSession ??= new Session(new MockArraySessionStorage()));
        $this->requestStack->push($request);
    }
}
