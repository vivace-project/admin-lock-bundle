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
 * Where the locks live. They have to be shared by all web servers of an application.
 *
 * A lock is kept until Lock::keptUntil(), also after it was released or has expired (find() returns it then as well);
 * after that it may disappear.
 */
interface LockStoreInterface
{
    public function find(string $key): ?Lock;

    public function save(Lock $lock): void;

    public function remove(string $key): void;
}
