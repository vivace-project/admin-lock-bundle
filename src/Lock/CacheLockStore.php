<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Lock;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Locks in a PSR-6 cache pool (option "cache_pool"), each one expiring when it is no longer kept (Lock::keptUntil()).
 * Reading and writing are two steps, so two users who open the same record at the very same moment can both get it;
 * the heartbeat of the edit page then tells the one who lost.
 *
 * A lock is stored as an array, not as an object: a cache entry written by another version of the bundle is then
 * ignored instead of becoming a broken object.
 */
final class CacheLockStore implements LockStoreInterface
{
    /**
     * With microseconds and the offset of the time zone, so a lock comes back as it was saved.
     */
    private const DATE_FORMAT = 'Y-m-d\TH:i:s.uP';

    public function __construct(
        private readonly CacheItemPoolInterface $pool,
    ) {
    }

    public function find(string $key): ?Lock
    {
        $item = $this->pool->getItem($this->itemKey($key));

        return $item->isHit() ? $this->fromArray($key, $item->get()) : null;
    }

    public function save(Lock $lock): void
    {
        $item = $this->pool->getItem($this->itemKey($lock->key));
        $item->set([
            'id'         => $lock->id,
            'owner'      => $lock->owner,
            'browser'    => $lock->browser,
            'since'      => $lock->since->format(self::DATE_FORMAT),
            'expires_at' => $lock->expiresAt->format(self::DATE_FORMAT),
            'released'   => $lock->released,
            'page'       => $lock->page,
        ]);
        $item->expiresAt($lock->keptUntil());
        $this->pool->save($item);
    }

    public function remove(string $key): void
    {
        $this->pool->deleteItem($this->itemKey($key));
    }

    /**
     * PSR-6 keys allow only a few characters, the key of a lock contains a class name and an identifier.
     */
    private function itemKey(string $key): string
    {
        return 'vivace_admin_lock.' . hash('xxh128', $key);
    }

    private function fromArray(string $key, mixed $data): ?Lock
    {
        if (!\is_array($data)
            || !\is_string($data['id'] ?? null) || !\is_string($data['owner'] ?? null)
            || !\is_string($data['since'] ?? null) || !\is_string($data['expires_at'] ?? null)
            || !\is_bool($data['released'] ?? null)
            || !\array_key_exists('browser', $data) || (null !== $data['browser'] && !\is_string($data['browser']))
            || !\array_key_exists('page', $data) || (null !== $data['page'] && !\is_string($data['page']))) {
            return null;
        }

        $since     = \DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $data['since']);
        $expiresAt = \DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $data['expires_at']);
        if (false === $since || false === $expiresAt) {
            return null;
        }

        return new Lock($key, $data['id'], $data['owner'], $data['browser'], $since, $expiresAt, $data['released'], $data['page']);
    }
}
