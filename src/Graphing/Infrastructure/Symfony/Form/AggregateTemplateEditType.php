<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\AggregateTemplateEdit;
use Kadupul\Graphing\Domain\AggregateTemplateEditorState;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The editor of an aggregate template: its settings, the graph configuration
 * overrides and the way each graph template item is aggregated. What it offers
 * comes from the worker's snapshot; the worker that saves checks it again.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class AggregateTemplateEditType extends AbstractType
{
    /** The label and help of each template setting, as the legacy form words them (its markup removed, as the worker does for the fields). */
    private const array SETTINGS = [
        'graph_type' => ['Graph Type', "Use this Option to create e.g. STACKed graphs.\nAREA/STACK: 1st graph keeps AREA/STACK items, others convert to STACK\nLINE1: all items convert to LINE1 items\nLINE2: all items convert to LINE2 items\nLINE3: all items convert to LINE3 items"],
        'total' => ['Totaling', 'Please check those Items that shall be totaled in the "Total" column, when selecting any totaling option here.'],
        'total_type' => ['Total Type', 'Which type of totaling shall be performed.'],
        'order_type' => ['Reorder Type', 'Reordering of Graphs.'],
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var AggregateTemplateEditorState $state the option is required and typed by configureOptions() */
        $state = $options['state'];
        $text = ['trim' => false, 'empty_data' => '', 'required' => false];
        $builder
            ->add('name', TextType::class, ['label' => 'Aggregate Template Name', 'help' => 'Please name this Aggregate Template.', 'attr' => ['maxlength' => AggregateTemplateEdit::TEXT_LENGTH, 'size' => 60]] + $text)
            ->add('gprint_prefix', TextType::class, ['label' => 'Prefix', 'help' => 'A Prefix for all GPRINT lines to distinguish e.g. different hosts.  You may use both Host as well as Data Query replacement variables in this prefix.',
                'attr' => ['maxlength' => AggregateTemplateEdit::TEXT_LENGTH, 'size' => 60]] + $text)
            ->add('gprint_format', CheckboxType::class, ['label' => 'Include Prefix Text', 'help' => 'Include the source Graphs\' GPRINT Title Text with the Aggregate Graph(s).', 'required' => false]);
        foreach (self::SETTINGS as $name => [$label, $help]) {
            $choices = array_column($state->choices[$name] ?? [], 'value', 'label');
            // A value the stored template already holds stays selectable, as the worker accepts it.
            $current = (string) $state->setting($name);
            if (!in_array($current, $choices, true)) {
                $choices[$current] = $current;
            }
            $builder->add($name, ChoiceType::class, ['label' => $label, 'help' => $help, 'choices' => $choices, 'placeholder' => false, 'required' => true]);
            // The prefix of the totals sits between the settings the legacy form shows it with.
            if ($name === 'total_type') {
                $builder->add('total_prefix', TextType::class, ['label' => 'Prefix for GPRINT Totals', 'help' => 'A Prefix for all totaling GPRINT lines.',
                    'attr' => ['maxlength' => AggregateTemplateEdit::TEXT_LENGTH, 'size' => 60]] + $text);
            }
        }
        $builder
            ->add('parameters', AggregateTemplateParametersType::class, ['fields' => $state->fields, 'label' => false])
            ->add('items', AggregateTemplateItemsType::class, ['items' => $state->items, 'color_templates' => $state->colorTemplates, 'label' => false])
            ->add('revision', HiddenType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'aggregate_template',
            'csrf_protection' => true,
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
        $resolver->setRequired(['state', 'csrf_token_id']);
        $resolver->setAllowedTypes('state', AggregateTemplateEditorState::class);
    }

    public function getBlockPrefix(): string
    {
        return 'aggregate_template_edit';
    }
}
