<?php

/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\If_;
use TypePhp\Analysis\ValueFlow\LocalBindings;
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
                $value = new Expr\ArrayDimFetch(
                    new Expr\Variable($listTmpVar, $item->getAttributes()),
                    $item->key ?? new Int_($k, $item->getAttributes()),
                    $item->getAttributes(),
                );
                if ($item->value instanceof Expr\List_) {
                    // Acquire the parent once, using the same owned read as a leaf.
                    $slot = $this->addTmpVar(Type::VAR);
                    $target = new Expr\Variable($slot, $item->getAttributes());
                    $code .= $this->getIndent() . $this->parseDestructuringWrite($target, $value) . ';' . PHP_EOL;
                    $code .= $this->parseForeachItemAsList($slot, $item->value->items);
                } elseif ($this->isTypedForeachTarget($item->value)) {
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
        return $this->parseStmts($node->stmts, $this->loopBodyScope());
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
        $probe = null;
        if ($snapshotType === Type::ARRAY && !$node->keyVar && $value !== null && $valueWrite !== ''
            && !$this->debug && !$this->isWasiTarget() && !$this->isNanoMode() && !$this->context->inClosure
            && !$this->functionDef?->generator && $this->allowLocalClassEntryHoisting
            && $node->valueVar instanceof Expr\Variable && $this->isPureCompositionValue($node->valueVar, Type::OBJECT)) {
            $class = $this->detectDeclaredClassOfExpr($node->valueVar);
            if ($this->hasClass($class) && !$this->isNativeObjectClass($class)) {
                $probe = $iterator . '.tryBindObject(' . $this->parseIdentifier($node->valueVar) . ', '
                    . $value . ', ' . $this->getLocalClassEntryPtr($class) . ')';
            }
        }
        $budget = 16;
        if ($node->valueVar instanceof Expr\List_ && !$this->isWasiTarget()
            && ($targets = $this->packedListTargets($node->valueVar, $budget)) !== null) {
            if ($snapshotType === Type::ARRAY && !$node->keyVar) {
                $probe = "typephp_try_unpack_next({$iterator}, {$value}, {$targets})";
            } else {
                $fallback = $this->indentStr . str_replace(PHP_EOL, PHP_EOL . $this->indentStr, rtrim($valueWrite)) . PHP_EOL;
                $valueWrite = $this->getIndent() . "if (!typephp_unpack_scalars({$value}, {$targets})) {" . PHP_EOL
                    . $fallback . $this->getIndent() . '}' . PHP_EOL;
            }
        }
        if ($probe !== null) {
            $fallback = $this->indentStr . str_replace(PHP_EOL, PHP_EOL . $this->indentStr, rtrim($valueWrite)) . PHP_EOL;
            $step = $this->getIndent() . "if (!{$probe}) {" . PHP_EOL
                . $this->getIndent(2) . "if (!{$iterator}.nextPackedValue({$value})) break;" . PHP_EOL
                . $fallback . $this->getIndent() . '}' . PHP_EOL;
            return ['true', $step];
        }

        if ($node->byRef && $node->valueVar instanceof Expr\Variable && is_string($node->valueVar->name)
            && !$this->isWasiTarget()) {
            if (!$node->keyVar) {
                $target = $this->parseIdentifier($node->valueVar);
                return ["{$iterator}.nextValueRef({$target})", ''];
            }
            if ($key !== null && $keyWrite === '' && $node->keyVar instanceof Expr\Variable
                && $this->isPlainMixedLocal($node->keyVar, $key) && $node->valueVar->name !== $node->keyVar->name) {
                $target = $this->parseIdentifier($node->valueVar);
                return ["{$iterator}.nextKeyValueRef({$key}, {$target})", ''];
            }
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

    private function castLengthOperand(Expr $call): ?Expr
    {
        if (!$call instanceof Expr\FuncCall || !$call->name instanceof Name || count($call->args) !== 1
            || !($arg = $call->args[0]) instanceof Node\Arg || $arg->name || $arg->unpack || $arg->byRef
            || !($cast = $arg->value) instanceof Expr\Cast\String_ || $call->getAttribute('typephpAsync')
            || $this->context->getMaterializedExpression($cast) !== null
            || $this->context->getMaterializedExpression($call) !== null) {
            return null;
        }
        if (!$this->rowCall($call, 'strlen', 1, 1)
            && (!(($fn = $this->resolveCalledFunctionDef($call))?->stringLengthLeaf)
                || $fn->sourceFile !== $this->file || $fn->nativeOnly)) {
            return null;
        }
        return $cast->expr;
    }

    private function lookupSumGuard(Foreach_ $node, string $source): string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->context->inClosure || $this->functionDef?->generator
            || $node->keyVar || count($node->stmts) !== 1 || !$node->stmts[0] instanceof Expression
            || !$node->expr instanceof Expr\Variable || !$this->isPureCompositionValue($node->expr, Type::ARRAY)
            || $this->getTypedArrayDefinition($node->expr) !== null || ($target = $this->rowLocal($node->valueVar)) === null
            || !($add = $node->stmts[0]->expr) instanceof Expr\AssignOp\Plus || !$add->var instanceof Expr\Variable
            || !$this->isNativeIntegerValue($add->var) || !($term = $add->expr) instanceof Expr\BinaryOp\Coalesce
            || !$term->right instanceof Int_ || !$this->isNativeIntegerValue($term->right)
            || !($read = $term->left) instanceof Expr\ArrayDimFetch || !$read->dim || $this->rowLocal($read->dim) !== $target
            || !$read->var instanceof Expr\Variable || !$this->isPureCompositionValue($read->var, Type::ARRAY)
            || $this->getTypedArrayDefinition($read->var) !== null || $this->context->getMaterializedExpression($term) !== null
            || $this->context->getMaterializedExpression($read) !== null) {
            return '';
        }
        return 'if (!typephp_try_sum_lookups(' . $source . ', ' . $this->parseIdentifier($read->var) . ', '
            . $this->parseIdentifier($term->right) . ', ' . $this->parseIdentifier($add->var) . ', ' . $target . ')) ';
    }

    private function lengthSumGuard(Foreach_ $node, string $source): string
    {
        if ($node->keyVar || !$this->canOptimizeRowBuiltins() || $this->context->inClosure || $this->functionDef?->generator
            || !$node->expr instanceof Expr\Variable || !$this->isPureCompositionValue($node->expr, Type::ARRAY)
            || count($node->stmts) !== 1 || !$node->stmts[0] instanceof Expression
            || !($add = $node->stmts[0]->expr) instanceof Expr\AssignOp\Plus
            || !$add->var instanceof Expr\Variable || !$this->isNativeIntegerValue($add->var)
            || !($value = $this->castLengthOperand($add->expr)) instanceof Expr\Variable
            || !$node->valueVar instanceof Expr\Variable || $value->name !== $node->valueVar->name
            || ($target = $this->rowLocal($value)) === null) {
            return '';
        }
        return 'if (!typephp_try_sum_lengths(' . $source . ', ' . $this->parseIdentifier($add->var) . ', ' . $target . ')) ';
    }

    /** Fold a value combined with an independent counter or the byte length of a string key. */
    private function weightedSumGuard(Foreach_ $node, string $source): string
    {
        if ($this->debug || $this->isWasiTarget() || $this->context->inClosure || $this->isNanoMode()
            || $this->bigintTypes || $this->decimalTypes || $this->functionDef?->generator
            || count($node->stmts) !== ($node->keyVar ? 1 : 2)
            || (!$node->expr instanceof Expr\StaticPropertyFetch
                && (!$node->expr instanceof Expr\Variable || !$this->isPureCompositionValue($node->expr, Type::ARRAY)))
            || ($target = $this->rowLocal($node->valueVar)) === null
            || !$node->stmts[0] instanceof Expression || !($add = $node->stmts[0]->expr) instanceof Expr\AssignOp\Plus
            || !$this->isNativeIntegerValue($add->var) || !$add->var instanceof Expr\Variable
            || !($term = $add->expr) instanceof Expr\BinaryOp || $this->context->getMaterializedExpression($term) !== null) {
            return '';
        }
        $op = match ($term->getOperatorSigil()) {
            '+' => 'intAddOverflow',
            '-' => 'intSubOverflow',
            '*' => 'intMulOverflow',
            default => null,
        };
        if ($op === null) {
            return '';
        }
        $value = $term->left;
        $weight = $term->right;
        if ($op !== 'intSubOverflow' && $this->rowLocal($weight) === $target) {
            [$value, $weight] = [$weight, $value];
        }
        if ($this->rowLocal($value) !== $target) {
            return '';
        }
        $sum = $this->parseIdentifier($add->var);
        if ($node->keyVar) {
            $key = $this->rowLocal($node->keyVar);
            if (!$key || $key === $target || !$this->isContextBuiltinCall($weight, 'strlen', 1, 1)
                || $weight->getAttribute('typephpAsync') || $this->context->getMaterializedExpression($weight) !== null
                || !($cast = $weight->args[0]->value) instanceof Expr\Cast\String_
                || $this->rowLocal($cast->expr) !== $key) {
                return '';
            }
            return "if (!typephp_try_sum_associative<php::detail::$op>($source, $sum, $target, &$key)) ";
        }
        if (!$weight instanceof Expr\Variable || !$this->isNativeIntegerValue($weight)
            || !$node->stmts[1] instanceof Expression || $weight->name === $add->var->name) {
            return '';
        }
        $inc = $node->stmts[1]->expr;
        if ((!$inc instanceof Expr\PostInc && !$inc instanceof Expr\PreInc)
            || !$inc->var instanceof Expr\Variable || $inc->var->name !== $weight->name) {
            return '';
        }
        $counter = $this->parseIdentifier($weight);
        return "if (!typephp_try_sum_counted<php::detail::$op>($source, $sum, $target, $counter)) ";
    }

    /** A repeated lookup must be independent of the changing foreach bindings. */
    private function stableForeachProperty(Expr $field): ?string
    {
        if (!$field instanceof Expr\PropertyFetch || (!$field->var instanceof Expr\Variable
            && !($field->var instanceof Expr\PropertyFetch && $field->var->var instanceof Expr\Variable))) {
            return null;
        }
        return $this->propertyArrayProbe($field);
    }

    private function sameForeachProperty(Expr $source, Expr $read): bool
    {
        if ($source instanceof Expr\PropertyFetch && $read instanceof Expr\PropertyFetch) {
            return ($site = $this->stableForeachProperty($source)) !== null && $site === $this->stableForeachProperty($read);
        }
        // The key and value bindings change on each iteration. Only compare
        // repeatable paths whose subscripts cannot depend on those bindings.
        return $source instanceof Expr\ArrayDimFetch && $read instanceof Expr\ArrayDimFetch
            && $source->var instanceof Expr\PropertyFetch && $read->var instanceof Expr\PropertyFetch
            && $this->isRowFieldKey($source->dim) && $this->isRowFieldKey($read->dim)
            && ($site = $this->arrayPropertySite($source->var)) !== null && $site === $this->arrayPropertySite($read->var)
            && $this->parseIdentifier($source->dim) === $this->parseIdentifier($read->dim);
    }

    private function isForeachEntry(Expr $read, Expr $source, string $target, ?string $key): bool
    {
        if ($this->context->getMaterializedExpression($read) !== null) {
            return false;
        }
        return $this->rowLocal($read) === $target || ($key !== null && $read instanceof Expr\ArrayDimFetch
            && $read->dim && $this->rowLocal($read->dim) === $key && $this->sameForeachProperty($source, $read->var));
    }

    /** Only hoist paths that are independent of both foreach bindings. */
    private function foreachLookupTable(Expr $expr): ?string
    {
        if ($expr instanceof Expr\ArrayDimFetch && $this->isRowFieldKey($expr->dim)
            && $this->stableForeachProperty($expr->var) !== null) {
            return $this->propertyDimensionProbe($expr);
        }
        return $this->stableForeachProperty($expr);
    }

    private function keyedLookupGuard(Foreach_ $node, ?string $keys): string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->context->inClosure || $this->functionDef?->generator
            || count($node->stmts) !== 1 || !$node->stmts[0] instanceof Expression
            || !($add = $node->stmts[0]->expr) instanceof Expr\AssignOp\Plus
            || !$add->var instanceof Expr\Variable || !$this->isNativeIntegerValue($add->var)
            || !($binding = $keys !== null ? $node->valueVar : $node->keyVar)
            || ($key = $this->rowLocal($binding)) === null) {
            return '';
        }
        $target = $keys !== null ? null : $this->rowLocal($node->valueVar);
        if ($keys === null && ($target === null || $target === $key)) {
            return '';
        }
        $length = $this->castLengthOperand($add->expr);
        $read = $length ?? $add->expr;
        $default = '';
        if ($read instanceof Expr\BinaryOp\Coalesce) {
            $fallback = $read->right;
            if ($length && $fallback instanceof Node\Scalar\String_) {
                $default = ', {' . strlen($fallback->value) . ', true}';
            } elseif (!$length && $fallback instanceof Int_ && $this->isNativeIntegerValue($fallback)) {
                $default = ', {' . $this->parseIdentifier($fallback) . ', true}';
            } else {
                return '';
            }
            $read = $read->left;
        }
        $slot = $this->genTmpVarName();
        $probe = $slot;
        if ($read instanceof Expr\ArrayDimFetch && $this->isRowFieldKey($read->dim)) {
            $field = $this->parseIdentifier($read->dim);
            $probe = 'php::detail::probeDim(' . $slot . ', ' . $field . ')';
            $read = $read->var;
        }
        if (!$read instanceof Expr\ArrayDimFetch || !$read->dim || $this->rowLocal($read->dim) !== $key
            || ($other = $this->foreachLookupTable($read->var)) === null
            || ($source = $keys ?? $this->foreachLookupTable($node->expr)) === null) {
            return '';
        }
        return 'typephp_try_fold_keys(' . $source . ', ' . $other . ', ' . $this->parseIdentifier($add->var)
            . ', ' . $key . ', ' . ($target !== null ? '&' . $target : 'nullptr')
            . ', [&](const zval *' . $slot . ') { return ' . ($length ? 'typephp_cast_length' : 'typephp_integer_dim')
            . '(' . $probe . $default . '); })';
    }

    /** Validate the complete keyed copy before changing any destination bucket. */
    private function keyedCopySumGuard(Foreach_ $node): string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->context->inClosure || $this->functionDef?->generator
            || !$node->keyVar || ($key = $this->rowLocal($node->keyVar)) === null
            || ($value = $this->rowLocal($node->valueVar)) === null || $value === $key
            || count($node->stmts) !== 2 || !$node->stmts[0] instanceof Expression || !$node->stmts[1] instanceof Expression
            || !($store = $node->stmts[0]->expr) instanceof Expr\Assign
            || !($to = $store->var) instanceof Expr\ArrayDimFetch || !$to->dim || $this->rowLocal($to->dim) !== $key
            || !$to->var instanceof Expr\PropertyFetch || !$to->var->var instanceof Expr\PropertyFetch
            || !($add = $node->stmts[1]->expr) instanceof Expr\AssignOp\Plus
            || !$add->var instanceof Expr\Variable || !$this->isNativeIntegerValue($add->var)
            || !($read = $add->expr) instanceof Expr\ArrayDimFetch || !$read->dim || $this->rowLocal($read->dim) !== $key
            || !$this->sameForeachProperty($to->var, $read->var)
            || ($site = $this->chainedPropertySite($to->var, Type::ARRAY)) === null
            || ($source = $this->stableForeachProperty($node->expr)) === null) {
            return '';
        }
        $rhs = $store->expr;
        $delta = '';
        if ($rhs instanceof Expr\BinaryOp\Plus && $rhs->right instanceof Int_ && $this->isNativeIntegerValue($rhs->right)) {
            $delta = ', ' . $this->parseIdentifier($rhs->right);
            $rhs = $rhs->left;
        }
        if ($this->rowLocal($rhs) !== $value) {
            return '';
        }
        return 'if (!typephp_try_copy_sum(' . $source . ', php::detail::writableChildArray(' . $site . '), '
            . $key . ', ' . $value . ', ' . $this->parseIdentifier($add->var) . $delta . ')) ';
    }

    /** The last chunk remains visible after the loop. Earlier chunks never escape. */
    private function chunkSumGuard(Foreach_ $node): string
    {
        if ($node->byRef || $node->keyVar || !$this->canOptimizeRowBuiltins()
            || $this->context->inClosure || $this->functionDef?->generator || $this->context->statements->hasPending()
            || !$this->rowCall($node->expr, 'array_chunk', 2, 2)
            || !($size = $node->expr->args[1]->value) instanceof Int_ || $size->value <= 0 || $size->value > 1024
            || !$this->isNativeIntegerValue($size) || count($node->stmts) !== 1
            || !$node->stmts[0] instanceof Expression || !($add = $node->stmts[0]->expr) instanceof Expr\AssignOp\Plus
            || !$add->var instanceof Expr\Variable || !$this->isNativeIntegerValue($add->var)
            || !$this->rowCall($add->expr, 'array_sum', 1, 1)
            || !$node->valueVar instanceof Expr\Variable || !$add->expr->args[0]->value instanceof Expr\Variable
            || $node->valueVar->name !== $add->expr->args[0]->value->name
            || ($input = $this->propertyArrayProbe($node->expr->args[0]->value)) === null) {
            return '';
        }
        return 'typephp_try_sum_chunks(' . $input . ', ' . $size->value . ', ' . $this->parseIdentifier($add->var);
    }

    /** Project a checked integer directly from each bucket, without repeating the source lookup. */
    private function projectedForeachGuard(Foreach_ $node): string
    {
        if (!$node->expr instanceof Expr\PropertyFetch || !$this->canOptimizeRowBuiltins() || $this->noLiteralStrings
            || $this->class || $this->context->inClosure || $this->functionDef?->generator || count($node->stmts) !== 1
            || !$node->stmts[0] instanceof Expression || !($add = $node->stmts[0]->expr) instanceof Expr\AssignOp\Plus
            || !$add->var instanceof Expr\Variable || !$this->isNativeIntegerValue($add->var)
            || ($target = $this->rowLocal($node->valueVar)) === null
            || ($site = $this->stableForeachProperty($node->expr)) === null) {
            return '';
        }
        $key = $node->keyVar ? $this->rowLocal($node->keyVar) : null;
        if ($node->keyVar && ($key === null || $key === $target)) {
            return '';
        }
        $entry = $this->genTmpVarName();
        $foldArgs = $site . ', ' . $this->parseIdentifier($add->var) . ', ' . $target . ', ' . ($key ? '&' . $key : 'nullptr');
        $project = ', [&](const zval *' . $entry . ') { return ';
        $read = $add->expr;
        if ($read instanceof Expr\MethodCall
            && ($method = $this->guardedIndexedIntegerCall($read, null, $target, $entry)) !== null) {
            return 'if (!typephp_try_fold_fields(' . $foldArgs . $project . $method . '; })) ';
        }
        if ($this->rowCall($read, 'array_sum', 1, 1) && $this->rowLocal($read->args[0]->value) === $target) {
            return 'if (!typephp_try_fold_fields(' . $foldArgs . $project . 'typephp_array_sum_term(' . $entry . '); })) ';
        }
        $lengths = $read instanceof Expr\BinaryOp\Plus ? [$read->left, $read->right] : [$read];
        foreach ($lengths as $length) {
            $operand = $this->castLengthOperand($length);
            // The fallback loop already materialized ?? inside its body.
            // A checked integer or string never takes the default.
            $input = $operand instanceof Expr\BinaryOp\Coalesce && $operand->right instanceof Node\Scalar\String_
                ? $operand->left : $operand;
            if (!$input || !$this->isForeachEntry($input, $node->expr, $target, $key)) {
                $lengths = [];
                break;
            }
        }
        if ($lengths) {
            return 'if (!typephp_try_fold_fields<true>(' . $foldArgs . $project
                . 'typephp_cast_length(' . $entry . '); }, ' . count($lengths) . ')) ';
        }
        $default = '';
        if ($read instanceof Expr\BinaryOp\Coalesce && $read->right instanceof Int_ && $this->isNativeIntegerValue($read->right)) {
            $default = ', {' . $this->parseIdentifier($read->right) . ', true}';
            $read = $read->left;
        }
        $index = null;
        if ($read instanceof Expr\ArrayDimFetch && $this->isRowFieldKey($read->dim)) {
            $index = $this->parseIdentifier($read->dim);
            if ($this->isExactStringKey($read->dim)) {
                $index = $this->literalStringPointer($index);
            }
            $read = $read->var;
        }
        if ($index !== null && $this->isForeachEntry($read, $node->expr, $target, $key)) {
            $probe = 'php::detail::probeDim(' . $entry . ', ' . $index . ')';
        } else {
            $path = [];
            while ($read instanceof Expr\PropertyFetch && $read->name instanceof Node\Identifier) {
                if (count($path) >= 4 || $this->context->getMaterializedExpression($read) !== null) {
                    return '';
                }
                $path[] = $read->name->name;
                $read = $read->var;
            }
            if (!$path || !$this->isForeachEntry($read, $node->expr, $target, $key)) {
                return '';
            }
            $probe = $entry;
            foreach (array_reverse($path) as $depth => $name) {
                $cache = $this->localLoopCallCache('php::IntegerPropertyCache');
                if ($cache === null) {
                    return '';
                }
                $args = $probe . ', ' . $this->loopStringLiteral($this->getLiteralString($name));
                if ($depth + 1 < count($path)) {
                    $probe = $cache . '.objectLink(' . $args . ')';
                } else {
                    $probe = $cache . ($index === null ? '.columnInteger(' . $args : '.probeIndexAt(' . $args . ', ' . $index) . ')';
                }
            }
        }
        return 'if (!typephp_try_fold_fields(' . $foldArgs . $project . 'typephp_integer_dim(' . $probe . $default . '); })) ';
    }

    /** Capture stable locals by value. Checked arithmetic retries the original loop on overflow. */
    private function foreachIntegerTerm(
        Expr $term, string $target, array &$captures, string &$body, ?string $key, bool &$keyLength, ?Expr $source,
    ): ?string {
        // The ordinary loop has already materialized ?? in its own body.
        // Match its untouched input before consulting that fallback temporary.
        // A plain array property cannot change during this checked fold. A
        // lookup by the current key consequently denotes the visited integer.
        $read = $term instanceof Expr\BinaryOp\Coalesce && $term->right instanceof Int_ ? $term->left : $term;
        if ($key !== null && $source && $read instanceof Expr\ArrayDimFetch && $read->dim instanceof Expr\Variable
            && $this->rowLocal($read->dim) === $key && $this->context->getMaterializedExpression($read) === null
            && $this->context->getMaterializedExpression($read->dim) === null
            && $this->sameForeachProperty($source, $read->var)) {
            return 'value';
        }
        if ($this->context->getMaterializedExpression($term) !== null) {
            return null;
        }
        // The fold only commits when every visited element is an integer.
        if ($term instanceof Expr\BinaryOp\Coalesce && $term->right instanceof Int_
            && $term->left instanceof Expr\Variable && $term->left->name === $target
            && $this->context->getMaterializedExpression($term->left) === null) {
            return 'value';
        }
        if ($key !== null && ($operand = $this->castLengthOperand($term)) instanceof Expr\Variable
            && $this->rowLocal($operand) === $key && $this->context->getMaterializedExpression($operand) === null) {
            $keyLength = true;
            return 'index';
        }
        if ($term instanceof Expr\Variable && $term->name === $target) {
            return 'value';
        }
        if ($term instanceof Expr\Variable && ($this->isNativeIntegerValue($term) || $this->rowLocal($term) !== null)) {
            $name = $this->parseIdentifier($term);
            return $captures[$name] ??= $this->genTmpVarName();
        }
        if ($term instanceof Int_ && $this->isNativeIntegerValue($term)) {
            return $this->parseIdentifier($term);
        }
        if ($term instanceof Expr\BinaryOp\BitwiseAnd || $term instanceof Expr\BinaryOp\BitwiseOr
            || $term instanceof Expr\BinaryOp\BitwiseXor || $term instanceof Expr\BinaryOp\Plus
            || $term instanceof Expr\BinaryOp\Minus) {
            $left = $this->foreachIntegerTerm($term->left, $target, $captures, $body, $key, $keyLength, $source);
            $right = $this->foreachIntegerTerm($term->right, $target, $captures, $body, $key, $keyLength, $source);
            if ($left !== null && $right !== null) {
                if ($term instanceof Expr\BinaryOp\Plus || $term instanceof Expr\BinaryOp\Minus) {
                    $op = $term instanceof Expr\BinaryOp\Plus ? 'intAddOverflow' : 'intSubOverflow';
                    $result = $this->genTmpVarName();
                    $body .= "php::Int $result; if (php::detail::$op($left, $right, &$result)) return Step::Retry; ";
                    return $result;
                }
                return '(' . $left . ' ' . $term->getOperatorSigil() . ' ' . $right . ')';
            }
        }
        return null;
    }

    /** Conditional exits and a single sum can run against private state until the last visited value is known. */
    private function filteredSumGuard(Foreach_ $node, string $source = '', ?Foreach_ $parent = null): string
    {
        $outer = $parent ? $this->rowLocal($parent->valueVar) : null;
        $rows = $parent && $node->expr instanceof Expr\Variable && $this->rowLocal($node->expr) === $outer;
        if (($parent && $outer === null) || $node->byRef || $this->debug || $this->isWasiTarget() || $this->context->inClosure
            || $this->isNanoMode() || $this->bigintTypes || $this->decimalTypes || $this->functionDef?->generator
            || (!$rows && !$node->expr instanceof Expr\PropertyFetch && !($node->expr instanceof Expr\ArrayDimFetch
                && ($parent || $this->isRowFieldKey($node->expr->dim)))
                && (!$node->expr instanceof Expr\Variable || !$this->isPureCompositionValue($node->expr, Type::ARRAY)))
            || ($target = $this->rowLocal($node->valueVar)) === null) {
            return '';
        }
        $key = $node->keyVar ? $this->rowLocal($node->keyVar) : null;
        if (($node->keyVar && ($key === null || $key === $target)) || ($outer !== null && ($node->keyVar || $target === $outer))) {
            return '';
        }
        $body = '';
        $sum = null;
        $captures = [];
        $propagateBreak = false;
        $keyLength = false;
        foreach ($node->stmts as $stmt) {
            if ($stmt instanceof Expression && $stmt->expr instanceof Expr\AssignOp\Plus && $sum === null) {
                $add = $stmt->expr;
                if (!$add->var instanceof Expr\Variable || !is_string($add->var->name)
                    || $this->getNativeScalarOperandType($add->var, $sum = $this->parseIdentifier($add->var)) !== Type::INT) {
                    return '';
                }
                $amount = $this->foreachIntegerTerm($add->expr, $node->valueVar->name, $captures, $body, $key, $keyLength, $node->expr);
                if ($amount === null) {
                    return '';
                }
                $body .= "if (php::detail::intAddOverflow(total, $amount, &total)) return Step::Retry; ";
                continue;
            }
            if (!$stmt instanceof If_ || $stmt->else || $stmt->elseifs || count($stmt->stmts) !== 1
                || !$stmt->cond instanceof Expr\BinaryOp) {
                return '';
            }
            $exit = $stmt->stmts[0];
            if (!($exit instanceof Node\Stmt\Break_ || $exit instanceof Node\Stmt\Continue_)
                || ($exit->num !== null && (!$exit instanceof Node\Stmt\Break_ || !$exit->num instanceof Int_))) {
                return '';
            }
            $op = match ($stmt->cond->getOperatorSigil()) {
                '===', '==' => '==',
                '!==', '!=' => '!=',
                '<', '<=', '>', '>=' => $stmt->cond->getOperatorSigil(),
                default => null,
            };
            $left = $this->foreachIntegerTerm($stmt->cond->left, $node->valueVar->name, $captures, $body, $key, $keyLength, $node->expr);
            $right = $this->foreachIntegerTerm($stmt->cond->right, $node->valueVar->name, $captures, $body, $key, $keyLength, $node->expr);
            if ($op === null || $left === null || $right === null) {
                return '';
            }
            if ($outer !== null && $exit->num && $exit->num->value > 1) {
                if ($exit->num->value !== 2) {
                    return '';
                }
                $body .= "if ($left $op $right) return Step::StopAll; ";
            } elseif ($exit->num && $exit->num->value > 1) {
                // Stop commits the fold immediately. No subsequent step can retry.
                $propagateBreak = true;
                $body .= "if ($left $op $right) { _brk_flag = " . ($exit->num->value - 1) . '; return Step::Stop; } ';
            } else {
                $action = $exit instanceof Node\Stmt\Break_ ? 'Stop' : 'Next';
                $body .= "if ($left $op $right) return Step::$action; ";
            }
        }
        if ($sum === null || isset($captures[$sum]) || ($keyLength && isset($captures[$key]))
            || ($rows && isset($captures[$outer]))) {
            return '';
        }
        // Cache offsets only after the whole loop body and both sources qualify.
        if ($rows) {
            if (($probe = $this->stableForeachProperty($parent->expr)) === null) {
                return '';
            }
            $source = (string) $probe;
        } elseif ($parent || $node->expr instanceof Expr\PropertyFetch || $node->expr instanceof Expr\ArrayDimFetch) {
            if (($parent && $this->plainLoopPropertyClass($parent->expr, Type::ARRAY) === null)
                || ($probe = $this->propertyArrayProbe($node->expr)) === null) {
                return '';
            }
            $source = (string) $probe;
            if ($parent) {
                $source = 'php::detail::propertyArray<false>(' . $this->arrayPropertySite($parent->expr) . '), ' . $source;
            }
        }
        $bindings = $propagateBreak ? ['&_brk_flag'] : [];
        $guards = '';
        foreach ($captures as $name => $alias) {
            if ($name === $key || $name === $outer) {
                continue;
            }
            if ($this->getRawVarType($name) === Type::VAR) {
                $guards .= 'Z_TYPE_P(' . $name . '.const_ptr()) != IS_LONG || ';
                $bindings[] = $alias . ' = Z_LVAL_P(' . $name . '.const_ptr())';
            } else {
                $bindings[] = $alias . ' = ' . $name;
            }
        }
        $fold = $outer !== null ? ($rows ? 'typephp_try_fold_rows' : 'typephp_try_fold_pairs')
            : 'typephp_try_fold_integers' . ($keyLength ? '<true>' : '');
        return 'if (' . $guards . '!' . $fold . '(' . $source . ', ' . $sum . ', ' . $target
            . ($outer !== null ? ', ' . $outer : '')
            . ', [' . implode(', ', $bindings) . '](php::Int &total, [[maybe_unused]] php::Int value'
            . ($key !== null && ($keyLength || isset($captures[$key])) ? ', [[maybe_unused]] php::Int ' . ($captures[$key] ?? 'index') : '')
            . ($outer !== null && !$rows ? ', [[maybe_unused]] php::Int ' . ($captures[$outer] ?? 'outerValue') : '')
            . ') { using Step = php::detail::IntegerStep; ' . $body . 'return Step::Next; }'
            . ($key !== null ? ', &' . $key : '') . ')) ';
    }

    /** Recognize one or both independent bounds, in either operand order. */
    private function integerBoundsGuard(Foreach_ $node, string $source): string
    {
        if ($node->keyVar || $this->debug || $this->isWasiTarget() || $this->isNanoMode()
            || $this->context->inClosure || $this->functionDef?->generator || count($node->stmts) > 2
            || !$node->expr instanceof Expr\Variable || !$this->isPureCompositionValue($node->expr, Type::ARRAY)
            || ($row = $this->rowLocal($node->valueVar)) === null || $row === $source) {
            return '';
        }
        $bounds = ['<' => 'nullptr', '>' => 'nullptr'];
        foreach ($node->stmts as $stmt) {
            if (!$stmt instanceof If_ || $stmt->else || $stmt->elseifs || count($stmt->stmts) !== 1
                || !$stmt->stmts[0] instanceof Expression || !$stmt->cond instanceof Expr\BinaryOp
                || !($assign = $stmt->stmts[0]->expr) instanceof Expr\Assign
                || !$assign->var instanceof Expr\Variable || !is_string($assign->var->name)
                || $this->rowLocal($assign->expr) !== $row
                || $this->getNativeScalarOperandType($assign->var, $bound = $this->parseIdentifier($assign->var)) !== Type::INT) {
                return '';
            }
            $op = $stmt->cond->getOperatorSigil();
            if (!isset($bounds[$op])) {
                return '';
            }
            $other = $stmt->cond->right;
            if ($this->rowLocal($stmt->cond->left) !== $row) {
                if ($this->rowLocal($other) !== $row) {
                    return '';
                }
                $other = $stmt->cond->left;
                $op = $op === '<' ? '>' : '<';
            }
            if (!$other instanceof Expr\Variable || $other->name !== $assign->var->name || $bounds[$op] !== 'nullptr') {
                return '';
            }
            $bounds[$op] = '&' . $bound;
        }
        return $bounds['<'] === $bounds['>'] ? '' : 'if (!typephp_try_integer_bounds(' . $source . ', ' . $row
            . ', ' . $bounds['<'] . ', ' . $bounds['>'] . ')) ';
    }

    /** A literal set value, or a lookup by the same foreach key with a literal default. */
    private function keyedProjectionGuard(Expr $value, string $args, string $row, string $dest): string
    {
        $lookup = '';
        if ($value instanceof Expr\BinaryOp\Coalesce && $value->left instanceof Expr\ArrayDimFetch
            && $value->left->var instanceof Expr\Variable && $value->left->dim
            && $this->rowLocal($value->left->dim) === $row
            && $this->isPureCompositionValue($value->left->var, Type::ARRAY)
            && $this->getTypedArrayAccessDefinition($value->left) === null
            && $this->context->getMaterializedExpression($value->left) === null
            && ($input = $this->parseIdentifier($value->left->var)) !== $dest && $input !== $row) {
            $lookup = ', &' . $input;
            $value = $value->right;
        }
        if ($this->context->getMaterializedExpression($value) !== null) {
            return '';
        }
        $literal = $value instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($value)
            ? $this->parseIdentifier($value) : $this->nativeBoolLiteral($value);
        return $literal === null ? '' : 'if (!typephp_try_project_keys(' . $args . ', ' . $literal . $lookup . ')) ';
    }

    private function rowProjectionGuard(Expr\Assign $op, string $args, string $source, string $row): string
    {
        $slot = $op->var;
        if (!$slot instanceof Expr\ArrayDimFetch || $this->getTypedArrayAccessDefinition($slot) !== null) {
            return '';
        }
        // Both $out[$row['id']] = ... and $out[$row['id']][] = ... read
        // the key before copying the whole row or a field from that same row.
        $group = $slot->dim === null;
        if ($group) {
            $slot = $slot->var;
            if (!$slot instanceof Expr\ArrayDimFetch || $this->getTypedArrayAccessDefinition($slot) !== null) {
                return '';
            }
        }
        if (!$slot->dim || !$slot->var instanceof Expr\Variable || !$this->isPureCompositionValue($slot->var, Type::ARRAY)
            || ($dest = $this->parseIdentifier($slot->var)) === $source || $dest === $row) {
            return '';
        }
        if (!$group && $this->rowLocal($slot->dim) === $row) {
            return $this->keyedProjectionGuard($op->expr, $args . $dest, $row, $dest);
        }
        $index = $this->rowFieldKey($slot->dim, $row);
        if ($index === null || $this->context->getMaterializedExpression($op->expr) !== null) {
            return '';
        }
        $args .= $dest . ', ' . $index;
        if ($this->rowLocal($op->expr) !== $row) {
            $field = $this->rowFieldKey($op->expr, $row);
            if ($field === null) {
                return '';
            }
            $args .= ', ' . $field;
        }
        $helper = $group ? 'typephp_try_group_rows' : 'typephp_try_index_rows';
        return 'if (!' . $helper . '(' . $args . ')) ';
    }

    /** Only pure reads of literal offsets may be replayed after a failed row probe. */
    /** Index by value, add a missing key, or append to an integer group. */
    private function integerOutputGuard(Foreach_ $node, string $source): string
    {
        if (!$this->canOptimizeRowBuiltins() || $node->byRef || count($node->stmts) !== 1
            || $this->context->inClosure || $this->functionDef?->generator
            || !$node->expr instanceof Expr\Variable || !$this->isPureCompositionValue($node->expr, Type::ARRAY)
            || $this->getTypedArrayDefinition($node->expr) !== null
            || ($value = $this->rowLocal($node->valueVar)) === null) {
            return '';
        }
        $stmt = $node->stmts[0];
        $test = null;
        if ($stmt instanceof If_) {
            if ($node->keyVar || $stmt->else || $stmt->elseifs || count($stmt->stmts) !== 1
                || !$stmt->cond instanceof Expr\BooleanNot || !$stmt->cond->expr instanceof Expr\Isset_
                || count($stmt->cond->expr->vars) !== 1
                || !($test = $stmt->cond->expr->vars[0]) instanceof Expr\ArrayDimFetch) {
                return '';
            }
            $stmt = $stmt->stmts[0];
        }
        if (!$stmt instanceof Expression || !$stmt->expr instanceof Expr\Assign
            || !($write = $stmt->expr->var) instanceof Expr\ArrayDimFetch) {
            return '';
        }
        $rhs = $stmt->expr->expr;
        $append = $write->dim === null;
        $entry = $append ? $write->var : $write;
        if (!$entry instanceof Expr\ArrayDimFetch || !$entry->var instanceof Expr\Variable
            || !$this->isPureCompositionValue($entry->var, Type::ARRAY)
            || $this->getTypedArrayDefinition($entry->var) !== null
            || in_array($dest = $this->parseIdentifier($entry->var), [$source, $value], true)) {
            return '';
        }
        $args = "$source, $dest, $value";
        $index = $entry->dim;
        if ($append) {
            if ($test || $node->keyVar || !$index instanceof Expr\BinaryOp\BitwiseAnd
                || $this->rowLocal($index->left) !== $value || !$index->right instanceof Int_
                || !$this->isNativeIntegerValue($index->right) || $this->rowLocal($rhs) !== $value) {
                return '';
            }
            return 'if (!typephp_try_group_values(' . $args . ', ' . $this->parseIdentifier($index->right) . ')) ';
        }
        if ($this->rowLocal($index) !== $value) {
            return '';
        }
        if ($test && $test->var instanceof Expr\Variable && $test->var->name === $entry->var->name
            && $test->dim && $this->rowLocal($test->dim) === $value && $rhs instanceof Int_
            && $this->isNativeIntegerValue($rhs)) {
            return 'if (!typephp_try_index_values(' . $args . ', nullptr, ' . $this->parseIdentifier($rhs) . ')) ';
        }
        if ($node->keyVar && ($key = $this->rowLocal($node->keyVar)) !== null
            && $key !== $value && $this->rowLocal($rhs) === $key) {
            return 'if (!typephp_try_index_values(' . $args . ', &' . $key . ', 0)) ';
        }
        return '';
    }

    private function rowLoopGuard(Foreach_ $node, string $source): string
    {
        if ($this->debug || $this->isWasiTarget() || $this->isNanoMode() || $this->context->inClosure
            || $this->functionDef?->generator || $node->keyVar || count($node->stmts) !== 1
            || !$node->expr instanceof Expr\Variable || !$this->isPureCompositionValue($node->expr, Type::ARRAY)
            || ($row = $this->rowLocal($node->valueVar)) === null || $row === $source) {
            return '';
        }
        $stmt = $node->stmts[0];
        $args = $source . ', ' . $row . ', ';
        if ($stmt instanceof Expression) {
            $op = $stmt->expr;
            if (!$this->class && !$this->noLiteralStrings && $this->canOptimizeRowBuiltins()
                && $op instanceof Expr\AssignOp\Plus && $op->var instanceof Expr\Variable && $this->isNativeIntegerValue($op->var)
                && $op->expr instanceof Expr\BinaryOp\Coalesce && $this->isNativeIntegerValue($op->expr->right)
                && (!$op->expr->right instanceof Expr\Variable || $op->expr->right->name !== $op->var->name)
                && ($item = $op->expr->left) instanceof Expr\ArrayDimFetch && $this->isStableLocalIndex($item->dim)
                && $item->dim->name !== $op->var->name && $item->var instanceof Expr\PropertyFetch
                && $item->var->name instanceof Node\Identifier && $this->rowLocal($item->var->var) === $row
                && ($cache = $this->localLoopCallCache('php::IntegerPropertyCache')) !== null) {
                return 'if (!' . $cache . '.trySumIndex(' . $args . $this->parseIdentifier($op->var) . ', '
                    . $this->getLiteralString($item->var->name->toString()) . ', ' . $this->parseIdentifier($item->dim)
                    . ', ' . $this->parseIdentifier($op->expr->right) . ')) ';
            }
            if ($op instanceof Expr\AssignOp\Plus && $op->var instanceof Expr\Variable && is_string($op->var->name)
                && $this->getNativeScalarOperandType($op->var, $sum = $this->parseIdentifier($op->var)) === Type::INT
                && ($key = $this->rowFieldKey($op->expr, $row)) !== null) {
                return 'if (!typephp_try_sum_rows(' . $args . $sum . ', ' . $key . ')) ';
            }
            return $op instanceof Expr\Assign ? $this->rowProjectionGuard($op, $args, $source, $row) : '';
        }

        if (!$stmt instanceof If_ || $stmt->else || $stmt->elseifs || count($stmt->stmts) !== 2
            || !$stmt->cond instanceof Expr\BinaryOp\Identical || !$stmt->stmts[0] instanceof Expression
            || !$stmt->stmts[1] instanceof Node\Stmt\Break_ || $stmt->stmts[1]->num !== null) {
            return '';
        }
        $assign = $stmt->stmts[0]->expr;
        $filter = $stmt->cond->left;
        $needle = $stmt->cond->right;
        if ($needle instanceof Expr\ArrayDimFetch) {
            [$filter, $needle] = [$needle, $filter];
        }
        if (!$assign instanceof Expr\Assign || !$assign->var instanceof Expr\Variable || !is_string($assign->var->name)
            || $this->getNativeScalarOperandType($assign->var, $result = $this->parseIdentifier($assign->var)) !== Type::INT
            || !$this->isSimpleIntegerOperand($needle) || ($key = $this->rowFieldKey($filter, $row)) === null
            || ($field = $this->rowFieldKey($assign->expr, $row)) === null) {
            return '';
        }
        return 'if (!typephp_try_find_row(' . $args . $result . ', ' . $key . ', '
            . $this->parseExprAsValue($needle) . ', ' . $field . ')) ';
    }

    private function integerLoopProperty(Foreach_ $node, Expr $property): ?string
    {
        if (!$property instanceof Expr\PropertyFetch || !$property->name instanceof Node\Identifier
            || !$property->var instanceof Expr\Variable || $property->var->name !== $node->valueVar->name
            || $this->context->getMaterializedExpression($property) !== null) {
            return null;
        }
        $class = $this->detectDeclaredClassOfExpr($property->var);
        $field = $this->findReadablePropertyDefinition($property);
        if (!$field || !$field->isPublic() || $field->isStatic() || $field->virtual || $field->getter !== null
            || $field->type !== Type::INT || $this->isNativeObjectClass($class)) {
            return null;
        }
        return $this->loopPropertySite($class, $property);
    }

    /** Only pure projections, comparisons and sums can defer the loop's observable writes. */
    private function propertyLoopGuard(Foreach_ $node, string $source): string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->context->inClosure || $this->functionDef?->generator
            || !$this->allowLocalClassEntryHoisting || $node->keyVar || count($node->stmts) !== 1
            || !$node->expr instanceof Expr\Variable || !$this->isPureCompositionValue($node->expr, Type::ARRAY)
            || !$node->valueVar instanceof Expr\Variable || !$this->isPureCompositionValue($node->valueVar, Type::OBJECT)) {
            return '';
        }
        $stmt = $node->stmts[0];
        $target = $this->parseIdentifier($node->valueVar);
        if ($stmt instanceof If_ && !$stmt->else && !$stmt->elseifs && count($stmt->stmts) === 1
            && $stmt->stmts[0] instanceof Expression && $stmt->cond instanceof Expr\BinaryOp
            && (($inc = $stmt->stmts[0]->expr) instanceof Expr\PreInc || $inc instanceof Expr\PostInc)
            && $inc->var instanceof Expr\Variable && $this->isNativeIntegerValue($inc->var)
            && in_array($op = $stmt->cond->getOperatorSigil(), ['<', '<=', '>', '>='], true)
            && $this->isNativeIntegerValue($stmt->cond->right)
            && (!($stmt->cond->right instanceof Expr\Variable) || $stmt->cond->right->name !== $inc->var->name)
            && ($site = $this->integerLoopProperty($node, $stmt->cond->left)) !== null) {
            $limit = $this->parseIdentifier($stmt->cond->right);
            return 'if (!typephp_try_count_property(' . $source . ', ' . $this->parseIdentifier($inc->var)
                . ", $target, $site, [bound = $limit](php::Int value) { return value $op bound; })) ";
        }
        if (!$stmt instanceof Expression) {
            return '';
        }
        $action = $stmt->expr;
        if ($action instanceof Expr\AssignOp\Plus && $action->var instanceof Expr\Variable
            && $this->isNativeIntegerValue($action->var)
            && ($site = $this->integerLoopProperty($node, $action->expr)) !== null) {
            return 'if (!typephp_try_sum_property(' . $source . ', ' . $this->parseIdentifier($action->var)
                . ", $target, $site)) ";
        }
        if (!$action instanceof Expr\Assign || !$action->var instanceof Expr\ArrayDimFetch
            || !$action->var->var instanceof Expr\Variable || $action->var->var->name === $node->expr->name
            || !$this->isPureCompositionValue($action->var->var, Type::ARRAY)
            || $this->getTypedArrayAccessDefinition($action->var) !== null
            || ($site = $this->integerLoopProperty($node, $action->expr)) === null) {
            return '';
        }
        $key = $action->var->dim;
        $index = $key ? $this->integerLoopProperty($node, $key) : null;
        if ($key && $index === null) {
            return '';
        }
        return 'if (!typephp_try_project_property(' . $source . ', ' . $this->parseIdentifier($action->var->var)
            . ", $target, $site" . ($index ? ', ' . $index : '') . ')) ';
    }

    /** Only tests of the current value and constants can run before committing loop writes. */
    private function foreachValueTest(Expr $condition, string $target, bool &$truth): ?string
    {
        if ($this->context->getMaterializedExpression($condition) !== null) {
            return null;
        }
        if ($condition instanceof Expr\BinaryOp\BooleanOr || $condition instanceof Expr\BinaryOp\BooleanAnd) {
            $left = $this->foreachValueTest($condition->left, $target, $truth);
            $right = $this->foreachValueTest($condition->right, $target, $truth);
            $op = $condition->getOperatorSigil();
            return $left !== null && $right !== null ? "($left $op $right)" : null;
        }
        if ($condition instanceof Expr\BooleanNot) {
            $test = $this->foreachValueTest($condition->expr, $target, $truth);
            return $test === null ? null : '!(' . $test . ')';
        }
        $isTarget = static fn($value) => $value instanceof Expr\Variable && $value->name === $target;
        if ($condition instanceof Expr\Isset_ && count($condition->vars) === 1 && $isTarget($condition->vars[0])) {
            return 'Z_TYPE_P(subject) > IS_NULL';
        }
        if ($isTarget($condition) || ($condition instanceof Expr\Empty_ && $isTarget($condition->expr))) {
            $truth = true;
            return ($condition instanceof Expr\Empty_ ? '!' : '') . 'i_zend_is_true(subject)';
        }
        if ($condition instanceof Expr\BinaryOp\Identical || $condition instanceof Expr\BinaryOp\NotIdentical) {
            $literal = $isTarget($condition->left) ? $condition->right
                : ($isTarget($condition->right) ? $condition->left : null);
            if ($literal === null || ($test = $this->literalIdentityTest($literal)) === null) {
                return null;
            }
            return $condition instanceof Expr\BinaryOp\NotIdentical ? '!(' . $test . ')' : $test;
        }
        if (!$condition instanceof Expr\FuncCall || !$condition->name instanceof Name
            || !$isTarget($condition->args[0]->value ?? null)) {
            return null;
        }
        $name = $this->resolveStaticFunctionCallTarget($condition->name)['lower'];
        if ($name === 'in_array') {
            $test = $this->literalMembershipTest($condition);
            return $test === null ? null : '(' . $test . ')';
        }
        $config = $this->getFuncCallConfig()[$name] ?? null;
        if (!is_array($config) || !$this->rowCall($condition, $name, 1, 1)) {
            return null;
        }
        $test = $config['fieldTest'] ?? $this->predicateMask($config);
        return $test === null ? null : $this->slotTypeTest($test, 'subject');
    }

    /** @return array{string, string, string}|null Field path, predicate name and test on the borrowed slot. */
    private function foreachFieldPredicate(Expr $condition, string $target): ?array
    {
        if (($check = $this->rowTypeCheck($condition)) === null
            || ($path = $this->callbackFieldProbe($condition->args[0]->value, $target)) === null) {
            return null;
        }
        return [$path, $check[0], $this->slotTypeTest($check[1], 'field')];
    }

    /** A type guard and its second test may share one ordinary array read. */
    private function packedFieldCount(Expr $condition, string $target): ?string
    {
        if ($this->noLiteralStrings || $this->context->getMaterializedExpression($condition) !== null
            || !($condition instanceof Expr\BinaryOp\BooleanAnd || $condition instanceof Expr\BinaryOp\BooleanOr)
            || ($first = $this->foreachFieldPredicate($condition->left, $target)) === null
            || $this->context->getMaterializedExpression($condition->right) !== null) {
            return null;
        }
        [$path, $name, $test] = $first;
        $right = $condition->right;
        if (($second = $this->foreachFieldPredicate($right, $target)) !== null && $second[0] === $path) {
            $other = $second[2];
        } elseif ($condition instanceof Expr\BinaryOp\BooleanAnd && $right instanceof Expr\BinaryOp
            && in_array($right->getOperatorSigil(), ['>', '>=', '<', '<='], true)
            && $right->right instanceof Int_ && $this->isNativeIntegerValue($right->right)) {
            $read = $right->left;
            if ($name === 'is_array' && $this->rowCall($read, 'count', 1, 1)) {
                $read = $read->args[0]->value;
                $operand = 'static_cast<php::Int>(zend_array_count(Z_ARRVAL_P(field)))';
            } elseif ($name === 'is_int') {
                $operand = 'Z_LVAL_P(field)';
            } else {
                return null;
            }
            if ($this->callbackFieldProbe($read, $target) !== $path) {
                return null;
            }
            $other = $operand . ' ' . $right->getOperatorSigil() . ' ' . $this->parseIdentifier($right->right);
        } else {
            return null;
        }
        // A missing bucket or an overloaded offset needs the original
        // short-circuit expression, including both reads when appropriate.
        return 'const auto *row = subject; const auto *field = ' . $path . '; '
            . 'if (UNEXPECTED(!field || field == php::undef())) return false; '
            . 'hits += ((' . $test . ') ' . $condition->getOperatorSigil() . ' (' . $other . ')); ';
    }

    /** No target writes are observable during a pure count over a dense list. */
    private function packedCountGuard(Foreach_ $node, string $source): string
    {
        if ($this->debug || $this->isWasiTarget() || $this->isNanoMode() || $this->bigintTypes || $this->decimalTypes
            || $node->keyVar || count($node->stmts) !== 1 || !$node->stmts[0] instanceof If_
            || !$node->expr instanceof Expr\Variable || $this->getDirectArrayOperandType($node->expr, $source) !== Type::ARRAY
            || ($target = $this->rowLocal($node->valueVar)) === null || $target === $source) {
            return '';
        }
        $branch = $node->stmts[0];
        if ($branch->else || $branch->elseifs || count($branch->stmts) !== 1 || !$branch->stmts[0] instanceof Expression) {
            return '';
        }
        $truth = false;
        $inc = $branch->stmts[0]->expr;
        if (!($inc instanceof Expr\PreInc || $inc instanceof Expr\PostInc)
            || !$inc->var instanceof Expr\Variable || !is_string($inc->var->name)
            || $this->getNativeScalarOperandType($inc->var, $sum = $this->parseIdentifier($inc->var)) !== Type::INT) {
            return '';
        }
        $condition = $branch->cond;
        $params = $args = '';
        if (($test = $this->foreachValueTest($condition, $node->valueVar->name, $truth)) !== null) {
            $count = 'hits += (' . $test . '); ';
        } elseif ($condition instanceof Expr\FuncCall && ($plan = $this->packedMembershipScan($condition)) !== null
            && ($needle = $condition->args[0]->value) instanceof Expr\Variable
            && $needle->name === $node->valueVar->name && $this->context->getMaterializedExpression($needle) === null) {
            [$values, $scan] = $plan;
            $params = ', const zval *values';
            $args = ', ' . $values . '.const_ptr()';
            $count = 'const int found = ' . $scan . '(subject, values); if (found < 0) return false; hits += found; ';
        } else {
            $fieldCount = $this->packedFieldCount($condition, $node->valueVar->name);
            if ($fieldCount === null) {
                return '';
            }
            $count = $fieldCount;
        }

        // Object casts and NaN diagnostics can invoke PHP during a truth test.
        $unsafe = 'Z_TYPE_P(subject) >= IS_REFERENCE';
        if ($truth) {
            $unsafe .= ' || Z_TYPE_P(subject) == IS_OBJECT'
                . ' || (Z_TYPE_P(subject) == IS_DOUBLE && zend_isnan(Z_DVAL_P(subject)))';
        }
        // Never release an old container/object early. It may have a destructor.
        // If it already holds the last entry, the source pins it for the whole scan.
        return 'if (![](const php::Array &source, php::Var &target, php::Int &sum' . $params . ') { '
            . 'if (UNEXPECTED(EG(exception) || !source.isArray())) return false; '
            . 'const auto *table = source.array(); '
            . 'if (!HT_IS_PACKED(table) || table->nNumUsed != table->nNumOfElements) return false; '
            . 'if (!table->nNumUsed) return true; '
            . 'const auto *last = &table->arPacked[table->nNumUsed - 1]; '
            . 'auto *out = target.ptr(); const bool keep = Z_TYPE_P(out) > IS_STRING; '
            . 'if (keep && (Z_TYPE_P(out) >= IS_REFERENCE || Z_TYPE_P(out) != Z_TYPE_P(last) '
            . '|| Z_COUNTED_P(out) != Z_COUNTED_P(last))) return false; '
            . 'php::Int hits = 0; for (uint32_t i = 0; i < table->nNumUsed; ++i) { '
            . 'const auto *subject = &table->arPacked[i]; if (UNEXPECTED(' . $unsafe . ')) return false; '
            . $count . '} '
            . 'php::Int result; if (php::detail::intAddOverflow(sum, hits, &result)) return false; '
            . 'if (!keep && !php::detail::tryAssignPlainValue(out, last)) return false; '
            . 'sum = result; return true; }(' . $source . ', ' . $target . ', ' . $sum . $args . ')) ';
    }

    /** A single independent integer update can bind the final reference after the loop. */
    /** Erasing only the current key makes the foreach snapshot unnecessary for plain integer arrays. */
    private function eraseCurrentGuard(Foreach_ $node, string $source): string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->context->inClosure || $this->functionDef?->generator
            || !$node->expr instanceof Expr\Variable || !$this->isPureCompositionValue($node->expr, Type::ARRAY)
            || $this->getTypedArrayDefinition($node->expr) !== null || !$node->keyVar
            || ($key = $this->rowLocal($node->keyVar)) === null || ($value = $this->rowLocal($node->valueVar)) === null
            || $key === $value || count($node->stmts) !== 1 || !($branch = $node->stmts[0]) instanceof If_
            || $branch->else || $branch->elseifs || count($branch->stmts) !== 1
            || !($erase = $branch->stmts[0]) instanceof Node\Stmt\Unset_ || count($erase->vars) !== 1
            || !($read = $erase->vars[0]) instanceof Expr\ArrayDimFetch || !$read->var instanceof Expr\Variable
            || $read->var->name !== $node->expr->name || !$read->dim instanceof Expr\Variable
            || $read->dim->name !== $node->keyVar->name || !($test = $branch->cond) instanceof Expr\BinaryOp
            || !$this->isNativeIntegerValue($test->right)) {
            return '';
        }
        $op = match ($test->getOperatorSigil()) {
            '===', '==' => '==', '!==', '!=' => '!=',
            '<', '<=', '>', '>=' => $test->getOperatorSigil(),
            default => null,
        };
        $input = $test->left;
        $mask = '';
        if ($input instanceof Expr\BinaryOp\BitwiseAnd && $this->isNativeIntegerValue($input->right)) {
            $mask = ' & ' . $this->parseIdentifier($input->right);
            $input = $input->left;
        }
        if (!$op || !$input instanceof Expr\Variable || $input->name !== $node->valueVar->name) {
            return '';
        }
        $arg = $this->genTmpVarName();
        return 'if (!typephp_try_erase_current(' . $source . ', ' . $key . ', ' . $value . ', '
            . '[&](php::Int ' . $arg . ') { return (' . $arg . $mask . ') ' . $op . ' '
            . $this->parseIdentifier($test->right) . '; })) ';
    }

    private function referenceUpdateGuard(Foreach_ $node, string $source, ?string $property = null): string
    {
        if ($node->keyVar || $this->context->inClosure || $this->functionDef?->generator
            || !$this->canOptimizeRowBuiltins() || $this->noLiteralStrings
            || !$node->stmts || count($node->stmts) > 2 || !$node->stmts[0] instanceof Expression
            || ($property === null && (!$node->expr instanceof Expr\Variable || !$this->isPureCompositionValue($node->expr, Type::ARRAY)))
            || $this->getTypedArrayDefinition($node->expr) !== null
            || !$node->valueVar instanceof Expr\Variable || !is_string($node->valueVar->name)
            || $this->isSuperGlobal($node->valueVar->name)
            || !$this->hasLocalVar($target = $this->parseIdentifier($node->valueVar))
            || $this->getRawVarType($target) !== Type::REF || $target === $source) {
            return '';
        }
        $update = $node->stmts[0]->expr;
        $mask = null;
        if ($update instanceof Expr\Assign && $update->var instanceof Expr\Variable) {
            $op = $update->expr;
            if ($op instanceof Expr\BinaryOp\BitwiseAnd && $this->isNativeIntegerValue($op->right)) {
                $mask = $op->right;
                $op = $op->left;
            }
            if (!($op instanceof Expr\BinaryOp\Plus || $op instanceof Expr\BinaryOp\Minus)) {
                return '';
            }
            // The runtime guard proves that every element is already an integer.
            // Keep the original loop (and the lazy default) on any miss.
            $read = $op->left;
            if ($read instanceof Expr\BinaryOp\Coalesce && $read->right instanceof Int_) {
                $read = $read->left;
            }
            if (!$read instanceof Expr\Variable || $read->name !== $update->var->name) {
                return '';
            }
            $amount = $op->right;
            $subtract = $op instanceof Expr\BinaryOp\Minus;
        } elseif ($update instanceof Expr\AssignOp\Plus || $update instanceof Expr\AssignOp\Minus) {
            $amount = $update->expr;
            $subtract = $update instanceof Expr\AssignOp\Minus;
        } else {
            return '';
        }
        $slot = $update->var;
        if ($slot instanceof Expr\PropertyFetch && count($node->stmts) === 1 && !$this->class
            && $slot->name instanceof Node\Identifier && $slot->var instanceof Expr\Variable
            && $slot->var->name === $node->valueVar->name && $amount instanceof Int_
            && $this->isNativeIntegerValue($amount) && $this->context->getMaterializedExpression($slot) === null
            && ($cache = $this->localLoopCallCache('php::IntegerPropertyCache')) !== null) {
            return 'if (!' . $cache . '.tryAdjustReferences<' . $this->escapeBool($subtract) . '>(' . $source
                . ', ' . $target . ', ' . $this->getLiteralString($slot->name->name) . ', '
                . $this->parseIdentifier($amount) . ')) ';
        }
        // The amount is evaluated even for an empty array. Do not speculate
        // on arithmetic that could overflow or change the result type.
        if (!$this->isPureNativeIntegerExpression($amount) || (!$this->isNativeIntegerValue($amount)
            && !(($amount instanceof Expr\BinaryOp\BitwiseAnd || $amount instanceof Expr\BinaryOp\BitwiseOr
                    || $amount instanceof Expr\BinaryOp\BitwiseXor || $amount instanceof Expr\BinaryOp\Mod)
                && $this->isNativeIntegerValue($amount->left) && $this->isNativeIntegerValue($amount->right)))) {
            return '';
        }
        $key = null;
        if ($slot instanceof Expr\ArrayDimFetch && $slot->dim && $this->isExactStringKey($slot->dim)
            && $this->context->getMaterializedExpression($slot) === null) {
            $key = $slot->dim;
            $slot = $slot->var;
        }
        if (!$slot instanceof Expr\Variable || $slot->name !== $node->valueVar->name) {
            return '';
        }
        $field = $key ? ', ' . $this->literalStringPointer($this->parseIdentifier($key)) : '';
        if ($mask !== null) {
            $field = ', nullptr, ' . $this->parseIdentifier($mask);
        }
        if (isset($node->stmts[1])) {
            $stop = $node->stmts[1];
            if ($key || $mask || !$stop instanceof If_ || $stop->else || $stop->elseifs || count($stop->stmts) !== 1
                || !$stop->stmts[0] instanceof Node\Stmt\Break_ || $stop->stmts[0]->num !== null
                || !($test = $stop->cond) instanceof Expr\BinaryOp || !$test->left instanceof Expr\Variable
                || $test->left->name !== $slot->name || $this->context->getMaterializedExpression($test) !== null
                || !in_array($test->getOperatorSigil(), ['>', '>=', '<', '<=', '==', '!='], true)) {
                return '';
            }
            $bound = $test->right;
            if ($this->isNativeIntegerValue($bound) || $this->isNativeBitwiseExpression($bound)) {
                $limit = $this->parseExpr($bound);
            } elseif ($bound instanceof Expr\BinaryOp\Plus && $bound->left instanceof Expr\BinaryOp\BitwiseAnd
                && $this->isNativeBitwiseExpression($bound->left) && $bound->left->right instanceof Int_
                && $bound->right instanceof Int_ && $bound->left->right->value >= 0 && $bound->right->value >= 0
                && $bound->right->value <= PHP_INT_MAX - $bound->left->right->value
                && $this->context->getMaterializedExpression($bound) === null) {
                $limit = $this->parseExpr($bound->left) . ' + ' . $this->parseIdentifier($bound->right);
            } else {
                return '';
            }
            $field = ', nullptr, -1, [limit = ' . $limit . '](php::Int n) { return n '
                . $test->getOperatorSigil() . ' limit; }';
        }
        $args = $property === null ? $source . ', ' . $target : 'typephp_array_field(' . $property . '), &' . $target;
        return 'if (!typephp_try_update_references<' . $this->escapeBool($subtract)
            . '>(' . $args . ', ' . $this->parseExpr($amount) . $field . ')) ';
    }

    protected function parseForeachIterable(
        Foreach_ $node,
        string $iterable,
        ?string $sourceType = null,
        bool $keysOnly = false,
    ): string {
        $iterator = $this->genTmpVarName();
        $byRef = $node->byRef ? 'true' : 'false';
        $scope = $this->class ? $this->getLocalClassEntryPtr($this->getFullClassName()) : 'nullptr';
        $snapshotType = $node->byRef ? null : $sourceType;
        $declaration = match ($snapshotType) {
            Type::ARRAY => "php::ArraySnapshotIterator {$iterator}{{$iterable}, {$scope}};",
            Type::VAR => $keysOnly
                ? "php::detail::ArrayKeysIterator {$iterator}{{$iterable}};"
                : "auto {$iterator} = php::ForeachIterator::byValue({$iterable}, {$scope});",
            default => "php::ForeachIterator {$iterator}{{$iterable}, {$byRef}, {$scope}};",
        };
        $guard = '';
        $code = $this->withIndentedBlock(function () use ($node, $iterator, $declaration, $snapshotType, $iterable, &$guard): string {
            [$next, $assignments, $body] = $this->withIndentedBlock(function () use (
                $node, $iterator, $snapshotType, $iterable, &$guard,
            ): array {
                [$next, $assignments] = $this->parseForeachStep($node, $iterator, $snapshotType);
                // Lowering the loop body materializes coalesces, so inspect the original read first.
                if (!$node->byRef && $snapshotType === Type::ARRAY && $assignments === '') {
                    $guard = $this->lookupSumGuard($node, $iterable);
                }
                return [$next, $assignments, $this->parseForeachBody($node)];
            });

            $reduction = in_array($snapshotType, [Type::VAR, Type::ARRAY], true) && $assignments === ''
                ? $this->packedIntegerReductionArgs($node) : '';
            if ($node->byRef && $assignments === '') {
                $guard = $this->referenceUpdateGuard($node, $iterable);
            } elseif ($reduction !== '' && $snapshotType === Type::VAR && $this->isPlainMixedLocal($node->expr, $iterable)) {
                $guard = 'if (!typephp_try_sum_packed(' . $iterable . ', ' . $reduction . ')) ';
            } elseif ($snapshotType === Type::ARRAY && $reduction !== '' && $node->expr instanceof Expr\Variable
                && $this->isPureCompositionValue($node->expr, Type::ARRAY)) {
                $guard = 'if (!typephp_try_sum_packed(' . $iterable . ', ' . $reduction
                    . ') && !typephp_try_sum_associative(' . $iterable . ', ' . $reduction . ')) ';
            } elseif ($guard === '' && $snapshotType === Type::ARRAY && $assignments === '') {
                $guard = count($node->stmts) > 1 ? $this->filteredSumGuard($node, $iterable)
                    : $this->packedCountGuard($node, $iterable);
                if ($guard === '' && $node->keyVar) {
                    $guard = $this->eraseCurrentGuard($node, $iterable);
                }
                if ($guard === '') {
                    $guard = $this->integerOutputGuard($node, $iterable);
                }
                if ($guard === '') {
                    $guard = $this->lengthSumGuard($node, $iterable);
                }
                if ($guard === '') {
                    $guard = $this->weightedSumGuard($node, $iterable);
                }
                if ($guard === '') {
                    $guard = $this->rowLoopGuard($node, $iterable);
                }
                if ($guard === '') {
                    $guard = $this->integerBoundsGuard($node, $iterable);
                }
            } elseif ($guard === '' && $snapshotType === Type::ARRAY) {
                $guard = $this->propertyLoopGuard($node, $iterable);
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

    /** array_keys snapshots keys only. Pinning a writable source could delay destructors. */
    private function foreachKeysSource(Foreach_ $node): ?string
    {
        $call = $node->expr;
        if ($node->byRef || !$call instanceof Expr\FuncCall || !$this->rowCall($call, 'array_keys', 1, 1)
            || !$this->canOptimizeRowBuiltins() || $this->context->inClosure || $this->inGeneratorBody
            || $this->functionDef?->generator || !($ssa = $this->context->ssaBuilder)
            || !($source = $call->args[0]->value) instanceof Expr\Variable
            || !$this->isPureCompositionValue($source, Type::ARRAY) || $this->isSuperGlobal($source->name)
            || $this->context->getMaterializedExpression($source) !== null
            || $this->getTypedArrayDefinition($source) !== null) {
            return null;
        }
        $local = $this->escapeVarName($source->name);
        if (isset($this->context->typedRefAliases[$local]) || !$this->isLoopSsaVarStable($ssa, $source->name)) {
            return null;
        }
        // Another argument or a call in the body may modify the caller's array.
        foreach ($this->functionDef?->argInfoList ?? [] as $param) {
            if ($param->byRef && ($param->phpName ?: $param->name) === $source->name) {
                return null;
            }
        }
        $used = [$source->name => true];
        foreach ([$node->valueVar, $node->keyVar] as $target) {
            if ($target === null) {
                continue;
            }
            if (!$target instanceof Expr\Variable || !is_string($target->name)
                || isset($used[$target->name]) || $this->isSuperGlobal($target->name)) {
                return null;
            }
            $name = $this->escapeVarName($target->name);
            if ($this->hasVar($name) && (!$this->hasLocalVar($name)
                || !in_array($this->getRawVarType($name), [Type::VAR, Type::INT, Type::STR, Type::BOOL, Type::FLOAT], true))) {
                return null;
            }
            $used[$target->name] = true;
        }
        $bindings = new LocalBindings(fn(Expr\CallLike $fn, Node\Arg $arg, int $i): bool =>
            !$this->loopExprUsesAny($arg->value, [$source->name => true]) || $this->isReadOnlyCallArgument($fn, $arg, $i));
        return $bindings->canIterateKeys($ssa->getStmts(), $node, $source->name) ? $local : null;
    }

    /** A silent read can skip the loop only when its default is exactly []. */
    private function foreachDimensionArguments(Foreach_ $node): ?string
    {
        $expr = $node->expr;
        if ($node->byRef || !$expr instanceof Expr\BinaryOp\Coalesce
            || !$expr->left instanceof Expr\ArrayDimFetch
            || !$expr->right instanceof Expr\Array_ || $expr->right->items
            || $this->debug || $this->isWasiTarget() || $this->isNanoMode()
            || $this->inGeneratorBody || $this->functionDef?->generator
            || $this->context->getMaterializedExpression($expr) !== null
            || $this->context->getMaterializedExpression($expr->right) !== null) {
            return null;
        }
        // Do not move callback-producing key expressions across earlier reads.
        $base = $expr->left;
        while ($base instanceof Expr\ArrayDimFetch) {
            if (!($base->dim instanceof Node\Scalar\String_ || $base->dim instanceof Int_
                || $base->dim instanceof Expr\Variable)) {
                return null;
            }
            $base = $base->var;
        }
        if (!$base instanceof Expr\Variable || $this->context->getMaterializedExpression($base) !== null
            || $this->getTypedArrayDefinition($base) !== null) {
            return null;
        }
        return $this->getArrayProbeArguments($expr->left);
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

        if (($source = $this->foreachKeysSource($node)) !== null) {
            return $this->parseBeforeStmtLines() . $this->parseForeachIterable($node, $source, Type::VAR, keysOnly: true);
        }
        if (($args = $this->foreachDimensionArguments($node)) !== null) {
            $source = $this->genTmpVarName();
            // ArraySnapshotIterator also delegates objects and invalid scalars
            // to the general cursor, preserving scope and diagnostics.
            return $this->parseBeforeStmtLines()
                . "if (auto {$source} = typephp_foreach_dim({$args}); !{$source}.isNull()) "
                . $this->parseForeachIterable($node, $source, Type::ARRAY);
        }

        // The cursor takes its own snapshot before the first target write.
        // Field probes evaluate magic accessors once and own their result.
        if (!$node->byRef && ($mixedSource = $this->mixedReadValue($node->expr)) !== null) {
            return $this->parseBeforeStmtLines() . $this->parseForeachIterable($node, $mixedSource, Type::VAR);
        }

        $code = '';
        $keys = !$node->byRef && !$node->keyVar && $this->rowCall($node->expr, 'array_keys', 1, 1)
            && !$this->context->statements->hasPending()
            ? $this->stableForeachProperty($this->arrayWithEmptyDefault($node->expr->args[0]->value)) : null;
        $chunk = $node->expr instanceof Expr\FuncCall ? $this->chunkSumGuard($node) : '';
        $expr = $node->byRef ? $this->parseForeachIterableRef($node) : null;
        $iterableType = $expr === null ? Type::VAR : Type::REF;
        $expr ??= $this->parseIdentifier($node->expr);
        if (!$node->byRef && $this->getLoweredExpressionType($node->expr) === Type::ARRAY) {
            $iterableType = Type::ARRAY;
        }
        $code .= $this->parseBeforeStmtLines() . PHP_EOL;

        $iterableVar = $iterableType === Type::ARRAY
            ? $this->addArrayValueTmpVar() : $this->addTmpVar($iterableType);

        $loop = $iterableVar . ' = ' . $expr . ';' . PHP_EOL
            . $this->parseForeachIterable($node, $iterableVar, $iterableType === Type::ARRAY ? Type::ARRAY : null);
        if ($chunk !== '' && ($binding = $this->rowLocal($node->valueVar)) !== null) {
            return 'if (!' . $chunk . ', ' . $binding . ')) { ' . $code . $loop . ' }';
        }
        if ($node->byRef && $node->expr instanceof Expr\PropertyFetch
            && ($site = $this->arrayPropertySite($node->expr)) !== null
            && ($guard = $this->referenceUpdateGuard($node, $iterableVar, $site)) !== '') {
            return $code . $guard . '{ ' . $loop . ' }';
        }
        if (!$node->byRef && $node->keyVar && $node->expr instanceof Expr\StaticPropertyFetch
            && ($site = $this->staticArrayPropertySite($node->expr)) !== null
            && ($guard = $this->weightedSumGuard($node, 'php::Array(' . $site . ')')) !== '') {
            return $code . $guard . '{ ' . $loop . ' }';
        }
        if (!$node->byRef && !$node->keyVar && count($node->stmts) === 1
            && ($inner = $node->stmts[0]) instanceof Foreach_ && !$inner->byRef && !$inner->keyVar
            && $node->expr instanceof Expr\PropertyFetch
            && ($inner->expr instanceof Expr\PropertyFetch || $inner->expr instanceof Expr\Variable
                || ($inner->expr instanceof Expr\ArrayDimFetch
                && $inner->expr->var instanceof Expr\PropertyFetch && $this->isRowFieldKey($inner->expr->dim)))
            && ($guard = $this->filteredSumGuard($inner, parent: $node)) !== '') {
            return $code . $guard . '{ ' . $loop . ' }';
        }
        if (!$node->byRef && ($node->expr instanceof Expr\PropertyFetch || $node->expr instanceof Expr\ArrayDimFetch)
            && (($guard = $this->filteredSumGuard($node)) !== '' || ($guard = $this->projectedForeachGuard($node)) !== ''
                || ($guard = $this->keyedCopySumGuard($node)) !== '')) {
            return $code . $guard . '{ ' . $loop . ' }';
        }
        if (!$node->byRef && ($keys !== null || $node->keyVar)
            && ($lookup = $this->keyedLookupGuard($node, $keys)) !== '') {
            if ($keys !== null) {
                return 'if (!' . $lookup . ') { ' . $code . $loop . ' }';
            }
            return $code . 'if (!' . $lookup . ') { ' . $loop . ' }';
        }
        if (!$node->byRef && $node->expr instanceof Expr\PropertyFetch
            && ($args = $this->packedIntegerReductionArgs($node)) !== ''
            && ($site = $this->arrayPropertySite($node->expr)) !== null) {
            return $code . 'if (!typephp_try_sum_array_property(' . $site . ', ' . $args . ')) { ' . $loop . ' }';
        }
        return $code . $loop;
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
