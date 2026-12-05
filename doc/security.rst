Security
========

The lock coordinates the users of the admin. It relies on the admin's security
for who may do what, and it adds no permissions of its own.

Logged-In Users and Sessions
----------------------------

A lock belongs to a logged-in user: the bundle records the user identifier of
the security token (``getUserIdentifier()``). An edit page opened without a
logged-in user takes no lock.

The bundle tells the browsers of a user apart by a random token it keeps in the
session (not the id of the session, which Symfony changes on login). The
firewall of the admin therefore needs a session, as the admin's usual login has
one. Without a session, all requests of a user count as one browser.

Permissions
-----------

The bundle only acts for users who may do what they ask for:

* the edit page takes a lock only for a user with the ``edit`` permission of the
  admin for the record;
* deleting is refused only for a user with the ``delete`` permission, and a
  custom action only for a user with the permission of its ``RefuseWhileLocked``
  attribute (see :doc:`/custom-actions`);
* the heartbeat and the release check the ``edit`` permission as well.

A user without the permission gets the admin's usual answer, a 403 for example,
and learns nothing about the lock.

CSRF Tokens
-----------

The heartbeat and the release of an edit page are POST requests to routes of the
admin (``lock_heartbeat`` and ``lock_release``, below the URL of the record).
Both need the CSRF token the page carries; without a valid token they answer
with a 403 and change nothing.

The link that takes a record over from another browser carries a CSRF token of
its own in its query string. An edit page opened with an invalid token takes
nothing over, and after a valid one the page redirects to its address without
the token, so that loading it again takes nothing over either.

What Other Users See
--------------------

Everybody who opens the edit page of a locked record sees the user identifier
of its owner and the time the lock was taken. If your user identifiers are
e-mail addresses, they see the e-mail address of the colleague who is editing
the record. The bundle escapes the identifier wherever a message is shown as
HTML.

.. _security-shared-accounts:

Shared Accounts
---------------

A lock belongs to the user in their browser, so the bundle tells people apart by
their account. If several people share one account, set the option
``take_over`` to ``false``:

.. code-block:: yaml

    # config/packages/vivace_admin_lock.yaml
    vivace_admin_lock:
        take_over: false

Take an account "editorial" that the whole editorial team logs in with. When
Anna edits an article and Ben opens it in his browser, the bundle sees the same
user in another browser. Ben's form is disabled like for anyone else, but the
message tells him that "you" are editing the item in another browser, and with
``take_over: true`` it links to taking the article over. Following the link
loses nothing (Anna's page can no longer save, and her input stays on her page),
but it interrupts her. With ``take_over: false`` there is no link, and Ben waits
until Anna is done, as with two accounts.

The messages still say "you": the bundle cannot know that the account is
shared. The same holds for one person in two browsers: the record is free again
once the edit page in the other browser is closed, or ``ttl`` seconds after its
heartbeat stopped.

No Overrides
------------

Nobody can take over the lock of another user, not even a user with every role
of the admin. A forgotten tab keeps a record locked as long as it is open and
its heartbeat runs; otherwise the lock expires ``ttl`` seconds after the last
heartbeat.

Changes Outside the Admin
-------------------------

Only the admin respects the locks. Changes through an API, a console command,
a message handler or other code of your application do not look at them. To
catch those as well, combine the lock with the admin's optimistic locking: with
the option ``vivace_admin.options.lock_protection`` and a version column on the
entity (Doctrine's ``#[ORM\Version]``), the admin refuses to save a form whose
record changed since the form was loaded. The recipe "Lock Protection" in the
documentation of `vivace-project/admin-bundle`_ describes it.

.. _`vivace-project/admin-bundle`: https://github.com/vivace-project/admin-bundle
