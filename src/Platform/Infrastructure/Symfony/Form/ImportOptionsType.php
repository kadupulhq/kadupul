<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Form;

use Kadupul\Platform\Domain\TemplateExchange\ImportOptions;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The Data Source and Graph/Data Template overrides both import pages share.
 * Profile 0 is "Create New from Template".
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ImportOptionsType extends AbstractType
{
    public function __construct(private readonly TranslatorInterface $translator) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // The validator translates in its own domain; these messages are this page's.
        $number = $this->translator->trans('Enter a whole number.', [], 'template_exchange');
        $profile = $this->translator->trans('Select a listed Data Source Profile.', [], 'template_exchange');
        $format = $this->translator->trans('Select a listed image format.', [], 'template_exchange');
        $profiles = self::names($options['profiles']);
        $create = is_string($options['create_label']) ? $options['create_label'] : '';
        $size = static fn(string $label, string $help): array => [
            'label' => $label,
            'help' => $help,
            'invalid_message' => $number,
            'attr' => ['min' => 1, 'max' => ImportOptions::MAX_GRAPH_SIZE, 'maxlength' => 5],
            'constraints' => [new NotNull(message: $number), new Range(min: 1, max: ImportOptions::MAX_GRAPH_SIZE)],
        ];
        $builder
            ->add('data_source_profile', ChoiceType::class, [
                'label' => 'Data Source Profile',
                'help' => 'Select the Data Source Profile.  The Data Source Profile controls polling interval, the data aggregation, and retention policy for the resulting Data Sources.',
                // Ids as values, so two profiles with one name both stay choosable. The caller
                // passes the translated "Create New from Template"; profile names are data.
                'choices' => [0, ...array_keys($profiles)],
                'choice_label' => static fn(int $id): string => $id === 0 ? $create : $profiles[$id] ?? '',
                'choice_value' => static fn(?int $id): string => $id === null ? '' : (string) $id,
                'choice_translation_domain' => false,
                'placeholder' => false,
                'invalid_message' => $profile,
                'constraints' => [new NotNull(message: $profile)],
            ])
            ->add('remove_orphans', CheckboxType::class, [
                'label' => 'Remove Orphaned Graph Items',
                'help' => 'If checked, Kadupul will delete any Graph Items from both the Graph Template and associated Graphs that are not included in the imported Graph Template.',
                'required' => false,
            ])
            ->add('replace_svalues', CheckboxType::class, [
                'label' => 'Replace Data Query Suggested Value Patterns',
                'help' => 'Replace Data Source and Graph Template Suggested Value Records.  Graphs and Data Sources will take on new names after either a Data Query Reindex or by using the forced Replace Suggested Values process.',
                'required' => false,
            ])
            ->add('image_format', ChoiceType::class, [
                'label' => 'Graph Template Image Format',
                'help' => 'The Image Format to be used when importing or updating Graph Templates.',
                'choices' => array_flip(ImportOptions::IMAGE_FORMATS),
                'choice_translation_domain' => false,
                'placeholder' => false,
                'invalid_message' => $format,
                'constraints' => [new NotNull(message: $format)],
            ])
            ->add('graph_height', IntegerType::class, $size('Graph Template Height', 'The Height to be used when importing or updating Graph Templates.'))
            ->add('graph_width', IntegerType::class, $size('Graph Template Width', 'The Width to be used when importing or updating Graph Templates.'));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['profiles', 'create_label']);
        $resolver->setAllowedTypes('profiles', 'array');
        $resolver->setAllowedTypes('create_label', 'string');
        $resolver->setDefaults(['translation_domain' => 'template_exchange', 'label' => false]);
    }

    /** @param array<string, mixed> $data the submitted overrides */
    public static function toOptions(array $data): ImportOptions
    {
        $profile = $data['data_source_profile'] ?? null;

        return new ImportOptions(
            is_int($profile) && $profile > 0 ? $profile : null,
            ($data['remove_orphans'] ?? false) === true,
            ($data['replace_svalues'] ?? false) === true,
            is_int($data['image_format'] ?? null) ? $data['image_format'] : 0,
            is_int($data['graph_width'] ?? null) ? $data['graph_width'] : 0,
            is_int($data['graph_height'] ?? null) ? $data['graph_height'] : 0,
        );
    }

    /**
     * The id => name pairs a caller passed, keeping only well-formed entries.
     *
     * @return array<int, string>
     */
    public static function names(mixed $pairs): array
    {
        $names = [];
        foreach (is_array($pairs) ? $pairs : [] as $id => $name) {
            if (is_int($id) && is_string($name)) {
                $names[$id] = $name;
            }
        }

        return $names;
    }
}
