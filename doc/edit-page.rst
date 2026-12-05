The Edit Page and Conflicts
===========================

This page describes what users see when two of them work on the same record,
and how the admin's other ways of changing a record (deleting, inline editing,
batch actions) respect the lock. The examples assume that alice is editing an
order and bob opens it as well.

When Someone Else Is Editing the Record
---------------------------------------

Bob's edit page shows the form disabled: he can read every field, but he cannot
change them, and the submit buttons are disabled. A message at the top of the
page says who is editing the record and since when:

    alice has been editing this item since 10:15. You can look at it; the form
    opens for editing as soon as they are done.

The name is the user identifier of alice's account, and the time is when she
opened the record. While the page is visible, it asks the server at the
interval of the heartbeat whether the record is free. Once alice is done, it
loads the edit page again: bob gets the lock and the current version of the
record, with alice's changes.

Redirecting Instead of Showing the Form
---------------------------------------

To send bob away instead of showing him the disabled form, set the option
``on_conflict`` to ``redirect``:

.. code-block:: yaml

    # config/packages/vivace_admin_lock.yaml
    vivace_admin_lock:
        on_conflict: redirect

Bob then goes to the show page of the record, or to the list if he may not see
the show page, with the message "alice has been editing this item since 10:15.
You can edit it once they are done." The form in a modal is still shown
disabled, because a redirect would load the other page into the modal, and so
is the form of a record that bob may neither show nor list.

When Saving Is Refused
----------------------

An edit page may save its form only as long as it holds its lock or can resume
it. While the page holds its lock, nobody else can take the record or change it
in the admin. Once its lock was released or has expired, for example because
the user left the page and came back with the back button, or because the
laptop slept for longer than ``ttl``, the page can resume the lock only if
nobody else took the record in the meantime and nobody changed it by inline
editing, a batch action or a custom action (see :doc:`/custom-actions`).
Otherwise the page lost its lock: it was loaded before those changes. Taking the
record over from another browser makes the pages there lose their lock as
well.

A form from such a page is not saved. The page shows the form again with the
user's input, the submit buttons disabled, and one message at the form, for
example:

    alice has been editing this item since 10:15, so your changes were not saved.

or, when the record was changed in the meantime:

    Someone else may have changed this item since this page was loaded, so your
    changes were not saved.

The message links to the current version ("Load the current version"), which
opens the edit page anew. The input stays on the refused page, so the user can
copy what they typed before following the link.

A disabled form that is sent anyway (it has no lock) is not processed at all:
the user goes back to the edit page with the reason.

When a Page Loses Its Lock While It Is Open
-------------------------------------------

The heartbeat also tells an open page that it lost its lock. The page then
disables its submit buttons and shows the reason with the link to the current
version, before the user types anything more:

    alice is editing this item now. Your changes can no longer be saved.

or:

    Someone else may have changed this item since this page was loaded; your
    changes can no longer be saved.

A page that lost its lock has to be loaded again, even if the other user only
opened the record and changed nothing: the bundle knows who held the lock, not
what changed.

Tabs, Reloads and the Back Button
---------------------------------

The tabs of one browser share the lock of the user (see
:ref:`locking-users-and-browsers`). Only the page that took or resumed the lock
last releases it, so:

* reloading the edit page keeps the lock;
* closing the older of two tabs of the same record leaves the lock with the
  newer one.

When the user leaves the edit page and comes back with the browser's back
button, the page resumes its lock right away, if nobody else took the record or
changed it in the meantime. Otherwise the page lost its lock and says so. A
released or expired lock keeps nobody out, but the bundle keeps it for a day, so
that the pages that held it can resume it.

.. note::

    Browsers may slow down or pause the timers of a tab in the background. If
    the heartbeat of such a tab stops for longer than ``ttl``, its lock expires,
    and the page tells the user when someone else took the record in the
    meantime.

Forms in Modals
---------------

The admin's association widgets can open a related record in a modal, for
example the customer of an order. If the lock is enabled for the admin of that
record, the form in the modal takes and keeps the lock like an edit page.
Closing the modal releases the lock, and so does saving the form in the modal.

If someone else is editing the record, the modal shows the disabled form with
the message "alice has been editing this item since 10:15. You can look at it,
but not save it until they are done." A form in a modal never loads itself
anew: when it loses its lock, close the modal and open it again.

Embedded Forms
--------------

Only the record of the edit page is locked. Records edited inside its form, in
an embedded admin form or a collection, take no lock of their own; they are
saved or refused together with the form.

Deleting a Record
-----------------

Deleting a record someone else is editing is refused, already before the
confirmation page and again when the confirmation is submitted. The user goes
back to the list with the message "alice has been editing this item since
10:15, so it cannot be deleted right now." The user who is editing the record
may delete it, and its lock goes with it.

Inline Editing in the List
--------------------------

A value edited inline in the list of a record someone else is editing is
refused with an error at the field (HTTP 409). Inline editing takes no lock
itself. A change saved inline makes the pages of a released or expired lock of
the record lose it, because they were loaded before the change.

Batch Actions
-------------

A batch action skips the selected records someone else is editing and says how
many it skipped, for example "One item was skipped because it is being edited
right now." The other records are processed as usual.

With "All elements" selected, the admin gives an extension no way to narrow the
query of the action. The action stops as a whole if any of the records is
locked (HTTP 409), with the message "Some of these items are being edited right
now. Select the items one by one instead of all of them, the locked ones are
then skipped."

Like inline editing, batch actions take no locks, and the records they process
count as changed for the pages of released or expired locks.

Changing the Messages
---------------------

The messages are in the translation domain ``VivaceAdminLockBundle``, in
English and German. To change a text, or to add a language, override its key in
a translation file of your application:

.. code-block:: yaml

    # translations/VivaceAdminLockBundle.en.yaml
    lock:
        edit_waiting: '%owner% is working on this item (since %since%). The form opens once they are done.'

``%owner%`` is the user identifier of the lock's owner and ``%since%`` the time
the lock was taken (hours and minutes). Every message about a lock has a
variant with the suffix ``_self`` (``edit_waiting_self``, for example), which the
bundle uses when the lock is the user's own in another browser. The keys below
``lock``:

=======================  ======================================================
Key                      Where it appears
=======================  ======================================================
``edit_waiting``         The disabled form of the edit page
``edit_read_only``       The disabled form in a modal
``edit_redirected``      After the redirect of ``on_conflict: redirect``
``take_over``            The link that takes the record over from another
                         browser
``not_saved``            A form refused because someone else holds the lock
``not_saved_lapsed``     A form refused because the record changed since the
                         page was loaded
``lost``                 An open page whose lock someone else took
``lapsed``               An open page that lost its lock to a change
``current_version``      The link to the current version
``not_deleted``          A refused delete
``not_changed``          A refused custom action
``batch_skipped``        The records a batch action skipped
``batch_blocked``        A batch action on all elements that stopped
=======================  ======================================================

``not_saved_lapsed``, ``lapsed``, ``take_over``, ``current_version``,
``batch_skipped`` and ``batch_blocked`` name no owner and have no ``_self``
variant.
