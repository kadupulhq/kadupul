<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * A validated selection of console objects of one kind: the subject a
 * management voter decides. Ids are unique, sorted and in the unsigned
 * MEDIUMINT range the id columns use, at most MAX_COUNT of them.
 */
final readonly class ManagedObjects
{
    public const int MAX_COUNT = 10000;
    public const int MAX_ID = 16777215;

    /** @param non-empty-list<int> $ids */
    private function __construct(public ManagedObjectKind $kind, public array $ids) {}

    /** @param array<mixed> $ids */
    public static function of(ManagedObjectKind $kind, array $ids): self
    {
        if ($ids === [] || count($ids) > self::MAX_COUNT || !array_is_list($ids)) {
            throw new \InvalidArgumentException('Invalid selection.');
        }
        $checked = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1 || $id > self::MAX_ID) {
                throw new \InvalidArgumentException('Invalid selection.');
            }
            $checked[$id] = $id;
        }
        $checked = array_values($checked);
        sort($checked, SORT_NUMERIC);

        return new self($kind, $checked);
    }

    public static function one(ManagedObjectKind $kind, int $id): self
    {
        return self::of($kind, [$id]);
    }
}
