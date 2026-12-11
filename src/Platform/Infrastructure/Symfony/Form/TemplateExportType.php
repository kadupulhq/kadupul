<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Form;

use Kadupul\Platform\Domain\TemplateExchange\ExportFormat;
use Kadupul\Platform\Domain\TemplateExchange\ExportType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * templates_export.php's form for one template kind. The kind is fixed by the
 * page the form was opened on; the item must be one of that kind's rows.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class TemplateExportType extends AbstractType
{
    public function __construct(private readonly TranslatorInterface $translator) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var ExportType $type */
        $type = $options['export_type'];
        // The validator translates in its own domain; these messages are this page's.
        $invalid = $this->translator->trans('Select a listed template.', [], 'template_exchange');
        $unlisted = $this->translator->trans('Select an output format.', [], 'template_exchange');
        $items = ImportOptionsType::names($options['items']);
        $builder
            ->add('export_type', HiddenType::class, ['data' => $type->value, 'constraints' => [new Choice(choices: [$type->value], message: $invalid)]])
            ->add('export_item_id', ChoiceType::class, [
                'label' => '%type% to Export',
                'label_translation_parameters' => ['%type%' => is_string($options['type_label']) ? $options['type_label'] : $type->label()],
                'help' => 'Choose the Template to export to XML.',
                'choices' => array_keys($items),
                'choice_label' => static fn(int $id): string => $items[$id] ?? '',
                'choice_value' => static fn(?int $id): string => $id === null ? '' : (string) $id,
                'choice_translation_domain' => false,
                'placeholder' => false,
                'invalid_message' => $invalid,
                'constraints' => [new NotNull(message: $invalid)],
            ])
            ->add('include_deps', CheckboxType::class, [
                'label' => 'Include Dependencies',
                'help' => 'Some templates rely on other items in Kadupul to function properly. It is highly recommended that you select this box or the resulting import may fail.',
                'required' => false,
                'data' => true,
            ])
            ->add('output_format', ChoiceType::class, [
                'label' => 'Output Format',
                'help' => 'Choose the format to output the resulting XML file in.',
                'choices' => array_combine(array_map(static fn(ExportFormat $format): string => $format->label(), ExportFormat::cases()), ExportFormat::cases()),
                'choice_value' => static fn(?ExportFormat $format): string => $format === null ? '' : $format->value,
                'expanded' => true,
                'data' => ExportFormat::Download,
                'invalid_message' => $unlisted,
                'constraints' => [new NotNull(message: $unlisted)],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['export_type', 'items', 'type_label']);
        $resolver->setAllowedTypes('type_label', 'string');
        $resolver->setAllowedTypes('export_type', ExportType::class);
        $resolver->setAllowedTypes('items', 'array');
        $resolver->setDefaults(['translation_domain' => 'template_exchange', 'csrf_protection' => true, 'csrf_token_id' => 'platform_template_export', 'method' => 'POST', 'allow_extra_fields' => false]);
    }

    public function getBlockPrefix(): string
    {
        return 'template_export';
    }
}
