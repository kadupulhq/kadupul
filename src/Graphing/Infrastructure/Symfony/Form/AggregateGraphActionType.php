<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class AggregateGraphActionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $operation = $options['operation'];
        $builder
            ->add('selection', HiddenType::class, ['required' => false])
            ->add('revisions', HiddenType::class, ['required' => false]);

        if ($operation === 'migrate-template' && $options['template_choices'] !== []) {
            $builder->add('aggregate_template_id', ChoiceType::class, [
                'label' => 'Aggregate Template',
                'choices' => $options['template_choices'],
                'placeholder' => false,
                'required' => true,
            ]);
        } elseif ($operation === 'combine') {
            $builder->add('aggregate_name', TextType::class, [
                'label' => 'Aggregate Name',
                'trim' => false,
                'empty_data' => '',
                'required' => true,
                'attr' => ['maxlength' => 128, 'size' => 40],
            ]);
        } elseif ($operation === 'add-to-report' && $options['report_choices'] !== []) {
            $builder
                ->add('report_id', ChoiceType::class, [
                    'label' => 'Report Name',
                    'choices' => $options['report_choices'],
                    'placeholder' => false,
                    'required' => true,
                ])
                ->add('timespan', ChoiceType::class, [
                    'label' => 'Timespan',
                    'choices' => $options['timespan_choices'],
                    'placeholder' => false,
                    'required' => true,
                ])
                ->add('align', ChoiceType::class, [
                    'label' => 'Align',
                    'choices' => $options['align_choices'],
                    'placeholder' => false,
                    'required' => true,
                ]);
        } elseif ($operation === 'place-on-tree' && $options['tree_choices'] !== []) {
            $builder
                ->add('tree_id', ChoiceType::class, [
                    'label' => 'Destination Tree',
                    'choices' => $options['tree_choices'],
                    'placeholder' => false,
                    'required' => true,
                ])
                ->add('tree_item_id', ChoiceType::class, [
                    'label' => 'Destination Branch',
                    'choices' => $options['branch_choices'],
                    'placeholder' => false,
                    'required' => true,
                ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'aggregate_graph',
            'csrf_protection' => true,
            'csrf_token_id' => 'aggregate_graph_action',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'operation' => 'delete',
            'template_choices' => [],
            'report_choices' => [],
            'timespan_choices' => [],
            'align_choices' => [],
            'tree_choices' => [],
            'branch_choices' => [],
        ]);
        $resolver->setAllowedTypes('operation', 'string');
        $resolver->setAllowedTypes('template_choices', 'array');
        $resolver->setAllowedTypes('report_choices', 'array');
        $resolver->setAllowedTypes('timespan_choices', 'array');
        $resolver->setAllowedTypes('align_choices', 'array');
        $resolver->setAllowedTypes('tree_choices', 'array');
        $resolver->setAllowedTypes('branch_choices', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'aggregate_graph_action';
    }
}
