<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Symfony\Form;

use Kadupul\Reporting\Domain\ReportChoices;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/** The Details tab of a report: the fields of $fields_reports_edit. */
/** @extends AbstractType<array<string, mixed>> */
final class ReportType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $text = static fn(string $label, int $max, bool $required = false): array => [
            'label' => $label, 'required' => $required, 'empty_data' => '', 'trim' => false,
            'attr' => ['maxlength' => $max],
            'constraints' => [new Assert\Length(max: max(1, $max)), ...($required ? [new Assert\NotBlank()] : [])],
        ];
        // Mail header fields are single lines; a line break would only corrupt the sent message.
        $line = static fn(string $label, int $max): array => [
            'label' => $label, 'required' => false, 'empty_data' => '', 'trim' => false, 'attr' => ['maxlength' => $max],
            'constraints' => [new Assert\Length(max: max(1, $max)), new Assert\Regex(pattern: '/[\r\n]/', match: false)],
        ];
        // Recipient lists are TEXT columns (65,535 bytes); the legacy 255-character maxlength was only a browser hint.
        $list = static fn(string $label, bool $required = false): array => [
            'label' => $label, 'required' => $required, 'empty_data' => '', 'trim' => false, 'attr' => ['rows' => 5, 'cols' => 60],
            'constraints' => [new Assert\Length(max: 65535, countUnit: Assert\Length::COUNT_BYTES), ...($required ? [new Assert\NotBlank()] : [])],
        ];
        $builder
            // 99, as the legacy form allowed: one short of the varchar(100) column.
            ->add('name', TextType::class, $text('Report Name', 99, true))
            ->add('enabled', CheckboxType::class, ['label' => 'Enable Report', 'required' => false])
            ->add('cformat', CheckboxType::class, ['label' => 'Use Custom Format HTML', 'required' => false])
            ->add('format_file', ChoiceType::class, ['label' => 'Format File to Use', 'required' => false, 'placeholder' => false, 'empty_data' => '', ] + LabelledChoices::options($options['formats']))
            ->add('font_size', ChoiceType::class, ['label' => 'Default Text Font Size'] + LabelledChoices::numbers(ReportChoices::FONT_SIZES))
            ->add('alignment', ChoiceType::class, ['label' => 'Default Object Alignment'] + LabelledChoices::options([], ReportChoices::ALIGNMENTS))
            ->add('graph_linked', CheckboxType::class, ['label' => 'Graph Linked', 'required' => false])
            ->add('graph_columns', ChoiceType::class, ['label' => 'Graph Columns'] + LabelledChoices::numbers(ReportChoices::GRAPH_COLUMNS))
            ->add('graph_width', ChoiceType::class, ['label' => 'Graph Width'] + LabelledChoices::numbers(ReportChoices::GRAPH_WIDTHS))
            ->add('graph_height', ChoiceType::class, ['label' => 'Graph Height'] + LabelledChoices::numbers(ReportChoices::GRAPH_HEIGHTS))
            ->add('thumbnails', CheckboxType::class, ['label' => 'Thumbnails', 'required' => false])
            ->add('mailtime', TextType::class, $text('Next Timestamp for Sending Mail Report', 20, true))
            ->add('intrvl', ChoiceType::class, ['label' => 'Report Interval'] + LabelledChoices::options([], ReportChoices::INTERVALS))
            ->add('count', IntegerType::class, ['label' => 'Interval Frequency', 'constraints' => [new Assert\NotNull(), new Assert\Range(min: 0, max: 65535)], 'attr' => ['min' => 0, 'max' => 65535]])
            ->add('subject', TextType::class, $line('Subject', 64))
            ->add('from_name', TextType::class, $line('From Name', 40))
            ->add('from_email', TextType::class, $line('From Email Address', 255))
            ->add('email', TextareaType::class, $list('To Email Address(es)', true))
            ->add('bcc', TextareaType::class, $list('BCC Address(es)'))
            ->add('revision', HiddenType::class, ['required' => false, 'empty_data' => '', 'constraints' => [new Assert\Regex('/\A([0-9a-f]{64})?\z/')]])
            ->add('attachment_type', ChoiceType::class, ['label' => 'Image attach type'] + LabelledChoices::options([], $options['attachment_types']));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'reporting',
            'csrf_protection' => true,
            'csrf_token_id' => 'reporting_report',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
        $resolver->setRequired(['formats', 'attachment_types']);
        $resolver->setAllowedTypes('formats', 'array');
        $resolver->setAllowedTypes('attachment_types', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'report';
    }
}
