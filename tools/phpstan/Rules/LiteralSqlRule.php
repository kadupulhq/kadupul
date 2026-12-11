<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tools\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Node\StaticMethodCallableNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * SQL text handed to DBAL or PDO must come from the source code, never from a
 * value. Placeholders carry values; identifiers come from an allowlist.
 *
 * "From the source code" is decided on PHPStan's native type, which ignores
 * PHPDoc: a parameter documented as 'ASC'|'DESC' is still any string at run
 * time when legacy code calls it, whereas `$asc ? 'ASC' : 'DESC'` and a
 * string built from literals in a loop are literal by construction. Integers
 * are accepted because their decimal form cannot leave a SQL token.
 *
 * @implements Rule<Expr>
 */
final class LiteralSqlRule implements Rule
{
    public const string IDENTIFIER = 'kadupul.dynamicSql';

    /**
     * Receiver class => methods whose first argument (or named argument) is SQL.
     */
    private const array STATEMENT_SINKS = [
        'Doctrine\DBAL\Connection' => [
            'executequery', 'executecachequery', 'executestatement', 'prepare',
            'fetchassociative', 'fetchnumeric', 'fetchone', 'fetchallnumeric',
            'fetchallassociative', 'fetchallkeyvalue', 'fetchallassociativeindexed',
            'fetchfirstcolumn', 'iteratenumeric', 'iterateassociative',
            'iteratekeyvalue', 'iterateassociativeindexed', 'iteratecolumn',
        ],
        'PDO' => ['prepare', 'query', 'exec'],
    ];

    private const array SQL_PARAMETER_NAMES = ['sql', 'query', 'statement'];

    /**
     * Receiver class => methods whose every string argument is a SQL fragment.
     */
    private const array FRAGMENT_SINKS = [
        'Doctrine\DBAL\Query\QueryBuilder' => [
            'select', 'addselect', 'from', 'join', 'innerjoin', 'leftjoin', 'rightjoin',
            'where', 'andwhere', 'orwhere', 'groupby', 'addgroupby', 'having',
            'andhaving', 'orhaving', 'orderby', 'addorderby', 'set', 'setvalue',
            'values', 'update', 'insert', 'delete', 'union', 'addunion', 'with',
        ],
        'Doctrine\DBAL\Query\Expression\CompositeExpression' => ['and', 'or', 'with'],
        'Doctrine\DBAL\Query\Expression\ExpressionBuilder' => [
            'and', 'or', 'comparison', 'eq', 'neq', 'lt', 'lte', 'gt', 'gte',
            'isnull', 'isnotnull', 'like', 'notlike', 'in', 'notin',
        ],
    ];

    /** Objects that render SQL already checked where it was built. */
    private const array SQL_OBJECTS = [
        'Doctrine\DBAL\Query\Expression\CompositeExpression',
        'Doctrine\DBAL\Query\QueryBuilder',
    ];

    /**
     * DBAL does not quote the table name or the column keys of these
     * convenience methods, so both are identifiers written into the SQL.
     */
    private const array IDENTIFIER_SINKS = [
        'Doctrine\DBAL\Connection' => ['insert', 'update', 'delete'],
    ];

    /** Method => position and name of each argument whose keys are columns. */
    private const array COLUMN_ARGUMENTS = [
        'insert' => [1 => 'data'],
        'update' => [1 => 'data', 2 => 'criteria'],
        'delete' => [1 => 'criteria'],
    ];

    private const array QUOTE_IDENTIFIER_OWNERS = [
        'Doctrine\DBAL\Connection',
        'Doctrine\DBAL\Platforms\AbstractPlatform',
    ];

    public function __construct(
        private readonly ReflectionProvider $reflection,
    ) {}

