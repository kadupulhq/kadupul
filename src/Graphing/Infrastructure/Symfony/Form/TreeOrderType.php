<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Moves a tree from the position the list showed, or sorts every tree by name. */
/** @extends AbstractType<array<string, mixed>> */
final class TreeOrderType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('sequence', HiddenType::class, ['required' => false]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'tree',
            'csrf_protection' => true,
            'csrf_token_id' => 'graph_tree_order',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'graph_tree_order';
    }
}
