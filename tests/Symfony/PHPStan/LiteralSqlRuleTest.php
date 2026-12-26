<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PHPStan;

use Kadupul\Tools\PHPStan\Rules\LiteralSqlRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * PHPStan's archive declares its own copy of PhpParser. When Pest runs
 * TranslationExtractionTest after this test in one process, PHP stops because
 * an interface is declared twice.
 *
 * @extends RuleTestCase<LiteralSqlRule>
 */
abstract class LiteralSqlRuleFixture extends RuleTestCase
{
    protected const string FIXTURES = __DIR__ . '/Fixture/LiteralSql/';

    protected function getRule(): Rule
    {
        return new LiteralSqlRule(self::createReflectionProvider());
    }

    protected static function message(string $class, string $method, ?string $why = null): string
    {
        return sprintf(
            'SQL passed to %s::%s() is built from a runtime value%s. Bind values as parameters (ArrayParameterType for IN lists) and take identifiers from a literal allowlist.',
            $class,
            $method,
            $why === null ? '' : ' (' . $why . ')',
        );
    }
}

// Only the child may boot RuleTestCase and register PHPStan's parser.
if (\Kadupul\Tests\inIsolatedProcess()) {
    pest()->extend(LiteralSqlRuleFixture::class);
}

test('accepts sql built from the source code', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $this->analyse([self::FIXTURES . 'Accepted.php'], []);
    });
});

test('rejects sql built from runtime values', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $this->analyse([self::FIXTURES . 'Rejected.php'], [
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 23],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 24],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchAllAssociative'), 25],
            [self::message('Doctrine\\DBAL\\Connection', 'executeQuery'), 26],
            [self::message('Doctrine\\DBAL\\Connection', 'executeStatement'), 27],
            [self::message('Doctrine\\DBAL\\Connection', 'prepare', 'its arguments are unpacked'), 28],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchAllAssociative'), 29],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchAllAssociative'), 30],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchAllAssociative'), 31],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchAllAssociative'), 32],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchAllAssociative'), 33],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchAllAssociative'), 34],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchAllAssociative'), 35],
            [self::message('PDO', 'query'), 36],
            [self::message('PDO', 'exec'), 37],
            [self::message('PDO', 'prepare'), 38],
            [self::message('Doctrine\\DBAL\\Query\\QueryBuilder', 'select'), 43],
            [self::message('Doctrine\\DBAL\\Query\\QueryBuilder', 'where'), 45],
            [self::message('Doctrine\\DBAL\\Query\\Expression\\ExpressionBuilder', 'eq'), 46],
            [self::message('Doctrine\\DBAL\\Query\\QueryBuilder', 'orderBy'), 47],
        ]);
    });
});

test('closes the edges of each accepted form', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $this->analyse([self::FIXTURES . 'EdgeCases.php'], [
            [self::message('Doctrine\\DBAL\\Connection', '?', 'the method name is dynamic'), 25],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 26],
            [self::message('Doctrine\\DBAL\\Query\\QueryBuilder', 'select', 'its arguments are unpacked'), 29],
            [self::message('Doctrine\\DBAL\\Query\\QueryBuilder', 'andWhere'), 31],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 32],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 34],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 35],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 36],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 37],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 39],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 40],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 41],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 43],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 44],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 45],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 46],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 50],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 51],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 52],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 53],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 55],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 56],
            [self::message('Doctrine\\DBAL\\Query\\QueryBuilder', 'andWhere'), 57],
        ]);
    });
});

test('rejects indirect routes to a sink', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $this->analyse([self::FIXTURES . 'Indirect.php'], [
            [self::message('Doctrine\\DBAL\\Connection', 'executeQuery'), 24],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 26],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 27],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne', 'it is taken as a callable'), 28],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne', 'it is taken as a callable'), 29],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne', 'it is called through a callable array'), 31],
            [self::message('Doctrine\\DBAL\\Connection', 'executeStatement', 'it is called through a callable array'), 32],
            [self::message('Doctrine\\DBAL\\Connection', '?', 'it is called through a callable array'), 33],
            [self::message('Doctrine\\DBAL\\Connection', 'insert', 'a column name is not literal'), 38],
            [self::message('Doctrine\\DBAL\\Connection', 'insert', 'a column name is not literal'), 39],
            [self::message('Doctrine\\DBAL\\Connection', 'update', 'the table name is not literal'), 40],
            [self::message('Doctrine\\DBAL\\Connection', 'delete', 'a column name is not literal'), 41],
            [self::message('Doctrine\\DBAL\\Connection', 'delete', 'its arguments are unpacked'), 42],
            [self::message('Doctrine\\DBAL\\Query\\Expression\\CompositeExpression', 'and'), 45],
            [self::message('Doctrine\\DBAL\\Query\\Expression\\CompositeExpression', 'with'), 46],
            [self::message('Doctrine\\DBAL\\Query\\QueryBuilder', 'with'), 47],
            [self::message('Doctrine\\DBAL\\Query\\QueryBuilder', 'values'), 48],
            [self::message('PDO', 'query'), 49],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 52],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 53],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 54],
            [self::message('Doctrine\\DBAL\\Connection', 'executeQuery', 'it is called through a callable array'), 55],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne', 'it is called through a callable array'), 56],
            [self::message('Doctrine\\DBAL\\Query\\Expression\\CompositeExpression', '__construct'), 57],
            [self::message('Doctrine\\DBAL\\Query\\Expression\\CompositeExpression', '__construct'), 59],
            [self::message('Doctrine\\DBAL\\Connection', 'insert', 'a column name is not literal'), 60],
            [self::message('Doctrine\\DBAL\\Connection', 'update', 'a column name is not literal'), 61],
            [self::message('Doctrine\\DBAL\\Connection', 'fetchOne'), 62],
            [self::message('Doctrine\\DBAL\\Connection', 'executeStatement'), 65],
            [self::message('Doctrine\\DBAL\\Connection', 'executeQuery', 'it is called through a callable array'), 68],
            [self::message('Doctrine\\DBAL\\Connection', 'executeQuery', 'it is called through a callable array'), 69],
        ]);
    });
});

test('recognises connection subclasses', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $this->analyse([self::FIXTURES . 'Subclass.php'], [
            [self::message('Doctrine\DBAL\Connection', 'fetchOne'), 18],
        ]);
    });
});

test('errors carry the baseline identifier', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $errors = $this->gatherAnalyserErrors([self::FIXTURES . 'Rejected.php']);

        self::assertNotEmpty($errors);
        foreach ($errors as $error) {
            self::assertSame(LiteralSqlRule::IDENTIFIER, $error->getIdentifier());
        }
    });
});
