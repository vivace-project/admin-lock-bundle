<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Vivace\AdminBundle\Admin\AdminInterface;
use Vivace\AdminBundle\Request\AdminFetcherInterface;
use Vivace\AdminLockBundle\Admin\LockAdminExtension;
use Vivace\AdminLockBundle\Lock\LockManager;
use Vivace\AdminLockBundle\Lock\LockMessages;

/**
 * The requests of an open edit page (Stimulus controller in public/app.js): the heartbeat that keeps the page's lock,
 * and the release when the page is left. Both carry the id of the page's lock (parameter "lock") and the token of the
 * page (parameter "page", see Lock). The routes belong to each admin with the extension
 * (LockAdminExtension::configureRoutes()).
 */
final class LockController
{
    public const TOKEN_ID = 'vivace_admin_lock';

    /**
     * Request parameters: the id of the page's lock, the token of the page.
     */
    public const LOCK_PARAMETER = 'lock';

    public const PAGE_PARAMETER = 'page';

    public function __construct(
        private readonly AdminFetcherInterface $adminFetcher,
        private readonly LockManager $locks,
        private readonly LockMessages $messages,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly LockAdminExtension $extension,
    ) {
    }

    /**
     * Extends the page's lock, or resumes it if it was released or had expired and nobody took the record or changed
     * it since. 409 if someone else holds the lock now ("free": false; with the "link" that takes the record over if it
     * is the user in another browser), or if the page lost its lock (it was loaded before those changes; "free": true,
     * nobody else holds it).
     *
     * A read-only edit page (someone else was editing the record when it was opened) asks without a lock: it gets 409
     * either way, and loads itself anew once the record is free. Without a matching id the request takes and extends
     * no lock.
     */
    public function heartbeat(Request $request): JsonResponse
    {
        [$admin, $object] = $this->resolve($request);

        if (!$this->locks->isLockable($admin, $object)) {
            return new JsonResponse(['locked' => false]);
        }

        $lock = $this->locks->resume($admin, $object, $this->parameter($request, self::LOCK_PARAMETER) ?? '', $this->parameter($request, self::PAGE_PARAMETER));
        if (null === $lock) {
            return new JsonResponse(['locked' => false, 'free' => true, 'message' => $this->messages->plain('lapsed')], Response::HTTP_CONFLICT);
        }

        if (!$this->locks->isOwn($lock)) {
            $answer = ['locked' => false, 'free' => false, 'message' => $this->messages->text('lost', $lock)];
            $link   = $this->extension->takeOverLink($admin, $object, $lock);

            return new JsonResponse(null === $link ? $answer : $answer + ['link' => $link], Response::HTTP_CONFLICT);
        }

        return new JsonResponse(['locked' => true, 'expires_at' => $lock->expiresAt->format(\DATE_ATOM)]);
    }

    /**
     * Releases the page's lock, if the page took or resumed it last; a newer lock of the user, the lock a newer page of
     * the user took, and the lock of another user stay.
     */
    public function release(Request $request): Response
    {
        [$admin, $object] = $this->resolve($request);

        $this->locks->release($admin, $object, $this->parameter($request, self::LOCK_PARAMETER) ?? '', $this->parameter($request, self::PAGE_PARAMETER));

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function parameter(Request $request, string $name): ?string
    {
        $value = $request->request->get($name);

        return \is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * @return array{AdminInterface<object>, object}
     */
    private function resolve(Request $request): array
    {
        $token = $request->request->get('_token');
        if (!\is_string($token) || !$this->csrfTokenManager->isTokenValid(new CsrfToken(self::TOKEN_ID, $token))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        try {
            $admin = $this->adminFetcher->get($request);
        }
        catch (\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        $id     = $request->attributes->get($admin->getIdParameter());
        $object = \is_string($id) || \is_int($id) ? $admin->getObject($id) : null;
        if (null === $object) {
            throw new NotFoundHttpException('The object does not exist.');
        }

        $admin->checkAccess('edit', $object);

        return [$admin, $object];
    }
}
