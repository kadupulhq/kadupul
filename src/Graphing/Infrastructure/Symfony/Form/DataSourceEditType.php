<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\DataSourceEditorState;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class DataSourceEditType extends AbstractType
{
    private const array SOURCE_LABELS = [
        'name' => 'Name',
        'data_source_path' => 'Data Source Path',
        'data_input_id' => 'Data Input Method',
        'data_source_profile_id' => 'Data Source Profile',
        'rrd_step' => 'Step',
        'active' => 'Data Source Active',
    ];

    private const array RRD_LABELS = [
        'data_source_name' => 'Internal Data Source Name',
        'rrd_minimum' => 'Minimum Value ("U" for No Minimum)',
        'rrd_maximum' => 'Maximum Value ("U" for No Maximum)',
        'data_source_type_id' => 'Data Source Type',
        'rrd_heartbeat' => 'Heartbeat',
        'data_input_field_id' => 'Output Field',
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var DataSourceEditorState $state */
        $state = $options['state'];

        $builder
            ->add('data_template_id', ChoiceType::class, [
                'label' => 'Selected Data Template',
                'choices' => self::choices($state->templates),
                'choice_translation_domain' => false,
                'placeholder' => false,
            ])
            ->add('host_id', ChoiceType::class, [
                'label' => 'Device',
                'choices' => self::choices($state->devices),
                'choice_translation_domain' => false,
                'placeholder' => false,
            ])
            ->add('revision', HiddenType::class, ['required' => false]);

        foreach ($state->editableSourceFields as $field => $editable) {
            if (!$editable) {
                continue;
            }
            $label = self::SOURCE_LABELS[$field] ?? $field;
            if ($field === 'active') {
                $builder->add('ds_active', CheckboxType::class, [
                    'label' => $label,
                    'required' => false,
                ]);
            } elseif ($field === 'data_input_id') {
                $builder->add('ds_data_input_id', ChoiceType::class, [
                    'label' => $label,
                    'choices' => self::choices($state->dataInputs),
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ]);
            } elseif ($field === 'data_source_profile_id') {
                $builder->add('ds_data_source_profile_id', ChoiceType::class, [
                    'label' => $label,
                    'choices' => self::choices($state->profiles),
                    'choice_translation_domain' => false,
                    'placeholder' => false,
                ]);
            } else {
                $maxLength = match ($field) {
                    'name' => 250,
                    'rrd_step' => 7,
                    default => 255,
                };
                $builder->add('ds_' . $field, TextType::class, [
                    'label' => $label,
                    'required' => $field === 'name' || $field === 'rrd_step',
                    'trim' => false,
                    'empty_data' => '',
                    'attr' => ['maxlength' => $maxLength],
                ]);
            }
        }

        foreach ($state->visibleRrdItems() as $item) {
            $prefix = 'rrd_' . $item['id'] . '_';
            foreach ($item['editable'] as $field => $editable) {
                if (!$editable) {
                    continue;
                }
                $label = self::RRD_LABELS[$field] ?? $field;
                if ($field === 'data_source_type_id') {
                    $builder->add($prefix . $field, ChoiceType::class, [
                        'label' => $label,
                        'choices' => self::choices($state->dataSourceTypes),
                        'choice_translation_domain' => false,
                        'placeholder' => false,
                    ]);
                } elseif ($field === 'data_input_field_id') {
                    $builder->add($prefix . $field, ChoiceType::class, [
                        'label' => $label,
                        'choices' => self::choices($state->outputFields),
                        'choice_translation_domain' => false,
                        'placeholder' => false,
                        'required' => false,
                    ]);
                } else {
                    $rrdMaxLength = match ($field) {
                        'data_source_name' => 19,
                        'rrd_heartbeat' => 7,
                        default => 20,
                    };
                    $builder->add($prefix . $field, TextType::class, [
                        'label' => $label,
                        'required' => true,
                        'trim' => false,
                        'empty_data' => '',
                        'attr' => ['maxlength' => $rrdMaxLength],
                    ]);
                }
            }
        }

        foreach ($state->customFields as $cf) {
            if (!$cf['editable']) {
                continue;
            }
            if ($cf['secret']) {
                $builder->add('custom_' . $cf['id'], PasswordType::class, [
                    'label' => $cf['name'],
                    'label_translation_parameters' => [],
                    'translation_domain' => false,
                    'required' => !$cf['allow_nulls'] && !$cf['has_stored_value'],
                    'always_empty' => true,
                    'trim' => false,
                    'empty_data' => '',
                    'attr' => ['autocomplete' => 'new-password'],
                ]);
            } else {
                $builder->add('custom_' . $cf['id'], TextType::class, [
                    'label' => $cf['name'],
                    'translation_domain' => false,
                    'required' => !$cf['allow_nulls'],
                    'trim' => false,
                    'empty_data' => '',
                ]);
            }
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'data_source',
            'csrf_protection' => true,
            'csrf_token_id' => 'data_source_edit',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
        $resolver->setRequired(['state']);
        $resolver->setAllowedTypes('state', DataSourceEditorState::class);
    }

    public function getBlockPrefix(): string
    {
        return 'data_source_edit';
    }

    /**
     * @param array<int, string> $items
     * @return array<string, int>
     */
    private static function choices(array $items): array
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
