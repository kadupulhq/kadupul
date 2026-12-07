<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Confirms a bulk action on rows selected on a Network list. "debug" adds the
 * Discover Now debug box.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class AutomationBulkActionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('selection', HiddenType::class)->add('revisions', HiddenType::class);
        if ($options['debug'] === true) {
            $builder->add('debug', CheckboxType::class, ['label' => 'Run discover in debug mode', 'required' => false]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'automation',
            'csrf_protection' => true,
            'method' => 'POST',
            'allow_extra_fields' => false,
            'debug' => false,
        ]);
        $resolver->setRequired('csrf_token_id');
        $resolver->setAllowedTypes('debug', 'bool');
    }

    public function getBlockPrefix(): string
    {
        return 'automation_bulk_action';
    }
}
