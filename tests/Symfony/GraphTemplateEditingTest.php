<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\GraphTemplateEditing;
use Kadupul\Graphing\Application\Port\GraphTemplateEditorGateway;
use Kadupul\Graphing\Application\Port\GraphTemplateInputAccess;
use Kadupul\Graphing\Application\Query\GraphTemplateInputAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateResize;
use Kadupul\Graphing\Domain\GraphTemplateSaved;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Kadupul\IdentityAccess\Contract\Actor;
use PHPUnit\Framework\TestCase;

/** Every graph template use case authorizes first and reaches the gateway as the authorized actor, and only then. */
final class GraphTemplateEditingTest extends TestCase
{
    private const string REVISION = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    /** @return list<string> the calls the gateway received, each with the actor it was given */
    private function calls(callable $use, bool $allowed): array
    {
        $calls = [];
        $access = new class ($allowed) implements GraphTemplateInputAccess {
            public function __construct(private readonly bool $allowed) {}

            public function authorize(): Actor
            {
                return $this->allowed ? new Actor(9, 'operator') : throw new GraphTemplateInputAccessDenied(false);
            }

            public function assertCurrent(int $actorId): void {}
        };
        $gateway = new class ($calls) implements GraphTemplateEditorGateway {
            /** @param list<string> $calls */
            public function __construct(private array &$calls) {}

            public function find(int $actorId, int $id): array
            {
                $this->calls[] = "find $actorId $id";

                return ['revision' => 'r'];
            }

            public function save(int $actorId, int $id, GraphTemplateEdit $edit, ?string $revision): GraphTemplateSaved
            {
                $this->calls[] = "save $actorId $id $revision";

                return new GraphTemplateSaved($id, 2);
            }

            public function select(int $actorId, array $ids): array
            {
                $this->calls[] = "select $actorId " . implode(',', $ids);

                return [];
            }

            public function delete(int $actorId, GraphTemplateSelection $selection): void
            {
                $this->calls[] = "delete $actorId " . implode(',', $selection->ids());
            }

            public function duplicate(int $actorId, GraphTemplateSelection $selection, string $titleFormat): array
            {
                $this->calls[] = "duplicate $actorId $titleFormat";

                return [8];
            }

            public function resize(int $actorId, GraphTemplateSelection $selection, GraphTemplateResize $resize): void
            {
                $this->calls[] = "resize $actorId {$resize->width}";
            }

            public function sync(int $actorId, GraphTemplateSelection $selection, bool $quick): array
            {
                $this->calls[] = 'sync ' . $actorId . ($quick ? ' quick' : ' full');

                return [];
            }
        };
        $use(new GraphTemplateEditing($access, $gateway));

        return $calls;
    }

    /** @return iterable<string, array{callable, string}> */
    public static function useCases(): iterable
    {
        $selection = static fn(): GraphTemplateSelection => new GraphTemplateSelection([3 => self::REVISION]);
        yield 'find' => [static fn(GraphTemplateEditing $editing): mixed => $editing->find(3), 'find 9 3'];
        yield 'save' => [static fn(GraphTemplateEditing $editing): mixed => $editing->save(3, GraphTemplateEdit::fromArray(['name' => 'T', 'multiple' => false, 'test_source' => false, 'graph_template_graph_id' => 4, 'parameters' => []]), 'rev'), 'save 9 3 rev'];
        yield 'select' => [static fn(GraphTemplateEditing $editing): mixed => $editing->select([3, 5]), 'select 9 3,5'];
        yield 'delete' => [static fn(GraphTemplateEditing $editing): mixed => $editing->delete($selection()), 'delete 9 3'];
        yield 'duplicate' => [static fn(GraphTemplateEditing $editing): mixed => $editing->duplicate($selection(), 'F'), 'duplicate 9 F'];
        yield 'resize' => [static fn(GraphTemplateEditing $editing): mixed => $editing->resize($selection(), new GraphTemplateResize(640, 200, 1)), 'resize 9 640'];
        yield 'quick sync' => [static fn(GraphTemplateEditing $editing): mixed => $editing->sync($selection(), true), 'sync 9 quick'];
        yield 'full sync' => [static fn(GraphTemplateEditing $editing): mixed => $editing->sync($selection(), false), 'sync 9 full'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('useCases')]
    public function testAUseCaseReachesTheGatewayAsTheAuthorizedActor(callable $use, string $call): void
    {
        self::assertSame([$call], $this->calls($use, true));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('useCases')]
    public function testADeniedActorNeverReachesTheGateway(callable $use, string $call): void
    {
        $calls = [];
        try {
            $calls = $this->calls($use, false);
            self::fail("A denied actor reached a use case: " . $call);
        } catch (GraphTemplateInputAccessDenied) {
            self::assertSame([], $calls);
        }
    }
}
