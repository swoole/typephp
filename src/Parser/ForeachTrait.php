<?php

/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Parser;

use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Foreach_;
use TypePhp\Type;

trait ForeachTrait
{
    protected function parseForeachItemAsList(string $listTmpVar, array $listItems): string
    {
        $code = '';
        foreach ($listItems as $k => $item) {
            if (!$item) {
                continue;
            }
            if ($item instanceof ArrayItem) {
                if ($item->byRef) {
                    $this->fatalError($item, 'Foreach list destructuring cannot bind items by reference');
                }
                if ($item->value instanceof Expr\List_) {
                    $key = $item->key ? $this->parseArrayKey($item->key, true) : (string) $k;
                    $nestedTmpVar = $this->genTmpVarName();
                    $this->addLocalVar($nestedTmpVar, Type::VAR);
                    $code .= $this->getIndent() . $nestedTmpVar . ' = ' . $listTmpVar . '.item(' . $key . ');' . PHP_EOL;
                    $code .= $this->parseForeachItemAsList($nestedTmpVar, $item->value->items);
                    continue;
                }
                $value = new Expr\ArrayDimFetch(
                    new Expr\Variable($listTmpVar, $item->getAttributes()),
                    $item->key ?? new Int_($k, $item->getAttributes()),
                    $item->getAttributes(),
                );
                if ($this->isTypedForeachTarget($item->value)) {
                    [$slot, $write] = $this->typedForeachBinding($item->value);
                    $code .= $this->getIndent() . $slot . ' = ' . $this->parseExprAsValue($value) . ';' . PHP_EOL . $write;
                } else {
                    $code .= $this->getIndent() . $this->parseDestructuringWrite($item->value, $value) . ';' . PHP_EOL;
                }
            } else {
                $this->fatalError($item, 'Unsupported foreach item type');
            }
        }
        return $code;
    }

    protected function parseForeachBody(Foreach_ $node): string
    {
        return $this->parseStmts($node->stmts);
    }

    private function isTypedForeachTarget(Expr $target): bool
    {
        return $target instanceof Expr\ArrayDimFetch
            && ($this->getTypedArrayAccessDefinition($target) !== null
                || $this->getTypedArrayPropertyDefinition($target->var) !== null);
    }

    /** Keep the key expression and its temporaries inside the loop. */
    private function typedForeachBinding(Expr $target, string $type = Type::VAR, string $class = ''): array
    {
        $slot = $this->addTmpVar($type);
        if ($class !== '') {
            $this->addObject($slot, $class);
        }
        $value = new Expr\Variable($slot, $target->getAttributes());
        [$write, $before, $after] = $this->captureStmtLines(fn() => $this->parseDestructuringWrite($target, $value));
        return [$slot, $this->formatCapturedStmtLines($before)
            . $this->getIndent() . $write . ';' . PHP_EOL . $this->formatCapturedStmtLines($after)];
    }

    /** @return array{?string, string} Key slot and any conversion that must precede reading the value. */
    private function parseForeachKeyBinding(Foreach_ $node, string $iterator): array
    {
        if ($node->keyVar === null) {
            return [null, ''];
        }

        if ($this->isTypedForeachTarget($node->keyVar)) {
            return $this->typedForeachBinding($node->keyVar);
        }
        $key = $this->parseIdentifier($node->keyVar);
        if ($this->isVarExpr($node->keyVar) && $this->hasVar($key) && $this->getRawVarType($key) !== Type::VAR) {
            $tmp = $this->addTmpVar(Type::VAR);
            $write = $this->parseDestructuringWrite(
                $node->keyVar,
                new Expr\Variable($tmp, $node->keyVar->getAttributes()),
            );
            return [$tmp, $this->getIndent() . $write . ';' . PHP_EOL];
        }
        $this->checkVar($node, $key);
        if (!$this->isVarExpr($node->keyVar)) {
            return [null, $this->getIndent() . "{$key} = {$iterator}.key();" . PHP_EOL];
        }
        return [$key, ''];
    }

