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
 * Form carrying the template revision for adding or removing a Data Source Item tab.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DataTemplateRrdActionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('revision', HiddenType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'data_template',
            'csrf_protection' => true,
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
        $resolver->setRequired(['csrf_token_id']);
    }

    public function getBlockPrefix(): string
    {
        return 'data_template_rrd_action';
    }
}
