<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\TemplateExchange;

/** The template kinds templates_export.php offered, keyed by its export_type values. */
enum ExportType: string
{
    case DeviceTemplate = 'host_template';
    case GraphTemplate = 'graph_template';
    case DataTemplate = 'data_template';
    case DataQuery = 'data_query';

    public function label(): string
    {
        return match ($this) {
            self::DeviceTemplate => 'Device Template',
            self::GraphTemplate => 'Graph Template',
            self::DataTemplate => 'Data Template',
            self::DataQuery => 'Data Query',
        };
    }
}
