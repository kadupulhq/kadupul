<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\GraphDefinition\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The confirmation form for deleting or duplicating CDEFs; the "duplicate" option adds the title format field.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class CdefActionType extends AbstractType
{
    /** Adds the hidden selection and revisions, and the title format when duplicating. */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('selection', HiddenType::class)->add('revisions', HiddenType::class);
        // Only duplication has a title; a delete form must not render a stray input.
        if ($options['duplicate'] === true) {
            $builder->add('title_format', TextType::class, ['label' => 'Title Format', 'required' => false, 'trim' => false, 'empty_data' => '', 'attr' => ['maxlength' => 255, 'size' => 30]]);
        }
    }

    /** Turns on CSRF protection and refuses extra fields. */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'cdef',
            'csrf_protection' => true,
            'csrf_token_id' => 'graph_cdef_action',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'duplicate' => false,
        ]);
        $resolver->setAllowedTypes('duplicate', 'bool');
    }

    /** The form's field name prefix. */
    public function getBlockPrefix(): string
    {
        return 'cdef_action';
    }
}
