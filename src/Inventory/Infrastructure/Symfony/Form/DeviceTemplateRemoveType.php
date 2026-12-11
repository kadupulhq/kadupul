<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The confirmation of removing one linked graph template or data query: a CSRF
 * token and nothing else, bound to the URL's template and item.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DeviceTemplateRemoveType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void {}

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['translation_domain' => 'device_template', 'csrf_protection' => true, 'method' => 'POST', 'allow_extra_fields' => false]);
        $resolver->setRequired('csrf_token_id');
    }

    public function getBlockPrefix(): string
    {
        return 'device_template_remove';
    }
}
