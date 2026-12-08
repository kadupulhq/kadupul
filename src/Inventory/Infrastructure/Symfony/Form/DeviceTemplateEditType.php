<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Form;

use Kadupul\Inventory\Domain\DeviceTemplateSettings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The name and class of a host_templates.php device template. The worker that
 * saves checks the class against the installation's class list again.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DeviceTemplateEditType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $classes = [];
        foreach (is_array($options['classes']) ? $options['classes'] : [] as $key => $label) {
            if (is_string($label)) {
                $classes[(string) $key] = $label;
            }
        }
        $builder
            ->add('name', TextType::class, ['label' => 'Name', 'help' => 'A useful name for this device template.', 'required' => false,
                'trim' => false, 'empty_data' => '', 'attr' => ['maxlength' => DeviceTemplateSettings::NAME_LENGTH, 'size' => 80]])
            // The label is the installation's own class label; one without a catalog entry is shown as it is.
            ->add('class', ChoiceType::class, ['label' => 'Class', 'help' => 'A suitable Class for the Device Template.',
                'choices' => array_flip($classes), 'choice_translation_domain' => 'device_template', 'placeholder' => 'Choose a class', 'required' => false])
            ->add('revision', HiddenType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'device_template',
            'csrf_protection' => true,
            'csrf_token_id' => 'device_template_edit',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'classes' => [],
        ]);
        $resolver->setAllowedTypes('classes', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'device_template';
    }
}
