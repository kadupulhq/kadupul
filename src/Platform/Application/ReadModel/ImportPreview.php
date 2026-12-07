<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\ReadModel;

/**
 * What an import would change. Every string is plain text for escaping by the
 * template; nothing here is markup.
 */
final readonly class ImportPreview
{
    public const array STATUSES = ['new', 'updated', 'unchanged', 'damaged'];
    /** The hash types lib/import.php reports, with their names in the shipped gettext catalog. */
    public const array TYPES = [
        'cdef' => 'CDEF',
        'cdef_item' => 'CDEF Item',
        'gprint_preset' => 'GPRINT Preset',
        'data_template' => 'Data Template',
        'data_input_method' => 'Data Input Method',
        'data_input_field' => 'Data Input Field',
        'data_source_profile' => 'Data Source Profile',
        'data_template_item' => 'Data Template Item',
        'graph_template' => 'Graph Template',
        'graph_template_item' => 'Graph Template Item',
        'graph_template_input' => 'Graph Template Input',
        'data_query' => 'Data Query',
        'host_template' => 'Device Template',
        'vdef' => 'VDEF',
        'vdef_item' => 'VDEF Item',
    ];

    /**
     * @param list<array{hash: string, type: string, name: string, status: string, met: int, unmet: int, differences: list<string>, orphans: list<string>}> $templates
     *        type is the hash type key: one of TYPES, or a plugin's own
     * @param list<array{name: string, statuses: list<string>}> $files package files with their write statuses, or the
     *        script and resource files a template refers to (found, notreadable, missing)
     * @param array{name: string, author: string, homepage: string, email: string, version: string, copyright: string, class: string}|null $package
     * @param list<string> $messages English msgids, in the shipped gettext catalog, of why the file did not validate
     */
    public function __construct(
        public array $templates,
        public array $files = [],
        public ?array $package = null,
        public array $messages = [],
    ) {}
}