    public function getNodeType(): string
    {
        // Expr rather than CallLike: PHPStan replaces `$db->fetchOne(...)` with
        // virtual callable nodes that are not calls.
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof MethodCallableNode || $node instanceof StaticMethodCallableNode) {
            $node = $node->getOriginalNode();
        }
        if ($node instanceof Expr\Array_) {
            return $this->checkCallableArray($node, $scope);
        }
        if ($node instanceof Expr\New_) {
            return $this->checkCompositeExpression($node, $scope);
        }
        if ($node instanceof FuncCall && $node->name instanceof Expr) {
            return $this->checkCalledArray($node, $scope);
        }
        if ($node instanceof Expr\StaticCall) {
            $receiver = $this->staticReceiver($node, $scope);
        } elseif ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
            $receiver = $this->receiver($node->var, $scope);
        } else {
            return [];
        }
        $sinks = [...array_keys(self::STATEMENT_SINKS), ...array_keys(self::FRAGMENT_SINKS), ...array_keys(self::IDENTIFIER_SINKS)];
        if (!$node->name instanceof Identifier) {
            // `$db->{$name}($sql)` cannot be checked, so it is not allowed on a sink.
            foreach ($sinks as $class) {
                if ($this->isA($receiver, $class)) {
                    return [$this->error($node, $class, '?', 'the method name is dynamic')];
                }
            }

            return [];
        }
        $method = $node->name->toLowerString();
        $name = $node->name->toString();
        foreach ([self::STATEMENT_SINKS, self::FRAGMENT_SINKS, self::IDENTIFIER_SINKS] as $table) {
            $owner = $this->owner($receiver, $table, $method);
            if ($owner !== null && $node->isFirstClassCallable()) {
                return [$this->error($node, $owner, $name, 'it is taken as a callable')];
            }
        }

        $owner = $this->owner($receiver, self::STATEMENT_SINKS, $method);
        if ($owner !== null) {
            return $this->checkStatement($node, $scope, $owner, $name);
        }
        $owner = $this->owner($receiver, self::FRAGMENT_SINKS, $method);
        if ($owner !== null) {
            return $this->checkFragments($node, $scope, $owner, $name);
        }
        $owner = $this->owner($receiver, self::IDENTIFIER_SINKS, $method);
        if ($owner !== null) {
            return $this->checkIdentifiers($node, $scope, $owner, $name);
        }

        return [];
    }

    /**
     * The receiver type, treating getNativeConnection() on a DBAL connection
     * as the PDO it returns under pdo_mysql.
     */
    private function receiver(Expr $var, Scope $scope): Type
    {
        if (($var instanceof MethodCall || $var instanceof NullsafeMethodCall)
            && $var->name instanceof Identifier && $var->name->toLowerString() === 'getnativeconnection'
            && $this->isA($scope->getType($var->var), 'Doctrine\DBAL\Connection')) {
            return new ObjectType('PDO');
        }

        return $scope->getType($var);
    }

    /**
     * parent::, self:: and static:: reach the same sinks as $this->.
     */
    private function staticReceiver(Expr\StaticCall $call, Scope $scope): Type
    {
        if (!$call->class instanceof Name) {
            return $scope->getType($call->class)->getObjectTypeOrClassStringObjectType();
        }
        $class = $scope->getClassReflection();
        $name = match ($call->class->toLowerString()) {
            'parent' => $class?->getParentClass()?->getName(),
            'self', 'static' => $class?->getName(),
            default => $call->class->toString(),
        };

        return new ObjectType($name ?? 'stdClass');
    }

    /**
     * `[$db, 'executeQuery']` is a callable wherever it appears: handed to
     * call_user_func() or array_map(), stored and called later, or wrapped by
     * Closure::fromCallable(). The SQL it later receives cannot be seen.
     *
     * @return list<IdentifierRuleError>
     */
    private function checkCallableArray(Expr\Array_ $array, Scope $scope): array
    {
        if (count($array->items) !== 2) {
            return [];
        }
        // By key, so `[1 => 'fetchOne', 0 => $db]` is read like `[$db, 'fetchOne']`.
        $type = $scope->getType($array);
        $method = $type->getOffsetValueType(new ConstantIntegerType(1));
        if ($method->isString()->no()) {
            return [];
        }
        $receiver = $type->getOffsetValueType(new ConstantIntegerType(0));
        $methods = $method->getConstantStrings();
        foreach ([self::STATEMENT_SINKS, self::FRAGMENT_SINKS, self::IDENTIFIER_SINKS] as $table) {
            foreach (array_keys($table) as $class) {
                if (!$this->isA($receiver, $class)) {
                    continue;
                }
                if (count($methods) !== 1) {
                    return [$this->error($array, $class, '?', 'it is called through a callable array')];
                }
                $owner = $this->owner($receiver, $table, strtolower($methods[0]->getValue()));
                if ($owner !== null) {
                    return [$this->error($array, $owner, $methods[0]->getValue(), 'it is called through a callable array')];
                }
            }
        }

        return [];
    }

    /**
     * `$f($sql)` where $f is an array holding a sink object, however the
     * array was built (`$f = [$db]; $f[] = 'fetchOne';`, reversed keys).
     *
     * @return list<IdentifierRuleError>
     */
    private function checkCalledArray(FuncCall $call, Scope $scope): array
    {
        $callee = $scope->getType($call->name);
        if ($callee->isArray()->no()) {
            return [];
        }
        // The object half of the pair; a union with the method name would
        // report no object class.
        $receiver = $callee->getConstantArrays() !== []
            ? $callee->getOffsetValueType(new ConstantIntegerType(0))
            : TypeCombinator::removeNull($callee->getIterableValueType());
        $methods = $callee->getOffsetValueType(new ConstantIntegerType(1))->getConstantStrings();
        foreach ([self::STATEMENT_SINKS, self::FRAGMENT_SINKS, self::IDENTIFIER_SINKS] as $table) {
            foreach (array_keys($table) as $class) {
                if (!$this->isA($receiver, $class)) {
                    continue;
                }
                $owner = count($methods) === 1 ? $this->owner($receiver, $table, strtolower($methods[0]->getValue())) : null;
                if (count($methods) !== 1 || $owner !== null) {
                    return [$this->error($call, $owner ?? $class, count($methods) === 1 ? $methods[0]->getValue() : '?', 'it is called through a callable array')];
                }
            }
        }

        return [];
    }

    /**
     * The CompositeExpression constructor is internal but public; its parts
     * are SQL like the arguments of and() and or().
     *
     * @return list<IdentifierRuleError>
     */
    private function checkCompositeExpression(Expr\New_ $new, Scope $scope): array
    {
        $class = 'Doctrine\\DBAL\\Query\\Expression\\CompositeExpression';
        if (!$new->class instanceof Name || !$this->classIs($scope->resolveName($new->class), $class)) {
            return [];
        }
        foreach (array_slice($new->getArgs(), 1) as $arg) {
            $type = $scope->getNativeType($arg->value);
            if ($arg->unpack ? !$this->isSafeType($type) : !$this->isSqlObject($type) && !$this->isSafe($arg->value, $scope)) {
                return [$this->error($new, $class, '__construct', null)];
            }
        }

        return [];
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function checkIdentifiers(MethodCall|NullsafeMethodCall|Expr\StaticCall $call, Scope $scope, string $owner, string $method): array
    {
        foreach ($call->getArgs() as $position => $arg) {
            if ($arg->unpack) {
                return [$this->error($call, $owner, $method, 'its arguments are unpacked')];
            }
            $named = $arg->name?->toLowerString();
            if ($named === 'table' || ($named === null && $position === 0)) {
                if (!$this->isSafe($arg->value, $scope)) {
                    return [$this->error($call, $owner, $method, 'the table name is not literal')];
                }
                continue;
            }
            $columns = self::COLUMN_ARGUMENTS[strtolower($method)];
            if (($named === null ? isset($columns[$position]) : in_array($named, $columns, true))
                && !$this->hasSafeKeys($scope->getNativeType($arg->value))) {
                return [$this->error($call, $owner, $method, 'a column name is not literal')];
            }
        }

        return [];
    }

    private function hasSafeKeys(Type $type): bool
    {
        // An argument that may not be an array is rejected too: a mixed or
        // decoded value can carry any keys.
        return $type->isArray()->yes()
            && ($type->isIterableAtLeastOnce()->no() || $this->isSafeType($type->getIterableKeyType()));
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function checkStatement(MethodCall|NullsafeMethodCall|Expr\StaticCall $call, Scope $scope, string $owner, string $method): array
    {
        foreach ($call->getArgs() as $position => $arg) {
            if ($arg->unpack) {
                return [$this->error($call, $owner, $method, 'its arguments are unpacked')];
            }
            $named = $arg->name?->toLowerString();
            if ($named === null ? $position !== 0 : !in_array($named, self::SQL_PARAMETER_NAMES, true)) {
                continue;
            }

            return $this->isSafe($arg->value, $scope) ? [] : [$this->error($call, $owner, $method, null)];
        }

        return [];
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function checkFragments(MethodCall|NullsafeMethodCall|Expr\StaticCall $call, Scope $scope, string $owner, string $method): array
    {
        foreach ($call->getArgs() as $arg) {
            if ($arg->unpack) {
                if (!$this->isSafeType($scope->getNativeType($arg->value))) {
                    return [$this->error($call, $owner, $method, 'its arguments are unpacked')];
                }
                continue;
            }
            if ($this->isSqlObject($scope->getNativeType($arg->value)) || $this->isSafe($arg->value, $scope)) {
                continue;
            }

            return [$this->error($call, $owner, $method, null)];
        }

        return [];
    }

    private function isSafe(Expr $expr, Scope $scope): bool
    {
        if ($this->isSafeType($scope->getNativeType($expr))) {
            return true;
        }
        if ($expr instanceof Concat) {
            return $this->isSafe($expr->left, $scope) && $this->isSafe($expr->right, $scope);
        }
        if ($expr instanceof InterpolatedString) {
            foreach ($expr->parts as $part) {
                if (!$part instanceof InterpolatedStringPart && !$this->isSafe($part, $scope)) {
                    return false;
                }
            }

            return true;
        }
        if ($expr instanceof Ternary) {
            // `$a ?: $b` yields $a itself when it is truthy.
            return $this->isSafe($expr->if ?? $expr->cond, $scope) && $this->isSafe($expr->else, $scope);
        }
        if ($expr instanceof Coalesce) {
            return $this->isSafe($expr->left, $scope) && $this->isSafe($expr->right, $scope);
        }
        if ($expr instanceof Match_) {
            foreach ($expr->arms as $arm) {
                if (!$this->isSafe($arm->body, $scope)) {
                    return false;
                }
            }

            return true;
        }
        if ($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) {
            return $this->isCheckedExpression($expr, $scope) || $this->isQuotedAllowlistedIdentifier($expr, $scope)
                || $this->isGeneratedSql($expr, $scope);
        }
        if ($expr instanceof FuncCall) {
            return $this->isSafeFunctionCall($expr, $scope);
        }
        if ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch) {
            return $this->isEnumCaseProperty($expr, $scope);
        }
        if ($expr instanceof Expr\Cast\String_) {
            return $this->isSafe($expr->expr, $scope);
        }

        return false;
    }

    /**
     * PHPStan gives `->value` and `->name` no native type, but a receiver
     * natively typed as an enum can only hold one of its cases, so the case
     * values and names are the complete set.
     */
    private function isEnumCaseProperty(Expr\PropertyFetch|Expr\NullsafePropertyFetch $fetch, Scope $scope): bool
    {
        if (!$fetch->name instanceof Identifier || !in_array($fetch->name->toString(), ['name', 'value'], true)) {
            return false;
        }
        $receiver = $scope->getNativeType($fetch->var);
        if (!$receiver->isEnum()->yes()) {
            return false;
        }

        return $this->isSafeType($scope->getType($fetch));
    }

    /**
     * Array arguments to implode(): array_fill() of a safe value, or an array
     * literal of safe values.
     */
    private function isSafeList(Expr $expr, Scope $scope): bool
    {
        if ($this->isSafeType($scope->getNativeType($expr))) {
            return true;
        }
        if ($expr instanceof FuncCall && $expr->name instanceof Name && !$expr->isFirstClassCallable()) {
            $args = $expr->getArgs();
            if (array_any($args, static fn($arg): bool => $arg->unpack || $arg->name !== null)) {
                return false;
            }

            return match ($expr->name->toLowerString()) {
                'array_fill' => count($args) === 3 && $this->isSafe($args[2]->value, $scope),
                'array_keys', 'array_values' => count($args) === 1 && $this->isSafeList($args[0]->value, $scope),
                default => false,
            };
        }
        if ($expr instanceof Expr\Array_) {
            foreach ($expr->items as $item) {
                // Keys too, for array_keys().
                if ($item->unpack || $item->byRef || !$this->isSafe($item->value, $scope)
                    || ($item->key !== null && !$this->isSafe($item->key, $scope))) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * ExpressionBuilder methods return SQL strings; this rule checks their own
     * arguments where they are called, so their result needs no second look.
     */
    private function isCheckedExpression(MethodCall|NullsafeMethodCall $call, Scope $scope): bool
    {
        if (!$call->name instanceof Identifier) {
            return false;
        }
        $class = 'Doctrine\DBAL\Query\Expression\ExpressionBuilder';

        return in_array($call->name->toLowerString(), self::FRAGMENT_SINKS[$class], true)
            && $this->isA($scope->getType($call->var), $class);
    }

    /**
     * quoteIdentifier() escapes, it does not validate: only a name the source
     * code chose (a literal or one of an allowlist's literals) may be quoted.
     */
    private function isGeneratedSql(MethodCall|NullsafeMethodCall $call, Scope $scope): bool
    {
        if (!$call->name instanceof Identifier || $call->isFirstClassCallable()) {
            return false;
        }
        $receiver = $scope->getType($call->var);
        $name = $call->name->toLowerString();
        // A QueryBuilder's parts are checked where they are added, so its SQL is.
        if ($name === 'getsql' && $this->isA($receiver, 'Doctrine\\DBAL\\Query\\QueryBuilder')) {
            return $call->getArgs() === [];
        }
        // Platform SQL generators quote what they are given only sometimes,
        // so every argument must itself be safe.
        if (str_ends_with($name, 'sql') && $this->isA($receiver, 'Doctrine\\DBAL\\Platforms\\AbstractPlatform')) {
            return array_all($call->getArgs(), fn($arg): bool => !$arg->unpack && $this->isSafe($arg->value, $scope));
        }

        return false;
    }

    private function isQuotedAllowlistedIdentifier(MethodCall|NullsafeMethodCall $call, Scope $scope): bool
    {
        if (!$call->name instanceof Identifier
            || !in_array($call->name->toLowerString(), ['quoteidentifier', 'quotesingleidentifier'], true)) {
            return false;
        }
        $args = $call->getArgs();
        if (count($args) !== 1 || $args[0]->unpack) {
            return false;
        }
        $receiver = $scope->getType($call->var);
        foreach (self::QUOTE_IDENTIFIER_OWNERS as $owner) {
            if ($this->isA($receiver, $owner)) {
                return $this->isLiteralString($scope->getNativeType($args[0]->value));
            }
        }

        return false;
    }

    /**
     * Placeholder lists such as implode(', ', array_fill(0, $n, '?')) and
     * rtrim(str_repeat('?, ', $n), ', '), and sprintf() over safe arguments.
     */
    private function isSafeFunctionCall(FuncCall $call, Scope $scope): bool
    {
        if (!$call->name instanceof Name || $call->isFirstClassCallable()) {
            return false;
        }
        $args = $call->getArgs();
        foreach ($args as $arg) {
            if ($arg->unpack || $arg->name !== null) {
                return false;
            }
        }

        return match ($call->name->toLowerString()) {
            'implode', 'join' => count($args) === 2
                && $this->isSafe($args[0]->value, $scope)
                && $this->isSafeList($args[1]->value, $scope),
            'str_repeat' => count($args) === 2
                && $this->isSafe($args[0]->value, $scope)
                && $scope->getNativeType($args[1]->value)->isInteger()->yes(),
            'sprintf' => $args !== [] && array_all($args, fn($arg): bool => $this->isSafe($arg->value, $scope)),
            'rtrim', 'ltrim', 'trim' => $args !== [] && count($args) <= 2
                && array_all($args, fn($arg): bool => $this->isSafe($arg->value, $scope)),
            'substr' => count($args) >= 2 && count($args) <= 3
                && $this->isSafe($args[0]->value, $scope)
                && array_all(array_slice($args, 1), fn($arg): bool => $scope->getNativeType($arg->value)->isInteger()->yes()),
            default => false,
        };
    }

    private function isSafeType(Type $type): bool
    {
        if ($this->isLiteralString($type) || $type->isInteger()->yes()) {
            return true;
        }
        if ($type->isConstantScalarValue()->yes()) {
            return true;
        }
        if ($type->isArray()->yes()) {
            // Keys matter too: QueryBuilder::values() writes them as column names.
            return $this->isSafeType($type->getIterableKeyType()) && $this->isSafeType($type->getIterableValueType());
        }

        return false;
    }

    private function isLiteralString(Type $type): bool
    {
        return $type->isString()->yes() && $type->isLiteralString()->yes();
    }

    private function isSqlObject(Type $type): bool
    {
        if (!$type->isObject()->yes() || $type->getObjectClassNames() === []) {
            return false;
        }
        foreach ($type->getObjectClassNames() as $class) {
            if (!array_any(self::SQL_OBJECTS, fn(string $allowed): bool => $this->classIs($class, $allowed))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, list<string>> $sinks
     */
    private function owner(Type $receiver, array $sinks, string $method): ?string
    {
        foreach ($sinks as $class => $methods) {
            if (in_array($method, $methods, true) && $this->isA($receiver, $class)) {
                return $class;
            }
        }

        return null;
    }

    /**
     * True when any class the receiver may hold is, or extends, $class: a
     * union of a sink and something else is still a sink.
     */
    private function isA(Type $receiver, string $class): bool
    {
        foreach ($receiver->getObjectClassNames() as $name) {
            if ($this->classIs($name, $class)) {
                return true;
            }
        }

        return false;
    }

    private function classIs(string $name, string $class): bool
    {
        if (strcasecmp($name, $class) === 0) {
            return true;
        }
        if (!$this->reflection->hasClass($name)) {
            return false;
        }

        return $this->reflection->getClass($name)->isSubclassOf($class);
    }

    private function error(MethodCall|NullsafeMethodCall|Expr\StaticCall|Expr\Array_|Expr\New_|FuncCall $call, string $owner, string $method, ?string $why): IdentifierRuleError
    {
        return RuleErrorBuilder::message(sprintf(
            'SQL passed to %s::%s() is built from a runtime value%s. Bind values as parameters (ArrayParameterType for IN lists) and take identifiers from a literal allowlist.',
            $owner,
            $method,
            $why === null ? '' : ' (' . $why . ')',
        ))->identifier(self::IDENTIFIER)->line($call instanceof MethodCall || $call instanceof NullsafeMethodCall || $call instanceof Expr\StaticCall ? $call->name->getStartLine() : $call->getStartLine())->build();
    }
}
