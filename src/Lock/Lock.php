<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Lock;

/**
 * A record someone is editing: who (the user identifier, in which browser session; see LockHolder), since when, and
 * until when the lock lasts without a heartbeat of the edit page.
 *
 * The id stays the same while the lock lasts; the edit pages carry it. A lock that was released or has expired no
 * longer keeps anyone out, but it is kept for a while: the pages that held it can resume it with its id, unless
 * someone else took the record or changed it in the meantime. A page that cannot resume its lock was loaded before
 * those changes and may not save.
 *
 * The page is the one that took the lock or resumed it last (each page the server renders gets a token of its own).
 * Only that page releases it: the release an older page sends when it is left may arrive after a newer page in the
 * same browser took the lock (a reload, another tab), and would take the lock away from that page.
 */
final readonly class Lock
{
    /**
     * How long a released or expired lock is kept for its pages.
     */
    public const KEPT_FOR = '+1 day';

    public function __construct(
        public string $key,
        public string $id,
        public string $owner,
        public ?string $browser,
        public \DateTimeImmutable $since,
        public \DateTimeImmutable $expiresAt,
        public bool $released = false,
        public ?string $page = null,
    ) {
    }

    /**
     * A new lock, with an id of its own.
     */
    public static function take(string $key, string $owner, ?string $browser, \DateTimeImmutable $now, \DateTimeImmutable $expiresAt, ?string $page = null): self
    {
        return new self($key, bin2hex(random_bytes(16)), $owner, $browser, $now, $expiresAt, false, $page);
    }

    /**
     * The user holds the lock, in this browser session or in another one.
     */
    public function isOwnedBy(?string $user): bool
    {
        return $user === $this->owner;
    }

    /**
     * The user holds the lock in this browser session: the lock is theirs here.
     */
    public function belongsTo(?string $user, ?string $browser): bool
    {
        return $this->isOwnedBy($user) && $browser === $this->browser;
    }

    /**
     * Neither released nor expired: only a held lock keeps others out.
     */
    public function isHeld(\DateTimeImmutable $now): bool
    {
        return !$this->released && $this->expiresAt > $now;
    }

    /**
     * The same lock, held until the given time: extended by a heartbeat (it keeps its start), or resumed after it was
     * released or had expired (it starts anew). With a page, that page releases it from now on.
     */
    public function heldUntil(\DateTimeImmutable $now, \DateTimeImmutable $expiresAt, ?string $page = null): self
    {
        return new self($this->key, $this->id, $this->owner, $this->browser, $this->isHeld($now) ? $this->since : $now, $expiresAt, false, $page ?? $this->page);
    }

    public function released(): self
    {
        return new self($this->key, $this->id, $this->owner, $this->browser, $this->since, $this->expiresAt, true, $this->page);
    }

    /**
     * Whether a release from the given page counts (without a page: a release by the server, which always counts).
     */
    public function isReleasableBy(?string $page): bool
    {
        return null === $page || null === $this->page || $page === $this->page;
    }

    /**
     * Until when the store keeps the lock, held or not.
     */
    public function keptUntil(): \DateTimeImmutable
    {
        return $this->expiresAt->modify(self::KEPT_FOR);
    }
}
