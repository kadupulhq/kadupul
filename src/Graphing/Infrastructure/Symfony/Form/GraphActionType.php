<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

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
final class GraphActionType extends AbstractType
{
    public const array OPERATIONS = [
        'delete', 'change-template', 'change-device', 'reapply-names',
        'duplicate', 'convert-to-template', 'create-aggregate',
        'create-aggregate-from-template', 'apply-automation',
        'place-on-report', 'place-on-tree',
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $operation = $options['operation'];
        /** @var array<int, string> $deleteModes */
        $deleteModes = $options['delete_modes'];
        /** @var array<string, string> $templates */
        $templates = $options['templates'];
        /** @var array<int, string> $devices */
        $devices = $options['devices'];
        /** @var array<int, string> $aggregateTemplates */
        $aggregateTemplates = $options['aggregate_templates'];
        /** @var array<int, string> $reports */
        $reports = $options['reports'];
        /** @var array<int, string> $timespans */
        $timespans = $options['timespans'];
        /** @var array<int, string> $alignments */
        $alignments = $options['alignments'];
        /** @var array<int, string> $trees */
        $trees = $options['trees'];
        /** @var array<int, string> $branches */
        $branches = $options['branches'];

        $builder
            ->add('selection', HiddenType::class, ['required' => false])
            ->add('revisions', HiddenType::class, ['required' => false]);

        if ($operation === 'delete' && count($deleteModes) > 1) {
            $choices = [];
            foreach ($deleteModes as $mode => $label) {
                $choices[$label] = $mode;
            }
            $builder->add('delete_type', ChoiceType::class, [
                'label' => 'Referenced Data Sources',
                'choices' => $choices,
                'choice_translation_domain' => false,
                'expanded' => true,
                'multiple' => false,
                'placeholder' => false,
            ]);
        } elseif ($operation === 'change-template') {
            $builder->add('template_spec', ChoiceType::class, [
                'label' => 'New Graph Template',
                'choices' => RecordChoices::labelled($templates),
                'choice_translation_domain' => false,
                'placeholder' => false,
            ]);
        } elseif ($operation === 'change-device') {
            $builder->add('host_id', ChoiceType::class, [
                'label' => 'New Device',
                'choices' => RecordChoices::labelled($devices),
                'choice_translation_domain' => false,
                'placeholder' => false,
            ]);
        } elseif ($operation === 'duplicate' || $operation === 'convert-to-template') {
            $builder->add('title_format', TextType::class, [
                'label' => 'Title Format',
                'required' => true,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 255],
            ]);
        } elseif ($operation === 'create-aggregate') {
            $builder
                ->add('title_format', TextType::class, [
                    'label' => 'Graph Title',
                    'required' => true,
                    'trim' => false,
                    'empty_data' => '',
                    'attr' => ['maxlength' => 255],
                ])
                ->add('gprint_prefix', TextType::class, [
                    'label' => 'Prefix',
                    'required' => false,
                    'trim' => false,
                    'empty_data' => '',
                    'attr' => ['maxlength' => 255],
                ])
                ->add('gprint_format', CheckboxType::class, [
                    'label' => 'Include Prefix Text',
                    'required' => false,
                ])
                ->add('aggregate_graph_type', ChoiceType::class, [
                    'label' => 'Graph Type',
                    'choices' => [
                        'Keep Graph Types' => 0,
                        'Convert to AREA/STACK Graph' => 50,
                        'Convert to LINE1 Graph' => 4,
                        'Convert to LINE2 Graph' => 5,
                        'Convert to LINE3 Graph' => 6,
                        'Convert to LINE1/STACK Graph' => 51,
                        'Convert to LINE2/STACK Graph' => 52,
                        'Convert to LINE3/STACK Graph' => 53,
                    ],
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ])
                ->add('aggregate_total', ChoiceType::class, [
                    'label' => 'Totaling',
                    'choices' => [
                        'No Totals' => 1,
                        'Print All Legend Items' => 2,
                        'Print Totaling Legend Items Only' => 3,
                    ],
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ])
                ->add('aggregate_total_type', ChoiceType::class, [
                    'label' => 'Total Type',
                    'choices' => [
                        'Total Similar Data Sources' => 1,
                        'Total All Data Sources' => 2,
                    ],
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ])
                ->add('aggregate_total_prefix', TextType::class, [
                    'label' => 'Prefix for GPRINT Totals',
                    'required' => false,
                    'trim' => false,
                    'empty_data' => '',
                    'attr' => ['maxlength' => 255],
                ])
                ->add('aggregate_order_type', ChoiceType::class, [
                    'label' => 'Reorder Type',
                    'choices' => [
                        'No Reordering' => 1,
                        'Data Source, Graph' => 10,
                        'Graph, Data Source' => 20,
                        'Base Graph Order' => 30,
                    ],
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ]);
        } elseif ($operation === 'create-aggregate-from-template') {
            $builder
                ->add('title_format', TextType::class, [
                    'label' => 'Graph Title',
                    'required' => true,
                    'trim' => false,
                    'empty_data' => '',
                    'attr' => ['maxlength' => 255],
                ])
                ->add('aggregate_template_id', ChoiceType::class, [
                    'label' => 'Aggregate Template',
                    'choices' => RecordChoices::labelled($aggregateTemplates),
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ]);
        } elseif ($operation === 'place-on-report') {
            $builder
                ->add('report_id', ChoiceType::class, [
                    'label' => 'Report Name',
                    'choices' => RecordChoices::labelled($reports),
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ])
                ->add('timespan', ChoiceType::class, [
                    'label' => 'Timespan',
                    'choices' => RecordChoices::labelled($timespans),
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ])
                ->add('align', ChoiceType::class, [
                    'label' => 'Align',
                    'choices' => RecordChoices::labelled($alignments),
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ]);
        } elseif ($operation === 'place-on-tree') {
            $builder
                ->add('tree_id', ChoiceType::class, [
                    'label' => 'Destination Tree',
                    'choices' => RecordChoices::labelled($trees),
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ])
                ->add('tree_item_id', ChoiceType::class, [
                    'label' => 'Destination Branch',
                    'choices' => RecordChoices::labelled($branches),
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'graph',
            'csrf_protection' => true,
            'csrf_token_id' => 'graph_action',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'delete_modes' => [],
            'templates' => [],
            'devices' => [],
            'aggregate_templates' => [],
            'reports' => [],
            'timespans' => [],
            'alignments' => [],
            'trees' => [],
            'branches' => [],
        ]);
        $resolver->setRequired(['operation']);
        $resolver->setAllowedValues('operation', self::OPERATIONS);
        foreach (['delete_modes', 'templates', 'devices', 'aggregate_templates', 'reports', 'timespans', 'alignments', 'trees', 'branches'] as $opt) {
            $resolver->setAllowedTypes($opt, 'array');
        }
    }

    public function getBlockPrefix(): string
    {
        return 'graph_action';
    }
}
