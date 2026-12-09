<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Adds one graph template or data query to a device template. The choices are
 * the candidates the editor offered, so any other id is an invalid choice and
 * is refused before a worker starts.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DeviceTemplateItemType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $items = [];
        foreach (is_array($options['items']) ? $options['items'] : [] as $id => $name) {
            if (is_int($id) && is_string($name)) {
                $items[$id] = $name;
            }
        }
        // Choices are ids, so templates that share a name stay distinct.
        $builder->add('item', ChoiceType::class, ['label' => $options['item_label'], 'choices' => array_keys($items),
            'choice_label' => static fn(int $id): string => $items[$id], 'choice_translation_domain' => false, 'placeholder' => false, 'required' => true]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'device_template',
            'csrf_protection' => true,
            'method' => 'POST',
            'allow_extra_fields' => false,
            'items' => [],
            'item_label' => 'Graph Template',
        ]);
        $resolver->setRequired('csrf_token_id');
        $resolver->setAllowedTypes('items', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'device_template_item';
    }
}