    /** @return array{?string, string} Variant slot to fill, followed by the remaining target write. */
    private function parseForeachValueBinding(Foreach_ $node, string $iterator): array
    {
        $valueExpr = $iterator . '.value()';
        if ($node->valueVar instanceof Expr\List_) {
            if ($node->byRef) {
                $this->fatalError($node, 'Foreach by reference cannot use list destructuring');
            }
            $slot = $this->addTmpVar(Type::VAR);
            $write = $this->parseForeachItemAsList($slot, $node->valueVar->items);
            return [$slot, $write];
        }

        if ($node->byRef && !$this->isVarExpr($node->valueVar)) {
            $this->fatalError($node, 'Foreach by reference only supports variable as value');
        }

        if ($this->isTypedForeachTarget($node->valueVar)) {
            return $this->typedForeachBinding($node->valueVar);
        }
        if ($this->isArrayDimFetch($node->valueVar)) {
            $array = $this->parseIdentifier($node->valueVar->var);
            if (!$this->hasVar($array) or $node->valueVar->dim === null) {
                $this->unsupportedSyntax($node->valueVar);
            }
            $dim = $this->parseIdentifier($node->valueVar->dim);
            return [null, $this->getIndent() . "{$array}.offsetSet({$dim}, {$valueExpr});" . PHP_EOL];
        }

        $valueVar = $this->isPropertyFetch($node->valueVar)
            ? $this->parseWritableIdentifier($node->valueVar)
            : $this->parseIdentifier($node->valueVar);
        if ($node->byRef) {
            if (!$this->hasVar($valueVar)) {
                $this->addLocalVar($valueVar, Type::REF);
            } elseif ($this->getVarType($valueVar) !== Type::REF && $this->getVarType($valueVar) !== Type::VAR) {
                $this->fatalError($node, 'Cannot bind foreach reference to native variable of type ' . $this->getVarType($valueVar));
            }
            return [null, $this->getIndent() . "{$iterator}.assignValueRef({$valueVar});" . PHP_EOL];
        }

        if (!$this->isVarExpr($node->valueVar)
            || ($this->hasVar($valueVar) && $this->getVarType($valueVar) === Type::REF)
        ) {
            return [null, $this->getIndent() . "{$valueVar} = {$valueExpr};" . PHP_EOL];
        }
        if (!$this->hasVar($valueVar) || $this->getRawVarType($valueVar) === Type::VAR) {
            $this->checkVar($node, $valueVar);
            return [$valueVar, ''];
        }

        // Fill the existing mixed temporary directly. The AST assignment still
        // owns all conversions and declared-type checks for the reused local.
        $slot = $this->addTmpVar(Type::VAR);
        $write = $this->parseDestructuringWrite(
            $node->valueVar,
            new Expr\Variable($slot, $node->valueVar->getAttributes()),
        );
        return [$slot, $this->getIndent() . $write . ';' . PHP_EOL];
    }

