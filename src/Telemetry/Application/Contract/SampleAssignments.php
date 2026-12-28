<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Telemetry\Application\Contract;

use Kadupul\Telemetry\Contract\SampleAssignment;

/** The server owns assignments. An assignment id is immutable and never reused. */
interface SampleAssignments
{
    /** Return null for an unknown or revoked assignment, an inactive plan or a device that has moved sites. */
    public function current(string $assignmentId): ?SampleAssignment;

    /**
     * Atomically recheck that this exact grant is current and unexpired, and
     * reserve the collector, assignment and batch tuple once across all workers.
     * Return false on stale grants or duplicate claims. Retain the reservation
     * through expiry even on sink failure, since a partial write may have occurred.
     */
    public function claim(SampleAssignment $assignment, string $batchId, \DateTimeImmutable $now): bool;
}
