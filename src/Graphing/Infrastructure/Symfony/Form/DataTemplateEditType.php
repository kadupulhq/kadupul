<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\DataTemplateEditorState;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Form for creating or editing a Data Template.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DataTemplateEditType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var DataTemplateEditorState $state */
        $state = $options['state'];
        $choices = $state->choices;
        $inUse = $state->inUse;

        $builder
            ->add('template_name', TextType::class, [
                'label' => 'Name',
                'help' => 'The name given to this data template.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => DataTemplateSelection::NAME_LENGTH, 'size' => 60],
            ])
            ->add('t_name', CheckboxType::class, [
                'label' => 'Use Per-Data Source Value (Ignore this Value)',
                'required' => false,
            ])
            ->add('name', TextType::class, [
                'label' => 'Name',
                'help' => 'Choose a title for this data source. It is suggested that you place |host_description| in this field.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 250, 'size' => 60],
            ])
            ->add('data_input_id', ChoiceType::class, [
                'label' => 'Data Input Method',
                'help' => 'The script or source used to gather data for this data source.',
                'choices' => self::flip($choices['data_inputs']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
                'disabled' => $inUse,
            ])
            ->add('t_data_source_profile_id', CheckboxType::class, [
                'label' => 'Use Per-Data Source Value (Ignore this Value)',
                'required' => false,
            ])
            ->add('data_source_profile_id', ChoiceType::class, [
                'label' => 'Data Source Profile',
                'help' => 'Select the Data Source Profile. The Data Source Profile controls polling interval, the data aggregation, and retention policy for the resulting Data Sources.',
                'choices' => self::flip($choices['profiles']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ])
            ->add('t_active', CheckboxType::class, [
                'label' => 'Use Per-Data Source Value (Ignore this Value)',
                'required' => false,
            ])
            ->add('active', CheckboxType::class, [
                'label' => 'Data Source Active',
                'help' => 'Whether Kadupul should gather data for this data source.',
                'required' => false,
            ])
            ->add('t_data_source_name', CheckboxType::class, [
                'label' => 'Use Per-Data Source Value (Ignore this Value)',
                'required' => false,
                'disabled' => $inUse,
            ])
            ->add('data_source_name', TextType::class, [
                'label' => 'Internal Data Source Name',
                'help' => 'Choose unique name to represent this piece of data inside of the RRD file.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'disabled' => $inUse,
                'attr' => ['maxlength' => 19, 'size' => 30],
            ])
            ->add('t_rrd_minimum', CheckboxType::class, [
                'label' => 'Use Per-Data Source Value (Ignore this Value)',
                'required' => false,
            ])
            ->add('rrd_minimum', TextType::class, [
                'label' => 'Minimum Value ("U" for No Minimum)',
                'help' => 'The minimum value of data that is allowed to be collected.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 20, 'size' => 30],
            ])
            ->add('t_rrd_maximum', CheckboxType::class, [
                'label' => 'Use Per-Data Source Value (Ignore this Value)',
                'required' => false,
            ])
            ->add('rrd_maximum', TextType::class, [
                'label' => 'Maximum Value ("U" for No Maximum)',
                'help' => 'The maximum value of data that is allowed to be collected.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 20, 'size' => 30],
            ])
            ->add('t_data_source_type_id', CheckboxType::class, [
                'label' => 'Use Per-Data Source Value (Ignore this Value)',
                'required' => false,
                'disabled' => $inUse,
            ])
            ->add('data_source_type_id', ChoiceType::class, [
                'label' => 'Data Source Type',
                'help' => 'How data is represented in the RRA.',
                'choices' => self::flip($choices['source_types']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
                'disabled' => $inUse,
            ]);

        if ($state->hasOutputFieldSelector) {
            $builder
                ->add('t_data_input_field_id', CheckboxType::class, [
                    'label' => 'Use Per-Data Source Value (Ignore this Value)',
                    'required' => false,
                ])
                ->add('data_input_field_id', ChoiceType::class, [
                    'label' => 'Output Field',
                    'help' => 'When data is gathered from the Data Input Method, which of the fields will populate this RRD?',
                    'choices' => self::flip($choices['output_fields']),
                    'choice_translation_domain' => false,
                    'required' => false,
                    'placeholder' => false,
                ]);
        }

        foreach ($state->customFields as $customField) {
            $key = $customField['data_name'];
            $builder->add('t_custom_' . $key, CheckboxType::class, [
                'label' => 'Use Per-Data Source Value (Ignore this Value)',
                'required' => false,
                'disabled' => $customField['disabled'],
                'attr' => $customField['disabled'] ? [] : ['data-custom-override' => '1'],
            ]);
            if ($customField['secret']) {
                $builder->add('custom_' . $key, PasswordType::class, [
                    'label' => $customField['name'],
                    'label_translation_parameters' => [],
                    'translation_domain' => false,
                    'help' => $customField['help'],
                    'required' => false,
                    'always_empty' => true,
                    'empty_data' => '',
                    'disabled' => $customField['disabled'],
                    'attr' => ['autocomplete' => 'new-password', 'size' => 30],
                ]);
                $builder->add('clear_custom_' . $key, CheckboxType::class, [
                    'label' => 'Clear stored value',
                    'required' => false,
                    'disabled' => $customField['disabled'],
                ]);
            } else {
                $builder->add('custom_' . $key, TextType::class, [
                    'label' => $customField['name'],
                    'translation_domain' => false,
                    'help' => $customField['help'],
                    'required' => false,
                    'trim' => false,
                    'empty_data' => '',
                    'disabled' => $customField['disabled'],
                    'attr' => ['maxlength' => 1024, 'size' => 30],
                ]);
            }
        }

        $builder
            ->add('data_template_data_id', HiddenType::class, ['required' => false])
            ->add('data_template_rrd_id', HiddenType::class, ['required' => false])
            ->add('revision', HiddenType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'data_template',
            'csrf_protection' => true,
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
        $resolver->setRequired(['state', 'csrf_token_id']);
        $resolver->setAllowedTypes('state', DataTemplateEditorState::class);
    }

    public function getBlockPrefix(): string
    {
        return 'data_template_edit';
    }

    /**
     * @param array<int|string, string> $map
     * @return array<string, string>
     */
    private static function flip(array $map): array
    {
        $counts = array_count_values($map);
        $choices = [];
        foreach ($map as $value => $label) {
            $key = ($counts[$label] ?? 0) > 1 ? sprintf('%s (#%s)', $label, $value) : $label;
            $choices[$key] = (string) $value;
        }

        return $choices;
    }
}
