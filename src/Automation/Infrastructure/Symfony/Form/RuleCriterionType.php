<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Form;

use Kadupul\Automation\Domain\RuleCriterionChange;
use Kadupul\Automation\Domain\RuleOperation;
use Kadupul\Automation\Domain\RuleOperator;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A Device Selection, Graph Creation or Object Selection criterion, with the
 * field names of the legacy form. The field is one of the offered columns, so
 * a value the page did not offer is refused before anything is written; the
 * sequence is not a field, as in the legacy form where it was only displayed.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class RuleCriterionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $fields = [];
        foreach (is_array($options['fields']) ? $options['fields'] : [] as $value => $label) {
            if (is_string($label)) {
                $fields[(string) $value] = $label;
            }
        }
        $tree = $options['tree_creation'] === true;
        $builder->add('field', ChoiceType::class, ['label' => $tree ? 'Header Type' : 'Field Name',
            'choices' => array_map('strval', array_keys($fields)), 'choice_value' => static fn(?string $value): string => $value ?? '',
            'choice_label' => static fn(string $value): string => $fields[$value], 'choice_translation_domain' => false,
            'placeholder' => $tree ? false : 'None', 'required' => $tree]);
        if ($tree) {
            $builder
                ->add('sort_type', ChoiceType::class, ['label' => 'Sorting Type', 'choices' => [
                    'Inherit Parent Sorting' => 0, 'Manual Ordering (No Sorting)' => 1, 'Alphabetic Ordering' => 2, 'Natural Ordering' => 4, 'Numeric Ordering' => 3,
                ]])
                ->add('propagate_changes', CheckboxType::class, ['label' => 'Propagate Changes', 'required' => false]);
            foreach (['search_pattern' => 'Matching Pattern', 'replace_pattern' => 'Replacement Pattern'] as $name => $label) {
                $builder->add($name, TextType::class, ['label' => $label, 'required' => $name === 'search_pattern', 'trim' => false, 'empty_data' => '', 'attr' => ['maxlength' => RuleCriterionChange::TEXT_LENGTH]]);
            }
        } else {
            $builder
                ->add('operation', ChoiceType::class, ['label' => 'Operation', 'help' => 'Logical operation to combine rules.',
                    'choices' => RuleOperation::cases(), 'choice_value' => static fn(?RuleOperation $case): string => $case === null ? '' : (string) $case->value,
                    'choice_label' => static fn(RuleOperation $case): string => $case->label(), 'choice_translation_domain' => false])
                ->add('operator', ChoiceType::class, ['label' => 'Operator', 'help' => 'Operator.',
                    'choices' => RuleOperator::cases(), 'choice_value' => static fn(?RuleOperator $case): string => $case === null ? '' : (string) $case->value,
                    'choice_label' => static fn(RuleOperator $case): string => $case->label()])
                ->add('pattern', TextType::class, ['label' => 'Matching Pattern', 'help' => 'The Pattern to be matched against.', 'required' => false, 'trim' => false, 'empty_data' => '',
                    'attr' => ['maxlength' => RuleCriterionChange::TEXT_LENGTH, 'size' => 50]]);
        }
        $builder->add('revision', HiddenType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'automation_rule',
            'csrf_protection' => true,
            'csrf_token_id' => 'automation_rule_criterion_edit',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'fields' => [],
            'tree_creation' => false,
        ]);
        $resolver->setAllowedTypes('fields', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'rule_criterion';
    }
}
