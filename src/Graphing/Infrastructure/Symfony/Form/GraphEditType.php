<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\GraphEditorState;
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
final class GraphEditType extends AbstractType
{
    private const array GRAPH_LABELS = [
        'title' => 'Title',
        'vertical_label' => 'Vertical Label',
        'image_format_id' => 'Image Format',
        'height' => 'Height',
        'width' => 'Width',
        'slope_mode' => 'Slope Mode',
        'auto_scale' => 'Auto Scale',
        'auto_scale_opts' => 'Auto Scale Options',
        'auto_scale_log' => 'Logarithmic Scaling',
        'scale_log_units' => 'Logarithmic SI Units',
        'auto_scale_rigid' => 'Rigid Boundaries Mode',
        'auto_padding' => 'Auto Padding',
        'base_value' => 'Base Value',
        'unit_value' => 'Unit Grid Value',
        'unit_exponent_value' => 'Unit Exponent Value',
        'upper_limit' => 'Upper Limit',
        'lower_limit' => 'Lower Limit',
        'alt_y_grid' => 'Alternative Y Grid',
        'right_axis' => 'Right Axis',
        'right_axis_label' => 'Right Axis Label',
        'right_axis_format' => 'Right Axis Format',
        'right_axis_formatter' => 'Right Axis Formatter',
        'left_axis_formatter' => 'Left Axis Formatter',
        'no_gridfit' => 'Disable Grid Fit',
        'unit_length' => 'Unit Length',
        'tab_width' => 'Tab Width',
        'dynamic_labels' => 'Dynamic Labels',
        'force_rules_legend' => 'Force Rules Legend',
        'legend_position' => 'Legend Position',
        'legend_direction' => 'Legend Direction',
    ];

    private const array CHECKBOX_FIELDS = [
        'slope_mode', 'auto_scale', 'auto_scale_log', 'scale_log_units',
        'auto_scale_rigid', 'auto_padding', 'alt_y_grid', 'no_gridfit',
        'dynamic_labels', 'force_rules_legend',
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var GraphEditorState $state */
        $state = $options['state'];

        if ($state->canChangeTemplate) {
            $builder->add('template_spec', ChoiceType::class, [
                'label' => 'Selected Graph Template',
                'choices' => self::strChoices($state->templates),
                'choice_translation_domain' => false,
                'placeholder' => false,
                'disabled' => $state->locked,
            ]);
        }
        if ($state->canChangeDevice) {
            $builder->add('host_id', ChoiceType::class, [
                'label' => 'Device',
                'choices' => self::intChoices($state->devices),
                'choice_translation_domain' => false,
                'placeholder' => false,
                'disabled' => $state->locked,
            ]);
        }

        $builder->add('revision', HiddenType::class, ['required' => false]);

        foreach ($state->editableGraphFields as $field => $editable) {
            if (!$editable) {
                continue;
            }
            $label = self::GRAPH_LABELS[$field] ?? $field;
            if (in_array($field, self::CHECKBOX_FIELDS, true)) {
                $builder->add('g_' . $field, CheckboxType::class, [
                    'label' => $label,
                    'required' => false,
                    'disabled' => $state->locked,
                ]);
            } elseif ($field === 'image_format_id') {
                $builder->add('g_image_format_id', ChoiceType::class, [
                    'label' => $label,
                    'choices' => self::intChoices($state->imageFormats),
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                    'disabled' => $state->locked,
                ]);
            } elseif ($field === 'auto_scale_opts') {
                $builder->add('g_auto_scale_opts', ChoiceType::class, [
                    'label' => $label,
                    'choices' => [
                        '--alt-autoscale-max' => '1',
                        '--alt-autoscale' => '2',
                        '--alt-autoscale-min' => '4',
                        '--alt-autoscale (ignoring limits)' => '3',
                    ],
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                    'disabled' => $state->locked,
                ]);
            } elseif ($field === 'legend_position') {
                $builder->add('g_legend_position', ChoiceType::class, [
                    'label' => $label,
                    'choices' => [
                        'Default' => '',
                        'North' => 'north',
                        'South' => 'south',
                        'West' => 'west',
                        'East' => 'east',
                    ],
                    'choice_translation_domain' => false,
                    'required' => false,
                    'empty_data' => '',
                    'placeholder' => false,
                    'disabled' => $state->locked,
                ]);
            } elseif ($field === 'legend_direction') {
                $builder->add('g_legend_direction', ChoiceType::class, [
                    'label' => $label,
                    'choices' => [
                        'Default' => '',
                        'Top Down' => 'topdown',
                        'Bottom Up' => 'bottomup',
                    ],
                    'choice_translation_domain' => false,
                    'required' => false,
                    'empty_data' => '',
                    'placeholder' => false,
                    'disabled' => $state->locked,
                ]);
            } else {
                $builder->add('g_' . $field, TextType::class, [
                    'label' => $label,
                    'required' => in_array($field, ['title', 'height', 'width', 'base_value'], true),
                    'trim' => false,
                    'empty_data' => '',
                    'disabled' => $state->locked,
                    'attr' => ['maxlength' => GraphEditorState::maxLengthForColumn($field)],
                ]);
            }
        }

        foreach ($state->inputFields as $inf) {
            $key = 'inp_' . $inf['id'];
            if ($inf['kind'] === 'choice') {
                $builder->add($key, ChoiceType::class, [
                    'label' => $inf['name'],
                    'translation_domain' => false,
                    'choices' => self::strChoices($inf['choices']),
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                    'disabled' => $state->locked,
                ]);
            } elseif ($inf['kind'] === 'checkbox') {
                $builder->add($key, CheckboxType::class, [
                    'label' => $inf['name'],
                    'translation_domain' => false,
                    'required' => false,
                    'disabled' => $state->locked,
                ]);
            } else {
                $builder->add($key, TextType::class, [
                    'label' => $inf['name'],
                    'translation_domain' => false,
                    'required' => false,
                    'trim' => false,
                    'empty_data' => '',
                    'disabled' => $state->locked,
                    'attr' => ['maxlength' => GraphEditorState::maxLengthForColumn($inf['column_name'])],
                ]);
            }
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'graph',
            'csrf_protection' => true,
            'csrf_token_id' => 'graph_edit',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
        $resolver->setRequired(['state']);
        $resolver->setAllowedTypes('state', GraphEditorState::class);
    }

    public function getBlockPrefix(): string
    {
        return 'graph_edit';
    }

    /**
     * @param array<string, string> $items
     * @return array<string, string>
     */
    private static function strChoices(array $items): array
    {
        $counts = array_count_values($items);
        $choices = [];
        foreach ($items as $id => $name) {
            $label = $name === '' ? sprintf('#%s', $id) : $name;
            $key = ($counts[$name] ?? 0) > 1 ? sprintf('%s (#%s)', $label, $id) : $label;
            $choices[$key] = $id;
        }

        return $choices;
    }

    /**
     * @param array<int, string> $items
     * @return array<string, int>
     */
    private static function intChoices(array $items): array
    {
        $counts = array_count_values($items);
        $choices = [];
        foreach ($items as $id => $name) {
            $label = $name === '' ? sprintf('#%d', $id) : $name;
            $key = ($counts[$name] ?? 0) > 1 ? sprintf('%s (#%d)', $label, $id) : $label;
            $choices[$key] = $id;
        }

        return $choices;
    }
}
