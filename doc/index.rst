VivaceAdminLockBundle
=====================

VivaceAdminLockBundle locks a record in the Vivace admin while someone has its
edit page open. A second user who opens the same record sees the form disabled,
with who is editing it and since when. Once the first user is done, the form
opens for editing by itself, with the current version of the record. Saving,
deleting, inline editing in the list and batch actions leave the record alone
in the meantime.

The bundle is an extension of the admin (``vivace-project/admin-bundle``): you
enable it for the admins whose records should be locked, and your admin classes
stay as they are. It needs no database table, because the locks live in a cache
pool of your application.

Table of Contents
-----------------

* :doc:`Locking Records </locking>` (enabling the lock per admin, how a lock is
  taken, kept and released, users and browsers, taking a record over)
* :doc:`The Edit Page and Conflicts </edit-page>` (the read-only form,
  redirecting, refused saves, tabs and the back button, modals, deleting,
  inline editing, batch actions, messages)
* :doc:`Custom Actions </custom-actions>` (the ``RefuseWhileLocked``
  attribute, permissions, requests of scripts)
* :doc:`Storing Locks </storage>` (cache pools, several web servers,
  deployments, a store of your own)
* :doc:`Security </security>` (logged-in users, sessions, permissions, CSRF
  tokens, shared accounts, changes outside the admin)
* :doc:`Limitations </limitations>` (what the lock does not cover, browsers,
  JavaScript)
* :doc:`Configuration Reference </configuration>` (all options and their
  defaults)

Technical Requirements
----------------------

VivaceAdminLockBundle requires the following:

* PHP 8.4 or higher;
* Symfony 7.4, or 8.1 or higher;
* ``vivace-project/admin-bundle`` 1.x;
* a PSR-6 cache pool for the locks; with several web servers, one that all of
  them share (see :doc:`/storage`);
* a session for the users of the admin, which the admin's usual login keeps.

Installation
------------

Run the following command to install the bundle in your application:

.. code-block:: terminal

    $ composer require vivace-project/admin-lock-bundle

If you use `Symfony Flex`_, the bundle is registered and its assets are
installed. Otherwise, keep reading, because you need to perform some manual
configuration.

The bundle adds its script (``bundles/vivaceadminlock/app.js``) to the admin's
``extra_javascripts`` by itself. It has no routes of its own either: the routes
of the heartbeat and of the release belong to each admin the lock is enabled
for.

Manual Configuration for Applications Not Using Symfony Flex
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Register the bundle in the ``config/bundles.php`` file of your application::

    // config/bundles.php
    return [
        // ...
        Vivace\AdminLockBundle\VivaceAdminLockBundle::class => ['all' => true],
    ];

Then install the assets of the bundle, which puts its script into the
``public/`` directory of your application:

.. code-block:: terminal

    $ php bin/console assets:install

Run this command again after every update of the bundle.

Next Steps
----------

The bundle locks nothing until you enable it for an admin. Start with
:doc:`enabling the lock for your admins </locking>`, then read
:doc:`/edit-page` to learn what your users see. If your application runs on
several web servers, also read :doc:`/storage`.

.. _`Symfony Flex`: https://symfony.com/doc/current/setup/flex.html
