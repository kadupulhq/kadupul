<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP'): void
{
    $GLOBALS['two_factor_upgrade_log'][] = [$environ, $message];
}
