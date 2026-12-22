<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;

/** What a Graph or Data Source bulk confirmation posts back, and the choice a delete offers. */
final class BulkActionFields
{
    /** @param FormBuilderInterface<array<string, mixed>|null> $builder */
    public static function selection(FormBuilderInterface $builder): void
    {
        $builder
            ->add('selection', HiddenType::class, ['required' => false])
            ->add('revisions', HiddenType::class, ['required' => false]);
    }

    /**
     * @param FormBuilderInterface<array<string, mixed>|null> $builder
     * @param array<int, string> $modes mode => what it does with the dependents
     */
    public static function deleteMode(FormBuilderInterface $builder, string $label, array $modes): void
    {
        $choices = [];
        foreach ($modes as $mode => $description) {
            $choices[$description] = $mode;
        }
        $builder->add('delete_type', ChoiceType::class, [
            'label' => $label,
            'choices' => $choices,
            'choice_translation_domain' => false,
            'expanded' => true,
            'multiple' => false,
            'placeholder' => false,
        ]);
    }
}
