<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\Tree;

/** One graph_tree row as the tree editor shows it. */
final readonly class GraphTree
{
    public const int NAME_LENGTH = 255;

    public function __construct(
        public int $id,
        public string $name,
        public bool $published,
        public bool $locked,
        public string $lockedDate,
        public int $sortType,
        public int $sequence,
        public int $ownerId,
        public int $modifiedBy,
        public ?string $modifiedByName,
        public string $revision,
    ) {}

    /** Only the account that took the lock may change the tree; legacy showed the editor read-only to everyone else. */
    public function lockedBy(int $actorId): bool
    {
        return $this->locked && $this->modifiedBy === $actorId;
    }

    /**
     * The legacy form refused an empty name; the column holds 255 characters.
     *
     * @throws \InvalidArgumentException carrying the message the form shows
     */
    public static function validateName(string $name): void
    {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('Enter a name for the tree.');
        }
        if (preg_match('//u', $name) !== 1 || mb_strlen($name, 'UTF-8') > self::NAME_LENGTH || str_contains($name, "\0")) {
            throw new \InvalidArgumentException('The tree name must be at most 255 characters of valid text.');
        }
    }
}
