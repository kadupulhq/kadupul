<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Command;

use Kadupul\Graphing\Application\Port\TreeNodeEditor;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Domain\Tree\TreeNodeAction as Action;

/** An authorized tree item operation. Unsigned BIGINT branch identifiers remain strings. */
final readonly class TreeNodeOperation
{
    private function __construct(
        public Action $action,
        public int $tree,
        public string $id,
        public string $parent,
        public int $position,
        public string $text,
        public string $type,
    ) {}

    /** @param array<string, mixed> $fields */
    public static function execute(int $actorId, Action $action, array $fields, TreeNodeEditor $editor, ?int $expectedTree = null): string
    {
        $sort = $action->namesBranchOnly();
        $id = $fields[$sort ? 'nodeid' : 'id'] ?? null;
        $branch = self::branch($id, $action === Action::Children || $action === Action::Create);
        if ($branch === null && $action !== Action::Copy) {
            throw new TreeAccessDenied();
        }
        if (($action === Action::Create || $action === Action::Rename) && str_contains($id, '_')) {
            throw new \InvalidArgumentException('Invalid tree branch.');
        }
        $tree = $sort && $branch !== null ? $editor->treeOf($actorId, $branch) : self::number($fields['tree_id'] ?? 0, 65535);
        if ($tree < 1 || ($expectedTree !== null && $tree !== $expectedTree) || !$editor->canView($actorId, $tree) || ($action->writes() && !$editor->holdsEditingLock($actorId, $tree))) {
            throw new TreeAccessDenied();
        }

        $parent = '#';
        $position = 0;
        if ($action === Action::Move || $action === Action::Copy) {
            if ($action === Action::Copy && !str_contains($id, 'thost:') && !str_contains($id, 'tgraph:') && !str_contains($id, 'tsite:')) {
                throw new \InvalidArgumentException('Invalid tree node identifier.');
            }
            $parent = $fields['parent'] ?? null;
            $destination = self::branch($parent, true);
            if ($destination === null || str_contains($parent, '_') || ($action === Action::Move && ($destination === $branch || ($destination !== '0' && $editor->isDescendantInTree($actorId, $tree, $branch, $destination))))) {
                throw new \InvalidArgumentException('Invalid destination branch.');
            }
            if ($destination !== '0' && $editor->nodeIdInTree($actorId, $tree, $destination) !== $parent) {
                throw new TreeAccessDenied();
            }
        }
        // A forged leaf suffix must not turn a recursive branch deletion into a leaf deletion.
        if ($branch !== null && $branch !== '0') {
            $actualNodeId = $editor->nodeIdInTree($actorId, $tree, $branch);
            if ($actualNodeId === null || ($id !== $actualNodeId && !($sort && $id === 'tbranch:' . $branch))) {
                throw new TreeAccessDenied();
            }
            if (($action === Action::HostGrouping || $action === Action::SetHostGrouping) && !str_contains($actualNodeId, '_thost:')) {
                throw new \InvalidArgumentException('Invalid tree node identifier.');
            }
            if (($action === Action::BranchOrder || $action === Action::SetBranchOrder) && str_contains($actualNodeId, '_')) {
                throw new \InvalidArgumentException('Invalid tree branch.');
            }
        }
        if (in_array($action, [Action::Move, Action::Copy, Action::Create], true)) {
            $position = self::number($fields['position'] ?? null, $action === Action::Move ? 4294967294 : 4294967295);
        }
        $text = '';
        if ($action === Action::Create || $action === Action::Rename) {
            $text = $fields['text'] ?? null;
            if (!is_string($text) || str_contains($text, "\0") || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text, 'UTF-8') > 255 || ($action === Action::Rename && trim($text) === '')) {
                throw new \InvalidArgumentException('Enter a valid branch title.');
            }
        }
        $type = '';
        if ($sort && $action->writes()) {
            $type = $fields['type'] ?? null;
            $choices = $action === Action::SetHostGrouping ? ['hsgt', 'hsdq'] : ['inherit', 'manual', 'alpha', 'natural', 'numeric'];
            if (!is_string($type) || !in_array($type, $choices, true)) {
                throw new \InvalidArgumentException('Choose a valid sorting option.');
            }
        }

        return $editor->perform($actorId, new self($action, $tree, $id, $parent, $position, $text, $type));
    }

    private static function number(mixed $value, int $maximum): int
    {
        if (is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 0 || $value > $maximum) {
            throw new \InvalidArgumentException('Invalid numeric tree parameter.');
        }

        return $value;
    }

    /**
     * Only "#" denotes the root. A device, graph or site dragged from the
     * search pane has no branch yet. Existing leaves carry both identifiers.
     *
     * @phpstan-assert string $node
     */
    private static function branch(mixed $node, bool $allowRoot): ?string
    {
        if ($node === '#' && $allowRoot) {
            return '0';
        }
        if (!is_string($node) || preg_match('/\A(?:tbranch:([1-9][0-9]{0,19})(?:_|\z))?(?:(thost|tgraph|tsite):([1-9][0-9]{0,9}))?\z/', $node, $parts) !== 1
            || $node === '' || str_ends_with($node, '_')) {
            throw new \InvalidArgumentException('Invalid tree node identifier.');
        }
        $branch = $parts[1] ?? '';
        if (strlen($branch) === 20 && strcmp($branch, '18446744073709551615') > 0) {
            throw new \InvalidArgumentException('Invalid tree node identifier.');
        }
        if (isset($parts[3])) {
            self::number($parts[3], $parts[2] === 'thost' ? 16777215 : 4294967295);
        }

        return $branch === '' ? null : $branch;
    }
}
