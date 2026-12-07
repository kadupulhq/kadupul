<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Contract;

/** Attributes the IdentityAccess voters decide, for isGranted() and #[IsGranted]. */
final class AccessAttribute
{
    public const string LOG_ADMINISTRATION = 'KADUPUL_REALM_18';
    public const string LOG_VIEWING = 'KADUPUL_REALM_19';
    /** The subject is the external link ID; its realm is 10000 plus that ID. */
    public const string VIEW_EXTERNAL_LINK = 'KADUPUL_VIEW_EXTERNAL_LINK';

    private function __construct() {}
}
