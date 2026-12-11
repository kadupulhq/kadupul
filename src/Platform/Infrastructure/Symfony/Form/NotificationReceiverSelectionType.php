<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The CSRF-protected confirmation managers.php's bulk actions, forwarding
 * changes and log purge now post. `fields` names the hidden fields carried
 * back: none for the purge, the selection, and revisions for receivers.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class NotificationReceiverSelectionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $fields = $options['fields'];
        foreach (is_array($fields) ? $fields : [] as $field) {
            if (is_string($field)) {
                $builder->add($field, HiddenType::class);
            }
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'notification_receiver',
            'csrf_protection' => true,
            'method' => 'POST',
            'allow_extra_fields' => false,
            'fields' => [],
        ]);
        $resolver->setRequired('csrf_token_id');
        $resolver->setAllowedValues('csrf_token_id', ['notification_receiver_action', 'notification_receiver_forwarding', 'notification_receiver_log_purge']);
        $resolver->setAllowedValues('fields', [[], ['selection'], ['selection', 'revisions']]);
    }

    public function getBlockPrefix(): string
    {
        return 'notification_receiver_selection';
    }
}
