<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph;

use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\State\ProviderInterface;
use Kadupul\Kernel;
use Kadupul\ResourceGraph\Application\Command\AdministerGraph;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcGraphAdministration;
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Compiles the container and follows every dependency of the services that
 * serve a web request: controllers, their action arguments, API providers and
 * processors, and event listeners.
 */
final class WebServiceGraph implements CompilerPassInterface
{
    private const array FORBIDDEN_CLASSES = [AdministerGraph::class, GrpcGraphAdministration::class];
    private const string ADMIN_CLIENT = 'kadupul.graph.admin_client';

    /** @var array<string, string> class of each service reached */
    private array $reached = [];
    /** @var list<string> */
    private array $forbidden = [];
    /** @var array<string, true> */
    private array $seen = [];

    /** @return array{list<string>, list<string>} the classes reached and the forbidden paths */
    public static function walk(string $projectDirectory): array
    {
        $pass = new self();
        $kernel = new Kernel('test', true);
        $method = static function (string $name) use ($kernel): mixed {
            return (new \ReflectionMethod($kernel, $name))->invoke($kernel);
        };
        $method('initializeBundles');
        $builder = $method('buildContainer');
        \assert($builder instanceof ContainerBuilder);
        // After autowiring has resolved every argument, before anything is inlined or removed.
        $builder->addCompilerPass($pass, PassConfig::TYPE_BEFORE_REMOVING, -1000);
        $builder->compile();

        return [array_values(array_unique($pass->reached)), $pass->forbidden];
    }

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if ($this->isWebEntry($container, $id, $definition)) {
                $this->visit($container, $id, $id);
            }
        }
    }

    private function isWebEntry(ContainerBuilder $container, string $id, Definition $definition): bool
    {
        // Holds the locator of every controller action's arguments.
        if ($id === 'argument_resolver.service') {
            return true;
        }
        $class = (string) $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);
        if ($definition->isAbstract() || !str_starts_with($class, 'Kadupul\\') || str_contains($class, '\\Console\\') || !class_exists($class)) {
            return false;
        }

        return is_a($class, ProviderInterface::class, true) || is_a($class, ProcessorInterface::class, true)
            || str_ends_with($class, 'Controller') || $definition->hasTag('controller.service_arguments')
            || $definition->hasTag('kernel.event_subscriber') || $definition->hasTag('kernel.event_listener');
    }

    private function visit(ContainerBuilder $container, string $id, string $path): void
    {
        while ($container->hasAlias($id)) {
            $id = (string) $container->getAlias($id);
        }
        if ($id === self::ADMIN_CLIENT) {
            $this->forbidden[] = $path;

            return;
        }
        if (isset($this->seen[$id]) || $id === 'service_container' || !$container->hasDefinition($id)) {
            return;
        }
        $this->seen[$id] = true;
        $this->follow($container, $container->getDefinition($id), $path, $id);
    }

    private function follow(ContainerBuilder $container, mixed $value, string $path, string $id = ''): void
    {
        if ($value instanceof Reference) {
            $this->visit($container, (string) $value, $path . ' > ' . $value);
        } elseif ($value instanceof ArgumentInterface) {
            $this->follow($container, $value->getValues(), $path);
        } elseif ($value instanceof Definition) {
            $class = (string) $container->getParameterBag()->resolveValue($value->getClass() ?? $id);
            $this->reached[$id === '' ? $path : $id] = $class;
            if (in_array($class, self::FORBIDDEN_CLASSES, true)) {
                $this->forbidden[] = $path;
            }
            $this->follow($container, [$value->getArguments(), $value->getProperties(), $value->getMethodCalls(), $value->getFactory(), $value->getConfigurator()], $path);
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                $this->follow($container, $item, $path);
            }
        }
    }
}
