<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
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

        BulkActionFields::selection($builder);

        if ($operation === 'delete' && count($deleteModes) > 1) {
            BulkActionFields::deleteMode($builder, 'Dependent Graphs', $deleteModes);
        } elseif ($operation === 'change-device') {
            $builder->add('host_id', ChoiceType::class, [
                'label' => 'New Device',
                'choices' => RecordChoices::labelled($devices),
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
