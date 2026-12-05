<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Translation\IdentityTranslator;
use Vivace\AdminBundle\Admin\AdminInterface;
use Vivace\AdminBundle\Datagrid\ProxyQueryInterface;
use Vivace\AdminBundle\Exception\LockException;
use Vivace\AdminBundle\Model\ModelManagerInterface;
use Vivace\AdminLockBundle\Admin\LockAdminExtension;
use Vivace\AdminLockBundle\Lock\CacheLockStore;
use Vivace\AdminLockBundle\Lock\Lock;
use Vivace\AdminLockBundle\Lock\LockHolder;
use Vivace\AdminLockBundle\Lock\LockManager;
use Vivace\AdminLockBundle\Lock\LockMessages;

/**
 * What the test app does not cover: the option "redirect", modals, when the lock is released after saving, and which
 * changes make the pages of a released lock lose it. alice holds the lock of record 42 unless a test says otherwise,
 * the requests are bob's.
 */
final class LockAdminExtensionTest extends TestCase
{
    private TokenStorage $tokenStorage;

    private LockManager $locks;

    private Lock $alicesLock;

    private RequestStack $requestStack;

    private Session $session;

    /**
     * @var array<string, object>
     */
    private array $records;

    protected function setUp(): void
    {
        $this->tokenStorage = new TokenStorage();
        $this->requestStack = new RequestStack();
        $this->locks        = new LockManager(new CacheLockStore(new ArrayAdapter()), new LockHolder($this->tokenStorage, $this->requestStack), new MockClock(), 300);
        $this->session      = new Session(new MockArraySessionStorage());
        $this->records      = ['42' => new \stdClass(), '43' => new \stdClass()];

        // all requests share one session: each user counts as one browser
        $this->request();
        $this->login('alice');
        $lock = $this->locks->acquire($this->admin(), $this->records['42']);
        self::assertNotNull($lock);
        $this->alicesLock = $lock;
        $this->login('bob');
    }

    public function testTheEditPageIsReadOnlyForAnotherUser(): void
    {
        $request = $this->request();

        self::assertNull($this->extension()->beforeEdit($this->admin(), $request, $this->records['42']));
        self::assertTrue($this->formOptions()['disabled'] ?? false);
        self::assertSame(['lock.edit_waiting'], $this->session->getFlashBag()->get('vivace_flash_info'));
    }

    public function testTheOwnerEditsAsUsual(): void
    {
        $this->login('alice');

        self::assertNull($this->extension()->beforeEdit($this->admin(), $this->request(), $this->records['42']));
        self::assertArrayNotHasKey('disabled', $this->formOptions());
        self::assertSame([], $this->session->getFlashBag()->all());
    }

    public function testASubmittedFormIsNotDisabledSoTheInputStays(): void
    {
        $request = $this->request('POST', ['s123' => [LockAdminExtension::FIELD => 'the id of bob\'s old lock']]);

        self::assertNull($this->extension()->beforeEdit($this->admin(), $request, $this->records['42']));
        self::assertArrayNotHasKey('disabled', $this->formOptions());
    }

    public function testAFormWithoutALockIsSentBackToTheEditPageWithoutBeingBound(): void
    {
        $response = $this->extension()->beforeEdit($this->admin(), $this->request('POST'), $this->records['42']);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/article/42/edit', $response->getTargetUrl());
        self::assertSame(['lock.not_saved'], $this->session->getFlashBag()->get('vivace_flash_error'));
    }

