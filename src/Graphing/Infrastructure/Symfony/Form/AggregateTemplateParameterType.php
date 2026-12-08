<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\AggregateTemplateField;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * One graph configuration field: a box that overrides the graph template's
 * value and the value. A value is read only for a row whose box is ticked, so
 * an inherited value that is not one of the choices never fails the form.
 *
 * @extends AbstractType<array{override: bool, value: mixed}>
 */
final class AggregateTemplateParameterType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var AggregateTemplateField $field the option is required and typed by configureOptions() */
        $field = $options['field'];
        $builder->add('override', CheckboxType::class, ['label' => 'Override this Value', 'required' => false]);
        $common = ['label' => $field->label, 'help' => $field->description !== '' ? $field->description : null, 'required' => false];
        if ($field->method === 'checkbox') {
            $builder->add('value', CheckboxType::class, $common);
        } elseif ($field->options !== null) {
            $choices = array_column($field->options, 'value', 'label');
            if ($field->none !== null) {
                $choices = [$field->none => '0'] + $choices;
            }
            // The stored value stays selectable even when the installation no longer lists it.
            if (is_string($field->value) && $field->value !== '' && !in_array($field->value, $choices, true)) {
                $choices[$field->value] = $field->value;
            }
            $builder->add('value', ChoiceType::class, $common + ['choices' => $choices, 'placeholder' => false, 'expanded' => $field->method === 'radio',
                // A list drawn from the database (the right axis formats) holds installation data, shown as it is.
                'choice_translation_domain' => $field->method !== 'drop_sql']);
        } else {
            $builder->add('value', TextType::class, $common + ['trim' => false, 'empty_data' => '', 'attr' => $field->maxLength === null ? [] : ['maxlength' => $field->maxLength]]);
        }
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($field): void {
            $data = $event->getData();
            if (!is_array($data) || !isset($data['override']) || $data['override'] === '' || $data['override'] === false) {
                // Not overridden: the value belongs to the graph template, so what was posted is neither read nor checked,
                // and the row shows the graph template's value again if the form is redrawn.
                $event->setData(['override' => false, 'value' => $field->value]);
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['translation_domain' => 'aggregate_template', 'allow_extra_fields' => false]);
        $resolver->setRequired('field');
        $resolver->setAllowedTypes('field', AggregateTemplateField::class);
    }

    public function getBlockPrefix(): string
    {
        return 'aggregate_template_parameter';
    }
}
