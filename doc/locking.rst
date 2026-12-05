Locking Records
===============

When two people open the edit page of the same record, the one who saves last
overwrites the changes of the other. The lock prevents this: while one user has
the edit page of a record open, everybody else sees its form disabled and waits
until the record is free.

Enabling the Lock for an Admin
------------------------------

The work is done by the admin extension ``vivace_admin_lock.admin_extension``.
The bundle does not tag it, so it applies to no admin by itself. Select the
admins in the ``extensions`` option of the admin's configuration:

.. code-block:: yaml

    # config/packages/vivace_admin.yaml
    vivace_admin:
        extensions:
            vivace_admin_lock.admin_extension:
                admins:
                    - admin.order
                    - admin.customer
                    - admin.product

Every way of selecting admins that the admin offers for its extensions works
here. For example, enable the lock for all admins, or for the admins whose model
class implements an interface of your own:

.. code-block:: yaml

    # config/packages/vivace_admin.yaml
    vivace_admin:
        extensions:
            vivace_admin_lock.admin_extension:
                global: true
                # or only the admins of some models:
                # implements: [App\Entity\LockableInterface]

Then clear the cache, also in the development environment:

.. code-block:: terminal

    $ php bin/console cache:clear

The admin caches the routes of each admin and renews them when the class of the
admin or of one of its extensions changes, but not when you add an extension in
the configuration. Without the routes of the lock, the edit page fails with an
error that tells you to clear the cache.

How a Lock Is Taken, Kept and Released
--------------------------------------

Opening the edit page of a record takes the lock. While the page stays open, it
sends a heartbeat to the server every 60 seconds (option ``heartbeat``), which
keeps the lock. The lock is released when the user:

* leaves the edit page, for example by following a link or closing the tab;
* saves the form with "Update and close", which goes back to the list;
* deletes the record.

Saving the form with "Update" keeps the lock, because the user stays on the
edit page and may go on editing.

If the browser crashes, the laptop goes to sleep or the connection is lost, the
page can no longer release its lock. The lock then expires 300 seconds after the
last heartbeat (option ``ttl``) and the record is free again.

To change the timing, set both values in seconds:

.. code-block:: yaml

    # config/packages/vivace_admin_lock.yaml
    vivace_admin_lock:
        ttl: 120
        heartbeat: 10

The heartbeat must be shorter than ``ttl``, otherwise locks would expire between
two heartbeats; the bundle refuses such a configuration. ``ttl`` is at least 10
seconds and ``heartbeat`` at least 5.

.. tip::

    A short heartbeat makes a waiting user's form open sooner, because a
    read-only page asks for the record at the same interval. A short ``ttl``
    frees the records of crashed browsers sooner, but a lock also expires sooner
    while a connection is down for a while.

One Lock per Record
-------------------

A lock belongs to the record, not to the admin: the bundle identifies it by the
class of the object and its identifier. The same record edited through two
admins has one lock. For example, an order edited through the order admin and
through the orders of its customer (a child admin) is locked in both places.

Only records that exist are locked. The page that creates a new record takes no
lock, and neither does an edit page opened by a user who is not logged in.

.. _locking-users-and-browsers:

Users and Browsers
------------------

A lock belongs to the user in their browser. The bundle identifies the browser
by the user's session, so:

* the tabs of one browser share the lock: the user may open the same record in
  a second tab and save it there;
* the same user in another browser, on another device or in a private window is
  kept out like anyone else.

The messages address a user whose lock is in another browser in the second
person, for example "You have been editing this item in another browser since
10:15".

Taking a Record Over From Another Browser
-----------------------------------------

A user may have left an edit page open on another device. To let them go on
without walking back to it, the message on the disabled form links to taking the
record over: "Edit it here instead (the other browser can then no longer save
it)". Following the link gives this browser a new lock, and the pages in the
other browser lose theirs: they can no longer save, and they say so with a link
that takes the record back.

Nobody can take over the lock of another user. That lock is released by its
owner or expires after ``ttl``.

If several people share one account, the bundle sees one user in several
browsers, and the link would let them interrupt each other. Turn it off with the
option ``take_over``, see :ref:`security-shared-accounts`.