    /** @return array{string, string} Loop condition and assignments at the start of each iteration. */
    private function parseForeachStep(Foreach_ $node, string $iterator, ?string $snapshotType): array
    {
        $direct = $snapshotType === Type::ARRAY || $snapshotType === Type::VAR;
        [$key, $keyWrite] = $this->parseForeachKeyBinding($node, $iterator);
        [$value, $valueWrite] = $this->parseForeachValueBinding($node, $iterator);
        $budget = 16;
        if ($node->valueVar instanceof Expr\List_ && !$this->isWasiTarget()
            && ($targets = $this->packedListTargets($node->valueVar, $budget)) !== null) {
            $fallback = $this->indentStr . str_replace(PHP_EOL, PHP_EOL . $this->indentStr, rtrim($valueWrite)) . PHP_EOL;
            if ($snapshotType === Type::ARRAY && !$node->keyVar) {
                $step = $this->getIndent() . "if (!typephp_try_unpack_next({$iterator}, {$value}, {$targets})) {" . PHP_EOL
                    . $this->getIndent(2) . "if (!{$iterator}.nextPackedValue({$value})) break;" . PHP_EOL
                    . $fallback . $this->getIndent() . '}' . PHP_EOL;
                return ['true', $step];
            }
            $valueWrite = $this->getIndent() . "if (!typephp_unpack_scalars({$value}, {$targets})) {" . PHP_EOL
                . $fallback . $this->getIndent() . '}' . PHP_EOL;
        }

        if ($node->byRef && !$node->keyVar && $node->valueVar instanceof Expr\Variable
            && is_string($node->valueVar->name) && !$this->isWasiTarget()) {
            $target = $this->parseIdentifier($node->valueVar);
            return ["{$iterator}.nextValueRef({$target})", ''];
        }

        // A key conversion can run user code or throw. Never fetch the value
        // ahead of such a write.
        if ($direct && $keyWrite === '' && $value !== null) {
            $pair = $snapshotType === Type::ARRAY ? 'nextPackedKeyValue' : 'nextKeyValue';
            $next = $key === null
                ? "{$iterator}.nextPackedValue({$value})"
                : "{$iterator}.{$pair}({$key}, {$value})";
            return [$next, $valueWrite];
        }

        if ($direct && $key !== null && $value !== null) {
            $read = $this->getIndent() . "{$iterator}.assignCurrentValue({$value});" . PHP_EOL;
            return ["{$iterator}.nextKey({$key})", $keyWrite . $read . $valueWrite];
        }

        $assignments = $keyWrite;
        if ($key !== null) {
            $assignments = $this->getIndent() . "{$key} = {$iterator}.key();" . PHP_EOL . $assignments;
        }
        if ($value !== null) {
            $assignments .= $this->getIndent() . "{$value} = {$iterator}.value();" . PHP_EOL;
        }
        return ["{$iterator}.next()", $assignments . $valueWrite];
    }

    /** Return only plain, unaliased local targets for a pure integer reduction. */
    private function packedIntegerReductionArgs(Foreach_ $node): string
    {
        if ($this->debug || $this->isWasiTarget() || count($node->stmts) !== 1
            || !$node->stmts[0] instanceof Expression || !$node->stmts[0]->expr instanceof Expr\AssignOp\Plus) {
            return '';
        }
        $add = $node->stmts[0]->expr;
        if (!$add->var instanceof Expr\Variable || !is_string($add->var->name)
            || !$add->expr instanceof Expr\Variable || !$node->valueVar instanceof Expr\Variable
            || $node->valueVar->name !== $add->expr->name
            || $this->getNativeScalarOperandType($add->var, $sum = $this->parseIdentifier($add->var)) !== Type::INT) {
            return '';
        }
        $args = [$sum];
        foreach ([$node->valueVar, $node->keyVar] as $target) {
            if ($target === null) {
                continue;
            }
            if (!$target instanceof Expr\Variable || !is_string($target->name)
                || !$this->isPlainMixedLocal($target, $name = $this->parseIdentifier($target))) {
                return '';
            }
            $args[] = ($target === $node->keyVar ? '&' : '') . $name;
        }
        return implode(', ', $args);
    }

