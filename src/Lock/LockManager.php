<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Lock;

use Psr\Clock\ClockInterface;
use Vivace\AdminBundle\Admin\AdminInterface;
use Vivace\AdminBundle\Model\ProxyResolverInterface;

/**
 * The locks of the records being edited, held by the user of the current request in their browser session
 * (LockHolder): a lock of the same user in another browser keeps them out like the lock of anyone else.
 *
 * A lock belongs to the record, not to the admin: the class of the object and its identifier, so the same record
 * edited through two admins (a child admin, for example) has one lock. Without a logged-in user nothing is locked.
 *
 * An edit page holds the lock with its id (Lock). It may save only as long as it can keep or resume that lock: if
 * someone else took the record or changed it in the meantime, the page was loaded before those changes. Each page the
 * server renders has a token of its own ($page); only the page that took or resumed the lock last releases it.
 */
final class LockManager
{
    public function __construct(
        private readonly LockStoreInterface $store,
        private readonly LockHolder $holder,
        private readonly ClockInterface $clock,
        private readonly int $ttl,
    ) {
    }

    /**
     * A logged-in user and an object with identifier: the record can be locked.
     *
     * @param AdminInterface<object> $admin
     */
    public function isLockable(AdminInterface $admin, object $object): bool
    {
        return null !== $this->holder->user() && null !== $this->key($admin, $object);
    }

    /**
     * Opening the edit page: takes the lock for the current user, extends theirs, or resumes it if it was released or
     * had expired (their other pages in this browser keep it then), unless someone else holds it. The page releases it
     * from now on. Returns the lock, the user's own or the other one's, or null without a user or for an object without
     * identifier.
     *
     * With $takeOver the user takes the record over from their own lock in another browser: they get a new lock, and
     * the pages there can no longer save. The lock of another user stays.
     *
     * @param AdminInterface<object> $admin
     */
    public function acquire(AdminInterface $admin, object $object, ?string $page = null, bool $takeOver = false): ?Lock
    {
        $user    = $this->holder->user();
        $browser = $this->holder->browser();
        $key     = $this->key($admin, $object);
        if (null === $user || null === $key) {
            return null;
        }

        $now  = $this->clock->now();
        $lock = $this->store->find($key);
        if (null !== $lock && $lock->isHeld($now) && !$lock->belongsTo($user, $browser) && !($takeOver && $lock->isOwnedBy($user))) {
            return $lock;
        }

        $lock = null !== $lock && $lock->belongsTo($user, $browser)
            ? $lock->heldUntil($now, $this->expiresAt($now), $page)
            : Lock::take($key, $user, $browser, $now, $this->expiresAt($now), $page);
        $this->store->save($lock);

        return $lock;
    }

    /**
     * An edit page that holds the lock with the given id (heartbeat, submitted form): extends it, or resumes it if it
     * was released or had expired and nobody took the record or changed it since. A page that resumes the lock
     * releases it from now on, and so does a new page ($newPage: the response to a submitted form). Returns the lock,
     * the lock of someone else who holds it now (also the user in another browser), or null if the page lost its lock
     * (also without a user or for an object without identifier, see isLockable()).
     *
     * @param AdminInterface<object> $admin
     */
    public function resume(AdminInterface $admin, object $object, string $id, ?string $page = null, bool $newPage = false): ?Lock
    {
        $user    = $this->holder->user();
        $browser = $this->holder->browser();
        $key     = $this->key($admin, $object);
        if (null === $user || null === $key) {
            return null;
        }

        $now  = $this->clock->now();
        $lock = $this->store->find($key);
        if (null !== $lock && $lock->isHeld($now) && !$lock->belongsTo($user, $browser)) {
            return $lock;
        }

        // gone, or taken after the page was loaded (by someone else in between, or anew by this user)
        if (null === $lock || !$lock->belongsTo($user, $browser) || $lock->id !== $id) {
            return null;
        }

        $lock = $lock->heldUntil($now, $this->expiresAt($now), $newPage || !$lock->isHeld($now) ? $page : null);
        $this->store->save($lock);

        return $lock;
    }

    /**
     * The lock of someone else, if someone else is editing the record: another user, or the user in another browser.
     *
     * @param AdminInterface<object> $admin
     */
    public function foreignLock(AdminInterface $admin, object $object): ?Lock
    {
        $lock = $this->find($admin, $object);
        if (null === $lock || !$lock->isHeld($this->clock->now()) || $this->isOwn($lock)) {
            return null;
        }

        return $lock;
    }

    /**
     * The lock is the user's own in this browser.
     */
    public function isOwn(Lock $lock): bool
    {
        return $lock->belongsTo($this->holder->user(), $this->holder->browser());
    }

    /**
     * The lock is the user's own, but in another browser: they may take the record over (acquire()).
     */
    public function isOwnElsewhere(Lock $lock): bool
    {
        return $lock->isOwnedBy($this->holder->user()) && !$this->isOwn($lock);
    }

    /**
     * The user left the edit page: releases their lock, so others can take the record. With an id only that lock (a
     * page releases its own lock, not a newer one), with a page only if that page took or resumed it last (not an
     * older page whose release arrives late). The pages that held it can still resume it, see Lock.
     *
     * @param AdminInterface<object> $admin
     */
    public function release(AdminInterface $admin, object $object, ?string $id = null, ?string $page = null): void
    {
        $lock = $this->find($admin, $object);
        if (null !== $lock && $this->isOwn($lock) && (null === $id || $id === $lock->id)
            && $lock->isReleasableBy($page) && !$lock->released) {
            $this->store->save($lock->released());
        }
    }

    /**
     * The record was changed elsewhere (inline editing in the list, a batch action): a lock that was released or has
     * expired can no longer be resumed by its pages. A held lock stays.
     *
     * @param AdminInterface<object> $admin
     */
    public function invalidate(AdminInterface $admin, object $object): void
    {
        $lock = $this->find($admin, $object);
        if (null !== $lock && !$lock->isHeld($this->clock->now())) {
            $this->store->remove($lock->key);
        }
    }

    /**
     * The record was deleted: its lock goes with it, whoever holds it.
     *
     * @param AdminInterface<object> $admin
     */
    public function remove(AdminInterface $admin, object $object): void
    {
        $key = $this->key($admin, $object);
        if (null !== $key) {
            $this->store->remove($key);
        }
    }

    /**
     * @param AdminInterface<object> $admin
     */
    private function find(AdminInterface $admin, object $object): ?Lock
    {
        $key = $this->key($admin, $object);

        return null === $key ? null : $this->store->find($key);
    }

    private function expiresAt(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(\sprintf('+%d seconds', $this->ttl));
    }

    /**
     * @param AdminInterface<object> $admin
     */
    private function key(AdminInterface $admin, object $object): ?string
    {
        $id = $admin->getNormalizedIdentifier($object);
        if (null === $id || '' === $id) {
            return null;
        }

        $modelManager = $admin->getModelManager();
        $class        = $modelManager instanceof ProxyResolverInterface ? $modelManager->getRealClass($object) : $object::class;

        return $class . '#' . $id;
    }
}
