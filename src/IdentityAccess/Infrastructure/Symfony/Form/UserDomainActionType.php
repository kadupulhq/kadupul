<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Form;

use Kadupul\IdentityAccess\Domain\UserDomainEdit;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class UserDomainActionType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('selection', HiddenType::class)
            ->add('revisions', HiddenType::class);

        if ($options['operation'] === 'duplicate') {
            $builder->add('title_format', TextType::class, [
                'label' => 'Title Format',
                'required' => true,
                'empty_data' => '',
                'attr' => ['maxlength' => (string) UserDomainEdit::NAME_MAX_LENGTH],
            ]);
        }
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('operation');
        $resolver->setAllowedTypes('operation', 'string');
        $resolver->setDefaults([
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'user_domain_action',
            'translation_domain' => 'user_domain',
            'allow_extra_fields' => false,
        ]);
    }
}
