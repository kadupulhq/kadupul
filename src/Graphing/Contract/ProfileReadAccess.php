<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Contract;

/** Shared access policy for stored profile metadata. */
interface ProfileReadAccess
{
    /** @throws ProfileReadDenied */
    public function authorize(): void;
}
