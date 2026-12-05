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
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Yaml\Yaml;
use Vivace\AdminLockBundle\Lock\Lock;
use Vivace\AdminLockBundle\Lock\LockHolder;
use Vivace\AdminLockBundle\Lock\LockMessages;

/**
 * With the bundle's translations. The messages are for bob.
 */
final class LockMessagesTest extends TestCase
{
    private const TRANSLATIONS = __DIR__ . '/../../../translations/VivaceAdminLockBundle.%s.yaml';

    public function testTheUserIdentifierIsEscapedForFlashMessages(): void
    {
        $message = $this->messages()->html('not_saved', $this->lock('<b>o\'brien</b>'));

        self::assertStringStartsWith('&lt;b&gt;o&#039;brien&lt;/b&gt; has been editing this item since 10:15', $message);
    }

    public function testTheUserIdentifierStaysPlainTextForScriptsAndJson(): void
    {
        $message = $this->messages()->text('lost', $this->lock('<b>o\'brien</b>'));

        self::assertSame('<b>o\'brien</b> is editing this item now. Your changes can no longer be saved.', $message);
    }

    public function testMessagesWithoutALock(): void
    {
        self::assertStringStartsWith('Someone else may have changed this item', $this->messages()->plain('lapsed'));
        self::assertStringStartsWith('Someone else may have changed this item', $this->messages()->plain('not_saved_lapsed'));
        self::assertSame('One item was skipped because it is being edited right now.', $this->messages()->count('batch_skipped', 1));
        self::assertSame('3 items were skipped because they are being edited right now.', $this->messages()->count('batch_skipped', 3));
    }

    public function testALockOfTheUserInAnotherBrowserAddressesThem(): void
    {
        self::assertSame(
            'You are editing this item in another browser now. Your changes here can no longer be saved.',
            $this->messages()->text('lost', $this->lock('bob')),
        );
        self::assertStringStartsWith('Sie bearbeiten dieses Element seit 10:15 in einem anderen Browser', $this->messages('de')->html('edit_waiting', $this->lock('bob')));
    }

    public function testEveryMessageAboutALockHasAVariantForTheUserInAnotherBrowser(): void
    {
        $english = Yaml::parseFile(\sprintf(self::TRANSLATIONS, 'en'));
        self::assertIsArray($english);
        self::assertIsArray($english['lock']);

        foreach ($english['lock'] as $key => $message) {
            self::assertIsString($message);
            if (str_contains($message, '%owner%')) {
                self::assertArrayHasKey($key . '_self', $english['lock']);
            }
        }
    }

    public function testInGerman(): void
    {
        self::assertSame(
            'alice bearbeitet dieses Element jetzt. Ihre Änderungen können nicht mehr gespeichert werden.',
            $this->messages('de')->text('lost', $this->lock('alice')),
        );
    }

    public function testEveryMessageIsTranslatedIntoGerman(): void
    {
        $english = Yaml::parseFile(\sprintf(self::TRANSLATIONS, 'en'));
        $german  = Yaml::parseFile(\sprintf(self::TRANSLATIONS, 'de'));
        self::assertIsArray($english);
        self::assertIsArray($german);
        self::assertIsArray($english['lock']);
        self::assertIsArray($german['lock']);

        self::assertSame(array_keys($english['lock']), array_keys($german['lock']));
    }

    private function messages(string $locale = 'en'): LockMessages
    {
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', \sprintf(self::TRANSLATIONS, $locale), $locale, LockMessages::DOMAIN);

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('bob', null), 'main'));

        return new LockMessages($translator, new LockHolder($tokenStorage, new RequestStack()));
    }

    private function lock(string $owner): Lock
    {
        $since = new \DateTimeImmutable('2026-11-20 10:15:00');

        return Lock::take('App\Entity\Article#42', $owner, null, $since, $since->modify('+300 seconds'));
    }
}