    public function testAFormWithoutALockInAModalGetsTheReason(): void
    {
        $request = $this->request('POST');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        $response = $this->extension()->beforeEdit($this->admin(), $request, $this->records['42']);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['result' => 'error', 'message' => 'lock.not_saved'], json_decode((string) $response->getContent(), true));
    }

    public function testTheUserInAnotherBrowserGetsTheLinkThatTakesTheRecordOver(): void
    {
        $this->login('alice');
        $laptop = new Session(new MockArraySessionStorage());

        self::assertNull($this->extension()->beforeEdit($this->admin(), $this->request(session: $laptop), $this->records['42']));
        self::assertTrue($this->formOptions()['disabled'] ?? false);
        self::assertSame(
            ['lock.edit_waiting_self <a href="/article/42/edit?_vivace_admin_lock_take_over=token">lock.take_over</a>'],
            $laptop->getFlashBag()->get('vivace_flash_info'),
        );
    }

    public function testTheLinkTakesTheRecordOver(): void
    {
        $this->login('alice');
        $request = $this->request(session: new Session(new MockArraySessionStorage()));
        $request->query->set(LockAdminExtension::TAKE_OVER, 'token');

        $response = $this->extension()->beforeEdit($this->admin(), $request, $this->records['42']);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/article/42/edit', $response->getTargetUrl());
        self::assertNull($this->locks->foreignLock($this->admin(), $this->records['42']), 'the lock is this browser\'s now');
    }

    public function testWithoutTheOptionTheUserInAnotherBrowserCannotTakeTheRecordOver(): void
    {
        $this->login('alice');
        $laptop  = new Session(new MockArraySessionStorage());
        $request = $this->request(session: $laptop);
        $request->query->set(LockAdminExtension::TAKE_OVER, 'token');

        self::assertNull($this->extension(takeOver: false)->beforeEdit($this->admin(), $request, $this->records['42']));
        self::assertTrue($this->formOptions()['disabled'] ?? false, 'the link takes nothing over');
        self::assertSame(['lock.edit_waiting_self'], $laptop->getFlashBag()->get('vivace_flash_info'), 'no link');
        self::assertNull($this->extension(takeOver: false)->takeOverLink($this->admin(), $this->records['42'], $this->alicesLock), 'none for the heartbeat or a refused form either');
    }

    public function testAnotherUserGetsNoLinkThatTakesTheRecordOver(): void
    {
        self::assertNull($this->extension()->takeOverLink($this->admin(), $this->records['42'], $this->alicesLock));
    }

    public function testRedirectsToTheShowPage(): void
    {
        $response = $this->extension(LockAdminExtension::ON_CONFLICT_REDIRECT)->beforeEdit($this->admin(), $this->request(), $this->records['42']);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/article/42/show', $response->getTargetUrl());
        self::assertSame(['lock.edit_redirected'], $this->session->getFlashBag()->get('vivace_flash_info'));
    }

    public function testRedirectsToTheListWithoutAShowPage(): void
    {
        $response = $this->extension(LockAdminExtension::ON_CONFLICT_REDIRECT)->beforeEdit($this->admin(['list']), $this->request(), $this->records['42']);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/article/list', $response->getTargetUrl());
    }

    public function testShowsTheFormDisabledInsteadOfARedirectWithoutAPageToGoTo(): void
    {
        self::assertNull($this->extension(LockAdminExtension::ON_CONFLICT_REDIRECT)->beforeEdit($this->admin([]), $this->request(), $this->records['42']));
        self::assertTrue($this->formOptions()['disabled'] ?? false);
    }

    public function testShowsTheFormDisabledInsteadOfARedirectInAModal(): void
    {
        $request = $this->request();
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        self::assertNull($this->extension(LockAdminExtension::ON_CONFLICT_REDIRECT)->beforeEdit($this->admin(), $request, $this->records['42']));
        self::assertTrue($this->formOptions()['disabled'] ?? false);
        self::assertSame([], $this->session->getFlashBag()->all(), 'a modal has no flash messages, the script shows the message');
    }

    public function testSavingIsRefused(): void
    {
        $this->request('POST');

        $this->expectException(LockException::class);

        $this->extension()->preUpdate($this->admin(), $this->records['42']);
    }

    public function testTheOwnerSaves(): void
    {
        $this->login('alice');
        $this->request('POST');

        $this->extension()->preUpdate($this->admin(), $this->records['42']);

        $this->addToAssertionCount(1);
    }

    public function testASubmittedFormResumesTheLockOfItsPage(): void
    {
        $this->login('alice');
        $this->locks->release($this->admin(), $this->records['42'], $this->alicesLock->id);

        $request = $this->request('POST', ['s123' => ['title' => 'x', LockAdminExtension::FIELD => $this->alicesLock->id]]);
        self::assertNull($this->extension()->beforeEdit($this->admin(), $request, $this->records['42']));

        $this->login('bob');
        self::assertSame($this->alicesLock->id, $this->locks->foreignLock($this->admin(), $this->records['42'])?->id);
    }

    public function testSavingAndGoingToTheListReleasesTheLock(): void
    {
        $this->login('alice');
        $this->request('POST', ['s123' => ['title' => 'x', LockAdminExtension::FIELD => $this->alicesLock->id], 'btn_update_and_list' => '']);

        $this->extension()->postUpdate($this->admin(), $this->records['42']);

        $this->login('bob');
        self::assertNull($this->locks->foreignLock($this->admin(), $this->records['42']));
    }

    public function testSavingInAModalReleasesTheLock(): void
    {
        $this->login('alice');
        $this->request('POST', ['s123' => ['title' => 'x', LockAdminExtension::FIELD => $this->alicesLock->id], '_xml_http_request' => 'true']);

        $this->extension()->postUpdate($this->admin(), $this->records['42']);

        $this->login('bob');
        self::assertNull($this->locks->foreignLock($this->admin(), $this->records['42']));
    }

    public function testSavingAndStayingKeepsTheLock(): void
    {
        $this->login('alice');
        $this->request('POST', ['s123' => ['title' => 'x', LockAdminExtension::FIELD => $this->alicesLock->id], 'btn_update_and_edit' => '']);

        $this->extension()->postUpdate($this->admin(), $this->records['42']);

        $this->login('bob');
        self::assertNotNull($this->locks->foreignLock($this->admin(), $this->records['42']));
    }

    public function testInlineEditingKeepsTheLockOfTheEditPage(): void
    {
        $this->login('alice');
        $this->request('POST', ['field' => 'title', 'value' => 'x']);

        $this->extension()->postUpdate($this->admin(), $this->records['42']);

        $this->login('bob');
        self::assertNotNull($this->locks->foreignLock($this->admin(), $this->records['42']));
    }

    public function testInlineEditingMakesThePagesOfAReleasedLockLoseIt(): void
    {
        $this->login('alice');
        $this->locks->release($this->admin(), $this->records['42'], $this->alicesLock->id);

        $this->login('bob');
        $this->request('POST', ['field' => 'title', 'value' => 'x']);
        $this->extension()->preUpdate($this->admin(), $this->records['42']);
        $this->extension()->postUpdate($this->admin(), $this->records['42']);

        $this->login('alice');
        self::assertNull($this->locks->resume($this->admin(), $this->records['42'], $this->alicesLock->id));
    }

    public function testBatchActionsSkipTheLockedRecords(): void
    {
        $this->request('POST');
        $idx = ['42', '43'];

        $this->extension()->preBatchAction($this->admin(), 'delete', self::createStub(ProxyQueryInterface::class), $idx, false);

        self::assertSame(['43'], $idx);
        self::assertSame(['lock.batch_skipped'], $this->session->getFlashBag()->get('vivace_flash_info'));
    }

    public function testBatchActionsMakeThePagesOfTheReleasedLocksOfTheirRecordsLoseThem(): void
    {
        $this->login('alice');
        $this->locks->release($this->admin(), $this->records['42'], $this->alicesLock->id);

        $this->login('bob');
        $this->request('POST');
        $idx = ['42', '43'];
        $this->extension()->preBatchAction($this->admin(), 'delete', self::createStub(ProxyQueryInterface::class), $idx, false);

        self::assertSame(['42', '43'], $idx);
        $this->login('alice');
        self::assertNull($this->locks->resume($this->admin(), $this->records['42'], $this->alicesLock->id));
    }

    public function testDeletingTheRecordRemovesItsLock(): void
    {
        $this->login('alice');
        $this->request('POST');

        $this->extension()->preRemove($this->admin(), $this->records['42']);

        self::assertNull($this->locks->resume($this->admin(), $this->records['42'], $this->alicesLock->id));
    }

    public function testDeletingARecordSomeoneElseEditsIsRefused(): void
    {
        $this->request('POST');

        try {
            $this->extension()->preRemove($this->admin(), $this->records['42']);
            self::fail('LockException expected');
        }
        catch (LockException) {
        }

        self::assertSame($this->alicesLock->id, $this->locks->foreignLock($this->admin(), $this->records['42'])?->id);
        self::assertSame(['lock.not_deleted'], $this->session->getFlashBag()->get('vivace_flash_error'));
    }

    private function extension(string $onConflict = LockAdminExtension::ON_CONFLICT_READ_ONLY, bool $takeOver = true): LockAdminExtension
    {
        // every token is valid, its value is "token"
        $csrfTokenManager = self::createStub(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $csrfTokenManager->method('getToken')->willReturnCallback(static fn (string $id): CsrfToken => new CsrfToken($id, 'token'));

        return new LockAdminExtension(
            $this->locks,
            new LockMessages(new IdentityTranslator(), new LockHolder($this->tokenStorage, $this->requestStack)),
            $this->requestStack,
            $csrfTokenManager,
            $onConflict,
            60,
            $takeOver,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        $options = [];
        $this->extension()->configureFormOptions($this->admin(), $options);

        return $options;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function request(string $method = 'GET', array $data = [], ?Session $session = null): Request
    {
        $request = Request::create('/article/42/edit', $method, $data);
        $request->setSession($session ?? $this->session);
        $this->requestStack->push($request);

        return $request;
    }

    /**
     * An admin of the records, with the pages the user may open.
     *
     * @param list<string> $pages
     *
     * @return AdminInterface<object>
     */
    private function admin(array $pages = ['show', 'list']): AdminInterface
    {
        $records = $this->records;
        // the keys are numeric strings, so PHP stores them as integers
        $id    = static function (object $object) use ($records): ?string {
            $key = array_search($object, $records, true);

            return false === $key ? null : (string) $key;
        };
        $admin = self::createStub(AdminInterface::class);
        $admin->method('getNormalizedIdentifier')->willReturnCallback($id);
        $admin->method('getObject')->willReturnCallback(static fn (string $id): ?object => $records[$id] ?? null);
        $admin->method('getModelManager')->willReturn(self::createStub(ModelManagerInterface::class));
        $admin->method('getUniqId')->willReturn('s123');
        $admin->method('hasRoute')->willReturnCallback(static fn (string $name): bool => \in_array($name, $pages, true));
        $admin->method('hasAccess')->willReturn(true);
        $admin->method('generateUrl')->willReturnCallback(static fn (string $name): string => '/article/' . $name);
        $admin->method('generateObjectUrl')->willReturnCallback(static fn (string $name, object $object, array $parameters = []): string => '/article/' . $id($object) . '/' . $name . ([] === $parameters ? '' : '?' . http_build_query($parameters)));

        return $admin;
    }

    private function login(string $user): void
    {
        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser($user, null), 'main'));
    }
}
