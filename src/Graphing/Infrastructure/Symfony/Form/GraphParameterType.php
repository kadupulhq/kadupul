<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\GraphParameterField;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One graph configuration field: a box and the value. In an aggregate template
 * the box overrides the graph template's value, so a value is read only for a row
 * whose box is ticked and an inherited value that is not one of the choices never
 * fails the form. In a graph template (inherit = false) every value is the
 * template's own and is always read; the box lets a graph override it.
 *
 * @extends AbstractType<array{override: bool, value: mixed}>
 */
final class GraphParameterType extends AbstractType
{
    public function __construct(private readonly TranslatorInterface $translator) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var GraphParameterField $field the option is required and typed by configureOptions() */
        $field = $options['field'];
        $builder->add('override', CheckboxType::class, ['label' => $options['override_label'], 'required' => false]);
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
        if ($options['inherit'] !== true) {
            if ($field->method !== 'checkbox') {
                // Every value is the template's own, so a row or a value the post lacks is a form that was cut short, not an empty value.
                $lost = false;
                $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use (&$lost, $field): void {
                    $data = $event->getData();
                    // A radio group with nothing checked posts no value, which is how a stored empty value is shown.
                    $lost = !is_array($data) || ($field->method !== 'radio' && !array_key_exists('value', $data));
                });
                $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use (&$lost): void {
                    if ($lost) {
                        // Only the graph template editor reads every value (inherit = false), so its catalog is the one to use.
                        $message = $this->translator->trans('Enter a value.', [], 'graph_template');
                        $event->getForm()->get('value')->addError(new FormError($message));
                    }
                });
            }

            return;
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
        $resolver->setRequired('field');
        $resolver->setDefaults(['allow_extra_fields' => false, 'inherit' => true, 'override_label' => 'Override this Value']);
        $resolver->setAllowedTypes('field', GraphParameterField::class);
        $resolver->setAllowedTypes('inherit', 'bool');
        $resolver->setAllowedTypes('override_label', 'string');
    }

    public function getBlockPrefix(): string
    {
        return 'graph_parameter';
    }
}
