<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Vivace\AdminBundle\Admin\AdminInterface;
use Vivace\AdminBundle\Controller\CRUDController;
use Vivace\AdminBundle\Request\AdminFetcherInterface;
use Vivace\AdminLockBundle\Admin\LockAdminExtension;
use Vivace\AdminLockBundle\Attribute\RefuseWhileLocked;

/**
 * Runs LockAdminExtension before the edit and delete actions of the admin's CRUD controller (also of a project's
 * controller that extends it), and before custom actions with RefuseWhileLocked, for the admins the extension is
 * enabled for: admin extensions have no hook that runs before an action and can answer instead of it. A record that does not exist and an action the user may not run are
 * left to the controller, which answers them with 404 and 403 as usual. A response of the extension replaces the
 * controller.
 *
 * The edit page needs the routes the extension adds to the admin. The admin caches the routes of each admin and renews
 * them only when the admin's class or the class of one of its extensions changes, not when an extension is added in
 * the configuration: an edit page without them would take a lock it cannot hold, so it fails with the reason.
 *
 * It runs before the controller's own preEdit() and preDelete(): if a project's controller answers there instead of
 * showing the edit page, the lock taken for that page expires after "ttl".
 */
final class LockActionListener implements EventSubscriberInterface
{
    /**
     * The actions the extension runs before, by the name of their method in CRUDController.
     */
    private const ACTIONS = ['editAction' => 'edit', 'deleteAction' => 'delete'];

    public function __construct(
        private readonly AdminFetcherInterface $adminFetcher,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // after the admin's ConfigureCRUDControllerListener (priority 0), which gives the controller its admin
        return [KernelEvents::CONTROLLER => ['onKernelController', -10]];
    }

    public function onKernelController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->attributes->has('_vivace_admin')) {
            return;
        }

        // edit or delete, or a custom action with the permission it needs
        $action = $this->action($event->getController());
        $custom = null === $action ? $event->getAttributes(RefuseWhileLocked::class)[0] ?? null : null;
        $access = $action ?? $custom?->access;
        if (null === $access) {
            return;
        }

        // the admin of the action, as CRUDController::configureAdmin() gets it
        $admin     = $this->adminFetcher->get($request);
        $extension = self::lockExtension($admin);
        if (null === $extension) {
            return;
        }

        if ('edit' === $action && !$admin->hasRoute('lock_heartbeat')) {
            throw self::staleRoutes($admin);
        }

        // hasSubject() loads the record from the id in the request; hasAccess() is checkAccess() without the exception
        if (!$admin->hasSubject() || !$admin->hasAccess($access, $admin->getSubject())) {
            return;
        }

        $object   = $admin->getSubject();
        $response = match ($action) {
            'edit'   => $extension->beforeEdit($admin, $request, $object),
            'delete' => $extension->beforeDelete($admin, $request, $object),
            default  => $extension->beforeAction($admin, $request, $object),
        };
        if (null !== $response) {
            $event->setController(static fn (): Response => $response);
        }
    }

    /**
     * The extension of this bundle among the admin's extensions, if the project enabled it for the admin.
     *
     * @param AdminInterface<object> $admin
     */
    private static function lockExtension(AdminInterface $admin): ?LockAdminExtension
    {
        foreach ($admin->getExtensions() as $extension) {
            if ($extension instanceof LockAdminExtension) {
                return $extension;
            }
        }

        return null;
    }

    /**
     * @param AdminInterface<object> $admin
     */
    private static function staleRoutes(AdminInterface $admin): \LogicException
    {
        return new \LogicException(\sprintf('The admin "%s" has the LockAdminExtension, but not its route "lock_heartbeat": the route cache of the admins (in "%%kernel.cache_dir%%/vivace/admin") was probably written before the extension was enabled, and it does not notice that. Clear the cache.', $admin->getCode()));
    }

    /**
     * The action of a controller that is a method of a CRUDController, given as an array or as a closure bound to the
     * controller (as the admin's ConfigureCRUDControllerListener finds it).
     */
    private function action(callable $controller): ?string
    {
        if (\is_array($controller)) {
            [$object, $method] = $controller;
        }
        else {
            try {
                $reflection = new \ReflectionFunction($controller(...));
            }
            catch (\ReflectionException) {
                return null;
            }
            $object = $reflection->getClosureThis();
            $method = $reflection->getName();
        }

        return $object instanceof CRUDController ? self::ACTIONS[$method] ?? null : null;
    }
}
