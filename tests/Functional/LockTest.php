<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Vivace\AdminLockBundle\Tests\App\Admin\ArticleAdmin;
use Vivace\AdminLockBundle\Tests\App\Entity\Article;
use Vivace\AdminLockBundle\Tests\App\Entity\Author;
use Vivace\AdminLockBundle\Tests\App\Entity\Category;

/**
 * Two users and one article: alice opens the edit page first, bob comes second. Each user keeps their session (and so
 * their CSRF tokens) when the test switches between them; a user in a second browser has a session of their own.
 *
 * A page that was loaded earlier stands for a page the user still has open, or gets back from the browser's
 * back/forward cache: its heartbeat and its form go out with the id of the lock it was loaded with.
 */
final class LockTest extends WebTestCase
{
    private KernelBrowser $client;

    private int $id;

    private ?string $user = null;

    /**
     * @var array<string, list<Cookie>>
     */
    private array $sessions = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = $this->entityManager();
        $metadata      = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool    = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->id = $this->createArticle('First');

        $pool = self::getContainer()->get('test.lock_pool');
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);
        $pool->clear();
    }

    public function testTheEditPageTakesTheLock(): void
    {
        $this->actAs('alice');
        $crawler = $this->client->request('GET', $this->url('edit'));

        self::assertResponseIsSuccessful();
        self::assertSame('own', $this->state($crawler));
        self::assertCount(0, $crawler->filter('.alert'));
    }

    public function testAnotherUserSeesTheFormDisabled(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('bob');
        $crawler = $this->client->request('GET', $this->url('edit'));

        self::assertResponseIsSuccessful();
        self::assertSame('foreign', $this->state($crawler));
        self::assertStringContainsString('alice has been editing this item since', $this->alerts($crawler));
        self::assertStringContainsString('the form opens for editing as soon as they are done', $this->alerts($crawler));
        self::assertSame('disabled', $crawler->filter('input[name$="[title]"]')->attr('disabled'));
        self::assertStringNotContainsString('Edit it here instead', $this->alerts($crawler), 'only the user may take their own lock over');
    }

    public function testAReadOnlyFormSubmittedAnywayIsSentBackToTheEditPage(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        // the form of bob's page is disabled, a browser does not send its fields: the request is not bound to the form
        $this->actAs('bob');
        $readOnly = $this->client->request('GET', $this->url('edit'));
        $this->client->request('POST', $this->url('edit'), [strstr($this->titleField($readOnly), '[', true) => [], 'btn_update_and_edit' => '']);

        self::assertResponseRedirects($this->url('edit'));
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('so your changes were not saved', $this->alerts($crawler));
        self::assertSame('foreign', $this->state($crawler));
        self::assertSame('First', $this->title());
    }

    public function testAReadOnlyPageLearnsFromTheHeartbeatWhenTheRecordIsFree(): void
    {
        $this->actAs('alice');
        $alicesPage = $this->client->request('GET', $this->url('edit'));

        $this->actAs('bob');
        $bobsPage = $this->client->request('GET', $this->url('edit'));
        self::assertSame('', $this->lockId($bobsPage));
        $this->post($this->url('lock/heartbeat'), $bobsPage);
        self::assertResponseStatusCodeSame(409);
        self::assertFalse($this->json()['free']);

        $this->actAs('alice');
        $this->post($this->url('lock/release'), $alicesPage);

        $this->actAs('bob');
        $this->post($this->url('lock/heartbeat'), $bobsPage);
        self::assertResponseStatusCodeSame(409);
        self::assertTrue($this->json()['free']);

        // asking took no lock: whoever opens the edit page next gets it
        $this->actAs('alice');
        self::assertSame('own', $this->state($this->client->request('GET', $this->url('edit'))));
    }

    public function testThePageLinksToTheCurrentVersionOfTheRecordButNotInAModal(): void
    {
        $this->actAs('alice');
        $page = $this->client->request('GET', $this->url('edit'));

        self::assertStringEndsWith($this->url('edit'), (string) $this->lockField($page)->attr('data-vivace-admin-lock-current-url-value'));
        self::assertSame('Load the current version', $this->lockField($page)->attr('data-vivace-admin-lock-current-label-value'));
        self::assertNull($this->lockField($this->xhr('GET', $this->url('edit')))->attr('data-vivace-admin-lock-current-url-value'));
    }

    public function testTheSameUserMayEditInASecondTab(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));
        $crawler = $this->client->request('GET', $this->url('edit'));

        self::assertSame('own', $this->state($crawler));
    }

    public function testTheSameUserInAnotherBrowserSeesTheFormDisabled(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('alice', 'laptop');
        $crawler = $this->client->request('GET', $this->url('edit'));

        self::assertSame('foreign', $this->state($crawler));
        self::assertStringContainsString('You have been editing this item in another browser since', $this->alerts($crawler));
        self::assertSame('disabled', $crawler->filter('input[name$="[title]"]')->attr('disabled'));
        self::assertCount(1, $crawler->selectLink('Edit it here instead (the other browser can then no longer save it)'));
    }

    public function testTheUserTakesTheRecordOverFromTheirOtherBrowser(): void
    {
        $this->actAs('alice');
        $officePage = $this->client->request('GET', $this->url('edit'));

        $this->actAs('alice', 'laptop');
        $readOnly = $this->client->request('GET', $this->url('edit'));
        $this->client->click($readOnly->selectLink('Edit it here instead (the other browser can then no longer save it)')->link());
        self::assertResponseRedirects($this->url('edit'), message: 'without the token, so loading the page again takes nothing over');
        $laptopPage = $this->client->followRedirect();
        self::assertSame('own', $this->state($laptopPage));

        // the office page learns it from its heartbeat, and its form is refused with the input
        $this->actAs('alice');
        $this->post($this->url('lock/heartbeat'), $officePage);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('You are editing this item in another browser now. Your changes here can no longer be saved.', $this->json()['message']);
        self::assertFalse($this->json()['free']);
        self::assertSame(['url', 'label'], array_keys((array) $this->json()['link']), 'the link takes the record back');
        self::assertStringContainsString('_vivace_admin_lock_take_over=', (string) ((array) $this->json()['link'])['url']);

        $crawler = $this->submit($officePage, 'Changed in the office');
        self::assertMatchesRegularExpression('/^× You have been editing this item in another browser since \d\d:\d\d, so your changes here were not saved\.$/', $this->alerts($crawler), 'one message');
        self::assertSame('First', $this->title());
        self::assertSame('Changed in the office', $crawler->filter('input[name$="[title]"]')->attr('value'));
        self::assertSame('Edit it here instead (the other browser can then no longer save it)', $this->lockField($crawler)->attr('data-vivace-admin-lock-current-label-value'));

        $this->actAs('alice', 'laptop');
        $this->submit($laptopPage, 'Changed on the laptop');
        self::assertSame('Changed on the laptop', $this->title());

        // the link of the refused page takes the record back to the office, with the current version
        $this->actAs('alice');
        $this->client->request('GET', (string) $this->lockField($crawler)->attr('data-vivace-admin-lock-current-url-value'));
        $officeAgain = $this->client->followRedirect();
        self::assertSame('own', $this->state($officeAgain));
        self::assertSame('Changed on the laptop', $officeAgain->filter('input[name$="[title]"]')->attr('value'));
    }

    public function testATakeOverWithoutAValidTokenTakesNothingOver(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('alice', 'laptop');
        $crawler = $this->client->request('GET', $this->url('edit') . '?_vivace_admin_lock_take_over=forged');

        self::assertSame('foreign', $this->state($crawler));
    }

    public function testSavingIsRefusedWhenSomeoneElseTookTheRecordOver(): void
    {
        // bob opens the edit page and leaves it, alice takes the record, bob submits the form of his old page
        $this->actAs('bob');
        $bobsPage = $this->client->request('GET', $this->url('edit'));
        $this->post($this->url('lock/release'), $bobsPage);
        self::assertResponseStatusCodeSame(204);

        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('bob');
        $crawler = $this->submit($bobsPage, 'Changed by bob');

        self::assertSame(1, substr_count($this->alerts($crawler), 'alice has been editing this item since'));
        self::assertStringContainsString('so your changes were not saved', $this->alerts($crawler));
        self::assertStringNotContainsString('Another user has modified', $this->alerts($crawler), 'The admin\'s message about optimistic locking does not apply');
        self::assertStringNotContainsString('An error has occurred', $this->alerts($crawler), 'The admin\'s general message: the reason says it all');
        self::assertSame('Load the current version', $this->lockField($crawler)->attr('data-vivace-admin-lock-current-label-value'));
        self::assertSame('First', $this->title());
        // the input stays, the script keeps no lock alive and disables the submit buttons
        self::assertSame('Changed by bob', $crawler->filter('input[name$="[title]"]')->attr('value'));
        self::assertNull($crawler->filter('input[name$="[title]"]')->attr('disabled'));
        self::assertSame('lapsed', $this->state($crawler), 'the page does not wait for the lock, it would drop the input');
        self::assertStringEndsWith('so your changes were not saved.', (string) $this->lockField($crawler)->attr('data-vivace-admin-lock-reason-value'), 'the script puts the link next to it');
    }

    public function testAPageThatLostItsLockCannotOverwriteChangesMadeInTheMeantime(): void
    {
        // alice leaves her edit page (the browser keeps it in its back/forward cache), bob edits the record and leaves
        $this->actAs('alice');
        $alicesPage = $this->client->request('GET', $this->url('edit'));
        $this->post($this->url('lock/release'), $alicesPage);

        $this->actAs('bob');
        $this->submit($this->client->request('GET', $this->url('edit')), 'Changed by bob', 'btn_update_and_list');
        self::assertSame('Changed by bob', $this->title());

        // alice comes back to her page: its heartbeat says it lost its lock, and her form is refused
        $this->actAs('alice');
        $this->post($this->url('lock/heartbeat'), $alicesPage);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('Someone else may have changed this item since this page was loaded;', (string) $this->client->getResponse()->getContent());

        $crawler = $this->submit($alicesPage, 'Changed by alice');
        self::assertStringContainsString('Someone else may have changed this item since this page was loaded, so your changes were not saved.', $this->alerts($crawler));
        self::assertSame('Changed by bob', $this->title());
        self::assertSame('Changed by alice', $crawler->filter('input[name$="[title]"]')->attr('value'), 'the input stays');
        self::assertSame('lapsed', $this->state($crawler));
    }

    public function testAPageResumesItsLockIfNobodyTookTheRecordInTheMeantime(): void
    {
        $this->actAs('alice');
        $alicesPage = $this->client->request('GET', $this->url('edit'));
        $this->post($this->url('lock/release'), $alicesPage);

        // back from the cache: the heartbeat resumes the lock, others are kept out again
        $this->post($this->url('lock/heartbeat'), $alicesPage);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"locked":true', (string) $this->client->getResponse()->getContent());

        $this->actAs('bob');
        self::assertSame('foreign', $this->state($this->client->request('GET', $this->url('edit'))));

        $this->actAs('alice');
        $this->submit($alicesPage, 'Changed by alice');
        self::assertSame('Changed by alice', $this->title());
    }

    public function testAnotherTabOfTheSameUserKeepsTheLockWhenTheFirstOneIsClosed(): void
    {
        $this->actAs('alice');
        $firstTab  = $this->client->request('GET', $this->url('edit'));
        $secondTab = $this->client->request('GET', $this->url('edit'));
        self::assertSame($this->lockId($firstTab), $this->lockId($secondTab));

        $this->post($this->url('lock/release'), $firstTab);
        $this->post($this->url('lock/heartbeat'), $secondTab);
        self::assertResponseIsSuccessful();

        $this->actAs('bob');
        self::assertSame('foreign', $this->state($this->client->request('GET', $this->url('edit'))));

        $this->actAs('alice');
        $this->submit($secondTab, 'Changed by alice');
        self::assertSame('Changed by alice', $this->title());
    }

    public function testInlineEditingInTheMeantimeMakesThePageLoseItsLock(): void
    {
        $this->actAs('alice');
        $alicesPage = $this->client->request('GET', $this->url('edit'));
        $this->post($this->url('lock/release'), $alicesPage);

        $this->actAs('bob');
        $this->editInline('Changed by bob');
        self::assertResponseIsSuccessful();

        $this->actAs('alice');
        $this->post($this->url('lock/heartbeat'), $alicesPage);
        self::assertResponseStatusCodeSame(409);
        $this->submit($alicesPage, 'Changed by alice');
        self::assertSame('Changed by bob', $this->title());
    }

    public function testAFormRefusedOnceStaysRefusedAfterTheOtherUserLeft(): void
    {
        $this->actAs('bob');
        $bobsPage = $this->client->request('GET', $this->url('edit'));
        $this->post($this->url('lock/release'), $bobsPage);

        $this->actAs('alice');
        $alicesPage = $this->submit($this->client->request('GET', $this->url('edit')), 'Changed by alice');

        $this->actAs('bob');
        $refused = $this->submit($bobsPage, 'Changed by bob');
        self::assertSame('lapsed', $this->state($refused));

        // alice saved and left (from the page she got after saving): bob's refused form was loaded before her changes
        $this->actAs('alice');
        $this->post($this->url('lock/release'), $alicesPage);

        $this->actAs('bob');
        $crawler = $this->submit($refused, 'Changed by bob');
        self::assertStringContainsString('so your changes were not saved', $this->alerts($crawler));
        self::assertSame('lapsed', $this->state($crawler));
        self::assertSame('Changed by alice', $this->title());
    }

    public function testAFormShownAgainWithValidationErrorsKeepsTheLockOfItsPage(): void
    {
        $this->actAs('alice');
        $page    = $this->client->request('GET', $this->url('edit'));
        $invalid = $this->submit($page, '');
        self::assertResponseIsSuccessful();
        self::assertSame('own', $this->state($invalid));
        self::assertSame($this->lockId($page), $this->lockId($invalid));

        $this->actAs('bob');
        self::assertSame('foreign', $this->state($this->client->request('GET', $this->url('edit'))));

        $this->actAs('alice');
        $this->submit($invalid, 'Changed by alice');
        self::assertSame('Changed by alice', $this->title());
    }

    public function testTheAssociationWidgetStillReloadsItsField(): void
    {
        // what the admin's widget does after its modal saved: it posts the whole edit form, the hidden field of the lock
        // included, and renders the field again
        $this->assignCategory('News');

        $this->actAs('alice');
        $page   = $this->client->request('GET', $this->url('edit'));
        $form   = $page->selectButton('btn_update_and_edit')->form();
        $uniqid = strstr($this->titleField($page), '[', true);
        $this->client->request('POST', '/admin/core/get-form-field-element?' . http_build_query([
            '_vivace_admin' => ArticleAdmin::class,
            'elementId'     => $uniqid . '_category',
            'objectId'      => $this->id,
            'uniqid'        => $uniqid,
        ]), $form->getPhpValues() + ['_xml_http_request' => 'true'], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('News', (string) $this->client->getResponse()->getContent());

        $this->post($this->url('lock/heartbeat'), $page);
        self::assertResponseIsSuccessful();
    }

    public function testAReleaseFromAnOlderPageArrivingAfterAReloadKeepsTheLock(): void
    {
        // the browser loads the page anew before it sends the release of the page it leaves
        $this->actAs('alice');
        $oldPage = $this->client->request('GET', $this->url('edit'));
        $newPage = $this->client->request('GET', $this->url('edit'));
        self::assertSame($this->lockId($oldPage), $this->lockId($newPage));
        $this->post($this->url('lock/release'), $oldPage);
        self::assertResponseStatusCodeSame(204);

        $this->actAs('bob');
        self::assertSame('foreign', $this->state($this->client->request('GET', $this->url('edit'))));

        // the new page releases it when it is left
        $this->actAs('alice');
        $this->post($this->url('lock/release'), $newPage);
        $this->actAs('bob');
        self::assertSame('own', $this->state($this->client->request('GET', $this->url('edit'))));
    }

    public function testClosingTheOlderOfTwoTabsKeepsTheLockForTheOtherOne(): void
    {
        $this->actAs('alice');
        $olderTab = $this->client->request('GET', $this->url('edit'));
        $newerTab = $this->client->request('GET', $this->url('edit'));
        $this->post($this->url('lock/release'), $olderTab);

        $this->actAs('bob');
        self::assertSame('foreign', $this->state($this->client->request('GET', $this->url('edit'))));

        // the newer tab is closed as well, the older one comes back (back/forward cache): it resumes the lock and
        // releases it when it is left
        $this->actAs('alice');
        $this->post($this->url('lock/release'), $newerTab);
        $this->post($this->url('lock/heartbeat'), $olderTab);
        self::assertResponseIsSuccessful();
        $this->post($this->url('lock/release'), $olderTab);

        $this->actAs('bob');
        self::assertSame('own', $this->state($this->client->request('GET', $this->url('edit'))));
    }

    public function testAPageReleasesOnlyItsOwnLock(): void
    {
        $this->actAs('alice');
        $oldPage = $this->client->request('GET', $this->url('edit'));
        $this->post($this->url('lock/release'), $oldPage);

        $this->actAs('bob');
        $this->post($this->url('lock/release'), $this->client->request('GET', $this->url('edit')));

        // alice opens the record again: a new lock, which her old page does not release
        $this->actAs('alice');
        $newPage = $this->client->request('GET', $this->url('edit'));
        self::assertNotSame($this->lockId($oldPage), $this->lockId($newPage));
        $this->post($this->url('lock/release'), $oldPage);
        self::assertResponseStatusCodeSame(204);

        $this->actAs('bob');
        self::assertSame('foreign', $this->state($this->client->request('GET', $this->url('edit'))));
    }

    public function testAnotherUserCannotDelete(): void
    {
        // bob opens the confirmation before alice starts editing
        $this->actAs('bob');
        $confirmation = $this->client->request('GET', $this->url('delete'));

        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('bob');
        $this->client->submit($confirmation->selectButton('btn_delete')->form());

        self::assertResponseRedirects('/admin/tests/app/article/list');
        self::assertStringContainsString('it cannot be deleted right now', $this->alerts($this->client->followRedirect()));
        self::assertSame('First', $this->title());
    }

    public function testTheUserWhoEditsMayDelete(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));
        $confirmation = $this->client->request('GET', $this->url('delete'));
        $this->client->submit($confirmation->selectButton('btn_delete')->form());

        $this->assertRedirectsToTheList();
        self::assertNull($this->title());
    }

    public function testACustomActionIsRefusedWhileSomeoneElseEditsTheRecord(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('bob');
        $this->client->request('POST', $this->url('publish'));

        self::assertResponseRedirects($this->url('show'));
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('alice has been editing this item since', $this->alerts($crawler));
        self::assertStringContainsString('so it cannot be changed right now', $this->alerts($crawler));
        self::assertSame('draft', $this->storedStatus());
    }

    public function testTheUserWhoEditsMayRunACustomAction(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));
        $this->client->request('POST', $this->url('publish'));

        self::assertResponseRedirects($this->url('show'));
        self::assertSame('published', $this->storedStatus());
    }

    public function testACustomActionRefusedForTheUserInAnotherBrowserSaysSo(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('alice', 'laptop');
        $this->client->request('POST', $this->url('publish'));

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('You have been editing this item in another browser since', $this->alerts($crawler));
        self::assertStringContainsString('so it cannot be changed here right now', $this->alerts($crawler));
        self::assertSame('draft', $this->storedStatus());
    }

    public function testACustomActionWithoutTheAttributeOnlyHasTheSafetyNet(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        // the extension's preUpdate() refuses the change, but the action does not expect its exception
        $this->actAs('bob');
        $this->client->request('POST', $this->url('archive'));

        self::assertResponseStatusCodeSame(500);
        self::assertSame('draft', $this->storedStatus());
    }

    public function testInlineEditingIsRefused(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('bob');
        $this->editInline('Changed by bob');

        self::assertResponseStatusCodeSame(409);
        self::assertSame('First', $this->title());
    }

    public function testBatchActionsSkipTheLockedRecords(): void
    {
        $second = $this->createArticle('Second');

        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('bob');
        $crawler = $this->batchDelete([$this->id, $second], false);

        self::assertStringContainsString('One item was skipped because it is being edited right now.', $this->alerts($crawler));
        self::assertSame('First', $this->title());
        self::assertNull($this->title($second));
    }

    public function testBatchActionsOnAllElementsStopWhenOneIsLocked(): void
    {
        $second = $this->createArticle('Second');

        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('bob');
        $this->batchDelete([], true);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('First', $this->title());
        self::assertSame('Second', $this->title($second));
    }

    public function testTheHeartbeatKeepsTheLockAndTellsTheOtherUser(): void
    {
        $this->actAs('alice');
        $alicesPage = $this->client->request('GET', $this->url('edit'));
        $this->post($this->url('lock/heartbeat'), $alicesPage);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"locked":true', (string) $this->client->getResponse()->getContent());

        $this->actAs('bob');
        $bobsPage = $this->client->request('GET', $this->url('edit'));
        $this->post($this->url('lock/heartbeat'), $bobsPage);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('alice is editing this item now', (string) $this->client->getResponse()->getContent());
    }

    public function testTheHeartbeatNeedsTheToken(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));
        $this->client->request('POST', $this->url('lock/heartbeat'), ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testReleasingFreesTheRecord(): void
    {
        $this->actAs('alice');
        $this->post($this->url('lock/release'), $this->client->request('GET', $this->url('edit')));
        self::assertResponseStatusCodeSame(204);

        $this->actAs('bob');
        self::assertSame('own', $this->state($this->client->request('GET', $this->url('edit'))));
    }

    public function testAnotherUserCannotReleaseTheLock(): void
    {
        $this->actAs('alice');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('bob');
        $this->post($this->url('lock/release'), $this->client->request('GET', $this->url('edit')));
        self::assertResponseStatusCodeSame(204);

        self::assertSame('foreign', $this->state($this->client->request('GET', $this->url('edit'))));
    }

    public function testSavingAndGoingToTheListReleasesTheLock(): void
    {
        $this->actAs('alice');
        $form = $this->client->request('GET', $this->url('edit'))->selectButton('btn_update_and_list')->form();
        $this->client->submit($form);
        $this->assertRedirectsToTheList();

        $this->actAs('bob');
        self::assertSame('own', $this->state($this->client->request('GET', $this->url('edit'))));
    }

    public function testSavingAndStayingKeepsTheLock(): void
    {
        $this->actAs('alice');
        $page = $this->client->request('GET', $this->url('edit'));
        $form = $page->selectButton('btn_update_and_edit')->form();
        $form[$this->titleField($page)] = 'Changed by alice';
        $this->client->submit($form);
        self::assertSame('Changed by alice', $this->title());

        $this->actAs('bob');
        self::assertSame('foreign', $this->state($this->client->request('GET', $this->url('edit'))));
    }

    public function testAModalOfARecordSomeoneElseEditsShowsTheMessageInThePage(): void
    {
        $category = $this->createCategory('News');

        $this->actAs('alice');
        $this->xhr('GET', $this->categoryUrl($category, 'edit'));

        $this->actAs('bob');
        $modal = $this->xhr('GET', $this->categoryUrl($category, 'edit'));

        self::assertSame('foreign', $this->state($modal));
        self::assertStringContainsString('alice has been editing this item since', (string) $this->lockField($modal)->attr('data-vivace-admin-lock-message-value'));
        self::assertSame('', $this->alerts($this->client->request('GET', '/admin/tests/app/category/list')), 'no flash message left for the next page');
    }

    public function testSavingInAModalReleasesTheLock(): void
    {
        $category = $this->createCategory('News');

        $this->actAs('alice');
        $modal = $this->xhr('GET', $this->categoryUrl($category, 'edit'));
        $this->submitInModal($modal, 'Sports');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"result":"ok"', (string) $this->client->getResponse()->getContent());

        $this->actAs('bob');
        self::assertSame('own', $this->state($this->client->request('GET', $this->categoryUrl($category, 'edit'))));
    }

    public function testAModalWhoseFormIsRefusedGetsTheMessage(): void
    {
        $category = $this->createCategory('News');

        $this->actAs('bob');
        $modal = $this->xhr('GET', $this->categoryUrl($category, 'edit'));
        $this->post($this->categoryUrl($category, 'lock/release'), $modal);

        $this->actAs('alice');
        $this->client->request('GET', $this->categoryUrl($category, 'edit'));

        $this->actAs('bob');
        $this->submitInModal($modal, 'Sports');
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('alice has been editing this item since', (string) $this->client->getResponse()->getContent());
        self::assertSame('News', $this->entityManager()->getConnection()->fetchOne('SELECT name FROM category WHERE id = ?', [$category]));
    }

    public function testTheSameArticleThroughTheChildAdminOfItsCategoryHasOneLock(): void
    {
        $category = $this->assignCategory('News');

        $this->actAs('alice');
        self::assertSame('own', $this->state($this->client->request('GET', $this->childUrl($category, 'edit'))));

        $this->actAs('bob');
        self::assertSame('foreign', $this->state($this->client->request('GET', $this->url('edit'))));
        self::assertSame('foreign', $this->state($this->client->request('GET', $this->childUrl($category, 'edit'))));
    }

    public function testTheChildAdminKeepsAndReleasesTheLockOfItsPage(): void
    {
        $category = $this->assignCategory('News');

        $this->actAs('alice');
        $page = $this->client->request('GET', $this->childUrl($category, 'edit'));
        self::assertStringEndsWith(\sprintf('/category/%d/article/%d/lock/heartbeat', $category, $this->id), (string) $this->lockField($page)->attr('data-vivace-admin-lock-heartbeat-url-value'));

        $this->post($this->childUrl($category, 'lock/heartbeat'), $page);
        self::assertResponseIsSuccessful();
        $this->post($this->childUrl($category, 'lock/release'), $page);
        self::assertResponseStatusCodeSame(204);

        $this->actAs('bob');
        self::assertSame('own', $this->state($this->client->request('GET', $this->url('edit'))));
    }

    public function testTheChildAdminSavesOnlyWhileItsPageHoldsTheLock(): void
    {
        $category = $this->assignCategory('News');

        $this->actAs('alice');
        $page = $this->client->request('GET', $this->childUrl($category, 'edit'));
        $page = $this->submit($page, 'Changed by alice');
        self::assertSame('Changed by alice', $this->title());
        $this->post($this->childUrl($category, 'lock/release'), $page);

        // bob edits the article through the other admin, alice's page lost its lock
        $this->actAs('bob');
        $this->submit($this->client->request('GET', $this->url('edit')), 'Changed by bob', 'btn_update_and_list');

        $this->actAs('alice');
        $crawler = $this->submit($page, 'Changed again by alice');
        self::assertStringContainsString('so your changes were not saved', $this->alerts($crawler));
        self::assertSame('lapsed', $this->state($crawler));
        self::assertSame('Changed by bob', $this->title());
    }

    public function testAnEmbeddedAdminFormTakesNoLockOfItsOwn(): void
    {
        $author = $this->assignAuthor('Ann');

        $this->actAs('alice');
        $page = $this->client->request('GET', $this->url('edit'));
        // lockField() asserts there is one field only, the one of the article
        self::assertSame('own', $this->state($page));
        self::assertCount(1, $page->filter('input[name$="[author][name]"]'), 'the embedded form is there');

        $this->actAs('bob');
        self::assertSame('own', $this->state($this->client->request('GET', $this->authorUrl($author, 'edit'))), 'the author is not locked');
    }

    public function testAFormWithAnEmbeddedAdminFormIsSavedAndRefusedAsAWhole(): void
    {
        $author = $this->assignAuthor('Ann');

        $this->actAs('alice');
        $page = $this->client->request('GET', $this->url('edit'));
        $form = $page->selectButton('btn_update_and_edit')->form();
        $form[(string) $page->filter('input[name$="[author][name]"]')->attr('name')] = 'Ann Smith';
        $this->client->submit($form);
        $page = $this->client->followRedirect();
        self::assertSame('Ann Smith', $this->authorName($author));

        // alice leaves, bob takes the article over: her old page is refused once, as a whole
        $this->post($this->url('lock/release'), $page);
        $this->actAs('bob');
        $this->client->request('GET', $this->url('edit'));

        $this->actAs('alice');
        $form = $page->selectButton('btn_update_and_edit')->form();
        $form[(string) $page->filter('input[name$="[author][name]"]')->attr('name')] = 'Ann Jones';
        $crawler = $this->client->submit($form);

        self::assertSame(1, substr_count((string) $this->lockField($crawler)->closest('form')?->text(), 'bob has been editing this item since'), 'once, not again at the embedded form');
        self::assertSame('Ann Smith', $this->authorName($author));
    }

    /**
     * Switches to a user in a browser: logs them in the first time, gives them their session back afterwards.
     */
    private function actAs(string $user, string $browser = 'browser'): void
    {
        $cookieJar = $this->client->getCookieJar();
        if (null !== $this->user) {
            $this->sessions[$this->user] = array_values($cookieJar->all());
        }
        $cookieJar->clear();
        $this->user = $user . ' in ' . $browser;

        if (isset($this->sessions[$this->user])) {
            foreach ($this->sessions[$this->user] as $cookie) {
                $cookieJar->set($cookie);
            }

            return;
        }

        $userProvider = self::getContainer()->get('security.user.provider.concrete.in_memory');
        self::assertInstanceOf(UserProviderInterface::class, $userProvider);
        $this->client->loginUser($userProvider->loadUserByIdentifier($user));
    }

    /**
     * A request of the Stimulus controller (public/app.js), with the CSRF token, the id of the page's lock and the
     * token of the page.
     */
    private function post(string $url, Crawler $page): void
    {
        $this->client->request('POST', $url, [
            '_token' => (string) $this->lockField($page)->attr('data-vivace-admin-lock-token-value'),
            'lock'   => $this->lockId($page),
            'page'   => (string) $this->lockField($page)->attr('data-vivace-admin-lock-page-value'),
        ], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    }

    /**
     * Submits the edit form of the given page with a new title.
     */
    private function submit(Crawler $page, string $title, string $button = 'btn_update_and_edit'): Crawler
    {
        $form = $page->selectButton($button)->form();
        $form[$this->titleField($page)] = $title;
        $crawler = $this->client->submit($form);

        return $this->client->getResponse()->isRedirection() ? $this->client->followRedirect() : $crawler;
    }

    /**
     * Inline editing of the title in the list.
     */
    private function editInline(string $title): void
    {
        $this->client->request('POST', '/admin/core/set-object-field-value', [
            '_vivace_admin' => ArticleAdmin::class,
            'objectId'      => $this->id,
            'field'         => 'title',
            'value'         => $title,
            'context'       => 'list',
        ], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    }

    /**
     * A request of the admin's association widget for its modal.
     */
    private function xhr(string $method, string $url): Crawler
    {
        return $this->client->request($method, $url, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    }

    /**
     * Submits the form in the modal the way the admin's association widget does.
     */
    private function submitInModal(Crawler $modal, string $name): void
    {
        $form = $modal->filter('form')->form();
        $form[(string) $modal->filter('input[name$="[name]"]')->attr('name')] = $name;

        $this->client->request('POST', $form->getUri(), $form->getPhpValues() + ['_xml_http_request' => 'true'], [], [
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_ACCEPT'           => 'application/json',
        ]);
    }

    /**
     * The batch action "delete" from the list, with its confirmation.
     *
     * @param list<int> $ids
     */
    private function batchDelete(array $ids, bool $allElements): Crawler
    {
        $list  = $this->client->request('GET', '/admin/tests/app/article/list');
        $token = (string) $list->filter('form[action*="/batch"] input[name="_vivace_csrf_token"]')->attr('value');

        $confirmation = $this->client->request('POST', '/admin/tests/app/article/batch', [
            'action' => 'delete',
            'idx' => array_map('strval', $ids),
            'all_elements' => $allElements ? '1' : '',
            '_vivace_csrf_token' => $token,
        ]);
        $this->client->submit($confirmation->filter('form[action*="/batch"]')->form());

        return $this->client->getResponse()->isRedirection() ? $this->client->followRedirect() : $this->client->getCrawler();
    }

    /**
     * The admin adds the filters of the list to its redirects.
     */
    private function assertRedirectsToTheList(): void
    {
        self::assertResponseRedirects();
        self::assertStringStartsWith('/admin/tests/app/article/list', (string) $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * The JSON answer to the last request.
     *
     * @return array<mixed>
     */
    private function json(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * The text of all flash messages of the page.
     */
    private function alerts(Crawler $page): string
    {
        return implode("\n", $page->filter('.alert')->each(static fn (Crawler $alert): string => $alert->text()));
    }

    /**
     * The admin's form has no name, its fields are named after the admin's unique id.
     */
    private function titleField(Crawler $page): string
    {
        return (string) $page->filter('input[name$="[title]"]')->attr('name');
    }

    private function lockField(Crawler $page): Crawler
    {
        $field = $page->filter('input[data-controller="vivace-admin-lock"]');
        self::assertCount(1, $field);

        return $field;
    }

    private function state(Crawler $page): ?string
    {
        return $this->lockField($page)->attr('data-vivace-admin-lock-state-value');
    }

    /**
     * The id of the lock the page holds (the value of the hidden field), empty if it holds none.
     */
    private function lockId(Crawler $page): string
    {
        return (string) $this->lockField($page)->attr('value');
    }

    private function url(string $action): string
    {
        return \sprintf('/admin/tests/app/article/%d/%s', $this->id, $action);
    }

    /**
     * The article through the child admin of its category.
     */
    private function childUrl(int $category, string $action): string
    {
        return \sprintf('/admin/tests/app/category/%d/article/%d/%s', $category, $this->id, $action);
    }

    private function authorUrl(int $id, string $action): string
    {
        return \sprintf('/admin/tests/app/author/%d/%s', $id, $action);
    }

    /**
     * Gives the article a new category, returns its id.
     */
    private function assignCategory(string $name): int
    {
        $category = $this->createCategory($name);
        $this->article()->setCategory($this->entityManager()->find(Category::class, $category));
        $this->entityManager()->flush();

        return $category;
    }

    /**
     * Gives the article a new author, returns its id.
     */
    private function assignAuthor(string $name): int
    {
        $author = new Author($name);
        $this->article()->setAuthor($author);
        $this->entityManager()->flush();

        return (int) $author->getId();
    }

    private function authorName(int $id): ?string
    {
        $name = $this->entityManager()->getConnection()->fetchOne('SELECT name FROM author WHERE id = ?', [$id]);

        return false === $name ? null : (string) $name;
    }

    private function article(): Article
    {
        $article = $this->entityManager()->find(Article::class, $this->id);
        self::assertInstanceOf(Article::class, $article);

        return $article;
    }

    private function categoryUrl(int $id, string $action): string
    {
        return \sprintf('/admin/tests/app/category/%d/%s', $id, $action);
    }

    private function createCategory(string $name): int
    {
        $category = new Category($name);
        $this->entityManager()->persist($category);
        $this->entityManager()->flush();

        return (int) $category->getId();
    }

    private function createArticle(string $title): int
    {
        $article = new Article($title);
        $this->entityManager()->persist($article);
        $this->entityManager()->flush();

        return (int) $article->getId();
    }

    /**
     * The status as stored.
     */
    private function storedStatus(): string
    {
        return (string) $this->entityManager()->getConnection()->fetchOne('SELECT status FROM article WHERE id = ?', [$this->id]);
    }

    /**
     * The title as stored, null if the article was deleted.
     */
    private function title(?int $id = null): ?string
    {
        $title = $this->entityManager()->getConnection()
            ->fetchOne('SELECT title FROM article WHERE id = ?', [$id ?? $this->id]);

        return false === $title ? null : (string) $title;
    }

    private function entityManager(): EntityManagerInterface
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $entityManager = $doctrine->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
