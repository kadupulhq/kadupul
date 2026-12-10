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

/**
 * A CSRF-protected POST that changes one association or suggested value.
 * Deleting an association carries its revision; moving or deleting a
 * suggested value names it in the URL and carries only the token.
 *
 * @extends AbstractType<array{revision?: string}>
 */
final class DataQueryConfirmationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['revision'] === true) {
            $builder->add('revision', HiddenType::class);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'data_query',
            'csrf_protection' => true,
            'csrf_token_id' => 'data_query_graph_change',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'revision' => false,
        ]);
        $resolver->setAllowedTypes('revision', 'bool');
    }

    public function getBlockPrefix(): string
    {
        return 'data_query_change';
    }
}
