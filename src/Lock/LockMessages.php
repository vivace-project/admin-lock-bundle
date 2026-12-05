<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Lock;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The messages about a lock (translations/), with who holds it and since when. A lock of the user in another browser
 * (LockHolder) has messages of its own, which address them: each message about a lock has a variant "<key>_self".
 */
final class LockMessages
{
    public const DOMAIN = 'VivaceAdminLockBundle';

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly LockHolder $holder,
    ) {
    }

    /**
     * Plain text, for JavaScript (which inserts it as text) and JSON responses.
     */
    public function text(string $message, Lock $lock): string
    {
        return $this->translate($message, $lock->owner, $lock);
    }

    /**
     * For flash messages: the admin's templates print them as HTML, so the user identifier is escaped.
     */
    public function html(string $message, Lock $lock): string
    {
        return $this->translate($message, htmlspecialchars($lock->owner, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'), $lock);
    }

    public function plain(string $message): string
    {
        return $this->translator->trans('lock.' . $message, [], self::DOMAIN);
    }

    /**
     * The admin's own message about an edit form it did not save, as its CRUDController gives it (escaped, for a flash).
     */
    public function adminEditError(string $name): string
    {
        return $this->translator->trans('flash_edit_error', ['%name%' => htmlspecialchars($name, \ENT_QUOTES | \ENT_SUBSTITUTE)], 'VivaceAdminBundle');
    }

    public function count(string $message, int $count): string
    {
        return $this->translator->trans('lock.' . $message, ['%count%' => $count], self::DOMAIN);
    }

    private function translate(string $message, string $owner, Lock $lock): string
    {
        $key = $lock->isOwnedBy($this->holder->user()) ? $message . '_self' : $message;

        return $this->translator->trans('lock.' . $key, ['%owner%' => $owner, '%since%' => $lock->since->format('H:i')], self::DOMAIN);
    }
}
