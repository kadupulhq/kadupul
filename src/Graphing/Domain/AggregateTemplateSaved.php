<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** The confirmed outcome of saving an aggregate template. */
final readonly class AggregateTemplateSaved
{
    /**
     * @param bool $changed whether anything stored differs from before; an unchanged save writes nothing and pushes nothing out
     * @param int $graphs the aggregate graphs that were regenerated from the template; 0 for an unchanged save and for a template no aggregate graph uses
     */
    public function __construct(public int $id, public bool $changed, public int $graphs) {}

    /** A changed template that no aggregate graph uses has nothing to regenerate. That is a success. */
    public function nothingToRegenerate(): bool
    {
        return $this->changed && $this->graphs === 0;
    }
}
