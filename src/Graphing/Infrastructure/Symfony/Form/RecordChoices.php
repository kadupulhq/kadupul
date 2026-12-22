<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

/**
 * ChoiceType wants label => value, so records that share a name would drop out of the
 * list: each of those carries its identifier, as does a record without a name.
 */
final class RecordChoices
{
    /**
     * @template TKey of array-key
     * @param array<TKey, string> $names value => name
     * @return array<string, TKey> label => value
     */
    public static function labelled(array $names): array
    {
        $counts = array_count_values($names);
        $choices = [];
        foreach ($names as $id => $name) {
            $label = $name === '' ? sprintf('#%s', $id) : $name;
            $choices[($counts[$name] ?? 0) > 1 ? sprintf('%s (#%s)', $label, $id) : $label] = $id;
        }

        return $choices;
    }
}
