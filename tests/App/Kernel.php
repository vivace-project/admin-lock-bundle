<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Tests\App;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Knp\Bundle\MenuBundle\KnpMenuBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\UX\StimulusBundle\StimulusBundle;
use Vivace\AdminBundle\VivaceAdminBundle;
use Vivace\AdminLockBundle\Tests\App\Admin\ArticleAdmin;
use Vivace\AdminLockBundle\Tests\App\Admin\AuthorAdmin;
use Vivace\AdminLockBundle\Tests\App\Admin\CategoryAdmin;
use Vivace\AdminLockBundle\Tests\App\Admin\CategoryArticleAdmin;
use Vivace\AdminLockBundle\Tests\App\Controller\ArticleController;
use Vivace\AdminLockBundle\Tests\App\Entity\Article;
use Vivace\AdminLockBundle\Tests\App\Entity\Author;
use Vivace\AdminLockBundle\Tests\App\Entity\Category;
use Vivace\AdminLockBundle\VivaceAdminLockBundle;
use Vivace\AdminORMBundle\VivaceAdminORMBundle;
use Vivace\BlockBundle\VivaceBlockBundle;
use Vivace\Exporter\Bridge\Symfony\VivaceExporterBundle;
use Vivace\Form\Bridge\Symfony\VivaceFormBundle;

use Vivace\Twig\Bridge\Symfony\VivaceTwigBundle;

/**
 * Test application of the lock bundle: a Vivace admin with Doctrine ORM on SQLite and two users, "alice" and "bob" (HTTP
 * basic, password as the name). The locks live in the cache pool "app.locks". With the lock extension:
 *
 * - the articles; their edit page edits the category in a modal (the admin's association widget) and the author in an
 *   embedded admin form;
 * - the categories, and the articles of a category (a child admin, the same articles through another admin);
 * - the authors.
 */
final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public const LOCK_POOL = 'app.locks';

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new SecurityBundle();
        yield new DoctrineBundle();
        yield new KnpMenuBundle();
        yield new StimulusBundle();
        yield new VivaceTwigBundle();
        yield new VivaceFormBundle();
        yield new VivaceBlockBundle();
        yield new VivaceAdminBundle();
        yield new VivaceAdminORMBundle();
        yield new VivaceExporterBundle();
        yield new VivaceAdminLockBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return __DIR__.'/var/cache/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return __DIR__.'/var/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'vivace-lock-test',
            'test' => 'test' === $this->environment,
            'http_method_override' => true,
            'session' => [
                'storage_factory_id' => 'test' === $this->environment ? 'session.storage.factory.mock_file' : 'session.storage.factory.native',
            ],
            'csrf_protection' => true,
            'form' => true,
            'validation' => true,
            'property_access' => true,
            'assets' => [],
            'default_locale' => 'en',
            'translator' => ['fallbacks' => ['en']],
            'router' => ['utf8' => true],
            'cache' => ['pools' => [self::LOCK_POOL => ['adapter' => 'cache.adapter.filesystem']]],
        ]);

        $container->extension('twig', [
            'strict_variables' => true,
        ]);

        $container->extension('security', [
            'password_hashers' => [InMemoryUser::class => 'plaintext'],
            'providers' => ['in_memory' => ['memory' => ['users' => [
                'alice' => ['password' => 'alice', 'roles' => ['ROLE_ADMIN']],
                'bob' => ['password' => 'bob', 'roles' => ['ROLE_ADMIN']],
            ]]]],
            'firewalls' => ['main' => ['lazy' => true, 'provider' => 'in_memory', 'http_basic' => ['realm' => 'Lock test app']]],
            'access_control' => [['path' => '^/admin', 'roles' => 'ROLE_ADMIN']],
        ]);

        $container->extension('doctrine', [
            'dbal' => ['url' => 'sqlite:///%kernel.project_dir%/var/data_%kernel.environment%.db'],
            'orm' => [
                'mappings' => [
                    'App' => [
                        'type' => 'attribute',
                        'dir' => '%kernel.project_dir%/Entity',
                        'prefix' => 'Vivace\AdminLockBundle\Tests\App\Entity',
                        'is_bundle' => false,
                    ],
                ],
            ],
        ]);

        $container->extension('vivace_admin', [
            'title' => 'Lock test app',
            'security' => ['handler' => 'vivace.admin.security.handler.noop'],
            // the lock bundle's extension for these admins only
            'extensions' => [VivaceAdminLockBundle::EXTENSION => ['admins' => [
                ArticleAdmin::class,
                CategoryAdmin::class,
                CategoryArticleAdmin::class,
                AuthorAdmin::class,
            ]]],
        ]);

        $container->extension('vivace_block', [
            'blocks' => ['vivace.admin.block.admin_list' => ['contexts' => ['admin']]],
        ]);

        // the environment "manual" for the browser test by hand (tests/e2e/manual.md): short times
        $container->extension('vivace_admin_lock', [
            'cache_pool' => self::LOCK_POOL,
        ] + ('manual' === $this->environment ? ['heartbeat' => 5, 'ttl' => 20] : []));

        $services = $container->services();
        $services->set(ArticleAdmin::class)
            ->tag('vivace.admin', ['model_class' => Article::class, 'manager_type' => 'orm', 'label' => 'Articles', 'default' => true, 'controller' => ArticleController::class]);
        $services->set(ArticleController::class)
            ->autowire()
            ->autoconfigure()
            ->tag('controller.service_arguments');
        $services->set(CategoryArticleAdmin::class)
            ->tag('vivace.admin', ['model_class' => Article::class, 'manager_type' => 'orm', 'label' => 'Articles of the category', 'show_in_dashboard' => false]);
        $services->set(CategoryAdmin::class)
            ->tag('vivace.admin', ['model_class' => Category::class, 'manager_type' => 'orm', 'label' => 'Categories'])
            ->call('addChild', [service(CategoryArticleAdmin::class), 'category']);
        $services->set(AuthorAdmin::class)
            ->tag('vivace.admin', ['model_class' => Author::class, 'manager_type' => 'orm', 'label' => 'Authors']);
        // the tests clear the locks before each test
        $services->alias('test.lock_pool', self::LOCK_POOL)->public();
        // the tests provoke errors (409, 403), they are no news on the console
        $services->set('logger', NullLogger::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@VivaceAdminBundle/Resources/config/routing/vivace_admin.php')->prefix('/admin');
        $routes->import('.', 'vivace_admin')->prefix('/admin');
    }
}
