<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Only the authenticated native popup can supply the live graph session and its cache key. */
#[Exclude]
final readonly class RealtimeGraphRequest
{
    /** @param \Closure(): array<string, mixed> $popup */
    public function __construct(
        public int $actorId,
        public string $hash,
        public string $action,
        public ?int $graphId,
        public string $pollerScript,
        public \Closure $popup,
    ) {}

    public function enabled(): bool
    {
        return \read_config_option('realtime_enabled') !== '';
    }

    public function allowed(int $id): bool
    {
        return \is_graph_allowed($id, $this->actorId);
    }
}
