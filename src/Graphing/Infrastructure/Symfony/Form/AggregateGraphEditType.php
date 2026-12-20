<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\AggregateGraphEdit;
use Kadupul\Graphing\Domain\AggregateGraphEditorState;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class AggregateGraphEditType extends AbstractType
{
    private const array SETTINGS = [
        'graph_type' => ['Graph Type', 'Select how the aggregated items are drawn on the graph.'],
        'total' => ['Totaling', 'Select whether totaling lines are included on the graph.'],
        'total_type' => ['Total Type', 'Select which totaling method is applied.'],
        'order_type' => ['Reorder Type', 'Select how member graph items are ordered.'],
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var AggregateGraphEditorState $state */
        $state = $options['state'];
        $text = ['trim' => false, 'empty_data' => '', 'required' => false];

        $builder->add('title_format', TextType::class, [
            'label' => 'Graph Title',
            'attr' => ['maxlength' => AggregateGraphEdit::TITLE_LENGTH, 'size' => 60],
        ] + $text);

        if ($state->aggregateTemplateId > 0) {
            $builder->add('template_propagation', CheckboxType::class, [
                'label' => 'Template Propagation',
                'help' => 'Keep this Aggregate Graph synchronized with its Aggregate Template. Untick to detach and customize settings.',
                'required' => false,
            ]);
        }

        $builder
            ->add('gprint_prefix', TextType::class, [
                'label' => 'Prefix',
                'attr' => ['maxlength' => AggregateGraphEdit::PREFIX_LENGTH, 'size' => 60],
            ] + $text)
            ->add('gprint_format', CheckboxType::class, [
                'label' => 'Include Prefix Text',
                'required' => false,
            ]);

        foreach (self::SETTINGS as $name => [$label, $help]) {
            $choices = array_column($state->choices[$name] ?? [], 'value', 'label');
            $current = (string) $state->setting($name);
            if (!in_array($current, $choices, true)) {
                $choices[$current] = $current;
            }
            $builder->add($name, ChoiceType::class, [
                'label' => $label,
                'help' => $help,
                'choices' => $choices,
                'placeholder' => false,
                'required' => true,
            ]);
            if ($name === 'total_type') {
                $builder->add('total_prefix', TextType::class, [
                    'label' => 'Prefix for GPRINT Totals',
                    'attr' => ['maxlength' => AggregateGraphEdit::PREFIX_LENGTH, 'size' => 60],
                ] + $text);
            }
        }

        $builder
            ->add('parameters', GraphParametersType::class, ['fields' => $state->fields, 'label' => false])
            ->add('items', AggregateTemplateItemsType::class, [
                'items' => $state->items,
                'color_templates' => $state->colorTemplates,
                'label' => false,
            ])
            ->add('revision', HiddenType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'aggregate_graph',
            'csrf_protection' => true,
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
        $resolver->setRequired(['state', 'csrf_token_id']);
        $resolver->setAllowedTypes('state', AggregateGraphEditorState::class);
    }

    public function getBlockPrefix(): string
    {
        return 'aggregate_graph_edit';
    }
}
