<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Contract;

/** What a data query worker answered: its result, and the fields that result lists. */
final readonly class DataQueryAnswer
{
    /**
     * @param array<mixed> $result
     * @param array<mixed> $fields
     */
    public function __construct(public array $result, private array $fields) {}

    /**
     * @return array<string, string> field name => label
     * @throws \RuntimeException when a label is not text
     */
    public function labels(): array
    {
        $labels = [];
        foreach ($this->fields as $name => $label) {
            if (!is_string($label)) {
                throw new \RuntimeException(DataQueryWorker::UNREADABLE);
            }
            $labels[(string) $name] = $label;
        }

        return $labels;
    }
}
