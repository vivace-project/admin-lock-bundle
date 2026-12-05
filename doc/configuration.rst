Configuration Reference
=======================

The bundle works without any configuration. These are all its options with their
defaults:

.. code-block:: yaml

    # config/packages/vivace_admin_lock.yaml
    vivace_admin_lock:
        # Seconds a lock lasts without a heartbeat of the edit page: after a crash
        # or a closed laptop, the record is free again after this time.
        # At least 10.
        ttl: 300

        # Seconds between two heartbeats of an open edit page. At least 5, and
        # shorter than "ttl".
        heartbeat: 60

        # Service id of the PSR-6 cache pool for the locks. With several web
        # servers, it has to be one they share (Redis, a database).
        cache_pool: cache.app

        # The edit page of a record someone else is editing: "read_only" shows
        # the form disabled, "redirect" sends the user to the show page (or the
        # list).
        on_conflict: read_only

        # Whether a user may take a record over from their own lock in another
        # browser (a link in the message). Turn it off if several people share
        # one account.
        take_over: true

The options in detail:

``ttl`` and ``heartbeat``
    See :doc:`/locking`. A configuration with a heartbeat that is not shorter
    than ``ttl`` is refused, because locks would expire between two heartbeats.

``cache_pool``
    See :doc:`/storage`.

``on_conflict``
    See :doc:`/edit-page`. A form in a modal is always shown disabled.

``take_over``
    See :doc:`/locking` and :ref:`security-shared-accounts`.

The lock itself is enabled per admin in the admin's configuration
(``vivace_admin.extensions``), see :doc:`/locking`.
