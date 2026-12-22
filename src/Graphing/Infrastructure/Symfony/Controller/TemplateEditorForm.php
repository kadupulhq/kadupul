<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormInterface;

/**
 * What the aggregate and graph template editors do the same way: where a
 * refusal is drawn and whether a request carried a field the form did not offer.
 */
final class TemplateEditorForm
{
    /**
     * The form control a refusal concerns: a template setting, a graph configuration value, or the form itself.
     * A hidden field draws no message, so a refusal about one is drawn on the form.
     *
     * @param FormInterface<*> $form
     * @return FormInterface<*>
     */
    public static function target(FormInterface $form, ?string $field): FormInterface
    {
        if ($field !== null && $form->has($field) && !$form->get($field)->getConfig()->getType()->getInnerType() instanceof HiddenType) {
            return $form->get($field);
        }

        return $field !== null && $form->has('parameters') && $form->get('parameters')->has($field) ? $form->get('parameters')->get($field)->get('value') : $form;
    }

    /**
     * The form control of that name, or the form itself.
     *
     * @param FormInterface<*> $form
     * @return FormInterface<*>
     */
    public static function named(FormInterface $form, ?string $field): FormInterface
    {
        return $field !== null && $form->has($field) ? $form->get($field) : $form;
    }

    /**
     * Whether the request carries a field the form did not offer, at any depth.
     *
     * @param FormInterface<*> $form
     */
    public static function hasExtraData(FormInterface $form): bool
    {
        foreach ($form->all() as $child) {
            if (self::hasExtraData($child)) {
                return true;
            }
        }

        return $form->getExtraData() !== [];
    }
}
