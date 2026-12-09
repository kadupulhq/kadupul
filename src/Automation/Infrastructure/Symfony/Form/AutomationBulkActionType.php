<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Confirms a bulk action on rows selected on a Network or Discovered Device
 * list. "debug" adds the Discover Now debug box; "choices" adds the drop-downs
 * Add Device asks for, each with its choices by label.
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
        /** @var array<string, array{label: string, choices: array<int, string>, translate?: bool}> $fields */
        $fields = $options['choices'];
        foreach ($fields as $name => $field) {
            // Choices are keyed by ID, so two records with the same name stay separate options.
            $labels = $field['choices'];
            $builder->add($name, ChoiceType::class, [
                'label' => $field['label'],
                'choices' => array_keys($labels),
                'choice_label' => static fn(int $id): string => $labels[$id],
                'choice_translation_domain' => ($field['translate'] ?? false) ? 'automation' : false,
                'constraints' => [new NotBlank()],
            ]);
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
            'choices' => [],
        ]);
        $resolver->setRequired('csrf_token_id');
        $resolver->setAllowedTypes('debug', 'bool');
        $resolver->setAllowedTypes('choices', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'automation_bulk_action';
    }
}
