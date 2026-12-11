<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * Pushing the template out to its aggregate graphs failed. The save and the
 * pushed-out changes ran in one transaction that was rolled back, so nothing
 * was stored.
 */
final class AggregateTemplateRegenerationFailed extends \RuntimeException {}
