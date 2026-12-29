<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony\Api;

/** One page of incidents. */
final readonly class IncidentList
{
    /**
     * @param list<Incident> $incidents
     * @param ?string $nextPageToken null on the last page
     */
    public function __construct(public array $incidents, public ?string $nextPageToken) {}
}
