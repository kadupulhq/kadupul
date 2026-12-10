<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\GraphDefinition\Contract;

/** Read access to CDEF and VDEF metadata through the existing realm-14 policy. */
interface FunctionReadAccess
{
    /** @throws FunctionReadDenied */
    public function authorize(): void;
}
