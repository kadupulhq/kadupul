<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\DataQuery;

/** A validated save of an association: its name, graph template and data source mappings. */
final readonly class DataQueryGraphChange
{
    /** snmp_query_graph.name is a varchar(100). */
    public const int NAME_LENGTH = 100;

    public string $name;

    /** @param list<DataQueryMapping> $mappings */
    public function __construct(string $name, public int $graphTemplateId, public array $mappings)
    {
        if (!mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            throw new \InvalidArgumentException('Enter a name of 1 to 100 characters.');
        }
        $name = trim($name);
        // form_input_validate() refused an empty name.
        if ($name === '' || mb_strlen($name, 'UTF-8') > self::NAME_LENGTH) {
            throw new \InvalidArgumentException('Enter a name of 1 to 100 characters.');
        }
        if ($graphTemplateId < 1 || $graphTemplateId > DataQueryRecord::MAX_ID) {
            throw new \InvalidArgumentException('Choose a Graph Template.');
        }
        $this->name = $name;
    }
}
