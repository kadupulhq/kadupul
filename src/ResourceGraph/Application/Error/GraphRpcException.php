<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Application\Error;

/**
 * A call the daemon did not answer. The message is the daemon's own, for the
 * operator's terminal and never for the API: it could name a hidden resource.
 */
abstract class GraphRpcException extends \RuntimeException
{
    /** The gRPC status name, such as NOT_FOUND. */
    abstract public function status(): string;
}
