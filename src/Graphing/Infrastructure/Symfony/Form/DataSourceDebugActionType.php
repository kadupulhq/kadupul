<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Application\Port\DataSourceDebugStore;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Every Troubleshooter state change: the list's selected checkboxes and
 * the CSRF token. Purge, Run All and the single-check buttons post the
 * token alone. Ids stay strings until the controller checks their grammar.
 *
 * @extends AbstractType<array{ids: list<string>}>
 */
final class DataSourceDebugActionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('ids', CollectionType::class, [
            'entry_type' => TextType::class,
            'entry_options' => ['constraints' => [new Assert\Regex(pattern: '/\A[1-9][0-9]{0,7}\z/D')]],
            'allow_add' => true,
            'required' => false,
            'constraints' => [new Assert\Count(max: DataSourceDebugStore::MAX_SELECTION)],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'data_source_debug',
            'csrf_protection' => true,
            'csrf_token_id' => 'data_source_debug',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'data_source_debug_action';
    }
}
