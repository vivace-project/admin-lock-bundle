Limitations
===========

The lock covers the edit pages of the admin. This page lists what it does not
cover, and the cases in which it behaves differently from what you might
expect.

Only the Admin Is Locked
------------------------

Changes through an API, a console command or other code of your application do
not look at the locks. See :doc:`/security` for combining the lock with the
admin's optimistic locking, which catches those changes.

Batch Actions on All Elements
-----------------------------

A batch action on "All elements" stops as a whole when one of the records is
locked, because the admin gives an extension no way to narrow the query of all
elements. Select the records one by one instead; the locked ones are then
skipped.

Two Users at the Same Moment
----------------------------

Two users who open the same record at the very same moment can both get the
lock, because the cache pool reads and writes in two steps. The heartbeat tells
the one who lost within ``heartbeat`` seconds, and saving is refused for them.

Embedded Forms
--------------

Only the record of the edit page is locked, not the records edited inside its
form (embedded admin forms, collections). A record opened in a modal of an
association widget is locked like any edit page.

One Lock per User and Browser, Not per Page
-------------------------------------------

The tabs of one browser share a lock, so the tab that saves last wins. A
private window counts as another browser. A forgotten tab keeps the record
locked as long as it is open and its heartbeat runs, also for the same user
elsewhere, who can take the record over unless ``take_over`` is ``false``.

A page that lost its lock has to be loaded again, also if the other user only
opened the record and changed nothing: the bundle knows who held the lock, not
what changed.

Modals of Other Libraries
-------------------------

A form in a modal releases its lock when the modal fires the event
``hidden.bs.modal``, as the modals of Bootstrap 3 and 5 do. A modal of another
library releases it only when it removes its content from the page; until then,
the heartbeat goes on and the record stays locked.

What the Browser Writes Into a Form
-----------------------------------

The server decides by the page a form comes from, not by how its fields got
their values. Some browsers write the values of the old page into the form of a
page they load anew: Firefox when the user reloads the edit page (F5), Chromium
when it loads the page anew on the way back (a response with ``no-store``,
without its back/forward cache). They write back what the user had typed and the
choice of select boxes, also of the ones the user never touched (Chromium also
checkboxes and radio buttons, and values a script set when the old page
loaded).

If the old page had lost its lock, the new page holds a new one, and saving it
saves those values over the other user's changes. The bundle itself never
reloads a page: a read-only page that opens the form, and the link to the
current version, load the edit page as a page of its own.

Browsers
--------

The bundle is tested automatically in Chromium and Firefox. For Safari and other
browsers, the repository has a `test by hand`_ with the same cases.

Without JavaScript
------------------

The heartbeat and the release run in a Stimulus controller that registers on
the admin's Stimulus application (``window.vivaceApplication``). The admin's own
theme and ``vivace-project/adminlte-theme-bundle`` provide it. Without
JavaScript, or with a theme without that application, the edit page has no
heartbeat and no release:

* its lock expires after ``ttl``, even while the page is open;
* a page the user left keeps the record locked until then;
* a read-only page does not open the form by itself.

Locking itself works on the server: a form is saved only while its page can
resume its lock, so after ``ttl`` only if nobody else took the record in the
meantime. Without the Stimulus application, the browser console says so.

Controllers That Answer Before the Edit Page
--------------------------------------------

The bundle takes the lock before the edit action of the admin's controller runs,
also before its ``preEdit()`` method. If a controller of your application answers
in ``preEdit()`` instead of showing the edit page, for example with a redirect,
the user holds a lock without an edit page, and the record stays locked until
the lock expires after ``ttl``.

.. _`test by hand`: https://github.com/vivace-project/admin-lock-bundle/blob/main/tests/e2e/manual.md
