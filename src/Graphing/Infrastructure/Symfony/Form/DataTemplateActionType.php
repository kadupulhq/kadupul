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
 * Bulk confirmation form for Delete, Duplicate, or Change Profile on Data Templates.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DataTemplateActionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $operation = $options['operation'];
        /** @var array<int|string, string> $profiles */
        $profiles = $options['profiles'];

        $builder
            ->add('selection', HiddenType::class, ['required' => false])
            ->add('revisions', HiddenType::class, ['required' => false]);

        if ($operation === 'duplicate') {
            $builder->add('title_format', TextType::class, [
                'label' => 'Title Format',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 255, 'size' => 40],
            ]);
        } elseif ($operation === 'change-profile') {
            $counts = array_count_values($profiles);
            $choices = [];
            foreach ($profiles as $id => $name) {
                $key = ($counts[$name] ?? 0) > 1 ? sprintf('%s (#%s)', $name, $id) : $name;
                $choices[$key] = (string) $id;
            }
            $builder->add('data_source_profile_id', ChoiceType::class, [
                'label' => 'New Data Source Profile',
                'choices' => $choices,
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'data_template',
            'csrf_protection' => true,
            'csrf_token_id' => 'data_template_action',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'profiles' => [],
        ]);
        $resolver->setRequired(['operation']);
        $resolver->setAllowedValues('operation', ['delete', 'duplicate', 'change-profile']);
        $resolver->setAllowedTypes('profiles', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'data_template_action';
    }
}
