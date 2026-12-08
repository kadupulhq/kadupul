<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\AggregateTemplateField;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The graph configuration overrides: one row per field the worker offers. The
 * page keeps no list of fields; it renders whatever the worker defines.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class AggregateTemplateParametersType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<AggregateTemplateField> $fields */
        $fields = $options['fields'];
        foreach ($fields as $field) {
            $builder->add($field->name, AggregateTemplateParameterType::class, ['field' => $field, 'label' => false]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['translation_domain' => 'aggregate_template', 'fields' => []]);
        $resolver->setAllowedTypes('fields', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'aggregate_template_parameters';
    }
}
