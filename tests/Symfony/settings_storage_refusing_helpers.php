<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/** db_* helpers that answer as they do when the database refuses a statement. */
function db_fetch_assoc_prepared($sql, $params = [])
{
    $GLOBALS['refused_statements'][] = $params;

    return false;
}

function db_fetch_row_prepared($sql, $params = [])
{
    $GLOBALS['refused_statements'][] = $params;

    return false;
}

function db_execute_prepared($sql, $params = [])
{
    $GLOBALS['refused_statements'][] = $params;

    return false;
}
