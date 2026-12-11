<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Package;

/** A package that was not read, or whose signature did not verify. The message names the reason, never key material. */
final class PackageRejected extends \RuntimeException {}