    protected function parseForeachIterable(
        Foreach_ $node,
        string $iterable,
        ?string $sourceType = null,
    ): string {
        $iterator = $this->genTmpVarName();
        $byRef = $node->byRef ? 'true' : 'false';
        $scope = $this->class ? $this->getLocalClassEntryPtr($this->getFullClassName()) : 'nullptr';
        $snapshotType = $node->byRef ? null : $sourceType;
        $declaration = match ($snapshotType) {
            Type::ARRAY => "php::ArraySnapshotIterator {$iterator}{{$iterable}, {$scope}};",
            Type::VAR => "auto {$iterator} = php::ForeachIterator::byValue({$iterable}, {$scope});",
            default => "php::ForeachIterator {$iterator}{{$iterable}, {$byRef}, {$scope}};",
        };
        $guard = '';
        $code = $this->withIndentedBlock(function () use ($node, $iterator, $declaration, $snapshotType, $iterable, &$guard): string {
            [$next, $assignments, $body] = $this->withIndentedBlock(function () use ($node, $iterator, $snapshotType): array {
                [$next, $assignments] = $this->parseForeachStep($node, $iterator, $snapshotType);
                return [$next, $assignments, $this->parseForeachBody($node)];
            });

            $reduction = in_array($snapshotType, [Type::VAR, Type::ARRAY], true) && $assignments === ''
                ? $this->packedIntegerReductionArgs($node) : '';
            if ($reduction !== '' && $snapshotType === Type::VAR && $this->isPlainMixedLocal($node->expr, $iterable)) {
                $guard = 'if (!typephp_try_sum_packed(' . $iterable . ', ' . $reduction . ')) ';
            }
            $code = $this->getIndent() . $declaration . PHP_EOL;
            if ($reduction !== '' && $snapshotType === Type::ARRAY) {
                $code .= $this->getIndent() . $iterator . '.accumulatePackedIntegers(' . $reduction . ');' . PHP_EOL;
            }
            $code .= $this->getIndent() . "while ({$next}) {" . PHP_EOL;
            $code .= $assignments;
            $code .= $this->parseBeforeStmtLines();
            $code .= $body;
            return $code . $this->getIndent() . '}';
        });
        return $guard . '{' . PHP_EOL . $code . PHP_EOL . $this->getIndent() . '}';
    }

    protected function parseForeachIterableRef(Foreach_ $node): ?string
    {
        $expr = $node->expr;
        if ($expr instanceof Expr\PropertyFetch) {
            return $this->emitDynamicPropertyFetchRef($expr, $node);
        }

        if ($expr instanceof Expr\StaticPropertyFetch) {
            return $this->emitStaticPropertyFetchRef($expr, $node);
        }

        if ($expr instanceof Expr\ArrayDimFetch) {
            if ($expr->dim === null) {
                $this->fatalError($expr, 'Cannot use [] for reading');
            }
            $array = $this->parseWritableIdentifier($expr->var);
            return $array . '.itemRef(' . $this->parseIdentifier($expr->dim) . ')';
        }

        return null;
    }

    private function parseStacklessArrayForeach(Foreach_ $node, string $cursor): string
    {
        $source = $this->parseIdentifier($node->expr);
        $value = $this->parseIdentifier($node->valueVar);
        $this->checkVar($node, $value);
        $args = $value;
        if ($node->keyVar) {
            $key = $this->parseIdentifier($node->keyVar);
            $this->checkVar($node, $key);
            $args .= ', &' . $key;
        }
        return $cursor . '.begin(' . $source . ');' . PHP_EOL
            . $this->getIndent() . 'while (' . $cursor . '.next(' . $args . ')) {' . PHP_EOL
            . $this->parseBlockStmts($node->stmts)
            . $this->getIndent() . '}' . PHP_EOL
            . $this->getIndent() . $cursor . '.reset();';
    }

