<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Vivace\AdminLockBundle\VivaceAdminLockBundle;

final class ConfigurationTest extends TestCase
{
    public function testDefaults(): void
    {
        self::assertSame(
            ['ttl' => 300, 'heartbeat' => 60, 'cache_pool' => 'cache.app', 'on_conflict' => 'read_only', 'take_over' => true],
            $this->process([]),
        );
    }

    public function testTheHeartbeatHasToBeShorterThanTheLock(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"heartbeat" has to be shorter than "ttl"');

        $this->process(['ttl' => 60, 'heartbeat' => 60]);
    }

    public function testUnknownBehaviourOnConflict(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['on_conflict' => 'wait']);
    }

    public function testTheExtensionGetsTheOptions(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        (new VivaceAdminLockBundle())->getContainerExtension()?->load([['on_conflict' => 'redirect', 'take_over' => false]], $container);

        $arguments = $container->getDefinition(VivaceAdminLockBundle::EXTENSION)->getArguments();
        self::assertSame(['redirect', 60, false], \array_slice($arguments, 4));
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function process(array $config): array
    {
        $extension = (new VivaceAdminLockBundle())->getContainerExtension();
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $extension);
        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        self::assertInstanceOf(ConfigurationInterface::class, $configuration);

        return (new Processor())->processConfiguration($configuration, [$config]);
    }
}
