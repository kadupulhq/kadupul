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

/** Confirms a bulk action against the trees the confirmation listed. */
/** @extends AbstractType<array<string, mixed>> */
final class TreeActionType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('selection', HiddenType::class, ['required' => false])->add('revisions', HiddenType::class, ['required' => false]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'tree',
            'csrf_protection' => true,
            'csrf_token_id' => 'graph_tree_action',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'graph_tree_action';
    }
}
