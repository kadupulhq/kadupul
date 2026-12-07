<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\ReadModel;

/** XML from get_item_xml(); $errors counts the items lib/export.php could not export. */
final readonly class ExportedTemplate
{
    public function __construct(public string $xml, public int $errors) {}
}
