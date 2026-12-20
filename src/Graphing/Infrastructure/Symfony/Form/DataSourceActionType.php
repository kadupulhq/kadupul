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
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class DataSourceActionType extends AbstractType
{
    public const array OPERATIONS = ['delete', 'change-device', 'enable', 'disable', 'reapply-names'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $operation = $options['operation'];
        /** @var array<int, string> $devices */
        $devices = $options['devices'];
        /** @var array<int, string> $deleteModes */
        $deleteModes = $options['delete_modes'];

        $builder
            ->add('selection', HiddenType::class, ['required' => false])
            ->add('revisions', HiddenType::class, ['required' => false]);

        if ($operation === 'delete' && count($deleteModes) > 1) {
            $choices = [];
            foreach ($deleteModes as $mode => $label) {
                $choices[$label] = $mode;
            }
            $builder->add('delete_type', ChoiceType::class, [
                'label' => 'Dependent Graphs',
                'choices' => $choices,
                'choice_translation_domain' => false,
                'expanded' => true,
                'multiple' => false,
                'placeholder' => false,
            ]);
        } elseif ($operation === 'change-device') {
            $counts = array_count_values($devices);
            $choices = [];
            foreach ($devices as $id => $name) {
                $label = $name === '' ? sprintf('#%d', $id) : $name;
                $key = ($counts[$name] ?? 0) > 1 ? sprintf('%s (#%d)', $label, $id) : $label;
                $choices[$key] = $id;
            }
            $builder->add('host_id', ChoiceType::class, [
                'label' => 'New Device',
                'choices' => $choices,
                'choice_translation_domain' => false,
                'placeholder' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'data_source',
            'csrf_protection' => true,
            'csrf_token_id' => 'data_source_action',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'devices' => [],
            'delete_modes' => [],
        ]);
        $resolver->setRequired(['operation']);
        $resolver->setAllowedValues('operation', self::OPERATIONS);
        $resolver->setAllowedTypes('devices', 'array');
        $resolver->setAllowedTypes('delete_modes', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'data_source_action';
    }
}
