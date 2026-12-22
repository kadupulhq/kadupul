<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** The graph template changed since the form or the confirmation that carried the revision was built. */
final class GraphTemplateConflict extends \RuntimeException implements EditConflicted {}
