<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Infrastructure\Persistence\DeviceVisibilityRules;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\RequiredValue;

/**
 * Builds the SQL condition that limits devices to those a user may see, using the legacy connection.
 * Unlike DoctrineDeviceVisibility, it can read the policies with locks, for use inside write transactions.
 */
final readonly class LegacyDeviceVisibility
{
    /**
     * Binds the builder to the connection used to read the policies.
     */
    public function __construct(private DatabaseConnection $database) {}
    /**
     * Returns the SQL condition limiting devices to those the user may see.
     * The condition refers to the host table as "h" and the local graph table as "gl". With $lock, the policy rows and their exceptions are read in share mode so the condition reflects current committed state.
     *
     * @throws \LogicException When locking is requested outside a transaction.
     * @throws \RuntimeException When the policies cannot be read.
     */
    public function predicate(int $userId, bool $lock = false): string
    {
        $db = $this->database->get();
        if ($lock && !$db->inTransaction()) {
            throw new \LogicException('Visibility locks require a transaction.');
        }
        $suffix = $lock ? ' LOCK IN SHARE MODE' : '';
        $mode = DeviceVisibilityRules::mode(RequiredValue::of($db->query(DeviceVisibilityRules::MODE . $suffix)));
        if (!$lock) {
            $query = $db->prepare(DeviceVisibilityRules::POLICIES);
            $query->execute([$userId, $userId]);

            return DeviceVisibilityRules::predicate($mode, $query->fetchAll());
        }
        // UNION does not reliably lock source rows; writes need current locks.
        $query = $db->prepare(DeviceVisibilityRules::USER_POLICY . $suffix);
        $query->execute([$userId]);
        $policies = $query->fetchAll();
        $query = $db->prepare(DeviceVisibilityRules::GROUP_POLICY . $suffix);
        $query->execute([$userId]);
        $policies = array_merge($policies, $query->fetchAll());

        // Materialize current locked exceptions instead of evaluating a
        // non-locking subquery against an earlier MVCC snapshot.
        return DeviceVisibilityRules::predicate($mode, $policies, static function (string $exceptions) use ($db, $suffix): string {
            $exceptionQuery = $db->query($exceptions . $suffix);
            if ($exceptionQuery === false) {
                throw new \RuntimeException('Visibility exceptions unavailable.');
            }
            $ids = [];
            foreach ($exceptionQuery->fetchAll(\PDO::FETCH_COLUMN) as $value) {
                $ids[] = is_scalar($value) ? (int) $value : 0;
            }
            return implode(',', $ids);
        });
    }
}