    protected function parseForeach(Foreach_ $node): string
    {
        foreach ([$node->keyVar, $node->valueVar] as $target) {
            if ($target === null) {
                continue;
            }
            if ($this->isFixedContainerBinding($target)) {
                $this->fatalError($target, 'Foreach cannot replace a container binding');
            }
            if ($this->context->callbackSignatures || $target instanceof Expr\ArrayDimFetch) {
                $this->assertImmutableMutationTarget($target);
            }
        }
        if (($enum = $this->nativeEnumCasesClass($node->expr)) !== '') {
            return $this->parseNativeEnumForeach($node, $enum);
        }
        if ($this->context->stacklessGenerator) {
            return $this->parseStacklessArrayForeach($node, $this->context->stacklessGenerator->cursors[spl_object_id($node)]);
        }
        if (($access = $this->temporaryContainerAccess($node->expr)) !== null && !$access[2]) {
            if (($loop = $this->tryFuseStdForeach($node)) !== null) {
                return $loop;
            }
            return $this->withTemporaryContainer($access, fn(string $ref) => $this->parseForeachStdContainer($node, $ref), true);
        }
        if (($container = $this->stdContainerOperand($node->expr)) !== null) {
            return $this->parseForeachStdContainer($node, $container);
        }
        if (($typedArray = $this->getTypedArrayDefinition($node->expr)) !== null) {
            return $this->parseTypedArrayForeach($node, $typedArray);
        }
        $typedProperty = $this->getTypedArrayPropertyDefinition($node->expr);
        if ($typedProperty !== null && !$node->byRef && $this->canBindTypedPropertyForeachTargets($node, $typedProperty)) {
            return $this->parseTypedArrayForeach($node, $typedProperty, true);
        }
        if ($node->byRef) {
            $this->assertImmutableMutationTarget($node->expr);
            $this->assertTypedArrayReferenceForbidden($node->expr);
        }
        $nativeClass = $this->detectClassOfExpr($node->expr);
        if ($this->isNativeObjectClass($nativeClass)) {
            if ($this->nativeClassImplementsInterface($nativeClass, 'Iterator')) {
                return $this->parseForeachNativeIterator($node, $node->expr, $nativeClass);
            }
            if ($this->nativeClassImplementsInterface($nativeClass, 'IteratorAggregate')) {
                return $this->parseForeachNativeAggregate($node, $node->expr, $nativeClass);
            }
            $this->fatalError(
                $node->expr,
                "Native class `{$nativeClass}` must implement `Iterator` or `IteratorAggregate` to use foreach",
            );
        }
        if ($this->isVarExpr($node->expr)) {
            $name = $this->parseIdentifier($node->expr);
            if ($this->hasVar($name)) {
                $type = $this->getVarType($name);
                // A by-reference foreach must operate on the original variable.
                // Copying a dynamically typed iterable into a temporary triggers
                // normal PHP array COW, so references would update only that
                // temporary instead of the source variable. ForeachIterator
                // performs the runtime array/object validation itself.
                if ($type === Type::ARRAY
                    || $type === Type::OBJECT
                    || ($node->byRef && ($type === Type::VAR || $type === Type::REF))
                ) {
                    return $this->parseForeachIterable($node, $name, $type);
                }
            }
        }

        // The cursor takes its own snapshot before the first target write.
        // Field probes evaluate magic accessors once and own their result.
        if (!$node->byRef && ($source = $this->mixedReadValue($node->expr)) !== null) {
            return $this->parseBeforeStmtLines() . $this->parseForeachIterable($node, $source, Type::VAR);
        }

        $code = '';
        $expr = $node->byRef ? $this->parseForeachIterableRef($node) : null;
        $iterableType = $expr === null ? Type::VAR : Type::REF;
        $expr ??= $this->parseIdentifier($node->expr);
        if (!$node->byRef && $this->getLoweredExpressionType($node->expr) === Type::ARRAY) {
            $iterableType = Type::ARRAY;
        }
        $code .= $this->parseBeforeStmtLines() . PHP_EOL;

        $iterableVar = $iterableType === Type::ARRAY
            ? $this->addArrayValueTmpVar() : $this->addTmpVar($iterableType);

        $code .= $iterableVar . ' = ' . $expr . ';' . PHP_EOL;
        $code .= $this->parseForeachIterable($node, $iterableVar, $iterableType === Type::ARRAY ? Type::ARRAY : null);

        return $code;
    }

    private function canBindTypedPropertyForeachTargets(Foreach_ $node, array $definition): bool
    {
        $keyName = null;
        foreach ([[$node->keyVar, $definition['keyType'], ''],
            [$node->valueVar, $definition['type'], $definition['class'] ?? '']] as [$target, $type, $class]) {
            if ($target === null) {
                continue;
            }
            if (!$this->isVarExpr($target)) {
                return false;
            }
            $name = $this->parseVariable($target);
            if ($name === $keyName || isset($this->context->varTypeDegradations[$name])) {
                return false;
            }
            if ($this->hasVar($name) && ($this->getRawVarType($name) !== $type
                || ($class !== '' && $this->getDeclaredObjectType($name) !== $class))) {
                return false;
            }
            $keyName = $name;
        }
        return true;
    }
}
