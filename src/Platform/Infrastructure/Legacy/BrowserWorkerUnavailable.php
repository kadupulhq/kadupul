<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Contract\BrowserWorkerNotStarted;

/** The installation could not start a browser worker; nothing ran. */
final class BrowserWorkerUnavailable extends \RuntimeException implements BrowserWorkerNotStarted {}
