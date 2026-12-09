<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Automation\Infrastructure\Symfony\RuleBulkAction;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Forms;

/** The submitted-data guard of the Graph Rule and Tree Rule bulk actions, which a browser cannot reach. */
final class RuleBulkActionTest extends TestCase
{
    public function testAFormWithoutArrayDataIsAnUncertainOutcomeNotAnEmptySubmission(): void
    {
        $form = Forms::createFormFactory()->create(FormType::class, 'not an array', ['data_class' => null]);
        $data = new \ReflectionMethod(RuleBulkAction::class, 'data');

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The submitted form has no data.');
        $data->invoke(null, $form);
    }

    public function testOnlyStringKeysSurviveAsFields(): void
    {
        $form = Forms::createFormFactory()->create(FormType::class, ['selection' => '[1]', 0 => 'positional', 'revisions' => '{}']);
        $data = new \ReflectionMethod(RuleBulkAction::class, 'data');

        self::assertSame(['selection' => '[1]', 'revisions' => '{}'], $data->invoke(null, $form));
    }
}
