<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\DataQuery\DataQueryRecord;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Confirms deleting or duplicating the Data Queries selected on the list; duplication adds the name format.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DataQueryActionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('selection', HiddenType::class)->add('revisions', HiddenType::class);
        if ($options['duplicate'] === true) {
            $builder->add('name_format', TextType::class, [
                'label' => 'Name Format:',
                'help' => 'Every <dataquery_name> is replaced by the name of the Data Query being copied.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => DataQueryRecord::NAME_FORMAT_LENGTH, 'size' => 30],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'data_query',
            'csrf_protection' => true,
            'csrf_token_id' => 'data_query_action',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'duplicate' => false,
        ]);
        $resolver->setAllowedTypes('duplicate', 'bool');
    }

    public function getBlockPrefix(): string
    {
        return 'data_query_action';
    }
}
