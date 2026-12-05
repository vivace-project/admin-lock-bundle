<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Vivace\AdminLockBundle\Admin\LockAdminExtension;
use Vivace\AdminLockBundle\Controller\LockController;
use Vivace\AdminLockBundle\EventListener\LockActionListener;
use Vivace\AdminLockBundle\Lock\CacheLockStore;
use Vivace\AdminLockBundle\Lock\LockHolder;
use Vivace\AdminLockBundle\Lock\LockManager;
use Vivace\AdminLockBundle\Lock\LockMessages;
use Vivace\AdminLockBundle\Lock\LockStoreInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Locks records in VivaceAdminBundle while someone is editing them. The admin extension
 * "vivace_admin_lock.admin_extension" does the work; an application enables it per admin.
 *
 * @phpstan-type LockConfig array{ttl: int, heartbeat: int, cache_pool: string, on_conflict: string, take_over: bool}
 */
final class VivaceAdminLockBundle extends AbstractBundle
{
    /**
     * Public path of the assets (assets:install).
     */
    public const ASSETS_PATH = 'bundles/vivaceadminlock';

    public const EXTENSION = 'vivace_admin_lock.admin_extension';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->integerNode('ttl')
                    ->info('Seconds a lock lasts without a heartbeat of the edit page: after a crash or a closed laptop the record is free again after this time.')
                    ->min(10)
                    ->defaultValue(300)
                ->end()
                ->integerNode('heartbeat')
                    ->info('Seconds between two heartbeats of an open edit page; shorter than "ttl".')
                    ->min(5)
                    ->defaultValue(60)
                ->end()
                ->scalarNode('cache_pool')
                    ->info('Service id of the PSR-6 cache pool for the locks. With several web servers it has to be one they share (Redis, a database).')
                    ->defaultValue('cache.app')
                ->end()
                ->enumNode('on_conflict')
                    ->info('Edit page of a record someone else is editing: "read_only" shows the form disabled, "redirect" sends the user to the show page (or the list).')
                    ->values([LockAdminExtension::ON_CONFLICT_READ_ONLY, LockAdminExtension::ON_CONFLICT_REDIRECT])
                    ->defaultValue(LockAdminExtension::ON_CONFLICT_READ_ONLY)
                ->end()
                ->booleanNode('take_over')
                    ->info('Whether a user may take a record over from their own lock in another browser (a link in the message). Turn it off if several people share one account: they would count as the same user in different browsers.')
                    ->defaultTrue()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['heartbeat'] >= $config['ttl'])
                ->thenInvalid('"heartbeat" has to be shorter than "ttl", otherwise locks expire between two heartbeats.')
            ->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // the Stimulus controller of the edit page, after the admin's app.js (extra scripts come last), also with themes that
        // replace the admin's scripts
        $builder->prependExtensionConfig('vivace_admin', [
            'assets' => ['extra_javascripts' => [self::ASSETS_PATH . '/app.js']],
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // processed by the tree of configure(), so of this shape
        /** @var LockConfig $lock */
        $lock = $config;

        $container->services()
            ->set('vivace_admin_lock.store', CacheLockStore::class)
                ->args([service($lock['cache_pool'])])
            ->alias(LockStoreInterface::class, 'vivace_admin_lock.store')
            ->set('vivace_admin_lock.holder', LockHolder::class)
                ->args([service('security.token_storage'), service('request_stack')])
            ->set('vivace_admin_lock.manager', LockManager::class)
                ->args([service(LockStoreInterface::class), service('vivace_admin_lock.holder'), service('clock'), $lock['ttl']])
            ->alias(LockManager::class, 'vivace_admin_lock.manager')
            ->set('vivace_admin_lock.messages', LockMessages::class)
                ->args([service('translator'), service('vivace_admin_lock.holder')])
            // no tag: an application enables the extension per admin (vivace_admin.extensions, see doc/locking.rst)
            ->set(self::EXTENSION, LockAdminExtension::class)
                ->args([
                    service('vivace_admin_lock.manager'),
                    service('vivace_admin_lock.messages'),
                    service('request_stack'),
                    service('security.csrf.token_manager'),
                    $lock['on_conflict'],
                    $lock['heartbeat'],
                    $lock['take_over'],
                ])
            // runs the extension before the edit and delete actions, for the admins it is enabled for
            ->set('vivace_admin_lock.action_listener', LockActionListener::class)
                ->args([service('vivace.admin.request.fetcher')])
                ->tag('kernel.event_subscriber')
            ->set(LockController::class)
                ->args([
                    service('vivace.admin.request.fetcher'),
                    service('vivace_admin_lock.manager'),
                    service('vivace_admin_lock.messages'),
                    service('security.csrf.token_manager'),
                    service(self::EXTENSION),
                ])
                ->tag('controller.service_arguments')
                ->public();
    }
}
