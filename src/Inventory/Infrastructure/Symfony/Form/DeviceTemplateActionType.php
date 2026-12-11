<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Form;

use Kadupul\Inventory\Domain\DeviceTemplateSelection;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Confirms Delete, Duplicate or Sync Devices on selected device templates; only
 * Duplicate names anything, so only its form carries the title format.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DeviceTemplateActionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('selection', HiddenType::class)->add('revisions', HiddenType::class);
        if ($options['duplicate'] === true) {
            $builder->add('title_format', TextType::class, [
                'label' => 'Title Format',
                'help' => 'Every <template_title> is replaced by the name of the Device Template being copied.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => DeviceTemplateSelection::TITLE_FORMAT_LENGTH, 'size' => 30],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'device_template',
            'csrf_protection' => true,
            'csrf_token_id' => 'device_template_action',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'duplicate' => false,
        ]);
        $resolver->setAllowedTypes('duplicate', 'bool');
    }

    public function getBlockPrefix(): string
    {
        return 'device_template_action';
    }
}
