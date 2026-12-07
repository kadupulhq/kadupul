<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

/**
 * The second factor cannot be used: the key file is missing, unreadable or
 * invalid, or a secret does not decrypt with it. Sign-in that needs the second
 * factor fails closed.
 */
final class TwoFactorUnavailable extends \RuntimeException {}
