<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Admin;

use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Vivace\AdminBundle\Admin\AbstractAdminExtension;
use Vivace\AdminBundle\Admin\AdminInterface;
use Vivace\AdminBundle\Datagrid\ProxyQueryInterface;
use Vivace\AdminBundle\Exception\LockException;
use Vivace\AdminBundle\Form\FormMapper;
use Vivace\AdminBundle\Route\RouteCollectionInterface;
use Vivace\AdminLockBundle\Controller\LockController;
use Vivace\AdminLockBundle\Form\LockFieldType;
use Vivace\AdminLockBundle\Lock\Lock;
use Vivace\AdminLockBundle\Lock\LockManager;
use Vivace\AdminLockBundle\Lock\LockMessages;

/**
 * Locks a record while a user has its edit page open, through the hooks of VivaceAdminBundle's admin extensions and,
 * before the edit and delete actions, through LockActionListener (beforeEdit(), beforeDelete()). Enabled per admin
 * through vivace_admin.extensions (see doc/locking.rst).
 *
 * - Edit page: takes the lock. Is someone else editing the record, the page shows the form disabled and loads itself
 *   anew once the record is free (or redirects, option "on_conflict"). Someone else is also the same user in another
 *   browser (LockHolder); they may take the record over from there, with a link in the message (option "take_over").
 * - The edit page holds the lock with its id (hidden field), keeps it with a heartbeat and releases it when it is left
 *   (the Stimulus controller in public/app.js, LockController). Its form is saved only if the page still holds that
 *   lock or can resume it (LockManager::resume()); otherwise it was loaded before someone else took the record or
 *   changed it, and the form is refused with the user's input.
 * - Deleting, inline editing in the list, batch actions and custom actions with RefuseWhileLocked leave locked
 *   records alone.
 *
 * @extends AbstractAdminExtension<object>
 */
final class LockAdminExtension extends AbstractAdminExtension
{
    /**
     * Name of the hidden field in the edit form: the id of the page's lock, and the Stimulus controller (public/app.js).
     */
    public const FIELD = '_vivace_admin_lock';

    /**
     * Identifier of the Stimulus controller.
     */
    public const CONTROLLER = 'vivace-admin-lock';

    public const ON_CONFLICT_READ_ONLY = 'read_only';

    public const ON_CONFLICT_REDIRECT = 'redirect';

    /**
     * States of the edit page for the Stimulus controller: it holds the lock; someone else does (the form is read-only
     * and the page waits for the lock); or the page lost its lock (its submitted form was refused, with the input).
     */
    public const STATE_OWN = 'own';

    public const STATE_FOREIGN = 'foreign';

    public const STATE_LAPSED = 'lapsed';

    /**
     * Query parameter of the edit page, with a CSRF token of TAKE_OVER_TOKEN_ID: the user takes the record over from
     * their own lock in another browser.
     */
    public const TAKE_OVER = '_vivace_admin_lock_take_over';

    public const TAKE_OVER_TOKEN_ID = 'vivace_admin_lock_take_over';

    /**
     * Request attribute: the lock of the edit page, taken when it was opened or resumed when its form was submitted.
     */
    private const LOCK = '_vivace_admin_lock';

    /**
     * Request attribute: the token of the page being rendered, see Lock.
     */
    private const PAGE = '_vivace_admin_lock_page';

    /**
     * Request attribute: the lock of someone else, for the edit page of a record someone else is editing (the form is
     * shown disabled).
     */
    private const CONFLICT = '_vivace_admin_lock_conflict';

    /**
     * Request attribute: the lock of someone else, for a submitted form that is refused (the form keeps the input).
     */
    private const SUBMIT_CONFLICT = '_vivace_admin_lock_submit_conflict';

    /**
     * Request attribute: a submitted form that is refused because its page lost its lock (the form keeps the input).
     */
    private const LAPSED = '_vivace_admin_lock_lapsed';

    public function __construct(
        private readonly LockManager $locks,
        private readonly LockMessages $messages,
        private readonly RequestStack $requestStack,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly string $onConflict,
        private readonly int $heartbeat,
        private readonly bool $takeOver,
    ) {
    }

    public function configureRoutes(AdminInterface $admin, RouteCollectionInterface $collection): void
    {
        $id = $admin->getRouterIdParameter();
        $collection->add('lock_heartbeat', $id . '/lock/heartbeat', ['_controller' => LockController::class . '::heartbeat'], methods: ['POST']);
        $collection->add('lock_release', $id . '/lock/release', ['_controller' => LockController::class . '::release'], methods: ['POST']);
    }

