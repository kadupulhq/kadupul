<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\GraphParameterField;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The graph configuration fields: one row per field the worker offers. The
 * page keeps no list of fields; it renders whatever the worker defines. The
 * aggregate template editor and the graph template editor share it, each in
 * its own translation domain.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class GraphParametersType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<GraphParameterField> $fields */
        $fields = $options['fields'];
        foreach ($fields as $field) {
            $builder->add($field->name, GraphParameterType::class, ['field' => $field, 'label' => false, 'inherit' => $options['inherit'], 'override_label' => $options['override_label']]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['fields' => [], 'inherit' => true, 'override_label' => 'Override this Value']);
        $resolver->setAllowedTypes('fields', 'array');
        $resolver->setAllowedTypes('inherit', 'bool');
        $resolver->setAllowedTypes('override_label', 'string');
    }

    public function getBlockPrefix(): string
    {
        return 'graph_parameters';
    }
}
