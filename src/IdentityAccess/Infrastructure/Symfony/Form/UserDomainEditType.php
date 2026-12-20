<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Form;

use Kadupul\IdentityAccess\Domain\UserDomainEdit;
use Kadupul\IdentityAccess\Domain\UserDomainEditorState;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class UserDomainEditType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var UserDomainEditorState $state */
        $state = $options['state'];

        $userChoices = [];
        foreach ($state->templateUsers as $uid => $uname) {
            $userChoices[$uname . "\0" . $uid] = $uid;
        }

        $builder
            ->add('domain_name', TextType::class, [
                'label' => 'Name',
                'required' => true,
                'empty_data' => '',
                'attr' => ['maxlength' => (string) UserDomainEdit::NAME_MAX_LENGTH],
            ])
            ->add('type', ChoiceType::class, [
                'label' => 'Domain Type',
                'choices' => [
                    'LDAP' => 1,
                    'Active Directory' => 2,
                ],
            ])
            ->add('user_id', ChoiceType::class, [
                'label' => 'User Template',
                'choices' => $userChoices,
                'choice_label' => static fn(int $val, string $key): string => explode("\0", $key, 2)[0],
                'choice_translation_domain' => false,
            ])
            ->add('enabled', CheckboxType::class, [
                'label' => 'Enabled',
                'required' => false,
            ])
            ->add('server', TextType::class, [
                'label' => 'Server(s)',
                'required' => true,
                'empty_data' => '',
                'attr' => ['maxlength' => (string) UserDomainEdit::SERVER_MAX_LENGTH],
            ])
            ->add('port', TextType::class, [
                'label' => 'Port Standard',
                'required' => true,
                'empty_data' => '389',
                'attr' => ['maxlength' => '5', 'inputmode' => 'numeric'],
            ])
            ->add('port_ssl', TextType::class, [
                'label' => 'Port SSL',
                'required' => true,
                'empty_data' => '636',
                'attr' => ['maxlength' => '5', 'inputmode' => 'numeric'],
            ])
            ->add('proto_version', ChoiceType::class, [
                'label' => 'Protocol Version',
                'choices' => [
                    'Version 2' => 2,
                    'Version 3' => 3,
                ],
            ])
            ->add('encryption', ChoiceType::class, [
                'label' => 'Encryption',
                'choices' => [
                    'None' => 0,
                    'LDAPS (SSL)' => 1,
                    'StartTLS' => 2,
                ],
            ])
            ->add('referrals', ChoiceType::class, [
                'label' => 'Referrals',
                'choices' => [
                    'Disabled' => 0,
                    'Enabled' => 1,
                ],
            ])
            ->add('mode', ChoiceType::class, [
                'label' => 'Mode',
                'choices' => [
                    'No Searching' => 0,
                    'Anonymous Searching' => 1,
                    'Specific Searching' => 2,
                ],
            ])
            ->add('dn', TextType::class, [
                'label' => 'Distinguished Name (DN)',
                'required' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => (string) UserDomainEdit::DN_MAX_LENGTH],
            ])
            ->add('group_require', CheckboxType::class, [
                'label' => 'Require Group Membership',
                'required' => false,
            ])
            ->add('group_dn', TextType::class, [
                'label' => 'Group Distinguished Name (DN)',
                'required' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => (string) UserDomainEdit::DN_MAX_LENGTH],
            ])
            ->add('group_attrib', TextType::class, [
                'label' => 'Group Member Attribute',
                'required' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => (string) UserDomainEdit::DN_MAX_LENGTH],
            ])
            ->add('group_member_type', ChoiceType::class, [
                'label' => 'Group Member Type',
                'choices' => [
                    'Distinguished Name' => 1,
                    'Username' => 2,
                ],
            ])
            ->add('search_base', TextType::class, [
                'label' => 'Search Base',
                'required' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => (string) UserDomainEdit::DN_MAX_LENGTH],
            ])
            ->add('search_filter', TextType::class, [
                'label' => 'Search Filter',
                'required' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => (string) UserDomainEdit::SEARCH_FILTER_MAX_LENGTH],
            ])
            ->add('specific_dn', TextType::class, [
                'label' => 'Search Distinguished Name (DN)',
                'required' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => (string) UserDomainEdit::DN_MAX_LENGTH],
            ])
            ->add('specific_password', PasswordType::class, [
                'label' => 'Search Password',
                'required' => false,
                'empty_data' => '',
                'always_empty' => true,
                'attr' => [
                    'maxlength' => (string) UserDomainEdit::PASSWORD_MAX_LENGTH,
                    'autocomplete' => 'new-password',
                ] + ($state->hasStoredPassword ? ['placeholder' => '********'] : []),
            ])
            ->add('specific_password_clear', CheckboxType::class, [
                'label' => 'Clear Stored Search Password',
                'required' => false,
            ])
            ->add('cn_full_name', TextType::class, [
                'label' => 'Full Name Attribute',
                'required' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => (string) UserDomainEdit::CN_MAX_LENGTH],
            ])
            ->add('cn_email', TextType::class, [
                'label' => 'Email Attribute',
                'required' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => (string) UserDomainEdit::CN_MAX_LENGTH],
            ])
            ->add('revision', HiddenType::class, [
                'required' => false,
                'empty_data' => '',
            ]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('state');
        $resolver->setAllowedTypes('state', UserDomainEditorState::class);
        $resolver->setDefaults([
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'user_domain_edit',
            'translation_domain' => 'user_domain',
            'allow_extra_fields' => false,
        ]);
    }
}