    /**
     * Before the edit action (LockActionListener): takes the lock for the page, or resumes the lock of the page whose
     * form was submitted. The outcome goes into request attributes for configureFormOptions() and
     * configureFormFields(). A response replaces the edit page.
     *
     * @param AdminInterface<object> $admin
     */
    public function beforeEdit(AdminInterface $admin, Request $request, object $object): ?Response
    {
        if (!$this->locks->isLockable($admin, $object)) {
            return null;
        }

        // A submitted form goes on, configureFormFields() refuses it if the page does not hold its lock any more: the
        // form shows the user's input again.
        $page = bin2hex(random_bytes(8));
        $request->attributes->set(self::PAGE, $page);

        if (!$request->isMethodSafe()) {
            $id = self::submittedLockId($admin, $request);
            if ('' === $id) {
                return $this->refuseWithoutLock($admin, $request, $object);
            }

            $lock = $this->locks->resume($admin, $object, $id, $page, newPage: true);
            if (null === $lock) {
                $request->attributes->set(self::LAPSED, true);
            }
            else {
                $request->attributes->set($this->locks->isOwn($lock) ? self::LOCK : self::SUBMIT_CONFLICT, $lock);
            }

            return null;
        }

        $takeOver = $this->isTakeOver($request);
        $lock     = $this->locks->acquire($admin, $object, $page, $takeOver);
        if (null === $lock) {
            return null;
        }

        if ($this->locks->isOwn($lock)) {
            // the edit page without the token in its address, so that loading it again takes nothing over
            if ($takeOver) {
                // the parameters as the iterator types them (string keys), not as all() does
                $query = iterator_to_array($request->query);
                unset($query[self::TAKE_OVER]);

                return new RedirectResponse($admin->generateObjectUrl('edit', $object, $query));
            }

            $request->attributes->set(self::LOCK, $lock);

            return null;
        }

        // In a modal (XmlHttpRequest) a redirect would load the other page into it, and without a show page or list to
        // go to there is nothing to redirect to: the form is shown disabled then.
        $url = self::ON_CONFLICT_REDIRECT === $this->onConflict && !$this->isXmlHttpRequest($request)
            ? $this->fallbackUrl($admin, $object, ['show', 'list'])
            : null;
        if (null !== $url) {
            $this->flash('vivace_flash_info', $this->messages->html('edit_redirected', $lock) . $this->takeOverHtml($admin, $object, $lock));

            return new RedirectResponse($url);
        }

        $request->attributes->set(self::CONFLICT, $lock);
        $this->flash('vivace_flash_info', $this->messages->html('edit_waiting', $lock) . $this->takeOverHtml($admin, $object, $lock));

        return null;
    }

    /**
     * The form of the edit page (beforeEdit()) is disabled if someone else is editing the record.
     */
    public function configureFormOptions(AdminInterface $admin, array &$formOptions): void
    {
        if ($this->lock(self::CONFLICT) instanceof Lock) {
            $formOptions['disabled'] = true;
        }
    }

