<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Attribute;

/**
 * On a custom action of an admin controller that changes the record of its route (the "{id}" of the admin): the
 * action is refused while someone else is editing the record, like deleting it (LockActionListener,
 * LockAdminExtension::beforeAction()). "access" is the permission the user needs for the action; without it the
 * controller answers as usual, and nothing is said about the lock.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class RefuseWhileLocked
{
    public function __construct(
        public string $access = 'edit',
    ) {
    }
}
