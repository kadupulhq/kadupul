<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Application\Port;

/** Installation settings and files the report form reads. */
interface ReportSettings
{
    /** Seconds; legacy treated an empty setting as 300. */
    public function pollerInterval(): int;

    /** @return array{from_name: string, from_email: string, attachment_type: int} defaults for a new report */
    public function defaults(): array;

    /** @return array<string, string> format file name => "Description (file)" from the formats directory */
    public function formatFiles(): array;

    /** @return array<int, string> the attachment types this installation offers */
    public function attachmentTypes(): array;
}
