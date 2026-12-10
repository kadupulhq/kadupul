<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * Confirms a purge of discovery results. "networks" maps 0, every Network, and
 * each Network that has results to its already translated or stored label.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DiscoveredDevicePurgeType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<int, string> $labels */
        $labels = $options['networks'];
        $builder->add('network', ChoiceType::class, [
            'label' => 'Network',
            // Keyed by ID, so two Networks with the same name stay separate options.
            'choices' => array_keys($labels),
            'choice_label' => static fn(int $id): string => $labels[$id],
            'choice_translation_domain' => false,
            'constraints' => [new NotNull()],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'automation',
            'csrf_protection' => true,
            'csrf_token_id' => 'automation_discovered_device_purge',
            'method' => 'POST',
            'allow_extra_fields' => true,
        ]);
        $resolver->setRequired('networks');
        $resolver->setAllowedTypes('networks', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'automation_discovered_device_purge';
    }
}
