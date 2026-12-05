Storing Locks
=============

The bundle keeps its locks in a PSR-6 cache pool of your application, so it
needs no database table and no migration. By default it uses ``cache.app``.

Choosing a Cache Pool
---------------------

The option ``cache_pool`` takes the service id of the pool. A pool of their own
keeps the locks apart from the other items of your application:

.. code-block:: yaml

    # config/packages/cache.yaml
    framework:
        cache:
            pools:
                app.locks:
                    adapter: cache.adapter.filesystem

.. code-block:: yaml

    # config/packages/vivace_admin_lock.yaml
    vivace_admin_lock:
        cache_pool: app.locks

Several Web Servers
-------------------

All web servers of an application must see the same locks. ``cache.app`` and
the filesystem adapter keep their items in a directory on each server, so with
several web servers a lock taken on one of them would be unknown to the others.
Give the locks a pool on an adapter that all servers share, such as Redis or a
database:

.. code-block:: yaml

    # config/packages/cache.yaml
    framework:
        cache:
            pools:
                app.locks:
                    adapter: cache.adapter.redis
                    provider: '%env(REDIS_URL)%'

.. code-block:: yaml

    # config/packages/vivace_admin_lock.yaml
    vivace_admin_lock:
        cache_pool: app.locks

Deployments
-----------

Losing the locks is not harmless: a page whose lock is gone can no longer
resume it, so every edit page that is open at that moment loses its lock and
can no longer save (see :doc:`/edit-page`). This happens when the pool is
cleared (``cache:pool:clear``), and also when its items live in the cache
directory of the application and a deployment clears that directory or starts
with a new one. Keep the locks in a pool that survives your deployments, such as
Redis or a database.

What a Lock Stores
------------------

The bundle stores one item per locked record, under a key that it derives from
the class and the identifier of the record. The item holds the user identifier
of the owner, a random token of the owner's browser session, when the lock was
taken, until when it lasts without a heartbeat, whether it was released, and
which page holds it.

A lock that was released or has expired no longer keeps anyone out, but the
bundle keeps it for one more day, so that the pages that held it can resume it
(see :doc:`/edit-page`). After that, the cache pool may remove it.

.. note::

    Reading and writing an item of a cache pool are two steps. Two users who
    open the same record at the very same moment can therefore both get the
    lock. The heartbeat tells the one who lost within ``heartbeat`` seconds, and
    saving is refused for them.

Using a Store of Your Own
-------------------------

The locks are read and written through
``Vivace\AdminLockBundle\Lock\LockStoreInterface``, a service alias of the cache
store ``vivace_admin_lock.store``. To keep the locks elsewhere, for example in a
store that reads and writes in one atomic step, implement the interface and
point the alias to your service:

.. code-block:: yaml

    # config/services.yaml
    services:
        Vivace\AdminLockBundle\Lock\LockStoreInterface: '@App\Lock\DatabaseLockStore'

The interface has three methods: ``find()`` returns the
``Vivace\AdminLockBundle\Lock\Lock`` of a key or ``null``, ``save()`` stores a
lock and ``remove()`` deletes the lock of a key. A store must return a lock
until ``Lock::keptUntil()``, also after it was released or has expired; after
that it may forget it. The option ``cache_pool`` has no effect then.
