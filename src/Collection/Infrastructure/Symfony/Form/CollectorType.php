<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * The pollers.php edit form. The remote database fields exist only for a
 * remote collector. The stored password is never rendered; a blank password
 * keeps it. Widths are the poller table's columns.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class CollectorType extends AbstractType
{
    /** $poller_sync_intervals in include/global_arrays.php. */
    public const array SYNC_INTERVALS = ['Disabled/Manual' => 0, 'Every 30 Minutes' => 1800, 'Every Hour' => 3600, 'Every 2 Hours' => 7200,
        'Every 4 Hours' => 14400, 'Every 8 Hours' => 28800, 'Every 16 Hours' => 57600, 'Every day' => 86400];

    // Constraint messages keep Symfony's defaults, which its validators catalog translates.
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $text = static fn(string $label, int $length, bool $required = false): array => [
            'label' => $label, 'required' => $required, 'trim' => false, 'empty_data' => '', 'attr' => ['maxlength' => $length],
            'constraints' => [...($required ? [new NotBlank()] : []), new Length(max: max(1, $length))],
        ];
        $count = static fn(string $label, int $digits): array => [
            'label' => $label, 'required' => true, 'trim' => true, 'empty_data' => '', 'attr' => ['maxlength' => $digits, 'inputmode' => 'numeric'],
            'constraints' => [new NotBlank(), new Regex(pattern: '/\A[0-9]{1,' . $digits . '}\z/D')],
        ];
        $builder
            ->add('name', TextType::class, $text('Name', 30, true))
            ->add('hostname', TextType::class, $text('Data Collector Hostname', 100, true))
            ->add('timezone', TextType::class, ['attr' => ['maxlength' => 40, 'list' => 'collector-timezones']] + $text('TimeZone', 40, true))
            ->add('notes', TextareaType::class, $text('Notes', 1024))
            ->add('processes', TextType::class, $count('Processes', 4))
            ->add('threads', TextType::class, $count('Threads', 4));
        if ($options['remote'] === true) {
            $builder
                ->add('sync_interval', ChoiceType::class, ['label' => 'Sync Interval', 'choices' => self::SYNC_INTERVALS])
                ->add('dbhost', TextType::class, $text('Hostname', 64))
                ->add('dbdefault', TextType::class, $text('Remote Database Name', 20))
                ->add('dbuser', TextType::class, $text('Remote Database User', 20))
                ->add('dbpass', PasswordType::class, [
                    'label' => 'Remote Database Password', 'required' => false, 'trim' => false, 'empty_data' => '', 'always_empty' => true,
                    'help' => 'The stored password is never shown. Leave this blank to keep it.',
                    'attr' => ['maxlength' => 64, 'autocomplete' => 'new-password'], 'constraints' => [new Length(max: 64)],
                ])
                // pollers.php saved a blanked password field as an empty password.
                ->add('dbpass_clear', CheckboxType::class, ['label' => 'Clear the stored password', 'required' => false])
                ->add('dbport', TextType::class, ['constraints' => [new NotBlank(), new Regex(pattern: '/\A[0-9]{1,5}\z/D'), new Range(min: 1, max: 65535)]]
                    + $count('Remote Database Port', 5))
                ->add('dbretries', TextType::class, ['constraints' => [new NotBlank(), new Regex(pattern: '/\A[0-9]{1,5}\z/D')]]
                    + $count('Remote Database Retries', 5))
                ->add('dbssl', CheckboxType::class, ['label' => 'Remote Database SSL', 'required' => false])
                ->add('dbsslkey', TextType::class, $text('Remote Database SSL Key', 255))
                ->add('dbsslcert', TextType::class, $text('Remote Database SSL Certificate', 255))
                ->add('dbsslca', TextType::class, $text('Remote Database SSL Authority', 255));
        }
        $builder->add('revision', HiddenType::class, ['required' => false, 'empty_data' => '']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'collector',
            'csrf_protection' => true,
            'csrf_token_id' => 'collection_collector_edit',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'remote' => false,
        ]);
        $resolver->setAllowedTypes('remote', 'bool');
    }

    public function getBlockPrefix(): string
    {
        return 'collector';
    }
}
