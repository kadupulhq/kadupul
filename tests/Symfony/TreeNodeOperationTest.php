<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\TreeNodeOperation;

use Kadupul\Graphing\Application\Command\TreeNodeOperation;
use Kadupul\Graphing\Application\Port\TreeNodeEditor;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Domain\Tree\TreeNodeAction as Action;

// Which tree item operations reach the editor, for a tree 2 that holds the nodes below.

const NODES = ['21' => 'tbranch:21', '22' => 'tbranch:22_thost:7', '23' => 'tbranch:23', '18446744073709551615' => 'tbranch:18446744073709551615'];
const MOVE = ['tree_id' => '2', 'id' => 'tbranch:21', 'parent' => 'tbranch:23', 'position' => '0'];
const RENAME = ['tree_id' => '2', 'id' => 'tbranch:21', 'text' => 'Core'];

beforeEach(function (): void {
    $this->visible = true;
    $this->locked = true;
    $this->performed = [];
});

/** @param array<string, mixed> $fields */
function execute(Action $action, array $fields, ?int $expectedTree = null): string
{
    $editor = test()->createStub(TreeNodeEditor::class);
    $editor->method('treeOf')->willReturnCallback(static fn(int $actorId, string $branch): int => isset(NODES[$branch]) ? 2 : 0);
    $editor->method('canView')->willReturnCallback(fn(int $actorId, int $tree): bool => test()->visible && $actorId === 1 && $tree === 2);
    $editor->method('holdsEditingLock')->willReturnCallback(fn(): bool => test()->locked);
    $editor->method('nodeIdInTree')->willReturnCallback(static fn(int $actorId, int $tree, string $branch): ?string => NODES[$branch] ?? null);
    $editor->method('perform')->willReturnCallback(function (int $actorId, TreeNodeOperation $operation): string {
        test()->performed = [...test()->performed, $operation];

        return 'done';
    });

    return TreeNodeOperation::execute(1, $action, $fields, $editor, $expectedTree);
}

dataset('operations', function (): iterable {
    $branch = ['tree_id' => 2, 'id' => 'tbranch:21'];
    yield 'open the root' => [Action::Children, ['tree_id' => '2', 'id' => '#'], [2, '#', '#', 0, '', '']];
    yield 'open the highest branch' => [Action::Children, ['tree_id' => '2', 'id' => 'tbranch:18446744073709551615'], [2, 'tbranch:18446744073709551615', '#', 0, '', '']];
    yield 'create under the root' => [Action::Create, ['tree_id' => '2', 'id' => '#', 'position' => '4294967295', 'text' => str_repeat('é', 255)], [2, '#', '#', 4294967295, str_repeat('é', 255), '']];
    yield 'rename' => [Action::Rename, RENAME, [2, 'tbranch:21', '#', 0, 'Core', '']];
    yield 'delete a leaf' => [Action::Delete, ['id' => 'tbranch:22_thost:7'] + $branch, [2, 'tbranch:22_thost:7', '#', 0, '', '']];
    yield 'move' => [Action::Move, ['position' => 4294967294] + MOVE, [2, 'tbranch:21', 'tbranch:23', 4294967294, '', '']];
    yield 'move to the root' => [Action::Move, ['parent' => '#'] + MOVE, [2, 'tbranch:21', '#', 0, '', '']];
    yield 'drag in a device' => [Action::Copy, ['id' => 'thost:16777215'] + MOVE, [2, 'thost:16777215', 'tbranch:23', 0, '', '']];
    yield 'drag in a graph' => [Action::Copy, ['id' => 'tgraph:4294967295'] + MOVE, [2, 'tgraph:4294967295', 'tbranch:23', 0, '', '']];
    yield 'copy a leaf' => [Action::Copy, ['id' => 'tbranch:22_thost:7'] + MOVE, [2, 'tbranch:22_thost:7', 'tbranch:23', 0, '', '']];
    yield 'read a sort order' => [Action::BranchOrder, ['nodeid' => 'tbranch:21'], [2, 'tbranch:21', '#', 0, '', '']];
    yield 'set a sort order' => [Action::SetBranchOrder, ['nodeid' => 'tbranch:21', 'type' => 'natural'], [2, 'tbranch:21', '#', 0, '', 'natural']];
    yield 'set a device grouping' => [Action::SetHostGrouping, ['nodeid' => 'tbranch:22_thost:7', 'type' => 'hsdq'], [2, 'tbranch:22_thost:7', '#', 0, '', 'hsdq']];
});

test('a valid operation is performed once', function (Action $action, array $fields, array $performed): void {
    expect(execute($action, $fields, 2))->toBe('done')
        ->and($this->performed)->toHaveCount(1);
    $operation = $this->performed[0];
    expect([$operation->action, $operation->tree, $operation->id, $operation->parent, $operation->position, $operation->text, $operation->type])->toBe([$action, ...$performed]);
})->with('operations');

