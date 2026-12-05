<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Lock;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Who edits in the current request: the logged-in user, in their browser session. A lock belongs to both (Lock), so
 * the same user in another browser or on another device is kept out like anyone else, while the tabs of one browser
 * share its session and so the lock.
 *
 * The browser session is a random token the session keeps, not the session's id: Symfony gives the session a new id
 * on login (migrate()), which keeps its attributes, and a new session on logout.
 */
final class LockHolder
{
    private const SESSION_ATTRIBUTE = '_vivace_admin_lock_browser';

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * The identifier of the logged-in user, null without one.
     */
    public function user(): ?string
    {
        $user = $this->tokenStorage->getToken()?->getUserIdentifier();

        return null === $user || '' === $user ? null : $user;
    }

    /**
     * The token of the browser session, taken the first time it is asked for; null for a request without a session.
     */
    public function browser(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request || !$request->hasSession()) {
            return null;
        }

        $session = $request->getSession();
        $browser = $session->get(self::SESSION_ATTRIBUTE);
        if (!\is_string($browser) || '' === $browser) {
            $browser = bin2hex(random_bytes(16));
            $session->set(self::SESSION_ATTRIBUTE, $browser);
        }

        return $browser;
    }
}
