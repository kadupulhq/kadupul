<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Symfony\Form;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * ChoiceType options keyed by value, so two records with the same name stay
 * separate choices. Fixed labels are translated; record names are not.
 */
final class LabelledChoices
{
    /**
     * @param mixed $names value => record name, shown as stored; the form option is untyped
     * @param mixed $fixed value => message in the reporting domain
     * @return array{choices: list<int|string>, choice_value: \Closure(int|string|null): string, choice_label: \Closure(int|string): (string|TranslatableMessage), choice_translation_domain: false}
     */
    public static function options(mixed $names, mixed $fixed = []): array
    {
        $labels = [];
        foreach (is_array($fixed) ? $fixed : [] as $value => $message) {
            if (is_string($message)) {
                $labels[$value] = new TranslatableMessage($message, [], 'reporting');
            }
        }
        foreach (is_array($names) ? $names : [] as $value => $name) {
            if (is_string($name)) {
                $labels[$value] ??= $name;
            }
        }
        return [
            'choices' => array_keys($labels),
            'choice_value' => static fn(int|string|null $value): string => (string) $value,
            'choice_label' => static fn(int|string $value): string|TranslatableMessage => $labels[$value] ?? (string) $value,
            'choice_translation_domain' => false,
        ];
    }

    /**
     * @param list<int> $values
     * @return array{choices: list<int|string>, choice_value: \Closure(int|string|null): string, choice_label: \Closure(int|string): (string|TranslatableMessage), choice_translation_domain: false}
     */
    public static function numbers(array $values): array
    {
        return self::options(array_combine($values, array_map(static fn(int $value): string => (string) $value, $values)));
    }
}