dataset('refused operations', function (): iterable {
    foreach ([
        'nothing' => null, 'no text' => '', 'the root' => '#', 'a leading zero' => 'tbranch:021', 'a suffix that is none' => 'tbranch:21_', 'a line break' => "tbranch:21\n", 'a list' => ['tbranch:21'],
        'a branch beyond the column' => 'tbranch:18446744073709551616', 'another kind' => 'tuser:1',
    ] as $name => $id) {
        yield "rename $name" => [Action::Rename, ['id' => $id] + RENAME, 'Invalid tree node identifier.'];
    }
    yield 'a device beyond the column' => [Action::Copy, ['id' => 'thost:16777216'] + MOVE, 'Invalid numeric tree parameter.'];
    yield 'a graph beyond the column' => [Action::Copy, ['id' => 'tgraph:4294967296'] + MOVE, 'Invalid numeric tree parameter.'];
    yield 'rename a leaf' => [Action::Rename, ['id' => 'tbranch:22_thost:7'] + RENAME, 'Invalid tree branch.'];
    yield 'create under a leaf' => [Action::Create, ['id' => 'tbranch:22_thost:7', 'position' => '0'] + RENAME, 'Invalid tree branch.'];
    yield 'a tree beyond the column' => [Action::Rename, ['tree_id' => '65536'] + RENAME, 'Invalid numeric tree parameter.'];
    yield 'move into itself' => [Action::Move, ['parent' => 'tbranch:21'] + MOVE, 'Invalid destination branch.'];
    yield 'move into a leaf' => [Action::Move, ['parent' => 'tbranch:22_thost:7'] + MOVE, 'Invalid destination branch.'];
    yield 'move into a device' => [Action::Move, ['parent' => 'thost:7'] + MOVE, 'Invalid destination branch.'];
    yield 'move nowhere' => [Action::Move, ['parent' => null] + MOVE, 'Invalid tree node identifier.'];
    yield 'move after the last position' => [Action::Move, ['position' => '4294967295'] + MOVE, 'Invalid numeric tree parameter.'];
    yield 'move before the first' => [Action::Move, ['position' => -1] + MOVE, 'Invalid numeric tree parameter.'];
    yield 'move to no position' => [Action::Move, ['position' => null] + MOVE, 'Invalid numeric tree parameter.'];
    foreach (['missing' => null, 'with a NUL' => "a\0", 'that is not UTF-8' => "\xff", 'beyond the column' => str_repeat('é', 256)] as $name => $text) {
        yield "a title $name" => [Action::Rename, ['text' => $text] + RENAME, 'Enter a valid branch title.'];
    }
    yield 'a branch order for devices' => [Action::SetHostGrouping, ['nodeid' => 'tbranch:22_thost:7', 'type' => 'alpha'], 'Choose a valid sorting option.'];
    yield 'a grouping for branches' => [Action::SetBranchOrder, ['nodeid' => 'tbranch:21', 'type' => 'hsgt'], 'Choose a valid sorting option.'];
    yield 'the grouping of a branch' => [Action::HostGrouping, ['nodeid' => 'tbranch:21'], 'Invalid tree node identifier.'];
    yield 'a grouping set on a branch' => [Action::SetHostGrouping, ['nodeid' => 'tbranch:21', 'type' => 'hsgt'], 'Invalid tree node identifier.'];
    yield 'the order below a leaf' => [Action::BranchOrder, ['nodeid' => 'tbranch:22_thost:7'], 'Invalid tree branch.'];
    yield 'a blank title' => [Action::Rename, ['text' => ' '] + RENAME, 'Enter a valid branch title.'];
    yield 'copy a branch' => [Action::Copy, MOVE, 'Invalid tree node identifier.'];
    yield 'no sort order' => [Action::SetBranchOrder, ['nodeid' => 'tbranch:21'], 'Choose a valid sorting option.'];
});

test('a malformed operation is refused before the editor acts', function (Action $action, array $fields, string $message): void {
    assertRefused($action, $fields, new \InvalidArgumentException($message));
})->with('refused operations');

dataset('denied operations', function (): iterable {
    yield 'a tree that is hidden' => [Action::Rename, RENAME, ['visible' => false]];
    yield 'a tree someone else edits' => [Action::Rename, RENAME, ['locked' => false]];
    yield 'another tree than the page shows' => [Action::Rename, RENAME, ['expected' => 3]];
    yield 'no tree' => [Action::Rename, ['tree_id' => '0'] + RENAME];
    yield 'a branch in no tree' => [Action::BranchOrder, ['nodeid' => 'tbranch:99']];
    yield 'a branch of another tree' => [Action::Rename, ['id' => 'tbranch:99'] + RENAME];
    yield 'a device that is in no branch' => [Action::Delete, ['tree_id' => '2', 'id' => 'thost:7']];
    yield 'a branch named as a leaf' => [Action::Delete, ['tree_id' => '2', 'id' => 'tbranch:21_thost:7']];
    yield 'a leaf named as a branch' => [Action::Delete, ['tree_id' => '2', 'id' => 'tbranch:22']];
    yield 'a sorted leaf with another suffix' => [Action::SetHostGrouping, ['nodeid' => 'tbranch:22_thost:8', 'type' => 'hsgt']];
    yield 'a destination in another tree' => [Action::Move, ['parent' => 'tbranch:99'] + MOVE];
    yield 'a destination that is a leaf' => [Action::Move, ['parent' => 'tbranch:22'] + MOVE];
});

test('an operation outside the tree the account edits is denied', function (Action $action, array $fields, array $state = []): void {
    $this->visible = $state['visible'] ?? true;
    $this->locked = $state['locked'] ?? true;
    assertRefused($action, $fields, new TreeAccessDenied(), $state['expected'] ?? null);
})->with('denied operations');

test('reading needs no editing lock', function (): void {
    $this->locked = false;
    expect(execute(Action::Children, ['tree_id' => '2', 'id' => '#']))->toBe('done')
        ->and(execute(Action::HostGrouping, ['nodeid' => 'tbranch:22_thost:7']))->toBe('done');
});

/** @param array<string, mixed> $fields */
function assertRefused(Action $action, array $fields, \Throwable $expected, ?int $expectedTree = null): void
{
    try {
        execute($action, $fields, $expectedTree);
        test()->fail('The operation was performed.');
    } catch (\InvalidArgumentException|TreeAccessDenied $error) {
        expect([$error::class, $error->getMessage()])->toBe([$expected::class, $expected->getMessage()]);
    }
    expect(test()->performed)->toBe([]);
}
