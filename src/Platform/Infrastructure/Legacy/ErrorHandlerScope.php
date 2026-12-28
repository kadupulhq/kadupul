<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/**
 * Installs a legacy error handler with deprecations masked, and puts back the
 * handler and mask of the caller when restored.
 *
 * Keep the instance in a local variable: the destructor covers a return or an
 * exception that never reaches restore().
 */
final class ErrorHandlerScope
{
    private readonly int $reporting;

    private bool $active = true;

    public function __construct(callable $handler)
    {
        $this->reporting = error_reporting(E_ALL & ~E_DEPRECATED);
        set_error_handler($handler);
    }

    public function __destruct()
    {
        $this->restore();
    }

    /** A second call does nothing, so it cannot remove the handler of the caller. */
    public function restore(): void
    {
        if (!$this->active) {
            return;
        }
        $this->active = false;
        restore_error_handler();
        error_reporting($this->reporting);
    }
}
