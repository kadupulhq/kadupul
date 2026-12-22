<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/** Removes the handlers a debug kernel leaves registered, so the next test starts with the runner's own. */
trait RestoresErrorHandlers
{
    /** @var array{?callable, ?callable} */
    private array $handlersBefore = [null, null];

    #[Before]
    protected function rememberHandlers(): void
    {
        $this->handlersBefore = [self::errorHandler(), self::exceptionHandler()];
    }

    #[After]
    protected function restoreHandlers(): void
    {
        while (($current = self::errorHandler()) !== null && $current !== $this->handlersBefore[0]) {
            restore_error_handler();
        }
        while (($current = self::exceptionHandler()) !== null && $current !== $this->handlersBefore[1]) {
            restore_exception_handler();
        }
    }

    private static function errorHandler(): ?callable
    {
        $handler = set_error_handler(null);
        restore_error_handler();

        return $handler;
    }

    private static function exceptionHandler(): ?callable
    {
        $handler = set_exception_handler(null);
        restore_exception_handler();

        return $handler;
    }
}
