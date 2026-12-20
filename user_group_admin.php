<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

$kernel = require __DIR__ . '/include/bootstrap_symfony.php';

\Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder::run($kernel, __DIR__, 'app.php/administration/user-groups/legacy');
