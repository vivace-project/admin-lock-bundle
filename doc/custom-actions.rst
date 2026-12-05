Custom Actions
==============

A custom action of an admin controller that changes a record (publish, archive,
mark as paid...) should not run while someone else is editing that record. The
bundle refuses such an action before it runs when you mark it with the
``Vivace\AdminLockBundle\Attribute\RefuseWhileLocked`` attribute.

Why Mark an Action
------------------

An action that saves the record with ``$this->admin->update()`` or deletes it
with ``$this->admin->delete()`` goes through the admin extension. While someone
else is editing the record, the extension refuses the change, but with an
exception the action does not expect (the admin's ``LockException``), so the
user gets an error page (HTTP 500). A marked action is refused before it runs,
with a message, like deleting.

Marking an Action
-----------------

Add the attribute to the method of the action in your admin controller::

    // src/Controller/Admin/InvoiceAdminController.php
    namespace App\Controller\Admin;

    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\Response;
    use Vivace\AdminBundle\Controller\CRUDController;
    use Vivace\AdminLockBundle\Attribute\RefuseWhileLocked;

    final class InvoiceAdminController extends CRUDController
    {
        #[RefuseWhileLocked]
        public function markPaidAction(Request $request): Response
        {
            $invoice = $this->assertObjectExists($request, true);
            $this->admin->checkAccess('edit', $invoice);

            $invoice->markPaid(new \DateTimeImmutable('today'));
            $this->admin->update($invoice);

            return $this->redirectTo($request, $invoice);
        }
    }

The attribute applies to actions of admins with the lock whose route contains
the identifier of the record, as ``getRouterIdParameter()`` gives it in
``configureRoutes()``::

    // src/Admin/InvoiceAdmin.php
    namespace App\Admin;

    use Vivace\AdminBundle\Admin\AbstractAdmin;
    use Vivace\AdminBundle\Route\RouteCollectionInterface;

    final class InvoiceAdmin extends AbstractAdmin
    {
        // ...

        protected function configureRoutes(RouteCollectionInterface $collection): void
        {
            $collection->add('mark_paid', $this->getRouterIdParameter().'/mark-paid');
        }
    }

What the User Sees
------------------

While someone else is editing the record, the action does not run. The user goes
to the show page of the record (or to the list, or to the edit page, whichever
they may open first) with a message like "alice has been editing this item since
10:15, so it cannot be changed right now."

A request of a script (an ``XMLHttpRequest``, or a request with the admin's
parameter ``_xml_http_request``) gets HTTP 409 with a JSON body instead:

.. code-block:: json

    {"result": "error", "message": "alice has been editing this item since 10:15, so it cannot be changed right now."}

The user who is editing the record may run the action.

A submitted action (POST and the other methods that are not safe, unlike GET)
counts as a change of the record, also if it saves through other code than the
admin: the pages of a released or expired lock of the record can no longer save
afterwards, as after inline editing. An action shown with GET, for example a
confirmation page, changes nothing yet.

Permissions
-----------

The attribute only refuses an action the user may run. Its argument ``access``
is the permission the user needs, checked with the admin's ``hasAccess()``; it
defaults to ``edit``. Without the permission, the attribute does nothing and the
controller answers as usual, with a 403 for example. Give an action with a
permission of its own that permission::

    // src/Controller/Admin/InvoiceAdminController.php
    #[RefuseWhileLocked(access: 'markPaid')]
    public function markPaidAction(Request $request): Response
    {
        // ...
        $this->admin->checkAccess('markPaid', $invoice);
        // ...
    }

Here ``markPaid`` is an entry of the admin's ``getAccessMapping()``, for example
``['markPaid' => 'MARK_PAID']``.

Pages With Forms of Their Own
-----------------------------

The attribute guards an action, it takes no lock. A custom page with a form of
its own, on which a user edits the record for a while, does not hold a lock like
the edit page. Build such a page as the edit page of an admin instead, for
example a second admin of the same model with that form, and enable the lock for
it.
