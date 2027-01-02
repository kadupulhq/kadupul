<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Application\Error;

final class GraphDeadlineExceeded extends GraphRpcException
{
    #[\Override]
    public function status(): string
    {
        return 'DEADLINE_EXCEEDED';
    }
}
