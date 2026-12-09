<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Port\ManagedObjectScope;
use Kadupul\Graphing\Domain\ManagedObjects;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads the permitted part of a selection with the management predicates, on
 * the connection the console readers use. The ids are bound; the predicate
 * text comes from ManagementGraphScope.
 */
#[AsAlias(ManagedObjectScope::class)]
final readonly class DbalManagedObjectScope implements ManagedObjectScope
{
    private const int CHUNK = 1000;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        private ManagementGraphScope $scope,
    ) {}

    #[\Override]
    public function permitted(int $actorId, ManagedObjects $objects): array
    {
        $scope = $this->scope->forActor($actorId);
        $table = $objects->kind->table();
        $predicate = ManagementGraphScope::predicate($objects->kind, 'o', $scope);
        $allowed = [];
        foreach (array_chunk($objects->ids, self::CHUNK) as $chunk) {
            $ids = $this->database->fetchFirstColumn(
                'SELECT o.id FROM ' . $table . ' o WHERE o.id IN (?) AND ' . $predicate,
                [$chunk],
                [ArrayParameterType::INTEGER],
            );
            foreach ($ids as $id) {
                if (!is_int($id) && (!is_string($id) || preg_match('/\A[1-9][0-9]*\z/D', $id) !== 1)) {
                    throw new \UnexpectedValueException('Unexpected managed object id.');
                }
                $allowed[] = (int) $id;
            }
        }
        sort($allowed, SORT_NUMERIC);

        return $allowed;
    }
}