    /**
     * Only in the form of the edit page (beforeEdit()), not in embedded forms:
     *
     * - the hidden field with the id of the page's lock and the Stimulus controller (public/app.js), with the state of
     *   the page and the URLs of the heartbeat and of the release;
     * - a submitted form whose page does not hold its lock any more is refused with an error. The admin then shows the
     *   form again with the user's input, instead of saving it.
     */
    public function configureFormFields(FormMapper $form): void
    {
        $admin = $form->getAdmin();
        $form->getFormBuilder()->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event) use ($admin): void {
            $object = $event->getData();
            if (!\is_object($object) || null !== $event->getForm()->getParent() || null === $admin->id($object)
                || !$admin->hasRoute('lock_heartbeat')) {
                return;
            }

            $own      = $this->lock(self::LOCK);
            $conflict = $this->lock(self::CONFLICT) ?? $this->lock(self::SUBMIT_CONFLICT);
            $state    = $this->pageState();
            if (null === $state) {
                return;
            }

            $value      = 'data-' . self::CONTROLLER . '-%s-value';
            $attributes = [
                'data-controller'                 => self::CONTROLLER,
                \sprintf($value, 'state')         => $state,
                \sprintf($value, 'heartbeat-url') => $admin->generateObjectUrl('lock_heartbeat', $object),
                \sprintf($value, 'release-url')   => $admin->generateObjectUrl('lock_release', $object),
                \sprintf($value, 'token')         => $this->csrfTokenManager->getToken(LockController::TOKEN_ID)->getValue(),
                \sprintf($value, 'page')          => $this->page(),
                \sprintf($value, 'interval')      => (string) $this->heartbeat,
            ];
            // without a page around it (a modal) there is no flash message, the controller shows it instead
            $request = $this->requestStack->getCurrentRequest();
            if (null === $own && null !== $conflict && null !== $request && $this->isXmlHttpRequest($request)) {
                $attributes[\sprintf($value, 'message')] = $this->messages->text('edit_read_only', $conflict);
            }
            // The link in the messages of a page that lost its lock: the edit page as a page of its own, not reloaded
            // (Firefox writes the values of the old page into the form of a reloaded one, next to its new lock); the
            // one that takes the record over, if the user holds the lock in another browser. A modal is closed and
            // opened again instead.
            if (null !== $request && !$this->isXmlHttpRequest($request)) {
                $link = self::STATE_LAPSED === $state && null !== $conflict ? $this->takeOverLink($admin, $object, $conflict) : null;

                $attributes[\sprintf($value, 'current-url')]   = $link['url'] ?? $admin->generateObjectUrl('edit', $object);
                $attributes[\sprintf($value, 'current-label')] = $link['label'] ?? $this->messages->plain('current_version');
                // the error of a refused form, which the controller puts the link next to
                if (self::STATE_LAPSED === $state) {
                    $attributes[\sprintf($value, 'reason')] = (string) $this->refusal();
                }
            }

            $event->getForm()->add(self::FIELD, LockFieldType::class, [
                'mapped'  => false,
                'data'    => $own->id ?? '',
                'attr'    => $attributes,
                'on_view' => self::STATE_LAPSED === $state ? fn (FormInterface $field) => $this->dropTheAdminsEditError($admin, $field) : null,
            ]);
        });

        $form->getFormBuilder()->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            if (null !== $event->getForm()->getParent()) {
                return;
            }

            $message = $this->refusal();
            if (null !== $message) {
                // The admin answers a form in a modal with its errors as violations, and leaves out errors without one
                $violation = new ConstraintViolation($message, $message, [], $event->getForm(), '', null);
                $event->getForm()->addError(new FormError($message, cause: $violation));
            }
        });
    }

    /**
     * Before the delete action (LockActionListener), so already before its confirmation page: refuses to delete a
     * record someone else is editing.
     *
     * @param AdminInterface<object> $admin
     */
    public function beforeDelete(AdminInterface $admin, Request $request, object $object): ?Response
    {
        $lock = $this->locks->foreignLock($admin, $object);
        if (null === $lock) {
            return null;
        }

        if ($this->isXmlHttpRequest($request)) {
            return new JsonResponse(['result' => 'error', 'message' => $this->messages->text('not_deleted', $lock)]);
        }

        $this->flash('vivace_flash_error', $this->messages->html('not_deleted', $lock));

        return new RedirectResponse($this->fallbackUrl($admin, $object, ['list', 'show', 'edit']) ?? $admin->generateUrl('list'));
    }

    /**
     * Before a custom action that changes the record (RefuseWhileLocked, LockActionListener): refuses it while someone
     * else is editing the record, like deleting it. A submitted action (not GET) changes the record: the pages of its
     * released or expired lock were loaded before and may no longer resume it, as after a batch action.
     *
     * @param AdminInterface<object> $admin
     */
    public function beforeAction(AdminInterface $admin, Request $request, object $object): ?Response
    {
        $lock = $this->locks->foreignLock($admin, $object);
        if (null === $lock) {
            if (!$request->isMethodSafe()) {
                $this->locks->invalidate($admin, $object);
            }

            return null;
        }

        if ($this->isXmlHttpRequest($request)) {
            return new JsonResponse(['result' => 'error', 'message' => $this->messages->text('not_changed', $lock)], Response::HTTP_CONFLICT);
        }

        $this->flash('vivace_flash_error', $this->messages->html('not_changed', $lock));

        return new RedirectResponse($this->fallbackUrl($admin, $object, ['show', 'list', 'edit']) ?? $admin->generateUrl('list'));
    }

    /**
     * The safety net for every change: inline editing in the list, and the edit form if someone took the record over
     * between beforeEdit() and saving.
     */
    public function preUpdate(AdminInterface $admin, object $object): void
    {
        $lock = $this->locks->foreignLock($admin, $object);
        if (null !== $lock) {
            $this->flash('vivace_flash_error', $this->messages->html('not_saved', $lock));

            throw new LockException($this->messages->text('not_saved', $lock));
        }
    }

    /**
     * A page of a released or expired lock was loaded before this change and may no longer resume its lock (the page
     * that saved its form holds its lock). After saving the edit form the lock stays while the user stays on the edit
     * page (the admin's default and "Update and edit again"), and is released when they go to the list or close the modal.
     */
    public function postUpdate(AdminInterface $admin, object $object): void
    {
        $this->locks->invalidate($admin, $object);

        $request = $this->requestStack->getCurrentRequest();
        if (null === $request || !$request->request->has($admin->getUniqId())) {
            return;
        }

        if ($request->request->has('btn_update_and_list') || $this->isXmlHttpRequest($request)) {
            $this->locks->release($admin, $object, self::submittedLockId($admin, $request));
        }
    }

    /**
     * The safety net behind beforeDelete(); the lock goes with the record.
     */
    public function preRemove(AdminInterface $admin, object $object): void
    {
        $lock = $this->locks->foreignLock($admin, $object);
        if (null !== $lock) {
            $this->flash('vivace_flash_error', $this->messages->html('not_deleted', $lock));

            throw new LockException($this->messages->text('not_deleted', $lock));
        }

        $this->locks->remove($admin, $object);
    }

    /**
     * Batch actions skip the selected records someone else is editing. With "all elements" the query cannot be
     * narrowed in a generic way, so the action stops if any of them is locked. The action may change the records it
     * processes: the pages of their released or expired locks may no longer resume them.
     *
     * @param mixed[] $idx
     */
    public function preBatchAction(AdminInterface $admin, string $actionName, ProxyQueryInterface $query, array &$idx, bool $allElements): void
    {
        if ($allElements) {
            $objects = [];
            foreach ($admin->getModelManager()->executeQuery($query) as $object) {
                if (null !== $this->locks->foreignLock($admin, $object)) {
                    $message = $this->messages->plain('batch_blocked');
                    $this->flash('vivace_flash_error', $message);

                    throw new ConflictHttpException($message);
                }

                $objects[] = $object;
            }

            foreach ($objects as $object) {
                $this->locks->invalidate($admin, $object);
            }

            return;
        }

        $selected = [];
        foreach ($idx as $id) {
            $object = \is_string($id) || \is_int($id) ? $admin->getObject($id) : null;
            if (null !== $object && null !== $this->locks->foreignLock($admin, $object)) {
                continue;
            }

            if (null !== $object) {
                $this->locks->invalidate($admin, $object);
            }
            $selected[] = $id;
        }

        $skipped = \count($idx) - \count($selected);
        if ($skipped > 0) {
            $idx = $selected;
            $this->flash('vivace_flash_info', $this->messages->count('batch_skipped', $skipped));
        }
    }

    /**
     * The admin adds its general message about a form it did not save ("flash_edit_error") next to the error of a refused
     * form (refusal()), which gives the reason, and the link to the current version: one message is enough. The view
     * of the hidden field (LockFieldType) is built after the admin added it and before the page shows it.
     *
     * @param AdminInterface<object> $admin
     * @param FormInterface<mixed>   $field
     */
    private function dropTheAdminsEditError(AdminInterface $admin, FormInterface $field): void
    {
        $request = $this->requestStack->getCurrentRequest();
        $session = null !== $request && $request->hasSession() ? $request->getSession() : null;
        $object  = $field->getRoot()->getData();
        if (!$session instanceof FlashBagAwareSessionInterface || !\is_object($object)) {
            return;
        }

        // with the name of the record as the admin gives it, after the form wrote the input into it
        $message  = $this->messages->adminEditError($admin->toString($object));
        $flashBag = $session->getFlashBag();
        $errors   = array_filter($flashBag->get('vivace_flash_error'), static fn (mixed $error): bool => $error !== $message);
        if ([] !== $errors) {
            $flashBag->set('vivace_flash_error', array_values($errors));
        }
    }

    /**
     * A submitted edit form without a lock comes from a page that had none: a read-only one (its fields are disabled,
     * and browsers do not send disabled fields), or a request made by hand. Such a page has no input to keep, so the
     * request is not bound to the form, which would set the fields it lacks to null (a TypeError in a setter that does
     * not take null): back to the edit page, with the reason.
     *
     * @param AdminInterface<object> $admin
     */
    private function refuseWithoutLock(AdminInterface $admin, Request $request, object $object): Response
    {
        $lock = $this->locks->foreignLock($admin, $object);
        if ($this->isXmlHttpRequest($request)) {
            $message = null === $lock ? $this->messages->plain('not_saved_lapsed') : $this->messages->text('not_saved', $lock);

            return new JsonResponse(['result' => 'error', 'message' => $message], Response::HTTP_CONFLICT);
        }

        $this->flash('vivace_flash_error', null === $lock ? $this->messages->plain('not_saved_lapsed') : $this->messages->html('not_saved', $lock));

        return new RedirectResponse($admin->generateObjectUrl('edit', $object));
    }

    /**
     * The link that takes the record over from the user's lock in another browser: the edit page with a CSRF token.
     * Null for the lock of another user, and without the option "take_over". Also for the heartbeat (LockController).
     *
     * @param AdminInterface<object> $admin
     *
     * @return array{url: string, label: string}|null
     */
    public function takeOverLink(AdminInterface $admin, object $object, Lock $lock): ?array
    {
        if (!$this->takeOver || !$this->locks->isOwnElsewhere($lock)) {
            return null;
        }

        return [
            'url'   => $admin->generateObjectUrl('edit', $object, [self::TAKE_OVER => $this->csrfTokenManager->getToken(self::TAKE_OVER_TOKEN_ID)->getValue()]),
            'label' => $this->messages->plain('take_over'),
        ];
    }

    /**
     * takeOverLink() for a flash message, which the admin prints as HTML.
     *
     * @param AdminInterface<object> $admin
     */
    private function takeOverHtml(AdminInterface $admin, object $object, Lock $lock): string
    {
        $link = $this->takeOverLink($admin, $object, $lock);

        return null === $link ? '' : \sprintf(' <a href="%s">%s</a>', htmlspecialchars($link['url'], \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'), htmlspecialchars($link['label'], \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'));
    }

    /**
     * The edit page was opened with a link of takeOverLink(), whose token proves that the user followed it.
     */
    private function isTakeOver(Request $request): bool
    {
        $token = $request->query->get(self::TAKE_OVER);

        return $this->takeOver && \is_string($token) && $this->csrfTokenManager->isTokenValid(new CsrfToken(self::TAKE_OVER_TOKEN_ID, $token));
    }

    /**
     * The id of the lock the submitted edit form was loaded with (the hidden field), empty if it has none.
     *
     * @param AdminInterface<object> $admin
     */
    private static function submittedLockId(AdminInterface $admin, Request $request): string
    {
        $data = $request->request->all()[$admin->getUniqId()] ?? null;
        $id   = \is_array($data) ? ($data[self::FIELD] ?? null) : null;

        return \is_string($id) ? $id : '';
    }

    /**
     * Why the submitted form is not saved, if it is not. In a modal the admin inserts the message into the page as HTML,
     * so the user identifier is escaped there.
     */
    private function refusal(): ?string
    {
        if ($this->isLapsed()) {
            return $this->messages->plain('not_saved_lapsed');
        }

        $lock = $this->lock(self::SUBMIT_CONFLICT);
        if (null === $lock) {
            return null;
        }

        $request = $this->requestStack->getCurrentRequest();

        return null !== $request && $this->isXmlHttpRequest($request)
            ? $this->messages->html('not_saved', $lock)
            : $this->messages->text('not_saved', $lock);
    }

    private function lock(string $attribute): ?Lock
    {
        $lock = $this->requestStack->getCurrentRequest()?->attributes->get($attribute);

        return $lock instanceof Lock ? $lock : null;
    }

    /**
     * The state of the edit page, null if the edit action did not ask for the lock (beforeEdit()): the page has none.
     */
    private function pageState(): ?string
    {
        return match (true) {
            null !== $this->lock(self::LOCK)                                  => self::STATE_OWN,
            null !== $this->lock(self::CONFLICT)                              => self::STATE_FOREIGN,
            null !== $this->lock(self::SUBMIT_CONFLICT) || $this->isLapsed()  => self::STATE_LAPSED,
            default                                                           => null,
        };
    }

    private function page(): string
    {
        $page = $this->requestStack->getCurrentRequest()?->attributes->get(self::PAGE);

        return \is_string($page) ? $page : '';
    }

    private function isLapsed(): bool
    {
        return true === $this->requestStack->getCurrentRequest()?->attributes->get(self::LAPSED);
    }

    /**
     * The first page of the given actions the user may open.
     *
     * @param AdminInterface<object> $admin
     * @param list<string>           $actions in the order of preference
     */
    private function fallbackUrl(AdminInterface $admin, object $object, array $actions): ?string
    {
        foreach ($actions as $action) {
            if ($admin->hasRoute($action) && $admin->hasAccess($action, 'list' === $action ? null : $object)) {
                return 'list' === $action ? $admin->generateUrl('list') : $admin->generateObjectUrl($action, $object);
            }
        }

        return null;
    }

    private function flash(string $type, string $message): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request || $this->isXmlHttpRequest($request) || !$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $message);
        }
    }

    private function isXmlHttpRequest(Request $request): bool
    {
        return $request->isXmlHttpRequest()
            || $request->request->getBoolean('_xml_http_request')
            || $request->query->getBoolean('_xml_http_request');
    }
}
