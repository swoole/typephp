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
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeAbstract;
use TypePhp\Resolver\PropertyWriteTarget;
use TypePhp\Syntax\GenericLowering;
use TypePhp\Type;

trait AssignOpTrait
{
    /** Recognize a side-effect-free write following a copy. Only a stable outer key may be used as a row hint. */
    private function immediateArrayWrite(Variable $dest, ?Expr $write): ?Expr\ArrayDimFetch
    {
        if (!$write instanceof Expr\Assign || !$write->var instanceof Expr\ArrayDimFetch
            || ($write->var->dim && !$this->isPureNativeIntegerExpression($write->var->dim))
            || !$this->isPureNativeIntegerExpression($write->expr)) {
            return null;
        }
        $base = $write->var->var;
        if ($base instanceof Variable && $base->name === $dest->name) {
            return $write->var;
        }
        return $base instanceof Expr\ArrayDimFetch && $base->var instanceof Variable
            && $base->var->name === $dest->name && $base->dim && $this->isNativeIntegerValue($base->dim)
            ? $write->var : null;
    }

    protected function parseAssignArrayDim(
        NodeAbstract $left,
        NodeAbstract $right,
        bool $resultUnused = false,
    ): string {
        if ($left instanceof Expr\ArrayDimFetch && $left->dim !== null) {
            $this->assertNotNativeObjectArrayKey($left->dim);
        }
        if ($this->isPropertyFetch($left)) {
            return $this->parseAssignPropertyArrayDim($left, $right, $resultUnused);
        }
        if ($this->isVarExpr($left->var) && $left->var->name === 'GLOBALS') {
            $target = $this->parseGlobalsArrayDimFetch($left);
            $tmp = $this->genTmpVarName();
            if ($this->isNativeObjectVar($target)) {
                $targetClass = $this->getNativeObjectVarClass($target);
                $rightClass = $this->detectClassOfExpr($right);
                if ($this->isNull($right)) {
                    $value = 'nullptr';
                } elseif (!$this->isNativeObjectClass($rightClass)) {
                    $this->fatalError($right, "Native object `\${$target}` cannot be converted to var/object");
                } elseif (!$this->isObjectClassStaticallyAssignableTo($rightClass, $targetClass)) {
                    $this->fatalError($right, "Cannot assign native object `{$rightClass}` to `{$targetClass}`");
                } else {
                    $value = $this->parseExprAsValue($right);
                }
                $this->addLocalVar($tmp, $this->getNativeStorageType($targetClass));
                $this->addNativeObject($tmp, $targetClass);
            } else {
                $value = $this->parseExprAsValue($right);
                $this->addLocalVar($tmp, Type::VAR);
            }
            return '((' . $tmp . ' = ' . $value . ', ' . $target . ' = ' . $tmp . '), ' . $tmp . ')';
        }
        $array = $this->parseWritableIdentifier($left->var);

        // item(dim, true) updates an existing reference's value, while offsetSet()
        // replaces the array bucket and breaks the reference. Keep offsetSet() for
        // ArrayAccess objects; dynamically typed/reference containers need a
        // runtime array check because either representation is possible.
        $arrayType = $this->getVarType($array);

        if ($resultUnused && $left instanceof Expr\ArrayDimFetch && $right instanceof Expr
            && ($left->dim instanceof Variable || ($left->dim && $this->isExactStringKey($left->dim)))
            && $left->var instanceof Variable && !$this->isWasiTarget() && !$this->debug
            && !$this->bigintTypes && !$this->decimalTypes && !$this->isNanoMode()
            && $this->getTypedArrayAccessDefinition($left) === null
            && $this->context->getMaterializedExpression($left) === null
            && $this->context->getMaterializedExpression($left->var) === null
            && $this->context->getMaterializedExpression($left->dim) === null) {
            if ($arrayType === Type::REF && $this->canOptimizeRowBuiltins() && $this->isNativeIntegerValue($left->dim)
                && $this->isPureNativeIntegerExpression($right) && $this->hasLocalVar($array)
                && !$this->hasStaticVar($array) && !$this->hasScopeGlobalVar($array)) {
                $this->context->statements->integerStore = $left;
                return 'typephp_store_reference_index(' . $array . ', {php::copyValue(' . $this->parseExpr($right)
                    . ')}, ' . $this->parseIdentifier($left->dim) . ')';
            }
            if ($this->staticOffsetRead($left) !== null && $this->isNativeIntegerValue($right)) {
                return 'typephp_assign_dim(' . $array . ', {php::copyValue(' . $this->parseIdentifier($right)
                    . ')}, ' . $this->parseIdentifier($left->dim) . ')';
            }
            // A by-reference array parameter can still own an exclusive table.
            // Require the very same local and key on both sides of the update.
            if ($arrayType === Type::ARRAY && is_string($left->var->name)
                && ($this->isStableLocalIndex($left->dim) || $this->isExactStringKey($left->dim)
                    || ($left->dim instanceof Variable && is_string($left->dim->name)
                        && $this->isPlainMixedLocal($left->dim, $this->parseIdentifier($left->dim))
                        && !$this->isDimArithmetic($right)))
                && ($right instanceof Expr\BinaryOp\Plus || $right instanceof Expr\BinaryOp\Minus)
                && $right->left instanceof Expr\BinaryOp\Coalesce && $right->left->right instanceof Node\Scalar\Int_
                && $this->isNativeIntegerValue($right->left->right)
                && ($this->isNativeIntegerValue($right->right) || $this->isNativeBitwiseExpression($right->right))
                && ($read = $right->left->left) instanceof Expr\ArrayDimFetch && $read->var instanceof Variable
                && $read->var->name === $left->var->name
                && (($read->dim instanceof Variable && $left->dim instanceof Variable && $read->dim->name === $left->dim->name)
                    || ($read->dim instanceof Node\Scalar\String_ && $left->dim instanceof Node\Scalar\String_
                        && $read->dim->value === $left->dim->value))
                && $this->context->getMaterializedExpression($read) === null
                && $this->context->getMaterializedExpression($right->left) === null
                && $this->context->getMaterializedExpression($right) === null
                && $this->hasLocalVar($array) && !$this->hasStaticVar($array) && !$this->hasScopeGlobalVar($array)
                && !$this->isStdContainer($array) && $this->context->getMaterializedExpression($read->var) === null
                && $this->context->getMaterializedExpression($read->dim) === null) {
                // Materialize the RHS before the helper snapshots the late CV key.
                $assignHelper = $this->isNativeIntegerValue($left->dim) ? 'typephp_assign_index' : 'typephp_assign_dim';
                [$capturedRhs, $pre, $post] = $this->captureStmtLines(fn() => $this->parseExprAsValue($right));
                $ordinary = $left->dim instanceof Node\Scalar\String_
                    ? 'typephp_assign_string_dim(' . $array . ', {{php::copyValue(' . $this->parseIdentifier($left->dim)
                        . ')}, {php::copyValue(' . $capturedRhs . ')}})'
                    : $assignHelper . '(' . $array . ', {php::copyValue(' . $capturedRhs . ')}, '
                        . $this->parseIdentifier($left->dim) . ')';
                return 'if (!typephp_try_update_index<' . $this->escapeBool($right instanceof Expr\BinaryOp\Minus)
                    . '>(' . $array . ', ' . $this->parseIdentifier($left->dim) . ', '
                    . $this->parseIdentifier($right->left->right) . ', ' . $this->parseExpr($right->right)
                    . ')) { ' . $this->formatCapturedStmtLines($pre) . $ordinary . '; '
                    . $this->formatCapturedStmtLines($post) . '}';
            }
        }

        if ($resultUnused && $left instanceof Expr\ArrayDimFetch && $right instanceof Expr
            && ($store = $this->parseDirectLocalArrayStore($left, $right, $array)) !== null
        ) {
            return $store;
        }

        if ($arrayType !== Type::ARRAY) {
            return $this->parseArrayDimAssignment($left, $right);
        }
        // A computed key must survive RHS callbacks. A discarded field write
        // can also transfer its snapshot directly, keeping CV keys late.
        $consume = $resultUnused && !$this->isWasiTarget()
            && $this->getDirectArrayOperandType($left->var, $array) === Type::ARRAY
            && $this->getTypedArrayAccessDefinition($left) === null;
        $computedKey = $left->dim !== null && $this->shouldMaterializeOrderedOperand($left->dim);
        if ($consume && $left->dim === null && $this->canOptimizeRowBuiltins()
            && $right instanceof Expr\BinaryOp\Plus && $right->left instanceof Variable
            && $this->context->getMaterializedExpression($right) === null
            && $this->isPlainMixedLocal($right->left, $local = $this->parseIdentifier($right->left))
            && $this->isPureNativeIntegerExpression($right->right)) {
            return 'if (!typephp_try_append_sum(' . $array . ', ' . $local . ', '
                . $this->parseExprAsValue($right->right) . ')) { ' . $array . '.appendValue('
                . $this->parseExprAsValue($right) . '); }';
        }
        if ($consume && $left->dim !== null && ($total = $this->arrayTotalProbe($right)) !== null) {
            return $this->parseArrayDimAssignment($left, $right, consume: true, total: $total);
        }
        // A native integer's decimal representation is normalized back to
        // that same integer by Zend. Preserve computed-key capture before RHS.
        if ($consume && $left->dim instanceof Expr\Cast\String_
            && $this->context->getMaterializedExpression($left->dim) === null
            && ($this->isComputedNativeInteger($left->dim->expr)
                || ($this->canOptimizeRowBuiltins() && $left->dim->expr instanceof Variable
                    && $this->isNativeIntegerValue($left->dim->expr) && $this->isPureNativeIntegerExpression($right)))) {
            $integerTarget = clone $left;
            $integerTarget->dim = $left->dim->expr;
            return $this->parseArrayDimAssignment($integerTarget, $right, consume: true);
        }
        if ($computedKey || ($consume && ($this->isMixedFieldRead($right) || $this->isNestedFieldRead($right)
            || ($left->dim !== null && $this->isDimArithmetic($right))))) {
            return $this->parseArrayDimAssignment($left, $right, null, $consume);
        }
        $value = $this->parseExprAsValue($right);

        if ($left->dim === null) {
            if ($consume
                && ($right->getAttribute('aotLiteralArrayCache', false)
                    || ($right->getAttribute(self::ATTR_OWNED_RESULT, false)
                        && $right->getAttribute(self::ATTR_LOWERED_TYPE) === Type::ARRAY))) {
                return 'typephp_append_owned_array(' . $array . ', ' . $value . ')';
            }
            if ($resultUnused
                && ($this->canEmitDirectArrayWriteOperand($right) || $right instanceof Expr\Array_
                    || $right instanceof Expr\BinaryOp\Concat || $right instanceof Node\Scalar\InterpolatedString
                    || $right->getAttribute(self::ATTR_OWNED_RESULT, false)
                    || ($right instanceof Expr\FuncCall && $right->getAttribute(self::ATTR_LOWERED_TYPE) === Type::STR))
            ) {
                return $array . '.appendValue(' . $value . ')';
            }
            $tmp = $this->addTmpVar(Type::VAR);
            return '((' . $tmp . ' = ' . $value . ', ' . "{$array}.append({$tmp})" . '), ' . $tmp . ')';
        }
        $dim = $this->parseIdentifier($left->dim);

        if ($resultUnused
            && !$this->shouldMaterializeOrderedOperand($left->dim)
            && $this->canEmitDirectArrayWriteOperand($right)
        ) {
            if ($this->getDirectArrayOperandType($left->var, $array) === Type::ARRAY
                && $this->usesNativeScalarStorage(Type::INT) && $this->isPureNativeIntegerExpression($right)
                && in_array($this->getDirectArrayOperandType($left->dim, $dim), [Type::INT, Type::STR], true)
                && $this->getTypedArrayAccessDefinition($left) === null) {
                $index = $this->literalIntegerIndex($left->dim);
                if (!$this->isWasiTarget() && ($index !== null || $this->getDirectArrayOperandType($left->dim, $dim) === Type::INT)) {
                    $dim = $index ?? $dim;
                    return 'typephp_assign_integer_index(' . $array . ', ' . $dim . ', ' . $value . ')';
                }
                return $array . '.assignInteger(' . $dim . ', ' . $value . ')';
            }
            return $array . '.item(' . $dim . ', true) = ' . $value;
        }

        $tmp = $this->addTmpVar(Type::VAR);
        return '((' . $tmp . ' = ' . $value . ', ' . "{$array}.item({$dim}, true) = {$tmp}" . '), ' . $tmp . ')';
    }

    private function isMixedFieldRead(NodeAbstract $expr, bool $allowMixedKey = false): bool
    {
        return $this->propertyProbeReceiver($expr) !== null
            || ($expr instanceof Expr\ArrayDimFetch
                && $this->mixedDimensionReadArguments($expr, allowMixedKey: $allowMixedKey) !== null);
    }

    // Either read can invoke PHP. Keep the second key literal so no
    // expression can run ahead of the first getter or offsetGet().
    private function isNestedFieldRead(NodeAbstract $expr, bool $allowMixedKey = false): bool
    {
        if ($expr instanceof Expr\ArrayDimFetch) {
            $key = $expr->dim;
            if (!$key instanceof Node\Scalar\String_ && !($key instanceof Node\Scalar\Int_
                && $this->usesNativeScalarStorage(Type::INT) && $this->detectTypeOfExpr($key) === Type::INT)) {
                return false;
            }
        } elseif (!$expr instanceof Expr\PropertyFetch || !$expr->name instanceof Node\Identifier
            || $this->classDef?->trait || $this->classDef?->nativeObject) {
            return false;
        }
        return ($expr->var instanceof Expr\PropertyFetch || $expr->var instanceof Expr\ArrayDimFetch)
            && $this->context->getMaterializedExpression($expr) === null
            && $this->isMixedFieldRead($expr->var, $allowMixedKey)
            && $this->getTypedArrayReadDefinition($expr) === null
            && $this->detectTypeOfExpr($expr->var) === Type::VAR
            && $this->detectDeclaredClassOfExpr($expr->var) === ''
            && $this->detectTypeOfExpr($expr) === Type::VAR;
    }

    private function copyNestedField(Expr\PropertyFetch|Expr\ArrayDimFetch $expr): string
    {
        $parent = $expr->var instanceof Expr\ArrayDimFetch
            ? $this->mixedDimensionReadArguments($expr->var, allowMixedKey: true)
            : $this->propertyProbeArguments($expr->var);
        if ($expr instanceof Expr\ArrayDimFetch) {
            return 'typephp_copy_nested_dim(' . $this->parseIdentifier($expr->dim) . ', ' . $parent . ')';
        }
        return 'typephp_copy_nested_property(' . $this->propertyProbeMember($expr->name) . ', ' . $parent . ')';
    }

    /** Only for immediate consumers that never retain a borrowed field. */
    protected function fieldReadArguments(NodeAbstract $expr, bool $allowArray = false): ?string
    {
        if ($this->isNestedFieldRead($expr, allowMixedKey: true)) {
            // The intermediate receiver may be a temporary whose destructor
            // changes the other operand before the comparison or conversion.
            return $this->copyNestedField($expr);
        }
        return $expr instanceof Expr\ArrayDimFetch
            ? $this->mixedDimensionReadArguments($expr, allowMixedKey: true, allowArray: $allowArray)
            : $this->propertyProbeArguments($expr);
    }

    /**
     * Only simple statement writes may consume the captured value. Computed
     * keys and reentrant operands stay on the sequenced assignment path.
     */
    private function parseDirectLocalArrayStore(Expr\ArrayDimFetch $target, Expr $right, string $array): ?string
    {
        $dim = $target->dim;
        if ($dim === null || $this->isWasiTarget() || !$this->isVarExpr($target->var)
            || !$this->hasLocalVar($array) || $this->hasStaticVar($array) || $this->hasScopeGlobalVar($array)
            || !in_array($this->getRawVarType($array), [Type::ARRAY, Type::VAR], true)
            || $this->isNativeObjectVar($array) || $this->isStdContainer($array)
            || $this->getTypedArrayAccessDefinition($target) !== null
        ) {
            return null;
        }

        if ($this->getRawVarType($array) === Type::ARRAY && $this->isComputedNativeInteger($dim)
            && $this->isPureNativeIntegerExpression($right) && $this->canOptimizeRowBuiltins()) {
            return 'typephp_assign_computed_index(' . $array . ', {{php::copyValue(' . $this->parseIdentifier($dim)
                . ')}, {php::copyValue(' . $this->parseExprAsValue($right) . ')}})';
        }
        $literal = $this->isExactStringKey($dim);
        if (!$literal && !$this->isVarExpr($dim)) {
            return null;
        }
        $key = $this->parseIdentifier($dim);
        if (!$literal && $this->getRawVarType($array) === Type::ARRAY
            && ($this->isNativeIntegerValue($dim) || ($this->isDimArithmetic($right) && $this->isPlainMixedLocal($dim, $key)))
            && !$this->debug && !$this->isNanoMode() && !$this->functionDef?->generator) {
            if ($right instanceof Expr\ArrayDimFetch && $right->var instanceof Variable
                && $this->isPureCompositionValue($right->var, Type::ARRAY) && $right->dim
                && $this->isNativeIntegerValue($right->dim) && $this->getTypedArrayAccessDefinition($right) === null
                && $this->context->getMaterializedExpression($right) === null
                && $this->context->getMaterializedExpression($right->var) === null) {
                $input = $this->parseIdentifier($right->var) . ', ' . $this->parseIdentifier($right->dim);
                $rhs = 'typephp_detail::copyOffsetOperand(' . $input . ')';
            } elseif ($right instanceof Variable && is_string($right->name)
                && $this->isPlainMixedLocal($right, $this->parseIdentifier($right))) {
                $input = $this->parseExprAsValue($right);
                $rhs = 'php::copyValue(' . $input . ')';
            } elseif ($this->isDimArithmetic($right) && ($value = $this->parseDimArithmetic($right)) !== null) {
                $read = $right->left->left;
                if ($read->var instanceof Variable && $read->var->name === $target->var->name
                    && $read->dim instanceof Variable && $read->dim->name === $dim->name) {
                    $subtract = $right instanceof Expr\BinaryOp\Minus ? 'true' : 'false';
                    $store = $this->isNativeIntegerValue($dim) ? 'typephp_assign_index' : 'typephp_assign_dim';
                    return 'if (!typephp_try_update_index<' . $subtract . '>(' . $array . ', ' . $key . ', '
                        . $this->parseIdentifier($right->left->right) . ', ' . $this->parseIdentifier($right->right)
                        . ')) { ' . $store . '(' . $array . ', {php::copyValue(' . $value . ')}, ' . $key . '); }';
                }
                return null;
            } else {
                return null;
            }
            return 'typephp_assign_index(' . $array . ', {' . $rhs . '}, ' . $key . ')';
        }
        if (!$literal && (!$this->hasLocalVar($key) || $this->hasStaticVar($key) || $this->hasScopeGlobalVar($key)
            || !in_array($this->getRawVarType($key), [Type::STR, Type::VAR], true))
        ) {
            return null;
        }
        if (!$this->canEmitDirectArrayWriteOperand($right)
            && !($literal && $this->getRawVarType($array) === Type::ARRAY
                && $right instanceof Expr\Ternary && $right->if !== null
                && $this->isScalarSelectionArm($right->if) && $this->isScalarSelectionArm($right->else))
            && ($literal || $this->getRawVarType($array) !== Type::ARRAY
                || (!$this->isNativeCounterUpdate($right) && !$this->isDimArithmetic($right)))) {
            return null;
        }

        $this->assertExprCanBeUsedAsValue($right, 'array value');
        $value = $this->parseExprAsValue($right);
        if (!$literal && $this->getRawVarType($array) === Type::ARRAY && $this->getRawVarType($key) === Type::STR
            && $this->getDirectArrayOperandType($right, $value) === Type::INT
        ) {
            return $array . '.assignInteger(' . $key . ', ' . $value . ')';
        }
        if ($literal) {
            $key = $this->literalStringPointer($key);
            if ($right instanceof Node\Scalar\String_) {
                $value = '(' . $value . ').str()';
            } elseif ($right instanceof Expr\ConstFetch && $this->isNullExpr($right)) {
                $value = 'nullptr';
            }
            if ($this->getRawVarType($array) === Type::ARRAY && $this->canOptimizeRowBuiltins()
                && $this->isPureNativeIntegerExpression($right)) {
                $this->context->statements->integerStore = $target;
            }
            return 'typephp_assign_string_dim(' . $array . ', {{php::copyValue(' . $key
                . ')}, {php::copyValue(' . $value . ')}})';
        }
        if ($this->getRawVarType($array) === Type::ARRAY && $this->isPlainMixedLocal($dim, $key)
            && $this->isPureNativeIntegerExpression($right) && $this->canOptimizeRowBuiltins()) {
            $this->context->statements->integerStore = $target;
            return 'typephp_store_mixed_index(' . $array . ', {php::copyValue(' . $value . ')}, ' . $key . ')';
        }
        // The helper snapshots a CV key only after the RHS has been captured.
        return 'typephp_assign_dim(' . $array . ', {php::copyValue(' . $value . ')}, ' . $key . ')';
    }

    protected function parseAssignPropertyFetch(
        NodeAbstract $left,
        NodeAbstract $right,
        ?PropertyWriteTarget $target = null,
        bool $resultUnused = false,
    ): string {
        if ($target !== null) {
            $this->assertCanAssignPropertyWrite($target, $right);
        }

        if ($resultUnused && $left instanceof Expr\PropertyFetch && $this->isReplayableStringWrite($right)
            && $this->getNativePropertyDef($left) === null && $this->callbackPropertySignature($left) === null
            && ($site = $this->indexedObjectField($left)) !== null) {
            [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseAssignPropertyFetch($left, $right, $target));
            return 'if (!' . $site[0] . '.tryCopyString(' . $site[1] . ', php::copyValue(' . $this->parseExpr($right)
                . ').const_ptr())) { ' . $this->formatCapturedStmtLines($pre) . $ordinary . '; '
                . $this->formatCapturedStmtLines($post) . '}';
        }
        if ($resultUnused && $left instanceof Expr\PropertyFetch
            && ($left->var instanceof Expr\ArrayDimFetch || $left->var instanceof Expr\PropertyFetch)
            && ($this->isNativeIntegerValue($right) || $this->isComputedNativeInteger($right))
            && $this->getNativePropertyDef($left) === null && $this->callbackPropertySignature($left) === null
        ) {
            if (($site = $this->integerPropertyArraySite($left)) !== null) {
                return $site[0] . '.writeAt(' . $site[1] . ', ' . $this->parseExpr($right) . ')';
            }
            if (($site = $this->indexedObjectField($left)) !== null) {
                [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseAssignPropertyFetch($left, $right, $target));
                $attempt = $site[0] . '.tryWriteAt(' . $site[1] . ', ';
                $value = $this->parseExpr($right);
                $fallback = $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post);
                $this->context->statements->integerStore = $left;
                $left->setAttribute('indexedIntegerWrite', [$attempt, $value, $fallback]);
                return 'if (!' . $attempt . $value . ')) { ' . $fallback . '}';
            }
        }

        if ($resultUnused && $left instanceof Expr\PropertyFetch && $right instanceof Expr\PropertyFetch
            && $this->canOptimizeRowBuiltins() && $this->getNativePropertyDef($left) === null
            && ($source = $this->indexedObjectField($right)) !== null
            && ($dest = $this->indexedObjectField($left)) !== null) {
            [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseAssignPropertyFetch($left, $right, $target));
            return 'if (!' . $dest[0] . '.tryCopyString(' . $dest[1] . ', '
                . $source[0] . '.readAt<IS_STRING>(' . $source[1] . '))) { '
                . $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
        }

        if ($resultUnused && $left instanceof Expr\PropertyFetch && $right instanceof Expr\Ternary
            && $right->if && $this->context->getMaterializedExpression($right) === null
            && $this->isPureNativeIntegerExpression($right->cond) && $this->canOptimizeRowBuiltins()
            && ($this->isPureNativeIntegerExpression($right->if) || $this->isNullExpr($right->if))
            && ($this->isPureNativeIntegerExpression($right->else) || $this->isNullExpr($right->else))) {
            $nullable = $this->isNullExpr($right->if) || $this->isNullExpr($right->else);
            $site = $nullable ? $this->nullableIntegerSite($left) : $this->chainedPropertySite($left);
            if ($site !== null) {
                $yes = $this->isNullExpr($right->if) ? 'std::nullopt' : $this->parseExpr($right->if);
                $no = $this->isNullExpr($right->else) ? 'std::nullopt' : $this->parseExpr($right->else);
                if ($nullable) {
                    $yes = 'std::optional<php::Int>{' . $yes . '}';
                    $no = 'std::optional<php::Int>{' . $no . '}';
                }
                $helper = $nullable ? 'typephp_try_write_nullable_integer' : 'php::detail::tryChildInteger<true>';
                $value = '((' . $this->parseExpr($right->cond) . ') ? ' . $yes . ' : ' . $no . ')';
                [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseAssignPropertyFetch($left, $right, $target));
                return 'if (!' . $helper . '(' . $site . ', ' . $value . ')) { ' . $this->formatCapturedStmtLines($pre)
                    . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
        }

        if ($resultUnused && $left instanceof Expr\PropertyFetch && $this->isPureNativeIntegerExpression($right)
            && $this->getNativePropertyDef($left) === null && $this->callbackPropertySignature($left) === null
            && ($chain = $this->chainedPropertySite($left)) !== null) {
            $value = $this->parseExprAsValue($right);
            [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseAssignPropertyFetch($left, $right, $target));
            return 'if (!php::detail::tryChildInteger<true>(' . $chain . ', ' . $value . ')) { '
                . $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
        }

        $rightExpr = $this->parseExprAsValue($right);
        if ($target !== null) {
            $rightExpr = $this->wrapPropertyWriteTypeCheck($target, $right, $rightExpr);
        } else {
            $rightExpr = $this->wrapObjectPropertyAssignTypeCheck($left, $right, $rightExpr);
        }

        if ($resultUnused
            && $left instanceof Expr\PropertyFetch
            && !$this->shouldMaterializeOrderedOperand($left->name)
            && ($this->canEmitDirectArrayWriteOperand($right) || $this->isNativeCounterUpdate($right))
            && $this->canEmitDynamicPropertyTarget($target)
        ) {
            if ($this->getNativeScalarOperandType($right, $rightExpr) === Type::INT
                && ($site = $this->integerPropertySite($left)) !== null) {
                [$cache, $object, $member] = $site;
                return $cache . '.write(' . $object . ', ' . $member . ', ' . $rightExpr . ')';
            }
            return $this->emitDynamicPropertyFetchWrite(
                $left, $rightExpr, $target,
                $this->usesNativeScalarStorage(Type::INT) && $this->isPureNativeIntegerExpression($right),
            );
        }

        $tmp = $this->genTmpVarName();
        $this->addLocalVar($tmp, Type::VAR);
        // Comma expression: store RHS → execute side effect → evaluate to stored value
        return '((' . $tmp . ' = ' . $rightExpr . ', ' . $this->emitDynamicPropertyFetchWrite($left, $tmp, $target) . '), ' . $tmp . ')';
    }

    protected function parseRightAssociativeAssign(NodeAbstract $left, Expr\Assign $right, bool $statement): string
    {
        $chain[] = $left;
        $next    = $right;
        while ($this->isAssignExpr($next)) {
            $var = $next->var;
            $chain[] = $var;
            $next    = $next->expr;
        }
        if ($statement && $this->boxedContract($next) !== null && !array_filter($chain, fn($var) => !$this->isVarExpr($var))) {
            // Bind from right to left. A row or a factory is evaluated once.
            $writes = [];
            foreach (array_reverse($chain) as $target) {
                $writes[] = $this->parseAssignFinally($target, $next, resultUnused: true);
                $next = $target;
            }
            return implode(';' . PHP_EOL . $this->getIndent(), $writes);
        }
        $tmpVar = $this->genTmpVarName();
        $nativeClass = $this->detectClassOfExpr($next);
        if ($this->isNativeObjectClass($nativeClass)) {
            $this->addLocalVar($tmpVar, $this->getNativeStorageType($nativeClass));
            $this->addNativeObject($tmpVar, $nativeClass);
        } else {
            $this->addLocalVar($tmpVar, Type::VAR);
        }

        // Reverse the assignment chain
        $chain = array_reverse($chain);
        $list  = [];

        if (($signature = $this->callbackValueSignature($next)) !== null) {
            $this->context->callbackSignatures[$tmpVar] = $signature;
        }
        $list[] = $tmpVar . ' = ' . $this->parseExpr($next);
        $rightVar  = new Variable($tmpVar);
        // Every destination must accept the Promise, even after flattening.
        if ($next->getAttribute('typephpAsync') === 'async') {
            $rightVar->setAttribute('typephpAsync', 'async');
        }
        foreach ($chain as $var) {
            $list[] = $this->parseAssignFinally($var, $rightVar);
            // The synthetic temporary has no PHP-level binding metadata. Use
            // the original RHS to retain immutable object identity across a
            // right-associative assignment chain after validating the write.
            $this->recordImmutableAlias($var, $next);
        }

        return '(' . implode(', ', $list) . ')';
    }

    protected function parseAssign(Expr\Assign $v): string
    {
        $this->markMergeAssignment($v);
        $nativeClosure = $this->parseNativeLocalClosureAssignment($v);
        if ($nativeClosure !== null) {
            return $nativeClosure;
        }

        $left  = $v->var;
        $right = $v->expr;
        if ($this->isAssignExpr($right)) {
            // Flattening evaluates the final RHS before any target. Dimension
            // targets must instead evaluate their receiver/key before the RHS
            // and retain the value returned by the inner assignment.
            $next = $right;
            while ($next instanceof Expr\Assign) {
                if (($left instanceof Expr\ArrayDimFetch && !$this->isStdContainerExpr($left))
                    || ($next->var instanceof Expr\ArrayDimFetch && !$this->isStdContainerExpr($next->var))
                ) {
                    return $this->parseAssignFinally($left, $right);
                }
                $next = $next->expr;
            }
            return $this->parseRightAssociativeAssign($left, $right, $v->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false));
        }
        if ($left instanceof Expr\List_ && $v->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)) {
            $optimized = $this->parseAssignToMultiReturn($left, $right);
            if ($optimized !== null) {
                return $optimized;
            }
        }
        $code = $this->parseAssignFinally(
            $left,
            $right,
            $this->canFoldLocalInitializerIntoDeclaration($v),
            $v->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false),
        );
        if ($this->context->isLiteralArrayCandidate($v)
            && !$this->hasArgument($this->parseIdentifier($left))
            && ($shape = $this->getLiteralArrayShape($right)) !== null) {
            $local = $this->parseIdentifier($left);
            $this->context->registerLiteralArrayShape($local, $shape, $right);
            if ($right->getAttribute('aotLiteralArrayCache', false)
                && $this->context->isConstantLiteralCandidate($v)
                && $this->getRawVarType($local) === Type::ARRAY
                && $this->context->getTypedArrayContract($local) === null
                && !$this->hasScopeGlobalVar($local) && !$this->hasStaticVar($local)
                && $this->literalArrayEntries($right) !== null) {
                $this->context->bindConstantLiteral($local, $right);
                return '';
            }
            if ($right->getAttribute('aotLiteralArrayCache', false)
                && $this->getRawVarType($local) === Type::ARRAY
                && !$this->hasScopeGlobalVar($local) && !$this->hasStaticVar($local)
                && !isset($this->context->localVarInitializers[$local])) {
                // Keep the assignment at its source position, but avoid an
                // empty HashTable allocation before installing the template.
                $this->initializeEmptyArrayValueSlot($local);
            }
        }
        return $code;
    }

    /**
     * A hoist-safe value assigned to a new function-top-level local can
     * initialize the already-hoisted C++ declaration directly. Keep runtime
     * constants, arrays and compound expressions on the ordinary path: their
     * evaluation order or generated temporaries must remain at the source site.
     */
    private function canFoldLocalInitializerIntoDeclaration(Expr\Assign $assign): bool
    {
        if ($this->context->stacklessGenerator !== null
            || !$assign->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
            || $this->context->scopeLevel !== 1
            || !$this->isVarExpr($assign->var)
            || !is_string($assign->var->name)
        ) {
            return false;
        }
        $name = $this->parseWritableIdentifier($assign->var);
        if ($name === 'this_' || $this->hasVar($name)) {
            return false;
        }
        return $this->isHoistSafeDeclarationInitializer($assign->expr);
    }

    private function isHoistSafeDeclarationInitializer(Expr $expr): bool
    {
        $literal = $expr instanceof Node\Scalar\Int_
            || $expr instanceof Node\Scalar\Float_
            || $expr instanceof Node\Scalar\String_
            || ($expr instanceof Expr\ConstFetch && $this->isHoistSafeConstFetch($expr))
            || ($expr instanceof Expr\ClassConstFetch && $this->isHoistSafeClassConstFetch($expr))
            || (($expr instanceof Expr\UnaryPlus || $expr instanceof Expr\UnaryMinus)
                && ($expr->expr instanceof Node\Scalar\Int_ || $expr->expr instanceof Node\Scalar\Float_));

        return $literal && in_array(
            $this->detectTypeOfExpr($expr),
            [Type::INT, Type::FLOAT, Type::BOOL, Type::STR, Type::VAR],
            true,
        );
    }

    private function parseAssignToMultiReturn(Expr\List_ $left, Expr $right): ?string
    {
        if (!$right instanceof Expr\FuncCall
            || (!$this->isNameExpr($right->name) && !$this->isFullNameExpr($right->name))) {
            return null;
        }

        $nativeFunc = $this->findNativeFunction($this->parseIdentifier($right->name));
        if ($nativeFunc === false) {
            return null;
        }
        $functionDef = $this->getFunction($nativeFunc);
        if (!$functionDef->hasMultiReturn()
            || $functionDef->multiReturnCount < count($left->items)
            || $this->shouldUseDynamicCallForNativeArgs($nativeFunc, $right->args)) {
            return null;
        }

        $variables = [];
        foreach ($left->items as $item) {
            if (!$item instanceof ArrayItem || $item->key !== null || $item->unpack || $item->byRef
                || !$this->isVarExpr($item->value) || !is_string($item->value->name)) {
                return null;
            }
            $name = $this->parseWritableIdentifier($item->value);
            if ($this->hasVar($name) && $this->getVarType($name) !== Type::VAR) {
                return null;
            }
            $variables[] = $name;
        }

        foreach ($variables as $variableName) {
            if (!$this->hasVar($variableName)) {
                $this->addLocalVar($variableName, Type::VAR);
            }
        }
        $tieItems = array_merge(
            $variables,
            array_fill(0, $functionDef->multiReturnCount - count($variables), 'std::ignore'),
        );
        $right->setAttribute(self::ATTR_MULTI_RETURN_IMPL, true);
        return 'std::tie(' . implode(', ', $tieItems) . ') = ' . $this->parseFuncCall($right);
    }

    protected function parseAssignToList(Expr $left, Expr $right): string
    {
        $items = $left->items;
        $code  = '{' . PHP_EOL;
        $code .= $this->withIndentedBlock(function () use ($items, $right): string {
            $tmpVar = $this->genTmpVarName();
            $this->addLocalVar($tmpVar, Type::VAR);
            $code = $this->getIndent() . $tmpVar . ' = ' . $this->parseExpr($right) . ';' . PHP_EOL;
            if (($shape = $this->getLiteralArrayShape($right)) !== null) {
                $this->context->registerLiteralArrayShape($tmpVar, $shape);
            }
            $split = $right instanceof Expr\FuncCall && !$this->isWasiTarget() && $this->rowCall($right, 'explode', 2, 3);
            foreach ($items as $k => $item) {
                if (!$item) {
                    continue;
                }
                if ($item instanceof ArrayItem) {
                    // explode returns a dense list. An absent token warns at
                    // its own read, after any preceding target was assigned.
                    if ($split && $item->key === null) {
                        $code .= $this->getIndent() . 'if (UNEXPECTED(' . $tmpVar . '.isArray() && zend_hash_num_elements(Z_ARRVAL_P('
                            . $tmpVar . '.unwrap_ptr())) <= ' . $k . ')) { zend_error(E_WARNING, '
                            . '"Undefined array key ' . $k . '"); php::throwErrorIfOccurred(); }' . PHP_EOL;
                    }
                    $key = $item->key ?? new Node\Scalar\Int_($k, $item->getAttributes());
                    $itemExpr = new Expr\ArrayDimFetch(
                        new Variable($tmpVar, $item->getAttributes()),
                        $key,
                        $item->getAttributes(),
                    );
                    if ($item->value instanceof Expr\List_) {
                        $code .= $this->getIndent()
                            . $this->parseAssignToList($item->value, $itemExpr)
                            . PHP_EOL;
                    } else {
                        $code .= $this->getIndent()
                            . $this->parseDestructuringWrite($item->value, $itemExpr)
                            . ';' . PHP_EOL;
                    }
                } else {
                    $this->unsupportedSyntax($item);
                }
            }
            // Don't leave the source pinned until the next destructuring.
            // In particular, the next write would separate the entire array.
            $code .= $this->getIndent() . $tmpVar . '.unset();' . PHP_EOL;
            return $code;
        });

        $code .= $this->getIndent() . '}';
        if ($right instanceof Expr\ArrayDimFetch && $this->canOptimizeRowBuiltins()
            && count($items) >= 2 && count($items) <= 16
            && $this->context->getMaterializedExpression($right) === null
            && ($args = $this->getDirectArrayDimOperands($right)) !== null) {
            $budget = 16;
            $targets = $this->packedListTargets($left, $budget);
            if ($targets !== null) {
                return 'if (!typephp_unpack_row(' . $args[0] . ', ' . $args[1] . ', ' . $targets . ')) ' . $code;
            }
        }
        if (!$this->isWasiTarget() && $right instanceof Variable && is_string($right->name)
            && !$this->isSuperGlobal($right->name) && count($items) >= 2 && count($items) <= 16) {
            $source = $this->parseIdentifier($right);
            if ($this->hasLocalVar($source) && $this->getRawVarType($source) === Type::ARRAY) {
                if (($keys = $this->keyedListTargets($left)) !== null) {
                    return 'if (!typephp_unpack_keys(' . $source . ', {' . $keys . '})) ' . $code;
                }
                $budget = 16;
                $targets = $this->packedListTargets($left, $budget);
                if ($targets !== null) {
                    return 'if (!typephp_unpack_scalars(' . $source . ', ' . $targets . ')) ' . $code;
                }
            }
        }
        return $code;
    }

    /**
     * Only the immutable table lookup moves out of the loop. Key and RHS
     * snapshots are still taken at the original assignment site.
     */
    private function literalStringPointer(string $literal): string
    {
        return $this->loopStringLiteral($literal, true);
    }

    private function loopStringLiteral(string $literal, bool $pointer = false): string
    {
        $key = $pointer ? '(' . $literal . ').str()' : $literal;
        if (!$this->context->inContinuableLoop || $this->context->inClosure || $this->functionDef?->generator
            || $this->noLiteralStrings || !str_starts_with($literal, self::LITERAL_STRING_GETTER . '(')) {
            return $key;
        }
        if (isset($this->context->loopLiteralKeys[$key])) {
            return $this->context->loopLiteralKeys[$key];
        }
        if (count($this->context->loopLiteralKeys) >= 16) {
            return $key;
        }
        $slot = $this->addTmpVar($pointer ? 'zend_string *const' : 'const php::Str &');
        $this->context->localVarInitializers[$slot] = $key;
        return $this->context->loopLiteralKeys[$key] = $slot;
    }

    /** Use the same hoisted strings for a dense literal selection as for a ternary. */
    private function literalStringSelection(Expr\ArrayDimFetch $read, string $dest): ?string
    {
        if (!$read->var instanceof Expr\Array_ || !$read->var->items || count($read->var->items) > 16
            || !$read->dim || !$this->isPureNativeIntegerExpression($read->dim) || $this->noLiteralStrings
            || $this->context->getMaterializedExpression($read) !== null
            || $this->context->getMaterializedExpression($read->var) !== null) {
            return null;
        }
        foreach ($read->var->items as $item) {
            if (!$item || $item->key || $item->byRef || $item->unpack || !$item->value instanceof Node\Scalar\String_) {
                return null;
            }
        }
        $values = [];
        foreach ($read->var->items as $item) {
            $values[] = $this->literalStringPointer($this->parseIdentifier($item->value));
        }
        return 'typephp_select_literal_string(' . $dest . ', ' . $this->parseExpr($read->dim)
            . ', {' . implode(', ', $values) . '})';
    }

    private function keyedListTargets(Expr\List_ $list): ?string
    {
        if ($this->noLiteralStrings) {
            return null;
        }
        $targets = [];
        foreach ($list->items as $item) {
            if (!$item || $item->byRef || !$item->key || !$this->isExactStringKey($item->key)
                || !$item->value instanceof Variable || !is_string($item->value->name)
                || !$this->isPlainMixedLocal($item->value, $name = $this->parseIdentifier($item->value))) {
                return null;
            }
            $targets[] = '{' . $this->literalStringPointer($this->parseIdentifier($item->key)) . ', ' . $name . '}';
        }
        return implode(', ', $targets);
    }

    private function packedListTargets(Expr\List_ $list, int &$budget): ?string
    {
        $targets = [];
        foreach ($list->items as $item) {
            if (--$budget < 0 || $item?->key || $item?->byRef) {
                return null;
            }
            if (!$item) {
                $targets[] = 'nullptr';
                continue;
            }
            $value = $item->value;
            if ($value instanceof Expr\List_) {
                $children = $this->packedListTargets($value, $budget);
                if ($children === null) {
                    return null;
                }
                $targets[] = 'std::forward_as_tuple(' . $children . ')';
            } elseif ($value instanceof Variable && is_string($value->name)
                && $this->isPlainMixedLocal($value, $name = $this->parseIdentifier($value))) {
                $targets[] = $name;
            } else {
                return null;
            }
        }
        return $targets ? implode(', ', $targets) : null;
    }

    /** List assignment and foreach share indirect-write checks and conversions. */
    protected function parseDestructuringWrite(Expr $target, Expr $value): string
    {
        $writeTarget = $target;
        while ($writeTarget instanceof Expr\ArrayDimFetch) {
            $writeTarget = $writeTarget->var;
        }
        if ($writeTarget instanceof Expr\PropertyFetch) {
            $this->preparePropertyWriteTarget($writeTarget, false);
        }
        return $this->parseAssignFinally($target, $value, false, $target instanceof Expr\Variable);
    }

    protected function parseAssignFinally(
        Expr $left,
        Expr $right,
        bool $foldIntoDeclaration = false,
        bool $resultUnused = false,
    ): string {
        $this->assertImmutableMutationTarget($left, true);
        if ($left->getAttribute('pendingFinallyReturn') && !$this->context->inClosure
            && isset($this->functionDef->containerReturn['nativeResult'])) {
            $name = $this->parseIdentifier($left);
            $info = $this->functionDef->containerReturn;
            $info['pendingReturn'] = true;
            $this->registerStdStorage($name, $info);
            return $this->writeNativeContainerResult($right, $info, $this->stdContainerRef($name));
        }
        $this->bindCallbackAssignment($left, $right);
        $nativeCallback = $this->parseNativeCallbackAssignment($left, $right);
        if ($nativeCallback !== null) {
            return $nativeCallback;
        }
        // Dimension writes keep the nested assignments to preserve evaluation order.
        $source = $right;
        while ($source instanceof Expr\Assign) {
            $source = $source->expr;
        }
        $async = $source->getAttribute('typephpAsync');
        if ($async !== null) {
            if (!$left instanceof Variable || !is_string($left->name)) {
                $this->fatalError($left, 'async results require a simple var variable');
            }
            $destination = $this->parseWritableIdentifier($left);
            if ($async === 'await') {
                // A mixed value can carry a Promise across calls. Only the
                // runtime can check the current value before replacing it.
                $this->requireVar($left, $destination);
            }
            if ($this->hasVar($destination) && $this->getRawVarType($destination) !== Type::VAR) {
                $this->fatalError($left, $async . ' requires var storage for $' . $destination);
            }
        }
        $this->recordImmutableAlias($left, $right);
        if ($left instanceof Expr\PropertyFetch || $left instanceof Expr\StaticPropertyFetch) {
            $this->checkGenericPropertyAssignment($left, $right);
        }
        $typedArrayAssignment = $this->parseTypedArrayAssignment($left, $right);
        if ($typedArrayAssignment !== null) {
            return $typedArrayAssignment;
        }
        $this->assertNotNullsafeWriteContext($left);
        $this->assertNativeArrayAccessDirectWrite($left, true);
        if ($left instanceof Expr\ArrayDimFetch) {
            $this->declareArrayWriteRoot($left);
        }
        if ($left instanceof Expr\ArrayDimFetch
            && $this->isNativeObjectClass($this->detectClassOfExpr($left->var))
        ) {
            if ($this->isNativeObjectClass($this->detectClassOfExpr($right))) {
                $this->fatalError(
                    $right,
                    'Native objects cannot cross a PHP/ZendVM argument boundary',
                );
            }
            $result = $this->addTmpVar(Type::VAR);
            $key = $this->addTmpVar(Type::VAR);
            $store = $this->parseNativeArrayAccessCall(
                $left,
                'offsetSet',
                [
                    new Node\Arg(new Variable($key)),
                    new Node\Arg(new Variable($result)),
                ],
            );
            if ($left->dim === null) {
                $keyExpr = self::VALUE_NULL;
                $keyBefore = $keyAfter = [];
            } else {
                [$keyExpr, $keyBefore, $keyAfter] = $this->parseExprWithCapturedStmts($left->dim);
            }
            [$rightExpr, $rightBefore, $rightAfter] = $this->parseExprWithCapturedStmts($right);

            $code = '[&]() -> php::Var {' . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($keyBefore);
            $code .= $this->getIndent() . $key . ' = ' . $keyExpr . ';' . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($keyAfter);
            $code .= $this->formatCapturedStmtLines($rightBefore);
            $code .= $this->getIndent() . $result . ' = ' . $rightExpr . ';' . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($rightAfter);
            $code .= $this->getIndent() . $store . ';' . PHP_EOL;
            $code .= $this->getIndent() . 'return ' . $result . ';' . PHP_EOL;
            return $code . $this->getIndent() . '}()';
        }
        $rightClass = $this->detectClassOfExpr($right);

        if ($this->isVarExpr($left) && ($right instanceof Expr\Variable || $right instanceof Expr\ArrayDimFetch
            || $right instanceof Expr\PropertyFetch || $right instanceof Expr\StaticPropertyFetch)) {
            $info = $this->boxedContract($right);
            if (isset($info['decl']) && !isset($info['accessor'])) {
                $var = $this->parseWritableIdentifier($left);
                if ($var === 'this_') {
                    $this->fatalError($left, 'Cannot re-assign $this');
                }
                // A dynamic destination retains the owner without acquiring a
                // generic type. New locals and typed bindings retain the contract.
                if ($this->hasVar($var) && !$this->isStdContainer($var) && $this->getVarType($var) === Type::VAR
                    && !$this->isNativeObjectClass($info['class'] ?? '')) {
                    $this->retainStdBoxValue($right);
                } else {
                    return $this->bindReturnedContainer($var, $right, $this->stdResultContract($info), $resultUnused);
                }
            }
        }
        $this->assertExprCanBeUsedAsValue($right, 'assignment');

        if ($left instanceof Expr\List_) {
            if ($this->isNativeObjectClass($rightClass)) {
                $this->fatalError($right, 'Native objects cannot be destructured into PHP values');
            }
            if ($resultUnused && $right instanceof Expr\FuncCall && count($left->items) <= 8
                && $this->canOptimizeRowBuiltins() && !$this->noLiteralStrings
                && ($spec = $this->literalSplitSpec($right)) !== null) {
                // Lower the ordinary assignment first to establish target types.
                // Keep all argument evaluation inside the fallback.
                [$code, $before, $after] = $this->captureStmtLines(fn() => $this->parseAssignToList($left, $right));
                $guard = $this->splitListGuard($left, $right, $spec);
                return ($guard === null ? '' : 'if (!' . $guard . ') ') . '{' . PHP_EOL
                    . $this->formatCapturedStmtLines($before) . $this->getIndent() . $code . PHP_EOL
                    . $this->formatCapturedStmtLines($after) . $this->getIndent() . '}';
            }
            return $this->parseAssignToList($left, $right);
        }

        if ($this->isNativeObjectClass($rightClass)) {
            if ($this->isVarExpr($left)) {
                $degradedName = $this->parseVariable($left);
                if (isset($this->context->varTypeDegradations[$degradedName])) {
                    $this->fatalError(
                        $left,
                        "Native object variable `\${$degradedName}` cannot be degraded to var for Closure reference capture",
                    );
                }
            }
            $allowed = false;
            if ($this->isVarExpr($left)) {
                $leftName = $this->parseVariable($left);
                $declaredClass = $this->getDeclaredObjectType($leftName);
                if ($declaredClass !== '' && $this->isInterface($declaredClass)) {
                    $this->fatalError(
                        $left,
                        'Native objects cannot be assigned to interface-typed variables',
                    );
                }
                $allowed = !$this->hasVar($leftName)
                    || $this->isNativeObjectVar($leftName)
                    || $this->hasScopeGlobalVar($leftName)
                    || $this->hasStaticVar($leftName);
                if (!$allowed && $this->getVarType($leftName) === Type::VAR) {
                    // `$x = null;` registers a php::Var local. Rejecting the later
                    // Native assignment with the generic array/property/mixed message
                    // hides the real cause and the idiomatic fix.
                    $this->fatalError(
                        $left,
                        'Cannot assign Native object `' . $rightClass . '` to local variable `$' . $leftName
                        . '` initialized as a dynamic/mixed value (for example with `null`); '
                        . 'Native objects must keep a typed variable. Initialize `$' . $leftName
                        . '` from a typed Native value, or return `?' . $rightClass
                        . '` from the selection helper and return the matching element directly',
                    );
                }
                if ($allowed && ($this->hasScopeGlobalVar($leftName) || $this->hasStaticVar($leftName))) {
                    $this->promoteGlobalOrStaticToNativeObject($leftName, $rightClass, $right);
                }
            } elseif (($globalSlot = $this->getStaticGlobalsSlot($left)) !== null) {
                if (!$this->hasGlobalVar($globalSlot)) {
                    $this->addGlobalVar($globalSlot, Type::VAR);
                }
                if (!$this->hasScopeGlobalVar($globalSlot)) {
                    $this->addScopeGlobalVar($globalSlot, $this->globalVars[$globalSlot]);
                }
                $this->promoteGlobalOrStaticToNativeObject($globalSlot, $rightClass, $right);
                $allowed = true;
            } elseif ($left instanceof Expr\StaticPropertyFetch) {
                $property = $this->nativeClassStaticProperty($left)?->propertyDef;
                $allowed = $property !== null && $property->type === Type::OBJECT
                    && $this->isNativeObjectClass($property->class);
            } elseif ($left instanceof Expr\PropertyFetch && $this->isIdExpr($left->name)) {
                $receiverClass = $this->detectClassOfExpr($left->var);
                if ($this->isNativeObjectClass($receiverClass)) {
                    $propertyName = $left->name->toString();
                    $resolution = $this->resolveNativeInstanceProperty($left, $propertyName, $receiverClass);
                    if ($resolution !== null) {
                        $this->applyNativePropertyAccessResult($left, $resolution);
                    }
                    $property = $resolution?->propertyDef;
                    if ($property !== null && $property->class !== '' && $this->isInterface($property->class)) {
                        $this->fatalError(
                            $left,
                            'Native objects cannot be assigned to interface-typed properties',
                        );
                    }
                    $allowed = $property !== null
                        && $property->type === Type::OBJECT
                        && $this->isNativeObjectClass($property->class);
                }
            } elseif ($left instanceof Expr\ArrayDimFetch && $this->isStdContainerExpr($left)) {
                $info = $this->isStdArrayExpr($left)
                    ? $this->getStdArrayInfo($left)
                    : $this->getStdContainerInfo($left);
                // A std container with a concrete Native class element type is
                // compile-time storage, not a PHP array/Variant boundary.
                $allowed = $info !== null
                    && isset($info['class'])
                    && $this->isNativeObjectClass($info['class']);
            }
            if (!$allowed) {
                $this->fatalError(
                    $left,
                    'Native objects cannot be stored in PHP arrays, PHP object properties, static properties, or mixed variables',
                );
            }
        }

        // A direct assignment to readonly must go through write_property so
        // Zend can enforce scope, initialization state, type and clone rules.
        $propertyWriteTarget = $this->preparePropertyWriteTarget($left, true);
        $type = $this->detectTypeOfExpr($right);
        $finalVarType = $this->getNormalAssignType($type);
        $runtimeObjectAssignClass = '';
        $assigningNullToTypedObject = false;
        $markNativeObjectNonNull = false;
        if ($type === Type::VOID) {
            $type = Type::VAR;
        }

        if ($left instanceof Expr\PropertyFetch && ($setter = $this->getPropertyHookSetter($left)) !== null) {
            return $this->parseAssignPropertyHook($left, $right, $propertyWriteTarget, $setter);
        }
        if ($left instanceof Expr\PropertyFetch && $this->isReadOnlyPropertyHook($left)) {
            $this->fatalError($left, 'Cannot write to read-only hooked property');
        }

        if ($left instanceof Expr\StaticPropertyFetch
            && (!$left->name instanceof Node\Identifier || !$left->class instanceof Node\Name)) {
            return $this->parseDynamicStaticPropertyFetch($left, write: $right);
        }
        if ($left instanceof Expr\StaticPropertyFetch && ($static = $this->nativeClassStaticProperty($left)) !== null) {
            return $this->assignNativeClassProperty($propertyWriteTarget, $static->requestedClass, $right);
        }
        if ($left instanceof Expr\PropertyFetch && $this->isIdExpr($left->name)) {
            $receiverClass = $this->detectClassOfExpr($left->var);
            if ($this->isNativeObjectClass($receiverClass)) {
                $propertyName = $left->name->toString();
                $access = $this->getNativePropertyAccess($left);
                if ($access === null) {
                    $resolution = $this->resolveNativeInstanceProperty($left, $propertyName, $receiverClass);
                    if ($resolution === null) {
                        $this->fatalError($left, "Native class `{$receiverClass}` has no property `\${$propertyName}`");
                    }
                    $this->applyNativePropertyAccessResult($left, $resolution);
                    $access = $this->getNativePropertyAccess($left);
                }
                return $this->assignNativeClassProperty($propertyWriteTarget, $receiverClass, $right);
            }
        }

        if ($propertyWriteTarget !== null && $this->shouldUseDynamicNativePropertyWrite($left, $type)) {
            return $this->parseAssignPropertyFetch($left, $right, $propertyWriteTarget, $resultUnused);
        }

        if ($this->isVarExpr($left)) {
            $var = $this->parseWritableIdentifier($left);
            if ($var === 'this_') {
                $this->fatalError($left, 'Cannot re-assign $this');
            }
            if ($right instanceof Expr\StaticCall && $right->hasAttribute(GenericLowering::FACTORY)
                && ($this->context->scopeLevel > 1 || $this->hasVar($var)
                    || $this->context->needsStdBindingSlot($left->name))) {
                $factory = $this->parseStdContract($right->getAttribute(GenericLowering::FACTORY));
                if (isset($factory['decl'])) {
                    if ($this->isNativeObjectClass($factory['class'] ?? '')) {
                        if ($this->hasScopeGlobalVar($var) || $this->hasStaticVar($var)) {
                            $this->assertNativeStdContainerFunctionLocal($right);
                        }
                        $factory['nativeResult'] = true;
                    }
                    return $this->bindReturnedContainer($var, $right, $factory, $resultUnused);
                }
            }
            $return = $right instanceof Expr\CallLike ? $this->calledContainerReturn($right)
                : ($this->selectionValues($right) !== null ? $this->selectedBoxContract($right) : null);
            if (isset($return['decl'])) {
                return $this->bindReturnedContainer($var, $right, $return, $resultUnused);
            }
            $assigningNullToTypedObject = $this->hasVar($var)
                && $this->getVarType($var) === Type::OBJECT
                && $this->isNull($right);
            if ($this->isStdContainer($var)) {
                $this->fatalError($left, 'Std container bindings cannot be replaced; modify the container contents instead');
            }
            // Infer the type and obtain the object's class name; return an empty string for non-objects
            $rightClass = $this->detectClassOfExpr($right);
            $markNativeObjectNonNull = $this->context->scopeLevel <= 1
                && !$this->hasScopeGlobalVar($var)
                && !$this->hasStaticVar($var)
                && $this->isNativeObjectClass($rightClass)
                && $this->isNativeObjectExpressionKnownNonNull($right);
            if ($this->isNativeObjectVar($var)) {
                // Assignment rebinds the local pointer slot. Even an
                // assignment nested in a conditional invalidates the simple
                // non-null proof; later reads fall back to nativeDeref().
                $this->forgetNativeObjectNonNull($var);
                $leftClass = $this->getNativeObjectVarClass($var);
                if ($this->isNull($right)) {
                    return $var . ' = ' . $this->nativeNull($leftClass);
                }
                if ($rightClass === '' || !$this->isNativeObjectClass($rightClass)) {
                    $this->fatalError($right, "Native object `\${$var}` cannot be converted to var/object");
                }
                if (!$this->isObjectClassStaticallyAssignableTo($rightClass, $leftClass)) {
                    $this->fatalError($right, "Cannot assign native object `{$rightClass}` to `{$leftClass}`");
                }
            }
            // The right-hand value is an object and its class name is known; the left-hand side must match the right-hand side's class
            if ($rightClass) {
                if (!$this->hasVar($var)) {
                    if ($this->isNativeObjectClass($rightClass)) {
                        $this->addLocalVar($var, $this->getNativeStorageType($rightClass));
                        $this->addNativeObject($var, $rightClass);
                    } else {
                        $this->addLocalVar($var, Type::OBJECT);
                        $this->addObject($var, $rightClass);
                    }
                } elseif (($leftClass = $this->getDeclaredObjectType($var)) !== '') {
                    if ($this->isObjectClassStaticallyAssignableTo($rightClass, $leftClass)) {
                        // A child object can be assigned to a parent typed object.
                    } elseif ($this->isInterface($rightClass) || $this->isAbstractClass($rightClass) || $this->isObjectClassStaticallyAssignableTo($leftClass, $rightClass)) {
                        if ($this->isKnownConcreteObjectExpr($right, $rightClass)) {
                            $this->fatalError($left, "Cannot re-assign typed object `\${$var}` from `{$leftClass}` to `{$rightClass}`");
                        }
                        // Parent/interface/abstract declarations are not precise enough for a concrete typed object.
                        $runtimeObjectAssignClass = $leftClass;
                    } else {
                        $this->fatalError($left, "Cannot re-assign typed object `\${$var}` from `{$leftClass}` to `{$rightClass}`");
                    }
                } else {
                    $this->checkVarAssignExpr($left, $this->getVarType($var), Type::OBJECT);
                }
            } else {
                if ($this->isFuncCallExpr($right) and $this->isNameExpr($right->name)) {
                    $type = $type === Type::VOID ? Type::VAR : $type;
                } elseif ($this->isStaticCall($right) and $this->isNameExpr($right->class) and $this->isIdExpr($right->name)) {
                    $class = $this->parseIdentifier($right->class);
                    if ($this->isStdClassExpr($right->class)) {
                        $stdMethod = strtolower($right->name->toString());
                        if (in_array($stdMethod, ['array', 'vector', 'map', 'orderedmap'], true)) {
                            $this->assertStdLocalCapture($left, $var);
                            if ($this->hasScopeGlobalVar($var) || $this->hasStaticVar($var)) {
                                $this->assertNativeStdContainerFunctionLocal($right);
                            }
                            if ($this->hasVar($var)) {
                                $this->fatalError($left, "Cannot re-assign `\${$var}` to std::{$right->name->toString()}");
                            }
                            if ($this->context->scopeLevel > 1) {
                                $this->fatalError($left, "Must create std::{$right->name->toString()} in the top-level scope of the function");
                            }
                            return $this->parseGenericFactory($right, $var);
                        } else {
                            if (!$this->hasVar($var)) {
                                $valueExpr = $this->parseStdCall($right);
                                $finalVarType = $right->getAttribute('nativeType') ?? Type::VAR;
                                $this->addLocalVar($var, $finalVarType);
                                if ($finalVarType !== Type::VAR) {
                                    $this->context->explicitNativeTypeVars[$var] = true;
                                }
                                return $var . ' = ' . $valueExpr;
                            }

                            // An existing local keeps its established storage and
                            // declared object constraint. std::any() deliberately
                            // erases only the RHS static type; returning directly
                            // here would bypass the normal assignment/type-check
                            // pipeline for typed objects and native scalars.
                            if (in_array($stdMethod, ['int', 'float', 'bool'], true)) {
                                $this->context->explicitNativeTypeVars[$var] = true;
                            }
                        }
                    }
                } elseif ($this->isVarExpr($right)) {
                    $rightVar = $this->parseIdentifier($right);
                    if (isset($this->context->explicitNativeTypeVars[$rightVar])) {
                        $this->context->explicitNativeTypeVars[$var] = true;
                    }
                    $this->assertStdContainerDoesNotEscapeNativeObjects($right, $rightVar);
                    $type = $right->getAttribute('owningStdBox') ? Type::VAR : $this->getVarType($rightVar);
                    $finalVarType = $this->getNormalAssignType($type);
                    $leftClass = $this->getDeclaredObjectType($var);
                    $rightClass = $this->getDeclaredObjectType($rightVar);
                    if ($leftClass !== '' and $rightClass !== '') {
                        if ($this->isObjectClassStaticallyAssignableTo($rightClass, $leftClass)) {
                            // A child object can be assigned to a parent typed object.
                        } elseif ($this->isInterface($rightClass) || $this->isAbstractClass($rightClass) || $this->isObjectClassStaticallyAssignableTo($leftClass, $rightClass)) {
                            $runtimeObjectAssignClass = $leftClass;
                        } else {
                            $this->fatalError($left, "Cannot re-assign typed object `\${$var}` from `{$leftClass}` to `{$rightClass}`");
                        }
                    }
                }
                // On first assignment the variable's type is determined. PHP variable scope is function-level, so variables declared in for/while blocks remain usable outside the block
                if (!$this->hasVar($var)) {
                    // Only bindings that exist before launch can supply operands
                    // or implicit captures. Do not expose the new Promise slot.
                    if ($async === 'async') {
                        $value = $this->parseAssignRightExpr($right);
                        if ($this->getRawVarType($var) !== Type::VAR) {
                            $this->fatalError($left, 'async requires var storage for $' . $var);
                        }
                        $this->addLocalVar($var, Type::VAR);
                        return $var . ' = ' . $value;
                    }
                    $finalVarType = $this->getNormalAssignType($type);
                    if ($finalVarType === Type::OBJECT && $this->context->getObjectBindingWriteCount($var) > 1) {
                        // Generic object unions may later be rebound to a
                        // scalar in PHP. Preserve that local's dynamic slot.
                        $finalVarType = Type::VAR;
                    }
                    $finalVarType = $this->isNativeType($finalVarType) ? $this->getNativeType($finalVarType) : $finalVarType;
                    $this->addLocalVar($var, $finalVarType);
                } else {
                    $finalVarType = $this->getVarType($var);
                    $rawVarType = $this->getRawVarType($var);
                    if (Type::isTypedRefType($rawVarType)) {
                        $this->checkTypedReferenceAssignExpr($left, $rawVarType, $type);
                    } else {
                        $this->checkVarAssignExpr($left, $finalVarType, $type);
                        if ($type === Type::VAR && !$assigningNullToTypedObject
                            && $finalVarType !== Type::VAR && $finalVarType !== Type::REF
                            && $this->hasLocalVar($var)) {
                            $this->warnDynamicLocalAssignment($left, $finalVarType);
                        }
                    }
                    $declaredObjectClass = $this->getDeclaredObjectType($var);
                    if (!$assigningNullToTypedObject
                        && $finalVarType === Type::OBJECT
                        && $declaredObjectClass !== ''
                        && ($type === Type::VAR || $type === Type::OBJECT)) {
                        $runtimeObjectAssignClass = $declaredObjectClass;
                    }
                }
            }
        } elseif ($this->isPropertyFetch($left) and !$this->isNativePropertyAccess($left)) {
            return $this->parseAssignPropertyFetch($left, $right, $propertyWriteTarget, $resultUnused);
        } elseif ($left instanceof Expr\ArrayDimFetch && $this->isStdContainerExpr($left)) {
            // Resolve the full access path before dispatching PHP/ArrayAccess
            // writes. Nested std::array elements must update native storage,
            // rather than a converted copy of an intermediate container.
            return $this->parseStdContainerAssign($left, $right);
        } elseif ($this->isArrayDimFetch($left) and $this->isVarExpr($left->var)) {
            $tmp = $this->parseIdentifier($left->var);
            $this->assertArrayDimVariableTypeIsSupported($left, $tmp);
            return $this->parseAssignArrayDim($left, $right, $resultUnused);
        } elseif ($this->isArrayDimFetch($left) and $this->isPropertyFetch($left->var)) {
            return $this->parseAssignPropertyArrayDim($left, $right, $resultUnused);
        } elseif ($this->isArrayDimFetch($left) and $this->isStaticPropertyFetch($left->var)) {
            $this->preparePropertyWriteTarget($left->var);
            return $this->parseAssignStaticPropertyArrayDim($left, $right, $resultUnused);
        } elseif ($left instanceof Expr\ArrayDimFetch) {
            $lookup = false;
            $amount = null;
            if ($resultUnused && $left->var instanceof Expr\ArrayDimFetch && $left->var->var instanceof Expr\PropertyFetch
                && $this->canOptimizeRowBuiltins() && $this->context->getMaterializedExpression($left) === null
                && $this->context->getMaterializedExpression($left->var) === null
                && ($this->isStableLocalIndex($left->var->dim) || $this->isRowFieldKey($left->var->dim))
                && ($this->isStableLocalIndex($left->dim) || $this->isRowFieldKey($left->dim))
                && ($this->isPureNativeIntegerExpression($right)
                    || (($amount = $this->checkedIntegerTree($right, 0, $lookup)) !== null && $lookup))
                && (($site = $this->indexedObjectField($left->var->var)) !== null
                    || ($chain = $this->chainedPropertySite($left->var->var, Type::ARRAY)) !== null)) {
                [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseArrayDimAssignment($left, $right));
                $snapshot = $amount !== null ? $this->addTmpVar('TypePhpIntegerTerm') : null;
                $rhs = $snapshot !== null ? $snapshot . '.value' : $this->parseExpr($right);
                $innerKey = $this->parseIdentifier($left->dim);
                if ($this->isExactStringKey($left->dim)) {
                    $innerKey = $this->literalStringPointer($innerKey);
                }
                $store = ($site !== null ? $site[0] . '.tryStoreNestedIndex(' . $site[1]
                    : 'typephp_try_store_nested_index(php::detail::writableChildArray(' . $chain . ')')
                    . ', {{php::copyValue('
                    . $this->parseIdentifier($left->var->dim) . ')}, {php::copyValue(' . $innerKey
                    . ')}, {php::copyValue(' . $rhs . ')}})';
                if ($snapshot !== null) {
                    $store = '(' . $snapshot . ' = ' . $amount . ', ' . $snapshot . '.valid ? ' . $store . ' : nullptr)';
                }
                $fallback = $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post);
                $this->context->statements->integerStore = $left;
                $left->setAttribute('indexedArrayStore', [$store, $fallback, $snapshot]);
                return 'if (!' . $store . ') { ' . $fallback . '}';
            }
            if ($resultUnused && $left->var instanceof Expr\ArrayDimFetch && $left->var->var instanceof Expr\PropertyFetch
                && ($right instanceof Expr\BinaryOp\Plus || $right instanceof Expr\BinaryOp\Minus)
                && $right->left instanceof Expr\BinaryOp\Coalesce && $right->left->right instanceof Node\Scalar\Int_
                && $right->left->left instanceof Expr\ArrayDimFetch && $this->isPureNativeIntegerExpression($right->right)
                && $this->context->getMaterializedExpression($right) === null
                && $this->context->getMaterializedExpression($right->left) === null
                && ($this->isStableLocalIndex($left->dim) || $this->isRowFieldKey($left->dim))
                && ($site = $this->arrayPropertyIndexSite($left->var)) !== null
                && ($read = $right->left->left)->var instanceof Expr\ArrayDimFetch
                && $this->context->getMaterializedExpression($read) === null
                && $this->context->getMaterializedExpression($left) === null
                && ($this->isStableLocalIndex($read->dim) || $this->isRowFieldKey($read->dim))
                && ($path = $this->propertyDimensionProbe($left->var)) !== null
                && $path === $this->propertyDimensionProbe($read->var)) {
                // Update only an existing integer. Missing and null entries
                // still evaluate the original default and ordinary assignment.
                [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseArrayDimAssignment($left, $right));
                $operation = $right instanceof Expr\BinaryOp\Plus ? 'intAddOverflow' : 'intSubOverflow';
                $key = $this->parseIdentifier($left->dim);
                $from = $this->parseIdentifier($read->dim);
                $input = $key === $from ? '' : ', php::copyValue(' . $from . ')';
                return 'if (!typephp_try_update_nested<php::detail::' . $operation . '>(php::detail::propertyArray<true>('
                    . $site . '), php::copyValue(' . $this->parseIdentifier($left->var->dim) . '), php::copyValue('
                    . $key . '), php::copyValue(' . $this->parseExpr($right->right) . ')' . $input . ')) { '
                    . $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
            if ($resultUnused && $left->var instanceof Expr\ArrayDimFetch && $left->var->var instanceof Expr\PropertyFetch
                && $this->canOptimizeRowBuiltins() && !$this->noLiteralStrings
                && (($this->isRowFieldKey($left->var->dim) && $this->isStableLocalIndex($left->dim))
                    || ($this->isStableLocalIndex($left->var->dim)
                        && ($this->isRowFieldKey($left->dim) || $this->isStableLocalIndex($left->dim))))
                && $this->context->getMaterializedExpression($left->dim) === null
                && $this->isPureNativeIntegerExpression($right)
                && ($site = $this->arrayPropertyIndexSite($left->var)) !== null) {
                [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseArrayDimAssignment($left, $right));
                return 'if (!typephp_try_store_nested_property(' . $site . ', {{php::copyValue('
                    . $this->parseIdentifier($left->var->dim) . ')}, {php::copyValue(' . $this->parseExpr($right)
                    . ')}}, ' . $this->parseIdentifier($left->dim) . ')) { '
                    . $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
            if ($resultUnused && !$this->noLiteralStrings && $left->var instanceof Expr\ArrayDimFetch
                && $left->var->var instanceof Expr\PropertyFetch && $this->isRowFieldKey($left->dim)
                && $this->isRowFieldKey($left->var->dim) && $this->context->getMaterializedExpression($left->dim) === null
                && ($right instanceof Node\Scalar\String_ || $this->isNativeIntegerValue($right) || $this->isComputedNativeInteger($right))
                && ($site = $this->arrayPropertyIndexSite($left->var)) !== null) {
                if (!$right instanceof Node\Scalar\String_) {
                    $this->context->statements->integerStore = $left;
                }
                return 'typephp_store_nested_property_index(' . $site . ', {{php::copyValue('
                    . $this->parseIdentifier($left->var->dim) . ')}, {php::copyValue('
                    . $this->parseIdentifier($left->dim) . ')}, {php::copyValue(' . $this->parseExpr($right) . ')}})';
            }
            $consume = $resultUnused && ($this->canConsumeNestedArrayWrite($left)
                || ($left->dim === null && $left->var instanceof Expr\ArrayDimFetch
                    && $this->canAppendNestedArray($left->var) && $this->isRowFieldKey($left->var->dim)
                    && $this->context->getMaterializedExpression($left->var->dim) === null
                    && $this->getTypedArrayAccessDefinition($left) === null));
            $total = $consume && $left->dim !== null ? $this->arrayTotalProbe($right) : null;
            return $this->parseArrayDimAssignment($left, $right, null, $consume, $total);
        }

        if ($propertyWriteTarget !== null) {
            $this->assertCanAssignPropertyWrite($propertyWriteTarget, $right);
        }

        $var = $this->parseWritableIdentifier($left);
        if ($resultUnused && !$foldIntoDeclaration && $finalVarType === Type::VAR
            && $this->isPlainMixedLocal($left, $var)) {
            if ($right instanceof Expr\PropertyFetch && ($site = $this->nullableIntegerSite($right)) !== null) {
                [$ordinary, $pre, $post] = $this->parseExprWithCapturedStmts($right);
                return 'if (!typephp_try_read_nullable_integer(' . $site . ', ' . $var . ')) { '
                    . $this->formatCapturedStmtLines($pre) . $var . ' = ' . $ordinary . '; '
                    . $this->formatCapturedStmtLines($post) . '}';
            }
            if ($this->isNestedFieldRead($right)) {
                return 'typephp_assign_field(' . $var . ', ' . $this->copyNestedField($right) . ')';
            }
            if (($args = $this->propertyProbeArguments($right)) !== null) {
                return 'typephp_assign_field(' . $var . ', typephp_copy_property(' . $args . '))';
            }
            // Preserve the exact string-key lookup for known arrays.
            if ($right instanceof Expr\ArrayDimFetch && $right->dim !== null
                && ($args = $this->mixedDimensionReadArguments(
                    $right, allowMixedKey: true, allowArray: !$this->isExactStringKey($right->dim),
                )) !== null) {
                return 'typephp_read_dim_into(' . $var . ', ' . $args . ')';
            }
        }
        $stringProbe = null;
        if ($right instanceof Expr\BinaryOp\Concat) {
            // An AST can be lowered repeatedly, or already be materialized.
            $right->setAttribute(self::ATTR_CONCAT_STRING_PAIR, null);
        } elseif ($right instanceof Expr\FuncCall || $right instanceof Expr\MethodCall) {
            $right->setAttribute(self::ATTR_STRING_ASSIGN_PROBE, null);
            $right->setAttribute(self::ATTR_STRING_ASSIGN_TARGET,
                !$foldIntoDeclaration && $left instanceof Variable && is_string($left->name) ? $left->name : null);
        }
        $rightExpr = $this->parseAssignRightExpr($right);
        if ($right instanceof Expr\FuncCall || $right instanceof Expr\MethodCall) {
            $stringProbe = $right->getAttribute(self::ATTR_STRING_ASSIGN_PROBE);
            $right->setAttribute(self::ATTR_STRING_ASSIGN_TARGET, null);
            $right->setAttribute(self::ATTR_STRING_ASSIGN_PROBE, null);
        }
        if ($propertyWriteTarget !== null) {
            $rightExpr = $this->wrapPropertyWriteTypeCheck($propertyWriteTarget, $right, $rightExpr);
        }
        if ($assigningNullToTypedObject) {
            // php::Object intentionally keeps the inferred class as its C++ type,
            // while an empty/null value represents the same state as unset($var).
            $rightExpr = 'php::Object{' . $rightExpr . '}';
        }
        if ($runtimeObjectAssignClass !== '') {
            // A typed object has two valid runtime states: the declared class or
            // null. Evaluate a dynamic RHS once, preserve null, and validate only
            // actual objects against the inferred class constraint.
            $checkedValue = 'typephp_nullable_object_value';
            $rightExpr = '([&](php::Var ' . $checkedValue . ') -> php::Object {'
                . ' if (' . $checkedValue . '.isNull()) { return php::Object{' . $checkedValue . '}; }'
                . ' return php::toObject(' . $checkedValue . ', ' . $this->getClassEntryPtr($runtimeObjectAssignClass) . ');'
                . ' })(' . $rightExpr . ')';
        }
        if ($markNativeObjectNonNull) {
            // Parsing is sequential: this proof affects only subsequent source
            // expressions. Nested control flow is excluded above because its
            // assignment may not execute on every path.
            $this->markNativeObjectNonNull($var);
        }
        $rightExprType = $this->detectTypeOfExpr($right);
        if ($propertyWriteTarget !== null && ($propertyDef = $this->getNativePropertyDef($left)) !== null) {
            if ($propertyDef->type === Type::OBJECT && $propertyDef->nullable) {
                // The write check already validated T|null. Preserve the value
                // without a cast or an extra Object temporary for the zval slot.
                return $var . ' = ' . $rightExpr;
            }
            $effectiveRightType = $rightExprType === Type::VAR && $this->getFixedPropertyTypeCheckHelper($propertyDef) !== null
                ? $propertyDef->type
                : $this->resolveNativePropertyRightStorageType($right, $rightExpr, $rightExprType);
            if ($resultUnused && $left instanceof Expr\PropertyFetch && $left->name instanceof Node\Identifier
                && $this->getNativeScalarOperandType($right, $rightExpr) === Type::INT
                && !$this->shouldMaterializeOrderedOperand($right) && ($site = $this->integerPropertySite($left))) {
                [$cache, $object, $member] = $site;
                return $cache . '.write(' . $object . ', ' . $member . ', ' . $rightExpr . ')';
            }
            if ($resultUnused && $left instanceof Expr\PropertyFetch && $this->isComputedNativeInteger($right)
                && ($site = $this->plainLoopPropertySite($left, Type::INT)) !== null) {
                return 'if (!php::detail::tryChildInteger<true>(' . $site . ', ' . $rightExpr . ')) { '
                    . $var . ' = ' . $rightExpr . '; }';
            }
            $scalarWrite = $this->emitDeclaredScalarPropertyWrite($left, $right, $rightExpr, $propertyDef);
            return $scalarWrite ?? $var . ' = ' . $this->convertNativePropertyWriteExpr($propertyDef->type, $effectiveRightType, $rightExpr);
        }
        $rawAssignedType = $this->getRawVarType($var);
        if ($resultUnused && !$foldIntoDeclaration && $right instanceof Expr\ArrayDimFetch
            && $left instanceof Variable && $this->isPlainMixedLocal($left, $var) && $this->canOptimizeRowBuiltins()
            && ($select = $this->literalStringSelection($right, $var)) !== null) {
            return 'if (!' . $select . ') { ' . $var . ' = ' . $rightExpr . '; }';
        }
        if ($left instanceof Variable && $rawAssignedType === Type::STR && $right instanceof Expr\Ternary
            && $right->if instanceof Node\Scalar\String_ && $right->else instanceof Node\Scalar\String_) {
            $this->context->stringAlternatives[$var] = [$right->if->value, $right->else->value];
            if ($resultUnused && !$foldIntoDeclaration && $this->canOptimizeRowBuiltins()
                && $this->isPureCompositionValue($left, Type::STR) && $this->isSelectedStringKey($right)) {
                return 'typephp_assign_literal_string(' . $var . ', ' . $this->selectedKeyPointer($right) . ')';
            }
        }
        if ($resultUnused && !$foldIntoDeclaration && $this->canOptimizeRowBuiltins()
            && $left instanceof Variable && $right instanceof Variable && $left->name !== $right->name
            && ($pendingWrite = $left->getAttribute('copiedForWrite')) instanceof Expr\ArrayDimFetch
            && $this->isPureCompositionValue($left, Type::ARRAY) && $this->isPureCompositionValue($right, Type::ARRAY)
            && $this->getTypedArrayDefinition($left) === null && $this->getTypedArrayDefinition($right) === null) {
            $rowHint = $pendingWrite->var instanceof Expr\ArrayDimFetch
                ? ', ' . $this->parseIdentifier($pendingWrite->var->dim) : '';
            return 'typephp_copy_for_write(' . $var . ', ' . $rightExpr . $rowHint . ')';
        }
        if ($resultUnused && !$foldIntoDeclaration && !$this->isWasiTarget() && $this->context->inContinuableLoop
            && $left instanceof Variable && $rawAssignedType === Type::ARRAY && $this->hasLocalVar($var)
            && !$this->hasScopeGlobalVar($var) && !$this->hasStaticVar($var)
            && ($right instanceof Expr\FuncCall || $right instanceof Expr\Array_ || $right instanceof Expr\Cast\Array_
                || ($right instanceof Expr\Ternary && $right->if instanceof Expr\Array_ && $right->else instanceof Expr\Array_))
            && $this->getLoweredExpressionType($right) === Type::ARRAY
            && $this->getTypedArrayDefinition($left) === null) {
            return 'typephp_assign_field(' . $var . ', ' . $rightExpr . ')';
        }
        if ($right instanceof Expr\StaticCall && $right->getAttribute('weakReferenceFactory')
            && $this->isPlainMixedLocal($left, $var)) {
            $this->context->weakReferenceLocals[$var] = true;
            if ($resultUnused && !$foldIntoDeclaration) {
                return 'typephp_assign_field(' . $var . ', ' . $rightExpr . ')';
            }
        }
        if ($resultUnused && !$foldIntoDeclaration && !$this->isWasiTarget()
            && $right instanceof Expr\Ternary && $right->if instanceof Expr\New_ && $right->else instanceof Expr\New_
            && !$this->isNativeObjectClass($this->detectClassOfExpr($right)) && $runtimeObjectAssignClass === ''
            && ($this->isPlainMixedLocal($left, $var)
                || ($left instanceof Variable && $this->isPureCompositionValue($left, Type::OBJECT)
                    && !$this->isNativeObjectVar($var)))) {
            $this->context->objectAlternatives[$var] = [
                $this->detectClassOfExpr($right->if),
                $this->detectClassOfExpr($right->else),
            ];
            return 'typephp_assign_field(' . $var . ', ' . $rightExpr . ')';
        }
        if ($resultUnused && !$foldIntoDeclaration && $right instanceof Expr\BinaryOp\Coalesce
            && $right->getAttribute(self::ATTR_OWNED_RESULT, false) && $this->isPlainMixedLocal($left, $var)
            && $this->getLoweredExpressionType($right) === Type::VAR) {
            return 'typephp_assign_field(' . $var . ', ' . $rightExpr . ')';
        }
        if ($resultUnused && !$foldIntoDeclaration && !$this->isWasiTarget() && $this->isPlainMixedLocal($left, $var)
            && $right instanceof Expr\Ternary
            && (($this->getLoweredExpressionType($right) === Type::VAR
                    && ($right->if === null ? $right->getAttribute(self::ATTR_OWNED_RESULT, false)
                        : $this->isScalarSelectionArm($right->if) && $this->isScalarSelectionArm($right->else)))
                || ($right->if instanceof Expr\ClassConstFetch && $right->else instanceof Expr\ClassConstFetch
                    && $right->if->getAttribute(self::ATTR_LOWERED_TYPE) === Type::OBJECT
                    && $right->else->getAttribute(self::ATTR_LOWERED_TYPE) === Type::OBJECT))) {
            return 'typephp_assign_field(' . $var . ', ' . $rightExpr . ')';
        }
        if ($resultUnused && $rawAssignedType === Type::OBJECT && $left instanceof Expr\Variable
            && $right instanceof Expr\Clone_ && !$this->isWasiTarget() && !$this->isNativeObjectVar($var)
            && $this->hasLocalVar($var) && !$this->hasScopeGlobalVar($var) && !$this->hasStaticVar($var)
            && $runtimeObjectAssignClass === '' && $this->context->getMaterializedExpression($right) === null) {
            return 'typephp_assign_field(' . $var . ', ' . $rightExpr . ')';
        }
        if ($resultUnused && $rawAssignedType === Type::STR && $left instanceof Expr\Variable
            && $right instanceof Expr\BinaryOp\Concat && !$this->isWasiTarget()
            && $this->hasLocalVar($var) && !$this->hasScopeGlobalVar($var) && !$this->hasStaticVar($var)
            && $this->context->localStrings?->constant($right) === null
            && ($pair = $right->getAttribute(self::ATTR_CONCAT_STRING_PAIR)) !== null) {
            return 'php::assignConcat(' . $var . ', ' . $pair[0] . ', ' . $pair[1] . ')';
        }
        if (Type::isTypedRefType($rawAssignedType)
            && ($rightExprType === Type::VAR || $rightExprType === Type::REF)
        ) {
            $rightExpr = match (Type::getReferencedType($rawAssignedType)) {
                Type::INT => 'php::toIntExact(' . $rightExpr . ')',
                Type::FLOAT => 'php::toFloatExact(' . $rightExpr . ')',
                Type::BOOL => 'php::toBoolExact(' . $rightExpr . ')',
                Type::STR => 'php::toStringExact(' . $rightExpr . ')',
                Type::ARRAY => 'php::toArrayExact(' . $rightExpr . ')',
                default => throw new \LogicException('Unsupported typed reference assignment'),
            };
            $rightExprType = Type::getReferencedType($rawAssignedType);
        }
        $assignedExpr = $finalVarType === Type::VAR
            ? $rightExpr
            : $this->convertExprType($rightExpr, $finalVarType, $rightExprType);
        if ($right instanceof Expr\Variable && isset($this->context->nativeStackAliases[$var])) {
            return 'auto *const ' . $var . ' = ' . $assignedExpr;
        }
        if (($right instanceof Expr\New_ || $right instanceof Expr\Clone_)
            && !empty($this->context->nativeStackPromotions[$var]['repeated'])) {
            // Keep both the one-shot slot and its pointer inside this
            // execution of the block. No stale pointer survives an unwind.
            $this->addBeforeStmtLine($this->nativeStackSlotDeclaration($this->context->nativeStackPromotions[$var]));
            return 'auto *const ' . $var . ' = ' . $assignedExpr;
        }
        if ($foldIntoDeclaration) {
            $this->context->localVarInitializers[$var] = $assignedExpr;
            return '';
        }
        if ($stringProbe !== null && $stringProbe[0] === $var) {
            return '(' . $stringProbe[1] . ' ? ' . $var . ' : (' . $var . ' = ' . $assignedExpr . '))';
        }
        return $var . ' = ' . $assignedExpr;
    }

    protected function parseAssignPropertyHook(
        Expr\PropertyFetch $left,
        Expr $right,
        ?PropertyWriteTarget $target,
        string $setter,
    ): string {
        $property = $this->getNativePropertyDef($left);
        $nativeObjectClass = $property !== null
            && $property->type === Type::OBJECT
            && $this->isNativeObjectClass($property->class)
            ? $property->class
            : '';
        if ($target !== null) {
            $this->assertCanAssignPropertyWrite($target, $right);
        }
        if ($nativeObjectClass !== '') {
            if ($this->isNull($right)) {
                if (!$property->nullable) {
                    $this->fatalError($right, "Cannot assign null to native property `{$nativeObjectClass}`");
                }
                $rightExpr = 'nullptr';
            } else {
                $rightClass = $this->detectClassOfExpr($right);
                if ($rightClass === ''
                    || !$this->isNativeObjectClass($rightClass)
                    || !$this->isObjectClassStaticallyAssignableTo($rightClass, $nativeObjectClass)
                ) {
                    $this->fatalError($right, "Cannot assign value to native property of type `{$nativeObjectClass}`");
                }
                $rightExpr = $this->parseExprAsValue($right);
            }
        } else {
            $rightExpr = $this->parseExprAsValue($right);
        }
        if ($target !== null && $nativeObjectClass === '') {
            $rightExpr = $this->wrapPropertyWriteTypeCheck($target, $right, $rightExpr);
        }
        $tmp = $this->genTmpVarName();
        if ($nativeObjectClass !== '') {
            // The synthesized value variable is also the assignment result and
            // the setter argument. Preserve its exact Native type so argument
            // validation and NativeRootFrame generation do not see a mixed
            // Zend value at this compiler-created boundary.
            $this->addLocalVar($tmp, $this->getNativeStorageType($nativeObjectClass));
            $this->addNativeObject($tmp, $nativeObjectClass);
        } else {
            $this->addLocalVar($tmp, Type::VAR);
        }
        $call = $this->emitPropertyHookSetterCall($left, $setter, new Variable($tmp));
        return '((' . $tmp . ' = ' . $rightExpr . ', ' . $call . '), ' . $tmp . ')';
    }

    private function assignNativeClassProperty(PropertyWriteTarget $target, string $receiverClass, Expr $right): string
    {
        $left = $target->node;
        $def = $this->getNativePropertyDef($left);
        $propertyName = $def->name;
        // Materialize an instance receiver before its RHS. A static slot has
        // no receiver and is already resolved to its declaring class.
        $leftExpr = $left instanceof Expr\StaticPropertyFetch
            ? $this->parseStaticPropertyFetch($left)
            : $this->parsePropertyFetchUpdate($left);
        if ($def->type === Type::OBJECT && $this->isNativeObjectClass($def->class)) {
            if ($this->isNull($right)) {
                if (!$def->nullable) {
                    $this->fatalError($right, "Cannot assign null to native property `{$receiverClass}::\${$propertyName}`");
                }
                return $leftExpr . ' = ' . $this->nativeNull($def->class);
            }
            $rightClass = $this->detectClassOfExpr($right);
            if ($rightClass === '' || !$this->isObjectClassStaticallyAssignableTo($rightClass, $def->class)) {
                $this->fatalError($right, "Cannot assign value to native property `{$receiverClass}::\${$propertyName}`");
            }
            $value = $this->parseExprAsValue($right);
            if (!$def->nullable && !$this->isNativeObjectExpressionKnownNonNull($right)) {
                $value = $this->requireNativeValue($def->class, $value);
            }
            return $leftExpr . ' = ' . $value;
        }

        $this->assertCanAssignPropertyWrite($target, $right);
        $rightExpr = $this->parseExprAsValue($right);
        $rightExpr = $this->wrapPropertyWriteTypeCheck($target, $right, $rightExpr);
        if ($this->getNativeObjectPropertyType($def) !== Type::VAR && !($def->type === Type::OBJECT && $def->nullable)) {
            $rightExpr = $this->convertExprFromType($def->type, $rightExpr);
        }
        return $this->promoteNativeObjectPropertyValue(
            $def,
            $leftExpr . ' = ' . $rightExpr,
        );
    }

    protected function shouldUseDynamicNativePropertyWrite(Expr $left, string $rightType): bool
    {
        if (!$this->isPropertyFetch($left)) {
            return false;
        }

        $def = $this->getNativePropertyDef($left);
        if ($def === null) {
            return false;
        }

        if ($def->isReadonly()) {
            return true;
        }

        return !in_array($def->type, [Type::INT, Type::FLOAT, Type::BOOL, Type::STR, Type::ARRAY], true)
            && $rightType === Type::VAR;
    }

    private function isScalarSelectionArm(Expr $arm): bool
    {
        return $arm instanceof Node\Scalar\String_ || $arm instanceof Node\Scalar\Int_
            || $arm instanceof Node\Scalar\Float_ || $this->isScalarBool($arm) || $this->isNull($arm)
            || $this->isComputedNativeInteger($arm)
            || ($arm instanceof Variable && is_string($arm->name)
                && $this->getNativeScalarOperandType($arm, $this->escapeVarName($arm->name)) !== null);
    }

    protected function parseAssignRightExpr(Expr $right): string
    {
        $rightExpr = $this->parseExprAsValue($right);
        if ($this->isVarExpr($right) && !$right->getAttribute('owningStdBox')) {
            $rightVar = $this->parseIdentifier($right);
            if ($this->isStdContainer($rightVar)) {
                return $this->convertArrayExpr($rightExpr);
            }
        }
        return $rightExpr;
    }

    protected function removeAssignOp(string $op): string
    {
        return str_replace('=', '', $op);
    }

    /** Preserve the original dynamic operation for non-integers and overflow. */
    private function guardIntegerSum(Expr $right, string $left, string $fallback): string
    {
        if ($right instanceof Expr\BinaryOp && $this->context->getMaterializedExpression($right) === null
            && ($bit = $this->localBitExpression($right->left, $right->right, $right->getOperatorSigil())) !== null) {
            // The input and literal are pure. On overflow only the ordinary
            // addition may convert the promoted result to the fixed local.
            $sum = $this->addTmpVar(Type::INT);
            return '(' . $bit[0] . '.isInt() && !php::detail::intAddOverflow(' . $left . ', ' . $bit[1]
                . ', &' . $sum . ') ? ' . $sum . ' : ' . $fallback . ')';
        }
        if (!$right instanceof Expr\BinaryOp\Plus || $this->isWasiTarget()) {
            return $fallback;
        }
        $terms = [];
        while ($right instanceof Expr\BinaryOp\Plus) {
            $terms[] = $right->right;
            $right = $right->left;
        }
        $terms[] = $right;
        $locals = [];
        foreach (array_reverse($terms) as $term) {
            if (!$term instanceof Variable || !is_string($term->name)
                || !$this->isPlainMixedLocal($term, $name = $this->parseIdentifier($term))) {
                return $fallback;
            }
            $locals[] = $name;
        }
        $partial = $this->addTmpVar(Type::INT);
        return '(typephp_try_int_sum(' . $partial . ', ' . implode(', ', $locals) . ')'
            . ' && !php::detail::intAddOverflow(' . $left . ', ' . $partial . ', &' . $partial . ')'
            . ' ? ' . $partial . ' : ' . $fallback . ')';
    }

    private function isLoopNumberLiteral(Expr $value): bool
    {
        return ($value instanceof Node\Scalar\Float_ && is_finite($value->value)
                && $this->context->getMaterializedExpression($value) === null
                && $this->detectTypeOfExpr($value) === Type::FLOAT)
            || ($value instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($value));
    }

    /** A probe is valid only until the first call into PHP. Share repeated reads within this expression. */
    private function floatFieldSlot(Expr $value, array &$fields): ?string
    {
        if ($this->context->getMaterializedExpression($value) !== null
            || ($key = $this->rowFieldPath($value, $fields['input'])) === null) {
            return null;
        }
        return $fields['slots'][$key] ??= 'field' . count($fields['slots']);
    }

    private function floatFieldNumber(string $slot, array &$guards): string
    {
        $guards[$slot] ??= $slot . ' && (Z_TYPE_P(' . $slot . ') == IS_DOUBLE || Z_TYPE_P(' . $slot . ') == IS_LONG)';
        return '(Z_TYPE_P(' . $slot . ') == IS_DOUBLE ? Z_DVAL_P(' . $slot
            . ') : static_cast<php::Float>(Z_LVAL_P(' . $slot . ')))';
    }

    private function floatLoopOperand(Expr $value, array &$guards, ?array &$fields): ?string
    {
        if ($this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        if ($fields === null) {
            if (($local = $this->rowLocal($value)) === null) {
                return null;
            }
            $guards[$local] = $local . '.isFloat()';
            return 'Z_DVAL_P(' . $local . '.unwrap_ptr())';
        }
        if (($slot = $this->floatFieldSlot($value, $fields)) === null) {
            return null;
        }
        $guards[$slot] = $slot . ' && Z_TYPE_P(' . $slot . ') == IS_DOUBLE';
        return 'Z_DVAL_P(' . $slot . ')';
    }

    /**
     * Once the left side is a double, an integer right operand can be
     * promoted directly. Never widen a purely integer subexpression.
     * @param array<array-key, string> $guards
     */
    private function floatLoopTerm(Expr $value, array &$guards, int $depth = 0, ?array &$fields = null): ?string
    {
        if ($this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        if ($value instanceof Variable || $value instanceof Expr\ArrayDimFetch) {
            return $this->floatLoopOperand($value, $guards, $fields);
        }
        if ($depth >= 3) {
            return null;
        }
        if ($fields !== null && $value instanceof Expr\BinaryOp\Coalesce && $value->right instanceof Node\Scalar\Float_
            && $this->isLoopNumberLiteral($value->right)
            && ($slot = $this->floatFieldSlot($value->left, $fields)) !== null) {
            $guards[] = $slot . ' && (Z_TYPE_P(' . $slot . ') <= IS_NULL || Z_TYPE_P(' . $slot . ') == IS_DOUBLE)';
            return '(Z_TYPE_P(' . $slot . ') <= IS_NULL ? ' . $this->parseIdentifier($value->right)
                . ' : Z_DVAL_P(' . $slot . '))';
        }
        if ($value instanceof Expr\UnaryMinus) {
            $term = $this->floatLoopTerm($value->expr, $guards, $depth + 1, $fields);
            return $term === null ? null : '(-' . $term . ')';
        }
        if ($depth === 0 && $value instanceof Expr\Ternary && $value->if !== null) {
            // Only the tested operand and constants may appear in either arm.
            // Do not read another variable before the branch is selected.
            $cond = $value->cond;
            if (!$cond instanceof Expr\BinaryOp || !in_array($cond->getOperatorSigil(), ['<', '<=', '>', '>='], true)
                || $this->context->getMaterializedExpression($cond) !== null || !$this->isLoopNumberLiteral($cond->right)
                || ($input = $this->floatLoopOperand($cond->left, $guards, $fields)) === null) {
                return null;
            }
            $arms = [];
            foreach ([$value->if, $value->else] as $arm) {
                if ($this->isLoopNumberLiteral($arm)) {
                    $arms[] = $this->parseIdentifier($arm);
                } elseif ($this->floatLoopOperand($arm, $guards, $fields) === $input) {
                    $arms[] = $input;
                } else {
                    return null;
                }
            }
            return '(' . $input . ' ' . $cond->getOperatorSigil() . ' ' . $this->parseIdentifier($cond->right)
                . ' ? ' . $arms[0] . ' : ' . $arms[1] . ')';
        }
        if ((!$this->isArithmeticValue($value) && !$value instanceof Expr\BinaryOp\Pow)
            || $this->context->getMaterializedExpression($value->right) !== null) {
            return null;
        }
        $rhs = $value->right;
        $slot = $fields === null ? null : $this->floatFieldSlot($rhs, $fields);
        if ($slot !== null && $value->left instanceof Expr\ArrayDimFetch) {
            if (($lhs = $this->floatFieldSlot($value->left, $fields)) === null) {
                return null;
            }
            $left = $this->floatFieldNumber($lhs, $guards);
        } elseif ($slot !== null && $value->left instanceof Node\Scalar\Float_
            && $this->isLoopNumberLiteral($value->left)) {
            $left = $this->parseIdentifier($value->left);
        } else {
            $leftTerm = $this->floatLoopTerm($value->left, $guards, $depth + 1, $fields);
            if ($leftTerm === null) {
                return null;
            }
            $left = $leftTerm;
        }
        if ($value instanceof Expr\BinaryOp\Pow) {
            return $rhs instanceof Node\Scalar\Int_ && $rhs->value > 0 && $this->isNativeIntegerValue($rhs)
                ? 'typephp_float_pow(' . $left . ', ' . $this->parseIdentifier($rhs) . ')' : null;
        }
        if ($this->isLoopNumberLiteral($rhs)) {
            if ($value instanceof Expr\BinaryOp\Div && $rhs->value == 0) {
                return null;
            }
            $right = $this->parseIdentifier($rhs);
        } elseif ($slot !== null) {
            $right = $this->floatFieldNumber($slot, $guards);
            if (isset($lhs)) {
                $guards[] = '(Z_TYPE_P(' . $lhs . ') == IS_DOUBLE || Z_TYPE_P(' . $slot . ') == IS_DOUBLE)';
            }
            if ($value instanceof Expr\BinaryOp\Div) {
                // Let the ordinary expression raise DivisionByZeroError.
                $guards[] = $right . ' != 0.0';
            }
        } else {
            if ($value instanceof Expr\BinaryOp\Div || ($fields === null && !$rhs instanceof Variable)
                || ($rightTerm = $this->floatLoopTerm($rhs, $guards, $depth + 1, $fields)) === null) {
                return null;
            }
            $right = $rightTerm;
        }
        return $this->floatArithmeticTerm($value, $left, $right);
    }

    private function floatArithmeticTerm(Expr\BinaryOp $value, string $left, string $right): string
    {
        $term = '(' . $left . ' ' . $value->getOperatorSigil() . ' ' . $right . ')';
        // Preserve the PHP multiplication boundary even on FMA targets.
        return $value instanceof Expr\BinaryOp\Mul
            ? '[](php::Float x) { volatile php::Float product = x; return product; }(' . $term . ')'
            : $term;
    }

    /** @return array{string, string, string}|null Receiver, guarded reads and a native double expression. */
    private function floatFieldPlan(Expr $value, string $miss): ?array
    {
        $fields = ['input' => null, 'slots' => []];
        $guards = [];
        $term = $this->floatLoopTerm($value, $guards, 0, $fields);
        if ($term === null || $fields['input'] === null) {
            return null;
        }
        $reads = '';
        foreach ($fields['slots'] as $key => $slot) {
            $reads .= 'const auto *' . $slot . ' = php::detail::probeDim(row.unwrap_ptr(), ' . $key . '); ';
        }
        return [$fields['input'], $reads . 'if (!(' . implode(' && ', $guards) . ')) return ' . $miss . '; ', $term];
    }

    private function tryAccumulateProperties(Expr $value, string $total): ?string
    {
        if (!$this->context->inContinuableLoop || $this->debug || $this->isNanoMode() || $this->isWasiTarget()
            || $this->bigintTypes || $this->decimalTypes || $this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        if (($value instanceof Expr\BinaryOp\Plus || $value instanceof Expr\BinaryOp\Minus || $value instanceof Expr\BinaryOp\Mul)
            && $this->propertyProbeReceiver($value->left) !== null && $this->canSnapshotField($value->left)
            && $this->propertyProbeReceiver($value->right) !== null && $this->canSnapshotField($value->right)) {
            // Snapshot each getter once, in PHP evaluation order. Overflow at
            // either operation must replay the arithmetic on the same values.
            $a = $this->parseOrderedOperand($value->left, true, true);
            $b = $this->parseOrderedOperand($value->right, true, true);
            [$op, $check] = match (true) {
                $value instanceof Expr\BinaryOp\Plus => ['+', 'intAddOverflow'],
                $value instanceof Expr\BinaryOp\Minus => ['-', 'intSubOverflow'],
                default => ['*', 'intMulOverflow'],
            };
            $result = $this->addTmpVar(Type::INT);
            $dynamic = $this->emitDynamicNumericBinaryOp($a, $b, $op, $value->left, $value->right);
            $lhs = $a . '.const_ptr()';
            $rhs = $b . '.const_ptr()';
            return '(Z_TYPE_P(' . $lhs . ') == IS_LONG && Z_TYPE_P(' . $rhs . ') == IS_LONG'
                . ' && !php::detail::' . $check . '(Z_LVAL_P(' . $lhs . '), Z_LVAL_P(' . $rhs . '), &' . $result . ')'
                . ' && !php::detail::intAddOverflow(' . $total . ', ' . $result . ', &' . $result . ')'
                . ' ? ' . $result . ' : typephp_int_add(' . $total . ', ' . $dynamic . '))';
        }
        $addend = $this->propertyAddend($value);
        return $addend === null ? null : 'typephp_int_add(' . $total . ', ' . $this->captureDynamicOperand($addend) . ')';
    }

    /** Keep the selected field owned until the integer addition completes. */
    private function propertyAddend(Expr $value): ?string
    {
        if ($value instanceof Expr\ArrayDimFetch && $value->var instanceof Expr\PropertyFetch
            && $this->isNestedFieldRead($value)) {
            return $this->copyNestedField($value);
        }
        if ($value instanceof Expr\BinaryOp\Coalesce && $value->left instanceof Expr\PropertyFetch
            && $this->propertyProbeReceiver($value->left) !== null && $this->propertyProbeReceiver($value->right) !== null
            && ($args = $this->coalesceReadArguments($value)) !== null) {
            // Finish the BP_VAR_IS read before evaluating the fallback. A
            // getter can change the receiver or throw even on a null result.
            $tmp = $this->genTmpVarName();
            return '[&]() -> php::Var { php::detail::ValueCapture ' . $tmp . '{typephp_field_or(nullptr, '
                . $args . ')}; if (!' . $tmp . '.value.isNull()) return std::move(' . $tmp . '.value); return typephp_copy_property('
                . $this->propertyProbeArguments($value->right) . '); }()';
        }
        if ($value instanceof Expr\Ternary && $value->if instanceof Expr\PropertyFetch
            && $value->else instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($value->else)
            && $this->propertyProbeReceiver($value->if) !== null && $this->propertyProbeReceiver($value->cond) !== null
            && ($condition = $this->tryFieldCast($value->cond, Type::BOOL)) !== null) {
            return '((' . $condition . ') ? typephp_copy_property(' . $this->propertyProbeArguments($value->if)
                . ') : php::Var(' . $this->parseIdentifier($value->else) . '))';
        }
        if (($value instanceof Expr\BinaryOp\Plus || $value instanceof Expr\BinaryOp\Minus || $value instanceof Expr\BinaryOp\Mul)
            && $this->propertyProbeReceiver($value->left) !== null
            && $value->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($value->right)) {
            return $this->parseExprAsValue($value);
        }
        return null;
    }

    protected function parseAssignOp(Expr\AssignOp $node, string $op): string
    {
        $this->assertImmutableMutationTarget($node->var);
        $this->assertStdContainerArithmeticOperands($node->var, $node->expr, $op);
        if ($this->getTypedArrayDefinition($node->var) !== null
            || $this->getTypedArrayAccessDefinition($node->var) !== null) {
            $this->fatalError($node, 'Typed array compound writes require an explicit checked element assignment');
        }
        if ($node->var instanceof Expr\ArrayDimFetch
            && ($this->isStdContainerExpr($node->var)
                || ($this->isVarExpr($node->var->var) && $node->var->var->name === 'GLOBALS'))
            && !$this->canUpdateKnownArraySlotInPlace($node, $op)
            && !$this->canBorrowMapUpdateKey($node)
        ) {
            $node = clone $node;
            $node->var = $this->stabilizeAssignOpArrayAccess($node->var);
        }

        if ($node->var instanceof Expr\PropertyFetch && !$this->isVarExpr($node->var->var)) {
            $stableProperty = $this->stabilizeAssignOpPropertyReceiver($node->var);
            if ($stableProperty !== $node->var) {
                $node = clone $node;
                $node->var = $stableProperty;
            }
        }

        $this->assertImmutableMutationTarget($node->var);
        $this->assertNativeArrayAccessDirectWrite($node->var, false);
        $this->assertNativeObjectOperatorOperandSupported($node->var, $node, $op);
        $this->assertNotNullsafeWriteContext($node->var);
        $this->assertNativePropertyHookDirectWriteTarget($node->var);
        $pythonOperator = $this->parsePythonAssignOperator($node);
        if ($pythonOperator !== null) {
            return $pythonOperator;
        }
        $this->assertPhpArrayArithmeticOperands($node->var, $node->expr, $op);
        $propertyWriteTarget = $this->preparePropertyWriteTarget($node->var);
        $this->guardLiteralDivisionByZero($node->var, $node->expr, $op);

        if ($node->var instanceof Expr\StaticPropertyFetch
            && !$this->isAssignOpConcat($op)
            && $this->hasDynamicScalarOperand($this->detectTypeOfExpr($node->var), $this->detectTypeOfExpr($node->expr))
            && !in_array($this->detectTypeOfExpr($node->var), [Type::BIGINT, Type::DECIMAL, Type::BIGFLOAT], true)
            && !in_array($this->detectTypeOfExpr($node->expr), [Type::BIGINT, Type::DECIMAL, Type::BIGFLOAT], true)
        ) {
            $property = clone $node->var;
            // Reuse dynamic class/property names for the read and write.
            if ($property->class instanceof Expr) {
                $property->class = new Variable($this->parseOrderedOperand($property->class, false, true));
            }
            if ($property->name instanceof Expr) {
                $property->name = new Variable($this->parseOrderedOperand($property->name, false, true));
            }
            $current = $this->addTmpVar(Type::VAR);
            $this->addBeforeStmtLine($current . ' = ' . $this->parseExprAsValue($property) . ';');
            [$right, $before, $after] = $this->parseExprWithCapturedStmts($node->expr);
            $this->appendCapturedStmtLinesToContext($before);
            $result = $this->addTmpVar(Type::VAR);
            $this->addBeforeStmtLine($result . ' = '
                . $this->emitDynamicBinaryOp($current, $right, $this->removeAssignOp($op)) . ';');
            $this->appendCapturedStmtLinesToContext($after);
            $this->scheduleTemporaryCleanup($current);
            $this->scheduleTemporaryCleanup($result);
            return $this->parseAssign(new Expr\Assign($property, new Variable($result)));
        }

        // A compound division/modulo on a NATIVE scalar slot with a proven
        // zero divisor cannot fall through to the raw C++ operator (SIGFPE
        // for ints, INF for floats). A zero divisor always throws the
        // catchable DivisionByZeroError before any assignment happens, so
        // lower the whole expression to the PHP-semantics binary operation
        // and leave the target untouched.
        if (($op === '/=' || $op === '%=')
            && $this->varIntTypes
            && $this->isZeroLiteral($node->expr)
            && $this->isVarExpr($node->var)
            && $this->hasVar((string) $this->parseIdentifier($node->var))
            && in_array($this->detectVarType($node->var), [Type::INT, Type::FLOAT], true)
        ) {
            // std::int()/std::float() values are an explicit opt-in to native
            // C++ arithmetic; changing them to PHP semantics here would be as
            // wrong as the undefined raw operation. Keep the compile-time
            // rejection used by the default native mode.
            if ($this->isExplicitNativeArithmeticExpr($node->var)) {
                $this->fatalError($node->expr, 'Cannot divide or modulo by zero');
            }
            $binOp = $op === '/=' ? '/' : '%';
            return '((php::Var(' . $this->parseExprAsValue($node->var) . ')) '
                . $binOp . ' (php::Var(' . $this->parseExprAsValue($node->expr) . ')))';
        }

        if ($node->var instanceof Expr\PropertyFetch && $this->isNativeObjectPropertyHook($node->var)) {
            $this->fatalError(
                $node->var,
                'Native property hooks only support direct reads and assignments',
            );
        }

        if ($node->var instanceof Expr\PropertyFetch && $this->isReadOnlyPropertyHook($node->var)) {
            $this->fatalError($node->var, 'Cannot write to read-only hooked property');
        }

        if ($node->var instanceof Expr\PropertyFetch
            && ($setter = $this->getPropertyHookSetter($node->var)) !== null
            && ($getter = $this->getPropertyHookGetter($node->var)) !== null) {
            $read = $this->emitPropertyHookGetterCall($node->var, $getter);
            $tmp = $this->genTmpVarName();
            $this->addLocalVar($tmp, Type::VAR);
            $binaryOp = $this->removeAssignOp($op);
            $value = match ($binaryOp) {
                '.' => $this->parseFlattenedConcat($node->expr, [
                    $this->prepareConcatOperand($read, $this->detectTypeOfExpr($node->var)),
                ]),
                '**' => 'php::fn::pow(' . $read . ', ' . $this->parseExprAsValue($node->expr) . ')',
                default => $read . ' ' . $binaryOp . ' (' . $this->parseExprAsValue($node->expr) . ')',
            };
            $call = $this->emitPropertyHookSetterCall($node->var, $setter, new Variable($tmp));
            return '((' . $tmp . ' = ' . $value . ', ' . $call . '), ' . $tmp . ')';
        }

        $nativePropertyAssignOp = $this->parseNativePropertyAssignOp($node, $op);
        if ($nativePropertyAssignOp !== null) {
            return $nativePropertyAssignOp;
        }

        if ($node->var instanceof Expr\ArrayDimFetch && $this->isStdContainerExpr($node->var)) {
            return $this->parseStdContainerAssignOp($node, $op);
        }
        if ($node->var instanceof Expr\ArrayDimFetch
            && !($this->isVarExpr($node->var->var) && $node->var->var->name === 'GLOBALS')
            && !$this->canUpdateKnownArraySlotInPlace($node, $op)
        ) {
            $base = $node->var->var;
            if (in_array($op, ['+=', '-=', '*='], true) && $node->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
                && $this->canOptimizeRowBuiltins() && $this->isPureNativeIntegerExpression($node->expr)
                && (($site = $this->arrayPropertyIndexSite($node->var)) !== null
                    || ($base instanceof Expr\ArrayDimFetch && !$this->noLiteralStrings
                        && ($this->isStableLocalIndex($node->var->dim) || $this->isRowFieldKey($node->var->dim))
                        && $this->context->getMaterializedExpression($node->var->dim) === null
                        && ($nested = $this->arrayPropertyIndexSite($base)) !== null))) {
                $key = $this->parseIdentifier($node->var->dim);
                $amount = $this->parseExpr($node->expr);
                [$ordinary, $pre, $post] = $this->captureStmtLines(fn() =>
                    $this->parseArrayDimAssignment($node->var, $node->expr, $this->removeAssignOp($op)));
                $operation = match ($op) {
                    '+=' => 'intAddOverflow',
                    '-=' => 'intSubOverflow',
                    '*=' => 'intMulOverflow',
                };
                $attempt = $site !== null
                    ? 'typephp_try_adjust_property_index<php::detail::' . $operation . '>(' . $site . ', ' . $key . ', ' . $amount . ')'
                    : 'typephp_try_update_nested<php::detail::' . $operation . '>(php::detail::propertyArray<true>('
                        . $nested . '), php::copyValue(' . $this->parseIdentifier($base->dim) . '), php::copyValue('
                        . $key . '), php::copyValue(' . $amount . '))';
                return 'if (!' . $attempt . ') { ' . $this->formatCapturedStmtLines($pre)
                    . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
            $isCounterUpdate = ($op === '+=' || $op === '-=') && $this->usesNativeScalarStorage(Type::INT)
                && !$this->bigintTypes && !$this->decimalTypes
                && ($node->var->dim instanceof Expr\ArrayDimFetch || $node->expr instanceof Expr\ArrayDimFetch
                    || ($node->var->dim instanceof Expr\BinaryOp\Coalesce && $this->isRowCounterKey($node->var->dim)));
            $consume = ($op === '.=' || $isCounterUpdate) && $node->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
                && !$this->isWasiTarget() && $base instanceof Variable && is_string($base->name)
                && !$this->isSuperGlobal($base->name)
                && $this->getDirectArrayOperandType($base, $this->parseIdentifier($base)) === Type::ARRAY;
            if (($op === '+=' || $op === '-=') && $node->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
                && $this->canUpdateGroupedCounter($node->var)
                && ($node->expr instanceof Expr\ArrayDimFetch || $this->isNativeIntegerValue($node->expr)
                    || ($node->expr instanceof Expr\BinaryOp\Coalesce && $this->isRowCounterKey($node->expr)))) {
                $consume = true;
            }
            return $this->parseArrayDimAssignment($node->var, $node->expr, $this->removeAssignOp($op), $consume);
        }

        $arrayDimFetch = $this->isArrayDimFetch($node->var);
        $var          = $arrayDimFetch ? '' : $this->parseWritableIdentifier($node->var);
        $operand = $node->var instanceof Expr\Variable && in_array($op, ['+=', '-=', '*=', '/='], true)
            ? $this->copyStdElementProperty($node->expr) : null;
        $addType = $op === '+=' && $node->var instanceof Expr\Variable
            ? $this->getNativeScalarOperandType($node->var, $var) : null;
        if ($addType === Type::INT && $node->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
            && ($sum = $this->tryAccumulateProperties($node->expr, $var)) !== null) {
            return $var . ' = ' . $sum;
        }
        if ($addType === Type::INT && $node->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
            && $node->expr instanceof Expr\PropertyFetch
            && ($chain = $this->chainedPropertySite($node->expr)) !== null) {
            $node->expr->setAttribute('ordinaryChildAccess', true);
            $result = $this->guardedAccumulation($node, 'php::detail::tryChildInteger<false>(' . $chain . ', ' . $var . ')');
            $node->expr->setAttribute('ordinaryChildAccess', false);
            return $result;
        }
        if ($addType === Type::INT && $node->expr instanceof Expr\PropertyFetch
            && ($site = $this->integerPropertyArraySite($node->expr)) !== null) {
            return $var . ' = ' . $site[0] . '.addAt(' . $var . ', ' . $site[1] . ')';
        }
        if ($addType === Type::INT && $node->expr instanceof Expr\ArrayDimFetch
            && ($site = $this->arrayPropertyIndexSite($node->expr)) !== null) {
            return $var . ' = typephp_add_property_index(' . $var . ', ' . $site . ', '
                . $this->parseIdentifier($node->expr->dim) . ')';
        }
        if ($operand === null && in_array($addType, [Type::INT, Type::FLOAT], true)
            && $node->expr instanceof Expr\PropertyFetch
            && $this->detectTypeOfExpr($node->expr) === Type::VAR) {
            $operand = $this->mixedReadValue($node->expr);
        }
        $expr = $this->isAssignOpConcat($op) ? '' : ($operand ?? (string) $this->parseIdentifier($node->expr));
        // Lowering attaches the declared property and its visibility to the AST.
        if ($addType === Type::INT && $node->expr instanceof Expr\PropertyFetch
            && ($site = $this->integerPropertySite($node->expr, true)) !== null) {
            [$cache, $object, $member] = $site;
            return $var . ' = ' . $cache . '.add(' . $var . ', ' . $object . ', ' . $member . ')';
        }

        if ($this->isVarExpr($node->var)) {
            if (!$this->hasVar($var)) {
                $this->fatalError($node->var, 'Cannot assign to undefined variable');
            }
            $type         = $this->detectVarType($node->var);
            $rightType    = $this->detectTypeOfExpr($node->expr);

            // Big* types: expand compound assignment to static method call.
            // BigInt/BigDecimal/BigFloat are immutable Box types stored inside
            // php::Var — Variant::operator+= calls ZendVM add_function which
            // cannot handle them.  We must generate `$v = Type::add($v, $x)`.
            if ($type === Type::BIGINT || $type === Type::DECIMAL || $type === Type::BIGFLOAT) {
                return $this->parseBigAssignOp($node, $var, $type, $expr, $rightType, $op);
            }

            // A dynamic local must retain the RHS runtime type. Variant's
            // compound operators already implement PHP coercion and checked
            // integer overflow; eagerly converting an int-looking expression
            // both adds an unnecessary unbox/rebox pair and can collapse an
            // overflowed float back to int before the assignment.
            $rightExprStr = $type === Type::VAR
                ? $expr
                : $this->convertExprType($expr, $type, $rightType);
            if ($this->isAssignOpConcat($op)) {
                if ($this->isArrayVar($node->var)) {
                    $this->fatalError($node->var, 'Cannot concat string to array');
                }
                return $this->parseLocalConcatAssign($node, $var, $type);
            }
            if ($this->hasDynamicScalarOperand($type, $rightType)
                && !in_array($rightType, [Type::BIGINT, Type::DECIMAL, Type::BIGFLOAT], true)
            ) {
                // Apply Zend coercion to the original operands, then convert
                // the result at the fixed local's assignment boundary.
                if ($type === Type::VAR || $type === Type::REF) {
                    if ($this->isAssignOpPow($op)) {
                        return $var . ' = ' . $this->emitDynamicBinaryOp($var, $expr, '**');
                    }
                    return $op === '+='
                        ? $var . '.addAssign(php::Var(' . $expr . '))'
                        : $var . ' ' . $op . ' php::Var(' . $expr . ')';
                }
                if ($addType === Type::INT) {
                    // The regex helper returns an owned Variant, including on
                    // failure. Its lifetime already spans the integer addition.
                    if ($node->expr instanceof Expr\FuncCall && $node->expr->getAttribute(self::ATTR_OWNED_RESULT)
                        && $this->canOptimizeRowBuiltins() && $this->rowCall($node->expr, 'preg_match', 2, 3)) {
                        return $var . ' = typephp_int_add(' . $var . ', ' . $expr . ')';
                    }
                    if (!$this->isWasiTarget() && $node->expr instanceof Variable
                        && ($this->isPlainMixedLocal($node->expr, $expr)
                            || ($this->hasLocalVar($expr) && $this->getRawVarType($expr) === Type::REF))) {
                        return $var . ' = typephp_int_add(' . $var . ', ' . $expr . ')';
                    }
                    if (!$this->isWasiTarget() && $rightType === Type::VAR
                        && ($node->expr instanceof Expr\FuncCall || $node->expr instanceof Expr\MethodCall
                            || $node->expr instanceof Expr\ArrayDimFetch
                            || ($this->canOptimizeRowBuiltins() && ($node->expr instanceof Expr\Ternary
                                || $node->expr instanceof Expr\BinaryOp\Mod || $node->expr instanceof Expr\BinaryOp\Spaceship))
                            || ($node->expr instanceof Expr\BinaryOp\Coalesce && $node->expr->getAttribute(self::ATTR_OWNED_RESULT))
                            || $node->expr instanceof Expr\ClassConstFetch
                            || ($operand !== null && $node->expr instanceof Expr\PropertyFetch))) {
                        return $var . ' = typephp_int_add(' . $var . ', ' . $this->captureDynamicOperand($expr) . ')';
                    }
                    $sum = $this->emitIntegerLeftAdd($var, $expr);
                    $fallback = 'php::toInt(' . $this->captureDynamicOperand($sum) . ')';
                    return $var . ' = ' . $this->guardIntegerSum($node->expr, $var, $fallback);
                }
                if ($addType === Type::FLOAT && $rightType === Type::VAR && !$this->isWasiTarget()) {
                    if ($this->isPlainMixedLocal($node->expr, $expr)) {
                        return $var . ' = typephp_float_add(' . $var . ', ' . $expr . ')';
                    }
                    if ($this->canOptimizeRowBuiltins() && ($this->isArithmeticValue($node->expr)
                        || $node->expr instanceof Expr\UnaryMinus || $node->expr instanceof Expr\BinaryOp\Pow
                        || $node->expr instanceof Expr\Ternary || $node->expr instanceof Expr\FuncCall)) {
                        $fallback = 'typephp_float_add(' . $var . ', ' . $this->captureDynamicOperand($expr) . ')';
                        $guards = [];
                        $term = $this->floatLoopTerm($node->expr, $guards);
                        return $var . ' = ' . ($term === null ? $fallback
                            : '(' . implode(' && ', $guards) . ' ? ' . $var . ' + ' . $term . ' : ' . $fallback . ')');
                    }
                    if ($node->expr instanceof Expr\ArrayDimFetch || $node->expr instanceof Expr\PropertyFetch) {
                        return $var . ' = typephp_float_add(' . $var . ', ' . $this->captureDynamicOperand($expr) . ')';
                    }
                }
                $value = $this->emitDynamicBinaryOp($var, $expr, $this->removeAssignOp($op));
                return $var . ' = ' . $this->convertExprFromType($type, $value);
            }
            if ($this->hasOnlyNativeScalarOperands($type, $rightType)
                && in_array($op, ['%=', '&=', '|=', '^=', '<<=', '>>='], true)
                && ($type !== Type::INT || $rightType !== Type::INT)
            ) {
                $value = $this->emitNativeIntegerBinaryOp($var, $expr, $this->removeAssignOp($op));
                return $var . ' = ' . $this->convertExprFromType($type, $value);
            }
            if ($this->isAssignOpPow($op)) {
                if ($this->hasOnlyNativeScalarOperands($type, $rightType)
                    && (!$this->varIntTypes || $this->isExplicitNativeArithmeticExpr($node->var)
                        || $type === Type::FLOAT || $rightType === Type::FLOAT)
                ) {
                    return $var . ' = ' . $this->convertExprFromType($type,
                        'std::pow(' . $this->convertExprFromType($type, $var) . ', '
                        . $this->convertExprFromType($rightType, $expr) . ')');
                }
                $powExpr = 'php::fn::pow(' . $var . ', ' . $rightExprStr . ')';
                return $var . ' = ' . $this->convertVarType($var, $powExpr);
            }
            if ($type === Type::VAR && $op === '+=') {
                return $var . '.addAssign(' . $rightExprStr . ')';
            }
            return $var . ' ' . $op . ' ' . $rightExprStr;
        }

        if ($arrayDimFetch) {
            if ($this->canUpdateKnownArraySlotInPlace($node, $op)) {
                if ($this->isVarExpr($node->var->var) && $node->var->var->name === 'GLOBALS') {
                    $slot = $this->parseGlobalsArrayDimFetch($node->var);
                    return $slot . ' ' . $op . ' ' . $this->parseExprAsValue($node->expr);
                }
                $counter = $this->parseArrayCounterUpdate($node, $op);
                if ($counter !== null) {
                    return $counter;
                }
                $array = $this->parseWritableIdentifier($node->var->var);
                $dim = $this->parseIdentifier($node->var->dim);
                return $array . '.item(' . $dim . ', true) ' . $op . ' '
                    . $this->parseExprAsValue($node->expr);
            }
            /**
             * $count[$r] -= 1;
             * must be lowered to the following statements:
             * $tmp_var = $count[$r] - 1;
             * $count[$r] = $tmp_var;
             */
            $isGlobals = $this->isVarExpr($node->var->var) && $node->var->var->name === 'GLOBALS';
            $type      = $isGlobals ? Type::VAR : $this->detectVarType($node->var);
            $rightType = $this->detectTypeOfExpr($node->expr);
            $tmpVar    = $this->genTmpVarName();
            // PHP arrays are dynamically typed even when SSA can currently
            // infer an element as int. Keep the compound result in Variant so
            // Zend arithmetic promotes overflowing integers to float instead
            // of evaluating a signed C++ expression with undefined behavior.
            $this->addLocalVar($tmpVar, Type::VAR);
            $stableAccess = $node->var;
            $dim = $this->parseIdentifier($node->var->dim);
            $readVar  = $this->parseArrayDimFetchRead($stableAccess);
            $binaryOp = $this->removeAssignOp($op);

            if ($binaryOp === '.') {
                $this->addBeforeStmtLine("{$tmpVar} = " .
                    $this->parseFlattenedConcat($node->expr, [
                        $this->prepareConcatOperand($this->convertVarType($tmpVar, $readVar), $type),
                    ]) . ';');
            } elseif ($type === Type::BIGINT || $type === Type::DECIMAL || $type === Type::BIGFLOAT) {
                $bigAssign = $this->parseBigAssignOpExpr($readVar, $type, $expr, $rightType, $binaryOp, $node->var, $node->expr);
                $this->addBeforeStmtLine("{$tmpVar} = {$bigAssign};");
            } else {
                $this->addBeforeStmtLine("{$tmpVar} = " .
                    $this->convertVarType($tmpVar, $readVar) . ' ' .
                    $binaryOp . ' ' .
                    $this->convertExprType($expr, $type, $rightType) . ';');
            }

            if ($isGlobals) {
                return $this->parseGlobalsArrayDimFetch($stableAccess) . ' = ' . $tmpVar;
            }
            return '(' . $this->parseArrayDimStore($stableAccess->var, $dim, $tmpVar) . ', ' . $tmpVar . ')';
        }

        if ($this->isPropertyFetch($node->var) and !$this->isNativePropertyAccess($node->var)) {
            if ($propertyWriteTarget !== null) {
                $this->assertCanAssignPropertyWrite($propertyWriteTarget, $node->expr);
            }
            $binaryOp = $this->removeAssignOp($op);
            $tmpVar = $this->genTmpVarName();
            $this->addLocalVar($tmpVar, Type::VAR);
            $readProperty = $this->emitDynamicPropertyFetchRead($node->var, $propertyWriteTarget);
            if ($this->isAssignOpConcat($op)) {
                $this->addBeforeStmtLine("{$tmpVar} = " .
                    $this->parseFlattenedConcat($node->expr, [
                        $this->prepareConcatOperand($readProperty, $this->detectTypeOfExpr($node->var)),
                    ]) . ';');
            } elseif ($this->isAssignOpPow($op)) {
                $this->addBeforeStmtLine("{$tmpVar} = php::fn::pow({$readProperty}, {$expr});");
            } else {
                $this->addBeforeStmtLine("{$tmpVar} = {$readProperty} {$binaryOp} ({$expr});");
            }
            // The write is part of the compound-assignment expression. Apart
            // from matching PHP's sequencing, this ensures a materialized
            // receiver remains alive until the write has completed.
            return '((' . $this->emitDynamicPropertyFetchWrite(
                $node->var,
                $tmpVar,
                $propertyWriteTarget,
            ) . '), ' . $tmpVar . ')';
        }

        if ($this->isAssignOpConcat($op)) {
            if (!$node->expr instanceof Expr\BinaryOp\Concat) {
                return $var . '.append(' . $this->parseExprAsValue($node->expr) . ')';
            }
            return $var . ' = php::toString(' . $this->parseFlattenedConcat($node->expr, [$var]) . ')';
        }
        if ($node->var instanceof Expr\StaticPropertyFetch
            && ($def = $this->getNativePropertyDef($node->var)) !== null
            && $this->isNativePropertyTypedValue($node->var)
        ) {
            $rightType = $this->detectTypeOfExpr($node->expr);
            $effectiveRightType = $this->resolveNativePropertyRightStorageType($node->expr, $expr, $rightType);
            if ($effectiveRightType === Type::VAR) {
                $targetType = $rightType === Type::VAR ? $def->type : $rightType;
                $expr = $this->convertExprFromType($targetType, $expr);
            }
            if ($def->type === Type::INT
                && in_array($op, ['%=', '&=', '|=', '^=', '<<=', '>>='], true)
                && $rightType !== Type::INT
            ) {
                $expr = $this->convertIntExpr($expr);
            }
            if ($def->nativeStorageType !== '' && $this->canUseNativePropertyAssignOp($def->type, $rightType, $op)) {
                return $this->fixedWidthCompoundAssignment(
                    $def->type, $def->nativeStorageType, $var, $this->removeAssignOp($op), $expr,
                );
            }
        }
        return $var . ' ' . $op . ' (' . $expr . ')';
    }

    /**
     * Evaluate every dynamic dimension of a compound-assignment target once,
     * from the innermost access to the outermost access, before evaluating the
     * right-hand side. Both the read and write lowering then reuse the cloned
     * access path and cannot observe keys changed by a later dimension or RHS.
     */
    private function stabilizeAssignOpArrayAccess(Expr\ArrayDimFetch $access): Expr\ArrayDimFetch
    {
        $dimensions = [];
        $base = $access;
        while ($base instanceof Expr\ArrayDimFetch) {
            $dimensions[] = $base;
            $base = $base->var;
        }

        $stableAccess = $base;
        foreach (array_reverse($dimensions) as $dimension) {
            $dim = $dimension->dim;
            $literal = $dim instanceof Node\Scalar\LNumber
                || $dim instanceof Node\Scalar\DNumber
                || $dim instanceof Node\Scalar\String_;
            if ($dim !== null && !$literal) {
                $tmp = $this->parseOrderedOperand($dim, false, true);
                $dim = new Variable($tmp, $dim->getAttributes());
            }
            $stableAccess = new Expr\ArrayDimFetch(
                $stableAccess,
                $dim,
                $dimension->getAttributes(),
            );
        }

        return $stableAccess;
    }

    /**
     * Materialize a statically known object receiver used by a property
     * compound assignment. The read and write phases may be emitted by
     * different helpers, but PHP evaluates the receiver only once.
     */
    private function stabilizeAssignOpPropertyReceiver(Expr\PropertyFetch $property): Expr\PropertyFetch
    {
        $receiverClass = $this->detectClassOfExpr($property->var);
        if ($receiverClass === '') {
            return $property;
        }

        [$receiverExpr, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($property->var);
        $this->appendCapturedStmtLinesToContext($beforeStmts);

        $tmp = $this->addObjectTmpVar($receiverClass, Type::VAR);
        $this->materializeStatementTemporary($tmp, $receiverExpr, $afterStmts);

        $stableProperty = clone $property;
        $stableProperty->var = new Variable($tmp, $property->var->getAttributes());
        return $stableProperty;
    }

    private function parseLocalConcatAssign(Expr\AssignOp\Concat $node, string $var, string $type): string
    {
        $rhs = $node->expr;
        $local = match ($type) {
            Type::VAR => $this->isPlainMixedLocal($node->var, $var),
            Type::STR => $this->hasLocalVar($var) && $this->getRawVarType($var) === Type::STR
                && !$this->hasScopeGlobalVar($var) && !$this->hasStaticVar($var),
            default => false,
        };
        $canBorrow = $local && !$this->isWasiTarget() && !$this->noLiteralStrings
            && $this->context->getMaterializedExpression($rhs) === null;
        if ($canBorrow) {
            $args = $rhs instanceof Expr\ArrayDimFetch
                ? $this->mixedDimensionReadArguments($rhs)
                : $this->propertyProbeArguments($rhs);
            if ($args !== null) {
                return '(typephp_append_field(' . $var . ', ' . $args . '), ' . $var . ')';
            }
        }

        if ($type !== Type::STR) {
            // Preserve the original coercions on a miss. Variant::append()
            // would treat an array or object as an offset assignment.
            $parts = $canBorrow ? [] : null;
            $assignment = $var . ' = ' . $this->parseFlattenedConcat($rhs, [
                $this->prepareConcatOperand($var, $type),
            ], appendParts: $parts);
            if ($parts && ($borrowed = $this->borrowedConcatParts($parts, $var)) !== null) {
                return $this->guardedStringAppend($var, $borrowed, $assignment);
            }
            return $assignment;
        }

        // String::append() can extend an unshared string in place even
        // when the RHS needs conversion. Evaluate it before the mutation.
        $parts = [];
        if ($canBorrow) {
            if ($rhs instanceof Expr\BinaryOp\Concat) {
                $this->flattenConcatExpr($rhs, $parts);
            } else {
                $parts = $rhs instanceof Node\Scalar\InterpolatedString ? $rhs->parts : [$rhs];
            }
        }
        if ($parts && ($fields = $this->tryFieldConcat($rhs, $parts, $var)) !== null) {
            return $fields;
        }
        if ($parts && ($append = $this->tryRowConcat($rhs, $var)) !== null) {
            return $append;
        }
        // The append guard already probes all parts. Its fallback must not
        // repeat that work when a value needs an actual PHP conversion.
        $borrowed = $parts ? $this->borrowedConcatParts($parts, $var) : null;
        $right = match (true) {
            $rhs instanceof Expr\BinaryOp\Concat =>
                $this->parseFlattenedConcat($rhs, forAppend: $borrowed !== null),
            $borrowed !== null && $rhs instanceof Node\Scalar\InterpolatedString =>
                $this->parseInterpolatedString($rhs, forAppend: true),
            default => $this->parseExprAsValue($rhs),
        };

        $append = $var . '.append(' . $right . ')';
        if ($borrowed !== null) {
            return $this->guardedStringAppend($var, $borrowed, $append);
        }
        return '(' . $append . ', ' . $var . ')';
    }

    private function guardedStringAppend(string $var, string $borrowed, string $fallback): string
    {
        return '([&]() { if (!php::tryAppendParts(' . $var . ', {' . $borrowed . '})) { '
            . $fallback . '; } }(), ' . $var . ')';
    }

    protected function parseNativePropertyAssignOp(Expr\AssignOp $node, string $op): ?string
    {
        if (!$this->isPropertyFetch($node->var)) {
            return null;
        }

        $def = $this->getNativePropertyDef($node->var);
        if ($def === null) {
            return null;
        }
        if ($def->isReadonly()) {
            // A native scalar reference mutates the property zval directly and
            // bypasses Zend's readonly checks. Keep readonly properties on the
            // normal attr() path so no raw scalar reference escapes the wrapper.
            return null;
        }

        $rightType = $this->detectTypeOfExpr($node->expr);

        // In varint mode, an int compound assignment must perform the
        // arithmetic before the typed-property write is validated. The result
        // may therefore be a float (division or integer overflow), in which
        // case Zend rejects the write and leaves the old property value intact.
        // A direct zend_long reference would bypass that behavior completely.
        // Native objects cannot cross the Variant boundary and retain their
        // native C++ property access path.
        if ($this->varIntTypes
            && $def->type === Type::INT
            && !$this->isNativeObjectClass($this->detectClassOfExpr($node->var->var))
            && in_array($op, ['+=', '-=', '*=', '/=', '%=', '**=', '<<=', '>>=', '&=', '|=', '^='], true)
        ) {
            return $this->parseCheckedPropertyAssignOp($node, $op);
        }

        if (in_array($def->type, [Type::BIGINT, Type::DECIMAL, Type::BIGFLOAT], true)) {
            $binaryOp = $this->removeAssignOp($op);
            $leftExpr = $this->parseWritableIdentifier($node->var);
            $rightExpr = (string) $this->parseIdentifier($node->expr);
            $value = $this->parseBigAssignOpExpr(
                $leftExpr,
                $def->type,
                $rightExpr,
                $rightType,
                $binaryOp,
                $node->var,
                $node->expr,
            );
            return $leftExpr . ' = ' . $value;
        }
        if (!$this->isAssignOpConcat($op)
            && $this->hasDynamicScalarOperand($def->type, $rightType)
            && !in_array($rightType, [Type::BIGINT, Type::DECIMAL, Type::BIGFLOAT], true)
        ) {
            if (!$this->isNativeObjectClass($this->detectClassOfExpr($node->var->var))) {
                return $this->parseCheckedPropertyAssignOp($node, $op);
            }
            $var = $this->parseWritableIdentifier($node->var);
            $rightExpr = (string) $this->parseIdentifier($node->expr);
            $leftValue = $this->promoteNativeObjectPropertyValue($def, $var);
            $value = $this->emitDynamicBinaryOp($leftValue, $rightExpr, $this->removeAssignOp($op));
            return $this->promoteNativeObjectPropertyValue($def,
                $var . ' = ' . $this->convertExprFromType($def->type, $value));
        }
        if ($this->isFixedObjectProp($def) && $rightType !== Type::VAR && !$this->canAssignStaticTypeToObjectProperty($def, $rightType)) {
            $this->fatalError(
                $node->var,
                'Cannot assign ' . $this->getPropertyAssignmentTypeName($rightType)
                . ' to property ' . $this->getObjectPropertyTypeCheckDisplayName($node->var)
                . ' of type ' . $this->getObjectPropertyTypeCheckTypeString($def)
            );
        }
        if (!$this->canUseNativePropertyAssignOp($def->type, $rightType, $op)) {
            return null;
        }

        $var = $this->parseWritableIdentifier($node->var);
        if (!$this->isNativePropertyTypedValue($node->var)) {
            $helper = $def->type === Type::FLOAT ? 'typephp_static_float_ref' : 'typephp_static_int_ref';
            $var = $helper . '(' . $var . '.unwrap_ptr())';
        }

        $rightExpr = $this->parseIdentifier($node->expr);
        if ($rightType === Type::VAR) {
            $rightExpr = $this->wrapObjectPropertyAssignTypeCheck($node->var, $node->expr, $rightExpr);
        }
        $effectiveRightType = $rightType === Type::VAR && $this->getFixedPropertyTypeCheckHelper($def) !== null
            ? $def->type
            : $this->resolveNativePropertyRightStorageType($node->expr, $rightExpr, $rightType);

        $rightExpr = $this->convertNativePropertyWriteExpr($def->type, $effectiveRightType, $rightExpr);
        if ($def->nativeStorageType !== '') {
            return $this->fixedWidthCompoundAssignment(
                $def->type, $def->nativeStorageType, $var, $this->removeAssignOp($op), $rightExpr,
            );
        }
        return $var . ' ' . $op . ' (' . $rightExpr . ')';
    }

    /** Use the same arithmetic for fixed-width fields and Std elements. */
    protected function fixedWidthCompoundAssignment(
        string $type,
        string $storage,
        string $left,
        string $op,
        string $right,
    ): string {
        // Evaluate the RHS once before borrowing the slot. In particular, a uint64_t
        // lvalue must not turn a negative divisor into an unsigned integer.
        $rhs = $this->genTmpVarName();
        $slot = $this->genTmpVarName();
        $value = "static_cast<$type>($slot)";
        return "([&]($type $rhs) { auto &$slot = $left; $slot = static_cast<$storage>($value $op $rhs); "
            . "return $value; }($right))";
    }

    protected function resolveNativePropertyRightStorageType(Expr $right, string $rightExpr, string $rightExprType): string
    {
        if ($rightExprType === Type::VAR) {
            return Type::VAR;
        }
        if ($this->expressionLowersToVariantStorage($right, $rightExpr)) {
            return Type::VAR;
        }
        return $rightExprType;
    }

    protected function expressionLowersToVariantStorage(NodeAbstract $expr, ?string $renderedExpr = null): bool
    {
        if ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\StaticPropertyFetch) {
            return $this->getOrderedOperandTmpType($expr, $renderedExpr ?? '') === Type::VAR;
        }
        if ($this->getLoweredExpressionType($expr) === Type::VAR) {
            return true;
        }
        if ($expr instanceof Variable && is_string($expr->name) && $this->hasVar($expr->name)) {
            return $this->getVarType($expr->name) === Type::VAR;
        }
        if ($renderedExpr !== null && $this->hasVar($renderedExpr) && $this->getVarType($renderedExpr) === Type::VAR) {
            return true;
        }
        if ($expr instanceof Expr\ArrayDimFetch) {
            return true;
        }
        if ($expr instanceof Expr\UnaryMinus || $expr instanceof Expr\UnaryPlus || $expr instanceof Expr\BitwiseNot) {
            return $this->expressionLowersToVariantStorage($expr->expr);
        }
        if ($expr instanceof Expr\BinaryOp && !$expr instanceof Expr\BinaryOp\Concat) {
            return $this->expressionLowersToVariantStorage($expr->left)
                || $this->expressionLowersToVariantStorage($expr->right);
        }
        if ($expr instanceof Expr\Ternary) {
            if ($expr->if === null) {
                return $this->expressionLowersToVariantStorage($expr->cond)
                    || $this->expressionLowersToVariantStorage($expr->else);
            }
            $lowered = $this->getLoweredExpressionType($expr);
            if ($lowered !== null && $lowered !== Type::VAR) {
                return false;
            }
            return $this->expressionLowersToVariantStorage($expr->if)
                || $this->expressionLowersToVariantStorage($expr->else);
        }
        return false;
    }

    protected function convertNativePropertyWriteExpr(string $propertyType, string $rightType, string $rightExpr): string
    {
        if ($propertyType === $rightType) {
            return $rightExpr;
        }

        return $this->convertExprFromType($propertyType, $rightExpr);
    }

    protected function canUseNativePropertyAssignOp(string $propertyType, string $rightType, string $op): bool
    {
        if ($rightType !== Type::VAR && !($propertyType === $rightType || ($propertyType === Type::FLOAT && $rightType === Type::INT))) {
            return false;
        }

        return match ($propertyType) {
            Type::INT => in_array($op, ['+=', '-=', '*=', '/=', '%=', '<<=', '>>=', '&=', '|=', '^='], true),
            Type::FLOAT => in_array($op, ['+=', '-=', '*=', '/='], true),
            default => false,
        };
    }

    /**
     * Apply PHP arithmetic first, then let Zend validate the property
     * write. A complex receiver is materialized before the property read, so
     * both the read and write refer to the same object and the receiver has
     * exactly one observable evaluation.
     */
    private function parseCheckedPropertyAssignOp(Expr\AssignOp $node, string $op): string
    {
        /** @var Expr\PropertyFetch $property */
        $property = $node->var;
        $receiver = $property->var;
        $receiverTmp = null;

        if ($this->isVarExpr($receiver)) {
            $objectExpr = $this->parseIdentifier($receiver);
        } else {
            [$receiverExpr, $receiverBefore, $receiverAfter] = $this->parseExprWithCapturedStmts($receiver);
            $this->appendCapturedStmtLinesToContext($receiverBefore);

            // Keep the object in a Variant: this path intentionally uses Zend
            // object handlers, and a Variant also covers dynamically resolved
            // receivers whose concrete class is known only at runtime.
            $receiverTmp = $this->addTmpVar(Type::VAR);
            $this->assignTemporaryValue($receiverTmp, $receiverExpr);
            $this->appendCapturedStmtLinesToContext($receiverAfter);
            $objectExpr = $receiverTmp;
        }

        $target = new PropertyWriteTarget(
            $property,
            'object property',
            $objectExpr,
            $this->propertyNameToStr($property->name, literal: true),
        );

        // Read before evaluating the RHS, matching PHP compound-assignment
        // order even when the RHS itself emits prerequisite statements.
        $current = $this->addTmpVar(Type::VAR);
        $this->addBeforeStmtLine($current . ' = '
            . $this->emitDynamicPropertyTargetRead($target) . ';');

        [$rightExpr, $rightBefore, $rightAfter] = $this->parseExprWithCapturedStmts($node->expr);
        $this->appendCapturedStmtLinesToContext($rightBefore);

        $result = $this->addTmpVar(Type::VAR);
        $binaryOp = $this->removeAssignOp($op);
        $value = $this->emitDynamicBinaryOp($current, $rightExpr, $binaryOp);
        $this->addBeforeStmtLine($result . ' = ' . $value . ';');
        $this->appendCapturedStmtLinesToContext($rightAfter);

        $this->scheduleTemporaryCleanup($current);
        if ($receiverTmp !== null) {
            $this->scheduleTemporaryCleanup($receiverTmp);
        }

        // Execute the checked write at the expression point. If Zend rejects
        // the result, the exception is raised before this expression yields and
        // the original property zval remains unchanged.
        return '((' . $this->emitDynamicPropertyTargetWrite($target, $result) . '), ' . $result . ')';
    }

    protected function parseBigAssignOp(Expr\AssignOp $node, string $var, string $type, string $expr, string $rightType, string $op): string
    {
        $binaryOp = $this->removeAssignOp($op);
        $bigExpr  = $this->parseBigAssignOpExpr($var, $type, $expr, $rightType, $binaryOp, $node->var, $node->expr);
        return $var . ' = ' . $bigExpr;
    }

    protected function parseBigAssignOpExpr(string $leftExpr, string $leftType, string $rightExpr, string $rightType, string $binaryOp, NodeAbstract $errorNode, ?NodeAbstract $rightNode = null): string
    {
        [$class, $opMap] = match ($leftType) {
            Type::BIGINT   => ['BigInt',   ['+' => 'add', '-' => 'sub', '*' => 'mul', '/' => 'div', '%' => 'mod', '&' => 'bitAnd', '|' => 'bitOr', '^' => 'bitXor', '<<' => 'bitShiftLeft', '>>' => 'bitShiftRight']],
            Type::DECIMAL  => ['Decimal',  ['+' => 'add', '-' => 'sub', '*' => 'mul', '/' => 'div', '%' => 'mod']],
            Type::BIGFLOAT => ['BigFloat', ['+' => 'add', '-' => 'sub', '*' => 'mul', '/' => 'div']],
            default => $this->fatalError($errorNode, "Unsupported compound assignment type '{$leftType}'"),
        };

        $method = $opMap[$binaryOp] ?? null;
        if ($method === null) {
            $this->fatalError($errorNode, "Unsupported compound assignment operator '{$binaryOp}' for type {$leftType}");
        }

        // For bitwise shifts, the right operand is a shift amount (Int), not BigInt
        $isShift = ($binaryOp === '<<' || $binaryOp === '>>');
        $convertedRight = match ($leftType) {
            Type::BIGINT   => $isShift ? $rightExpr : $this->convertBigIntExpr($rightExpr, $rightType),
            Type::DECIMAL  => $this->convertDecimalExpr($rightExpr, $rightType, $rightNode),
            Type::BIGFLOAT => $this->convertBigFloatExpr($rightExpr, $rightType),
            default => $this->fatalError($errorNode, "Unsupported compound assignment type '{$leftType}'"),
        };

        return 'php::' . $class . '::' . $method . '(' . $leftExpr . ', ' . $convertedRight . ')';
    }

    private function canAppendNestedArray(Expr\ArrayDimFetch $path): bool
    {
        while ($path->var instanceof Expr\ArrayDimFetch && $path->var->var instanceof Expr\ArrayDimFetch) {
            if (!$path->var->dim || $this->getTypedArrayAccessDefinition($path) !== null) {
                return false;
            }
            $path = $path->var;
        }
        return $this->canConsumeNestedArrayWrite($path);
    }

    private function canConsumeNestedArrayWrite(Expr\ArrayDimFetch $target): bool
    {
        $parent = $target->var;
        return !$this->isWasiTarget() && $parent instanceof Expr\ArrayDimFetch
            && $parent->dim !== null && $parent->var instanceof Variable && is_string($parent->var->name)
            && !$this->isSuperGlobal($parent->var->name)
            && $this->getDirectArrayOperandType($parent->var, $this->parseIdentifier($parent->var)) === Type::ARRAY
            && $this->getTypedArrayAccessDefinition($parent) === null
            && $this->getTypedArrayAccessDefinition($target) === null;
    }

    private function isRowCounterKey(?Expr $key): bool
    {
        if (!$this->canOptimizeRowBuiltins() || $key === null || $this->context->getMaterializedExpression($key) !== null) {
            return false;
        }
        if ($key instanceof Expr\BinaryOp\Coalesce) {
            if (!($key->right instanceof Node\Scalar\String_ || $key->right instanceof Node\Scalar\Int_)
                || $this->context->getMaterializedExpression($key->right) !== null) {
                return false;
            }
            $key = $key->left;
        }
        $input = null;
        return $this->rowFieldPath($key, $input, allowArray: true) !== null;
    }

    private function canUpdateGroupedCounter(Expr\ArrayDimFetch $target): bool
    {
        return $target->var instanceof Expr\ArrayDimFetch && $this->canOptimizeRowBuiltins()
            && $this->isRowFieldKey($target->dim) && $this->canConsumeNestedArrayWrite($target)
            && ($this->isRowFieldKey($target->var->dim) || $this->isRowCounterKey($target->var->dim)
                || $this->rowLocal($target->var->dim) !== null);
    }

    private function writableCounterField(Expr\ArrayDimFetch $target): ?string
    {
        if (($site = $this->arrayPropertyIndexSite($target)) !== null) {
            return $site;
        }
        $base = $target->var;
        if ($this->context->getMaterializedExpression($target) !== null) {
            return null;
        }
        if ($base instanceof Expr\PropertyFetch && $this->isExactStringKey($target->dim)
            && ($chain = $this->chainedPropertySite($base, Type::ARRAY)) !== null) {
            return 'php::detail::writableChildArray(' . $chain . ')';
        }
        if ($base instanceof Expr\ArrayDimFetch && $base->var instanceof Expr\PropertyFetch
            && $this->context->getMaterializedExpression($base) === null
            && ($this->isStableLocalIndex($base->dim) || $this->isRowFieldKey($base->dim))
            && ($chain = $this->chainedPropertySite($base->var, Type::ARRAY)) !== null) {
            return 'typephp_exclusive_array_row(php::detail::writableChildArray(' . $chain . '), '
                . $this->parseIdentifier($base->dim) . ')';
        }
        return null;
    }

    /** A discarded result allows both prefix and postfix forms to update the same bucket. */
    private function parseArrayCounterUpdate(
        Expr\AssignOp|Expr\PreInc|Expr\PostInc|Expr\PreDec|Expr\PostDec $expr,
        string $op,
    ): ?string
    {
        $target = $expr->var;
        if (!$expr instanceof Expr\AssignOp && $target instanceof Expr\PropertyFetch
            && $expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false) && $this->canOptimizeRowBuiltins()
            && ($this->getNativePropertyDef($target) === null && $this->callbackPropertySignature($target) === null)
            && (($chain = $this->chainedPropertySite($target)) !== null || ($indexed = $this->indexedObjectField($target)) !== null)) {
            $subtract = $this->escapeBool($op === '--');
            $attempt = $chain !== null
                ? 'php::detail::tryAdjustInteger<' . $subtract . '>(php::detail::probeChildProperty<true>(' . $chain . '), 1)'
                : $indexed[0] . '.tryAdjust<' . $subtract . '>(' . $indexed[1] . ', 1)';
            $ordinary = clone $expr;
            $ordinary->setAttribute(self::ATTR_STATEMENT_EXPRESSION, false);
            [$normal, $before, $after] = $this->parseExprWithCapturedStmts($ordinary);
            return 'if (!' . $attempt . ') { ' . $this->formatCapturedStmtLines($before)
                . 'static_cast<void>(' . $normal . '); ' . $this->formatCapturedStmtLines($after) . '}';
        }
        if (!$expr instanceof Expr\AssignOp && $target instanceof Expr\ArrayDimFetch
            && !$expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false) && $this->canOptimizeRowBuiltins()
            && $this->isStableLocalIndex($target->dim) && $this->context->getMaterializedExpression($target) === null
            && ($args = $this->getDirectArrayDimOperands($target)) !== null) {
            $post = $expr instanceof Expr\PostInc || $expr instanceof Expr\PostDec;
            return 'typephp_counter_value<' . $this->escapeBool($op === '--') . ', ' . $this->escapeBool($post)
                . '>(' . $args[0] . ', ' . $args[1] . ')';
        }
        if (!$target instanceof Expr\ArrayDimFetch || !$expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
            || $this->isWasiTarget() || $this->isStdContainerExpr($target)
            || ($target->var instanceof Variable && $target->var->name === 'GLOBALS')
        ) {
            return null;
        }
        if (!$expr instanceof Expr\AssignOp && $this->canOptimizeRowBuiltins() && $this->isRowFieldKey($target->dim)
            && ($field = $this->writableCounterField($target)) !== null) {
            $ordinary = clone $expr;
            $ordinary->setAttribute(self::ATTR_STATEMENT_EXPRESSION, false);
            [$normal, $before, $after] = $this->parseExprWithCapturedStmts($ordinary);
            $operation = $op === '--' ? 'intSubOverflow' : 'intAddOverflow';
            return 'if (!typephp_try_adjust_property_index<php::detail::' . $operation . '>('
                . $field . ', ' . $this->parseIdentifier($target->dim) . ', 1)) { '
                . $this->formatCapturedStmtLines($before) . $normal . '; ' . $this->formatCapturedStmtLines($after) . '}';
        }
        if (!$expr instanceof Expr\AssignOp && $this->canUpdateGroupedCounter($target)) {
            // The group key is captured before the writable lookup. The inner
            // key is a literal, so resolving it cannot invalidate the group.
            [$group, $before, $after, $resolve] = $this->parseArrayDimWriteContainer($target->var, true);
            $stable = $this->genTmpVarName();
            $operation = $op === '++' ? 'Increment' : 'Decrement';
            return '[&]() { ' . $this->formatCapturedStmtLines($before) . $this->formatCapturedStmtLines($resolve)
                . 'auto&& ' . $stable . ' = ' . $group . '; typephp_update_dim<php::DimUpdate::' . $operation
                . '>(' . $stable . ', ' . $this->parseIdentifier($target->dim) . '); '
                . $this->formatCapturedStmtLines($after) . '}()';
        }
        $operands = $this->getDirectArrayDimOperands($target, true);
        if ($operands === null) {
            if ($expr instanceof Expr\AssignOp || !$target->var instanceof Variable || !is_string($target->var->name)
                || $this->isSuperGlobal($target->var->name) || !$this->isRowCounterKey($target->dim)
                || $this->getDirectArrayOperandType($target->var, $array = $this->parseIdentifier($target->var)) !== Type::ARRAY) {
                return null;
            }
            // The key may alias the target array. Own it before separation,
            // missing-key diagnostics or an overloaded offset can change it.
            $this->assertNotNativeObjectArrayKey($target->dim);
            [$key, $before, $after] = $this->captureArrayOperand($target->dim, true);
            $stable = $this->genTmpVarName();
            $operation = $op === '++' ? 'Increment' : 'Decrement';
            return '[&]() { ' . $this->formatCapturedStmtLines($before)
                . 'php::detail::ValueCapture ' . $stable . '{' . $key . '}; '
                . $this->formatCapturedStmtLines($after)
                . 'typephp_update_dim<php::DimUpdate::' . $operation . '>(' . $array . ', ' . $stable . '.get()); }()';
        }
        [$array, $key] = $operands;
        $step = '';
        if ($expr instanceof Expr\AssignOp) {
            if (!in_array($op, ['+=', '-='], true)
                || !($expr->expr instanceof Variable || $expr->expr instanceof Node\Scalar\Int_)
            ) {
                return null;
            }
            $value = $this->parseIdentifier($expr->expr);
            if ($this->getDirectArrayOperandType($expr->expr, $value) !== Type::INT) {
                return null;
            }
            $step = ', ' . $value;
        }
        $operation = match ($op) {
            '++' => 'Increment',
            '--' => 'Decrement',
            '+=' => 'Add',
            '-=' => 'Subtract',
        };
        return 'typephp_update_dim<php::DimUpdate::' . $operation . '>(' . $array . ', ' . $key . $step . ')';
    }

    private function canUpdateKnownArraySlotInPlace(Expr\AssignOp $node, string $op): bool
    {
        if (!$node->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
            || !$node->var instanceof Expr\ArrayDimFetch
            || $node->var->dim === null
            || !$this->isVarExpr($node->var->var)
            || $this->shouldMaterializeOrderedOperand($node->var->dim)
            || !$this->canEmitDirectArrayWriteOperand($node->expr)
        ) {
            return false;
        }

        $array = $this->parseIdentifier($node->var->var);
        return $this->hasVar($array)
            && $this->getVarType($array) === Type::ARRAY
            && in_array($op, ['+=', '-=', '*=', '/=', '%=', '<<=', '>>=', '&=', '|=', '^='], true);
    }

    private function isNativeCounterUpdate(NodeAbstract $expr): bool
    {
        return ($expr instanceof Expr\PostInc || $expr instanceof Expr\PostDec)
            && $this->isVarExpr($expr->var)
            && $this->getDirectArrayOperandType($expr->var, $this->parseIdentifier($expr->var)) === Type::INT;
    }

    private function canEmitDirectArrayWriteOperand(NodeAbstract $expr): bool
    {
        if (!$this->shouldMaterializeOrderedOperand($expr)) {
            return true;
        }
        if (!$expr instanceof Expr\ArrayDimFetch
            || $expr->dim === null
            || !$this->isVarExpr($expr->var)
            || $this->shouldMaterializeOrderedOperand($expr->dim)
        ) {
            return false;
        }

        $array = $this->parseIdentifier($expr->var);
        return $this->hasVar($array) && $this->getVarType($array) === Type::ARRAY;
    }

    protected function parseAssignOpConcat(Expr\AssignOp\Concat $expr): string
    {
        return $this->parseAssignOp($expr, '.=');
    }

    /** @return array{string, string, string}|null Read-only probe, operation and literal defaults. */
    private function integerDimensionTerm(Expr $term, bool $allowMixed = false, bool $truthTest = false): ?array
    {
        if ($term instanceof Expr\FuncCall && ($source = $this->castLengthOperand($term)) !== null) {
            $suffix = '';
            if ($source instanceof Expr\BinaryOp\Coalesce && ($source->right instanceof Node\Scalar\String_
                || ($source->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($source->right)))
                && $this->context->getMaterializedExpression($source) === null) {
                $suffix = ', {' . strlen((string) $source->right->value) . ', true}';
                $source = $source->left;
            }
            if ($source instanceof Expr\ArrayDimFetch && ($slot = $this->integerDimensionTerm($source, $allowMixed))) {
                return [$slot[0], 'typephp_cast_length', $suffix];
            }
            return null;
        }
        $read = $term;
        $helper = 'typephp_integer_dim';
        $suffix = '';
        if ($term instanceof Expr\Ternary && $term->if === null && $term->cond instanceof Expr\ArrayDimFetch
            && $term->else instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($term->else)) {
            $read = $term->cond;
            $helper = 'typephp_elvis_integer';
            $suffix = ', ' . $this->parseIdentifier($term->else);
        } elseif ($term instanceof Expr\Ternary && $term->if instanceof Expr\ArrayDimFetch
            && $term->cond instanceof Expr\BinaryOp\NotIdentical && $term->cond->right instanceof Node\Scalar\Int_
            && $term->cond->right->value === 0 && $term->else instanceof Node\Scalar\Int_
            && $this->isNativeIntegerValue($term->else) && $this->context->getMaterializedExpression($term->cond) === null
            && ($site = $this->repeatedPropertyIndex($term->if, $term->cond->left)) !== null) {
            // Only an actual integer may use truthiness for !== 0.
            return ['php::detail::probePropertyIndex(' . $site . ')', 'typephp_elvis_integer',
                ', ' . $this->parseIdentifier($term->else)];
        } elseif ($term instanceof Expr\BinaryOp\Coalesce && $term->right instanceof Node\Scalar\Int_) {
            $read = $term->left;
            $suffix = ', {' . $this->parseIdentifier($term->right) . ', true}';
        } elseif ($term instanceof Expr\BinaryOp\Coalesce && $term->right instanceof Expr\UnaryMinus
            && $term->right->expr instanceof Node\Scalar\Int_ && $term->right->expr->value >= 0
            && $this->isNativeIntegerValue($term->right->expr)
            && $this->context->getMaterializedExpression($term->right) === null) {
            $read = $term->left;
            $suffix = ', {' . $this->genIntegerLiteral(-$term->right->expr->value) . ', true}';
        } elseif ($term instanceof Expr\Ternary && $term->cond instanceof Expr\Isset_
            && count($term->cond->vars) === 1 && $term->if instanceof Node\Scalar\Int_
            && $term->else instanceof Node\Scalar\Int_) {
            $read = $term->cond->vars[0];
            $helper = 'typephp_isset_dim_select';
            $suffix = ', ' . $this->parseIdentifier($term->if) . ', ' . $this->parseIdentifier($term->else);
        }
        if ($read instanceof Expr\PropertyFetch || $read instanceof Expr\NullsafePropertyFetch) {
            if (($site = $this->indexedObjectField($read)) !== null) {
                return [$site[0] . '.columnInteger(' . $site[1] . ')', $helper, $suffix];
            }
            $property = $this->integerPropertyProbe($read);
            return $property === null ? null : [$property, $helper, $suffix];
        }
        if ($term instanceof Expr\BinaryOp\Coalesce && $read instanceof Expr\ArrayDimFetch
            && ($read->var instanceof Expr\PropertyFetch || $read->var instanceof Expr\NullsafePropertyFetch)
            && $this->context->getMaterializedExpression($read) === null && $this->isStableLocalIndex($read->dim)
            && ($site = $this->integerPropertyArraySite($read->var) ?? $this->indexedObjectField($read->var)) !== null) {
            return [$site[0] . '.probeIndexAt(' . $site[1] . ', ' . $this->parseIdentifier($read->dim) . ')', $helper, $suffix];
        }
        if ($read instanceof Expr\ArrayDimFetch && ($this->isRowFieldKey($read->dim) || $this->isStableLocalIndex($read->dim))
            && ($site = $this->staticArraySite($read)) !== null) {
            return ['php::detail::probeDim(' . $site . '.unwrap_ptr(), ' . $this->parseIdentifier($read->dim) . ')', $helper, $suffix];
        }
        if ($read instanceof Expr\ArrayDimFetch && $read->var instanceof Expr\PropertyFetch
            && $read->dim instanceof Expr\BinaryOp\Minus && $read->dim->right instanceof Node\Scalar\Int_
            && $this->isNativeIntegerValue($read->dim->right) && $read->dim->right->value >= 0
            && $this->context->getMaterializedExpression($read) === null
            && $this->context->getMaterializedExpression($read->dim) === null
            && $this->rowCall($read->dim->left, 'count', 1, 1)
            && ($site = $this->arrayPropertySite($read->var)) !== null
            && $this->arrayPropertySite($read->dim->left->args[0]->value) === $site) {
            return ['typephp_probe_property_count_offset(' . $site . ', '
                . $this->parseIdentifier($read->dim->right) . ')', $helper, $suffix];
        }
        if ($read instanceof Expr\ArrayDimFetch
            && ($read->var instanceof Expr\NullsafePropertyFetch || ($read->var instanceof Expr\PropertyFetch
                && !$read->var->var instanceof Variable) || $read->var instanceof Expr\ArrayDimFetch)
            && ($probe = $this->propertyDimensionProbe($read)) !== null) {
            return [$probe, $helper, $suffix];
        }
        $keys = [];
        while ($read instanceof Expr\ArrayDimFetch && $read->var instanceof Expr\ArrayDimFetch) {
            if (!$read->dim || $this->context->getMaterializedExpression($read) !== null
                || $this->getTypedArrayAccessDefinition($read) !== null || count($keys) >= 3) {
                return null;
            }
            if ($this->isExactStringKey($read->dim)) {
                $keys[] = $this->literalStringPointer($this->parseIdentifier($read->dim));
            } elseif ($this->isRowFieldKey($read->dim) || $this->isStableLocalIndex($read->dim)) {
                $keys[] = $this->parseIdentifier($read->dim);
            } else {
                return null;
            }
            $read = $read->var;
        }
        if ($read instanceof Expr\ArrayDimFetch && $read->var instanceof Expr\ClassConstFetch
            && $read->dim && ($this->isStableLocalIndex($read->dim) || $this->rowLocal($read->dim) !== null
                || (!$this->noLiteralStrings && $this->isRowFieldKey($read->dim)))
            && $this->context->getMaterializedExpression($read->dim) === null && $this->canOptimizeRowBuiltins()
            && $this->context->getMaterializedExpression($read) === null
            && $this->context->getMaterializedExpression($read->var) === null
            && $this->isHoistSafeClassConstFetch($read->var)
            && ($constant = $read->var->getAttribute('nativeArrayConstant')) !== null) {
            $constantKey = $this->parseIdentifier($read->dim);
            $keys[] = $this->isExactStringKey($read->dim) ? $this->literalStringPointer($constantKey) : $constantKey;
            return ['php::detail::probeDim(' . $constant . '.const_ptr(), '
                . implode(', ', array_reverse($keys)) . ')', $helper, $suffix];
        }
        if ($read instanceof Expr\ArrayDimFetch && !$this->noLiteralStrings
            && ($site = $this->arrayPropertyIndexSite($read, true)) !== null) {
            $keys[] = $this->parseIdentifier($read->dim);
            $path = implode(', ', array_reverse($keys));
            return ['php::detail::probePropertyIndex(' . $site . ', ' . $path . ')', $helper, $suffix];
        }
        if (!$keys && $read instanceof Expr\ArrayDimFetch && $read->var instanceof Variable
            && $this->isPureCompositionValue($read->var, Type::ARRAY)
            && $this->context->getMaterializedExpression($read) === null
            && $this->getTypedArrayAccessDefinition($read) === null) {
            $dim = $read->dim;
            $arrayName = $this->parseIdentifier($read->var);
            if ($dim instanceof Expr\Cast\String_ && $dim->expr instanceof Variable
                && $this->context->getMaterializedExpression($dim) === null && $this->isNativeIntegerValue($dim->expr)) {
                return ['typephp_probe_integer_dim(' . $arrayName . ', ' . $this->parseIdentifier($dim->expr) . ')',
                    $helper, $suffix];
            }
            if ($dim instanceof Expr\Ternary && ($index = $this->selectedIntegerIndex($dim)) !== null) {
                return ["typephp_probe_integer_dim($arrayName, $index)", $helper, $suffix];
            }
            if ($dim instanceof Expr\BinaryOp\Minus && $dim->right instanceof Node\Scalar\Int_
                && $this->isNativeIntegerValue($dim->right) && $this->context->getMaterializedExpression($dim) === null
                && ($base = $this->countedLocalArray($dim->left)) !== null) {
                return ['typephp_probe_count_offset(' . $arrayName . ', ' . $base . ', '
                    . $this->parseIdentifier($dim->right) . ')', $helper, $suffix];
            }
        }
        if (!$read instanceof Expr\ArrayDimFetch || !$read->var instanceof Variable
            || !is_string($read->var->name) || $this->isSuperGlobal($read->var->name)
            || $this->noLiteralStrings || !$read->dim || !($read->dim instanceof Node\Scalar\Int_
                || $this->isExactStringKey($read->dim) || $read->dim instanceof Expr\Ternary
                || $this->isComputedNativeInteger($read->dim)
                || ($read->dim instanceof Variable && ($this->isNativeIntegerValue($read->dim)
                    || ($this->isPureCompositionValue($read->dim, Type::STR)
                        && $this->isPureCompositionValue($read->var, Type::ARRAY)))))
            || $this->context->getMaterializedExpression($read) !== null
            || $this->context->getMaterializedExpression($read->var) !== null
            || (!$truthTest && $this->getLiteralArrayElement($read) !== null)
            || ($args = $this->getDirectArrayDimOperands($read, $allowMixed, allowSelection: true)) === null
            || $this->context->getConstantLiteral($args[0]) !== null) {
            return null;
        }
        [$array, $key, $literal] = $args;
        $keys[] = $literal ? $this->literalStringPointer($key) : $key;
        $path = implode(', ', array_reverse($keys));
        // A foreach value is usually a Variant. probeDim rejects non-arrays
        // before any conversion, ArrayAccess call or diagnostic can occur.
        $probe = $this->isPlainMixedLocal($read->var, $array)
            ? 'php::detail::probeDim(' . $array . '.unwrap_ptr(), ' . $path . ')'
            : 'typephp_probe_integer_dim(' . $array . ', ' . $path . ')';
        return [$probe, $helper, $suffix];
    }

    /**
     * Forward a plain integer only between adjacent statements in one block.
     * No cleanup, key evaluation, user code or intervening branch may run.
     * A slow store or an overflowing addition repeats the original read.
     */
    /** Reuse a checked literal store only in the very next condition, before any side effect. */
    private function forwardStoredCondition(Expr\ArrayDimFetch|Expr\PropertyFetch $store, Expr $consumer, string &$write): void
    {
        if ($store instanceof Expr\PropertyFetch) {
            if (!$consumer instanceof Expr\AssignOp\Plus || !$consumer->var instanceof Variable
                || !$this->isNativeIntegerValue($consumer->var) || !$this->canOptimizeRowBuiltins()
                || $this->context->getMaterializedExpression($consumer->expr) !== null) {
                return;
            }
            $read = $consumer->expr instanceof Expr\BinaryOp\Coalesce ? $consumer->expr->left : $consumer->expr;
            if ($read instanceof Expr\PropertyFetch && $read->name instanceof Node\Identifier
                && $read->name->name === $store->name->name && $this->context->getMaterializedExpression($read) === null
                && $this->sameIndexedReceiver($store->var, $read->var)) {
                [$attempt, $value, $fallback] = $store->getAttribute('indexedIntegerWrite');
                $snapshot = $this->addTmpVar('TypePhpIntegerTerm');
                $write = $snapshot . '.value = ' . $value . '; ' . $snapshot . '.valid = ' . $attempt . $snapshot . '.value); '
                    . 'if (!' . $snapshot . '.valid) { ' . $fallback . '}';
                $consumer->setAttribute('storedIntegerProbe', $snapshot);
            }
            return;
        }
        if (($saved = $store->getAttribute('storedScalar')) !== null) {
            if (!$consumer instanceof Expr\AssignOp\Plus || !$consumer->var instanceof Variable
                || !$this->isNativeIntegerValue($consumer->var)
                || $this->context->getMaterializedExpression($consumer->expr) !== null) {
                return;
            }
            [$term, $length] = $saved;
            $value = $consumer->expr;
            if ($length) {
                if (!$this->rowCall($value, 'strlen', 1, 1)) {
                    return;
                }
                $value = $value->args[0]->value;
            }
            if ($value instanceof Expr\BinaryOp\Coalesce && $this->context->getMaterializedExpression($value) === null) {
                $value = $value->left;
            }
            // Both stores require literal keys. Compare the keys directly
            // before probing the owners, without hoisting an unused key.
            if ($value instanceof Expr\ArrayDimFetch && $value->var instanceof Expr\PropertyFetch
                && $this->context->getMaterializedExpression($value) === null
                && $this->isRowFieldKey($value->dim) && $value->dim->getType() === $store->dim->getType()
                && $value->dim->value === $store->dim->value && ($probe = $this->propertyArrayProbe($store->var)) !== null
                && $probe === $this->propertyArrayProbe($value->var)) {
                $consumer->setAttribute('storedIntegerProbe', $term);
            }
            return;
        }
        if ($store->getAttribute('indexedArrayStore') !== null) {
            $this->forwardIndexedRead($store, $consumer, $write);
            return;
        }
        if (!$store->var instanceof Variable || !$store->dim instanceof Node\Scalar\String_
            || !$consumer instanceof Expr\Assign || !$consumer->var instanceof Variable || !is_string($consumer->var->name)
            || !$consumer->expr instanceof Expr\Ternary || !($read = $consumer->expr->cond) instanceof Expr\ArrayDimFetch
            || !$read->var instanceof Variable || $read->var->name !== $store->var->name
            || !$read->dim instanceof Node\Scalar\String_ || $read->dim->value !== $store->dim->value) {
            return;
        }
        $term = $this->addTmpVar('TypePhpIntegerTerm');
        $write = $term . ' = ' . $write;
        $read->setAttribute('storedCondition', $term);
    }

    /** Group consecutive local copies, retaining their original lowered statements on failure. */
    private function guardPackedTransfers(array &$lines, array $copies): void
    {
        $array = '';
        $steps = [];
        $slots = [];
        $first = 0;
        $next = -1;
        $group = $this->genTmpVarName();
        foreach ($copies as $line => $copy) {
            if ($next !== $line || $copy[0] !== $array || count($steps) === 16) {
                $this->wrapPackedTransfers($lines, $first, $next, $array, $group, $steps, $slots);
                $array = $copy[0];
                $steps = [];
                $slots = [];
                $first = $line;
            }
            $steps[] = $group . '.copy(' . $copy[1] . ', ' . $copy[2] . ');';
            $slots[$copy[1]] = true;
            $slots[$copy[2]] = true;
            $next = $line + 1;
        }
        $this->wrapPackedTransfers($lines, $first, $next, $array, $group, $steps, $slots);
    }

    private function wrapPackedTransfers(
        array &$lines, int $first, int $next, string $array, string $group, array $steps, array $slots,
    ): void {
        if (count($steps) < 2) {
            return;
        }
        $lines[$first] = 'if (!typephp_try_packed_transfers(' . $array . ', [&](auto ' . $group . ') { '
            . implode(' ', $steps) . ' }, ' . implode(', ', array_keys($slots)) . ')) { ' . $lines[$first];
        $lines[$next - 1] .= ' }';
    }

    private function packedTransfer(Expr\Assign $copy): ?array
    {
        $array = '';
        $args = [];
        foreach ([$copy->var, $copy->expr] as $operand) {
            if ($operand instanceof Variable && is_string($operand->name)
                && $this->isPlainMixedLocal($operand, $this->parseIdentifier($operand))) {
                $args[] = $this->parseIdentifier($operand);
                continue;
            }
            if (!$operand instanceof Expr\ArrayDimFetch || !$operand->dim
                || $this->getTypedArrayAccessDefinition($operand) !== null
                || $this->context->getMaterializedExpression($operand) !== null
                || $this->context->getMaterializedExpression($operand->var) !== null
                || $this->context->getMaterializedExpression($operand->dim) !== null) {
                return null;
            }
            if ($operand->var instanceof Variable && $this->isPureCompositionValue($operand->var, Type::ARRAY)
                && $this->isNativeIntegerValue($operand->dim)) {
                $base = $this->parseIdentifier($operand->var);
            } elseif ($operand->var instanceof Expr\PropertyFetch && !$this->noLiteralStrings
                && ($this->isExactStringKey($operand->dim) || $this->isNativeIntegerValue($operand->dim))
                && ($site = $this->arrayPropertySite($operand->var)) !== null) {
                $base = 'php::detail::propertyArray<true>(' . $site . ')';
            } else {
                return null;
            }
            if ($array !== '' && $base !== $array) {
                return null;
            }
            $array = $base;
            $args[] = $this->parseIdentifier($operand->dim);
        }
        return $array === '' ? null : [$array, $args[0], $args[1]];
    }

    /**
     * Read the same array immediately after a checked store, even at a different key.
     * Only the scalar result crosses the statement boundary. On failure repeat
     * the read alone, never the completed store.
     */
    private function forwardIndexedRead(Expr\ArrayDimFetch $store, Expr $consumer, string &$write): void
    {
        if (!$consumer instanceof Expr\AssignOp\Plus || !$consumer->var instanceof Variable
            || !$this->isNativeIntegerValue($consumer->var) || $this->bigintTypes || $this->decimalTypes
            || $this->context->getMaterializedExpression($consumer->expr) !== null) {
            return;
        }
        $source = $store->var instanceof Expr\ArrayDimFetch ? $store->var->var : $store->var;
        $field = $this->genTmpVarName();
        $read = $consumer->expr;
        if ($source instanceof Expr\PropertyFetch && $read instanceof Expr\MethodCall && count($read->args) === 1
            && $read->args[0] instanceof Node\Arg && !$read->args[0]->unpack && !$read->args[0]->byRef
            && ($argument = $read->args[0]->value) instanceof Expr\BinaryOp\Coalesce
            && $argument->left instanceof Expr\ArrayDimFetch && $argument->right instanceof Node\Scalar\Int_
            && ($projection = $this->storedArrayProjection($argument, $source, $field)) !== null) {
            // Only the guarded method path may consume this value. A receiver
            // requiring PHP code must evaluate the argument after that code.
            [$storeCode, $ordinary] = $store->getAttribute('indexedArrayStore');
            $saved = $this->addTmpVar('TypePhpIntegerTerm');
            $write = '{ const auto *' . $field . ' = ' . $storeCode . '; if (' . $field . ') { '
                . $saved . ' = ' . $projection . '; } else { ' . $saved . ' = {0, false}; ' . $ordinary . ' } }';
            $argument->setAttribute('storedMethodArgument', $saved);
            return;
        }
        if (!$source instanceof Expr\PropertyFetch
            || ($value = $this->storedArrayProjection($consumer->expr, $source, $field)) === null) {
            return;
        }
        $retry = $this->propertyArrayProbe($source);
        if ($retry === null) {
            return;
        }
        $plan = $store->getAttribute('indexedArrayStore');
        [$fast, $fallback] = $plan;
        // An exact read of the same path only needs the checked scalar.
        // Reentrant writes and COW misses must re-read the actual destination.
        if (isset($plan[2]) && $consumer->expr instanceof Expr\ArrayDimFetch
            && ($path = $this->propertyDimensionProbe($store)) !== null
            && $path === $this->propertyDimensionProbe($consumer->expr)) {
            $write = 'if (!' . $fast . ') { ' . $plan[2] . '.valid = false; ' . $fallback . '}';
            $consumer->setAttribute('storedIntegerProbe', $plan[2]);
            return;
        }
        $term = $this->addTmpVar('TypePhpIntegerTerm');
        // The first write often separates a shared array. Resolve again after
        // the slow store so that the read does not keep an extra array owner.
        $write = '{ const auto *' . $field . ' = ' . $fast . '; if (!' . $field . ') { ' . $fallback
            . $field . ' = ' . $retry . '; } ' . $term . ' = ' . $field . ' ? ' . $value . ' : TypePhpIntegerTerm{0, false}; }';
        $consumer->setAttribute('storedIntegerProbe', $term);
    }

    /** Only pure reads of the just-written array may consume the borrowed field. */
    private function storedArrayProjection(Expr $value, Expr\PropertyFetch $source, string $field, int $depth = 0): ?string
    {
        if ($depth > 3 || $this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        if ($value instanceof Expr\BinaryOp\Plus || $value instanceof Expr\BinaryOp\Minus) {
            $left = $this->storedArrayProjection($value->left, $source, $field, $depth + 1);
            $right = $this->storedArrayProjection($value->right, $source, $field, $depth + 1);
            $op = $value instanceof Expr\BinaryOp\Plus ? 'intAddOverflow' : 'intSubOverflow';
            return $left === null || $right === null ? null
                : 'typephp_integer_binary<php::detail::' . $op . '>(' . $left . ', ' . $right . ')';
        }
        $lookup = $value;
        $missing = '';
        $helper = 'typephp_integer_dim';
        if ($this->rowCall($value, 'count', 1, 1) || $this->rowCall($value, 'array_sum', 1, 1)) {
            $helper = $this->rowCall($value, 'count', 1, 1) ? 'typephp_array_count_term' : 'typephp_array_sum_term';
            $lookup = $this->arrayWithEmptyDefault($value->args[0]->value);
        } elseif ($lookup instanceof Expr\BinaryOp\Coalesce && $lookup->right instanceof Node\Scalar\Int_
            && $this->isNativeIntegerValue($lookup->right)) {
            $missing = ', {' . $this->parseIdentifier($lookup->right) . ', true}';
            $lookup = $lookup->left;
        } elseif ($value instanceof Expr\Ternary && $value->cond instanceof Expr\Empty_
            && $this->context->getMaterializedExpression($value->cond) === null
            && $value->cond->expr instanceof Expr\ArrayDimFetch && $value->if instanceof Node\Scalar\Int_
            && $value->else instanceof Node\Scalar\Int_) {
            $helper = 'typephp_empty_dim_select';
            $lookup = $value->cond->expr;
            $missing = ', ' . $this->parseIdentifier($value->if) . ', ' . $this->parseIdentifier($value->else);
        } elseif ($value instanceof Expr\Ternary && $value->cond instanceof Expr\Isset_
            && count($value->cond->vars) === 1 && $value->if instanceof Expr\ArrayDimFetch
            && $value->cond->vars[0] instanceof Expr\ArrayDimFetch && $this->isNativeIntegerValue($value->else)
            && ($slot = $this->propertyDimensionProbe($value->if)) !== null
            && $slot === $this->propertyDimensionProbe($value->cond->vars[0])) {
            $lookup = $value->if;
            $missing = ', {' . $this->parseIdentifier($value->else) . ', true}';
        }
        $keys = [];
        while ($lookup instanceof Expr\ArrayDimFetch) {
            if (count($keys) >= 4 || $this->context->getMaterializedExpression($lookup) !== null
                || !($this->isStableLocalIndex($lookup->dim) || $this->isRowFieldKey($lookup->dim))) {
                return null;
            }
            $keys[] = $this->parseIdentifier($lookup->dim);
            $lookup = $lookup->var;
        }
        if (!$lookup instanceof Expr\PropertyFetch || !$lookup->name instanceof Node\Identifier
            || $source->name->name !== $lookup->name->name || $this->context->getMaterializedExpression($lookup) !== null
            || (!$this->sameIndexedReceiver($source->var, $lookup->var)
                && (($site = $this->chainedPropertySite($source, Type::ARRAY)) === null
                    || $site !== $this->chainedPropertySite($lookup, Type::ARRAY)))) {
            return null;
        }
        $slot = $keys ? 'php::detail::probeDim(' . $field . ', ' . implode(', ', array_reverse($keys)) . ')' : $field;
        return $helper . '(' . $slot . $missing . ')';
    }

    private function forwardIntegerStore(Expr\ArrayDimFetch|Expr\PropertyFetch $store, Expr $consumer, string &$write, string $read): string
    {
        if ($store instanceof Expr\PropertyFetch || $store->getAttribute('indexedArrayStore') !== null || $store->getAttribute('storedScalar') !== null) {
            return $read;
        }
        if (!$consumer instanceof Expr\AssignOp\Plus || !$consumer->expr instanceof Expr\ArrayDimFetch
            || $this->bigintTypes || $this->decimalTypes
            || !$consumer->var instanceof Variable || !$this->isNativeIntegerValue($consumer->var)
            || $this->context->getMaterializedExpression($consumer->expr) !== null
            || !$store->dim || $consumer->expr->dim?->getType() !== $store->dim->getType()) {
            return $read;
        }
        if ($store->dim instanceof Variable) {
            if ($store->var instanceof Variable && $consumer->expr->var instanceof Variable) {
                if ($store->dim->name !== $consumer->expr->dim->name
                    || !(($this->isNativeIntegerValue($store->dim) && $this->isNativeIntegerValue($consumer->expr->dim))
                        || ($this->isPlainMixedLocal($store->dim, $this->parseIdentifier($store->dim))
                            && $this->isPlainMixedLocal($consumer->expr->dim, $this->parseIdentifier($consumer->expr->dim))))) {
                    return $read;
                }
            } elseif ($this->repeatedPropertyIndex($store, $consumer->expr) === null) {
                return $read;
            }
        } elseif (!($store->dim instanceof Node\Scalar\Int_ || $store->dim instanceof Node\Scalar\String_)
            || $consumer->expr->dim->value !== $store->dim->value) {
            return $read;
        }
        $from = $store->var;
        $to = $consumer->expr->var;
        if ($from instanceof Expr\ArrayDimFetch && $to instanceof Expr\ArrayDimFetch
            && $this->isRowFieldKey($from->dim) && $from->dim->getType() === $to->dim?->getType()
            && $from->dim->value === $to->dim->value && $this->context->getMaterializedExpression($to) === null) {
            $from = $from->var;
            $to = $to->var;
        }
        if ($from instanceof Expr\PropertyFetch && $to instanceof Expr\PropertyFetch
            && $from->name instanceof Node\Identifier && $to->name instanceof Node\Identifier
            && $from->name->name === $to->name->name) {
            $from = $from->var;
            $to = $to->var;
        }
        if (!$from instanceof Variable || !$to instanceof Variable || !is_string($from->name)
            || $from->name !== $to->name) {
            return $read;
        }
        $value = $this->addTmpVar('TypePhpIntegerTerm');
        $write = $value . ' = ' . $write;
        return 'if (!typephp_accumulate_integers(' . $this->parseIdentifier($consumer->var) . ', ' . $value . ')) { '
            . $read . ' }';
    }

    private function integerCoalesceChain(Expr\BinaryOp\Coalesce $expr): ?string
    {
        $probes = [];
        $next = $expr;
        while ($next instanceof Expr\BinaryOp\Coalesce) {
            if (!($next->left instanceof Expr\ArrayDimFetch || $next->left instanceof Expr\PropertyFetch
                || $next->left instanceof Expr\NullsafePropertyFetch) || count($probes) >= 8
                || $this->context->getMaterializedExpression($next) !== null
                || ($probe = $this->integerDimensionTerm($next->left)) === null) {
                return null;
            }
            $probes[] = '[&]() { return ' . $probe[0] . '; }';
            $next = $next->right;
        }
        if (!$next instanceof Node\Scalar\Int_ || !$this->isNativeIntegerValue($next)) {
            return null;
        }
        return 'typephp_coalesce_dims(' . $this->parseIdentifier($next) . ', ' . implode(', ', $probes) . ')';
    }

    /**
     * Preserve every intermediate overflow boundary. Only side-effect-free leaves may be replayed.
     * @param array<string, string> $slots Stable probes already evaluated by the enclosing condition.
     */
    private function checkedIntegerTree(Expr $node, int $depth, bool &$lookup, array $slots = []): ?string
    {
        if ($depth > 3 || $this->context->getMaterializedExpression($node) !== null) {
            return null;
        }
        $operation = match (true) {
            $node instanceof Expr\BinaryOp\Plus => 'intAddOverflow',
            $node instanceof Expr\BinaryOp\Minus => 'intSubOverflow',
            $node instanceof Expr\BinaryOp\Mul => 'intMulOverflow',
            default => null,
        };
        if ($operation !== null) {
            $left = $this->checkedIntegerTree($node->left, $depth + 1, $lookup, $slots);
            $right = $this->checkedIntegerTree($node->right, $depth + 1, $lookup, $slots);
            return $left === null || $right === null ? null
                : 'typephp_integer_binary<php::detail::' . $operation . '>(' . $left . ', ' . $right . ')';
        }
        if ($this->isNativeIntegerValue($node)) {
            return 'TypePhpIntegerTerm{' . $this->parseIdentifier($node) . ', true}';
        }
        if ($this->isNativeBitwiseExpression($node)) {
            return 'TypePhpIntegerTerm{' . $this->parseExpr($node) . ', true}';
        }
        if ($node instanceof Expr\FuncCall && $this->canOptimizeRowBuiltins()
            && ($count = $this->propertyCountTerm($node)) !== null) {
            $lookup = true;
            return $count;
        }
        if (!($node instanceof Expr\ArrayDimFetch || $node instanceof Expr\PropertyFetch
            || $node instanceof Expr\BinaryOp\Coalesce)
            || ($term = $this->integerDimensionTerm($node, truthTest: $node instanceof Expr\BinaryOp\Coalesce)) === null) {
            return null;
        }
        $lookup = true;
        return $term[1] . '(' . ($slots[$term[0]] ?? $term[0]) . $term[2] . ')';
    }

    /** The default of a short ternary must stay lazy, even in a chain. */
    private function integerElvisTerm(Expr $expr, bool $truthOnly = false, int $depth = 0): ?string
    {
        if ($depth > 8 || $this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        if ($expr instanceof Expr\Ternary && !$expr->if) {
            $test = $this->integerElvisTerm($expr->cond, true, $depth + 1);
            if ($test === null || ($other = $this->integerElvisTerm($expr->else, $truthOnly, $depth + 1)) === null) {
                return null;
            }
            $n = $this->genTmpVarName();
            return '[&](TypePhpIntegerTerm ' . $n . ') { return !' . $n . '.valid || ' . $n . '.value ? '
                . $n . ' : ' . $other . '; }(' . $test . ')';
        }
        if (!$truthOnly && $this->isNativeIntegerValue($expr)) {
            return 'TypePhpIntegerTerm{' . $this->parseIdentifier($expr) . ', true}';
        }
        if ($expr instanceof Expr\BinaryOp\Plus || $expr instanceof Expr\BinaryOp\Minus || $expr instanceof Expr\BinaryOp\Mul) {
            $lookup = false;
            return $this->checkedIntegerTree($expr, 0, $lookup);
        }
        // Only a truth test may treat a missing or null value as integer zero.
        if ($truthOnly && $expr instanceof Expr\BinaryOp\Coalesce && $this->isNullExpr($expr->right)
            && $expr->left instanceof Expr\ArrayDimFetch) {
            $probe = $this->integerDimensionTerm($expr->left, truthTest: true);
            return $probe ? 'typephp_integer_dim(' . $probe[0] . ', {0, true})' : null;
        }
        if (!$expr instanceof Expr\BinaryOp\Coalesce && !$expr instanceof Expr\NullsafePropertyFetch
            && !($truthOnly && ($expr instanceof Expr\ArrayDimFetch || $expr instanceof Expr\PropertyFetch))) {
            return null;
        }
        // A bare offset must be present. Missing keys need the original diagnostic.
        $probe = $this->integerDimensionTerm($expr);
        return $probe ? $probe[1] . '(' . $probe[0] . $probe[2] . ')' : null;
    }

    private function projectedIntegerTerm(Expr $expr): ?string
    {
        if ($this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        if ($expr instanceof Expr\MethodCall) {
            return $this->guardedIndexedIntegerCall($expr, null);
        }
        if ($expr instanceof Expr\FuncCall && $this->rowCall($expr, 'abs', 1, 1)
            && ($input = $this->integerDimensionTerm($expr->args[0]->value)) !== null) {
            return 'typephp_integer_abs(' . $input[1] . '(' . $input[0] . $input[2] . '))';
        }
        if ($expr instanceof Expr\BinaryOp\Coalesce && $expr->right instanceof Node\Scalar\Int_
            && $this->isNativeIntegerValue($expr->right) && ($miss = $this->nullsafeGetterMiss($expr->left)) !== null) {
            return 'TypePhpIntegerTerm{' . $this->parseIdentifier($expr->right) . ', ' . $miss . '}';
        }
        if ($expr instanceof Expr\Ternary && $expr->if && $this->context->getMaterializedExpression($expr->cond) === null
            && ($selection = $this->integerSelectionTerm($expr)) !== null) {
            return $selection;
        }
        // An actual child with a plain integer field proves isset on its parent slot.
        // On null, let the original ternary evaluate its (possibly effectful) else arm.
        if ($expr instanceof Expr\Ternary && $expr->cond instanceof Expr\Isset_ && count($expr->cond->vars) === 1
            && $this->context->getMaterializedExpression($expr->cond) === null
            && $expr->if instanceof Expr\PropertyFetch && $expr->if->var instanceof Expr\PropertyFetch
            && ($parent = $this->plainLoopPropertySite($expr->cond->vars[0], Type::OBJECT)) !== null
            && $parent === $this->plainLoopPropertySite($expr->if->var, Type::OBJECT)
            && ($probe = $this->integerPropertyProbe($expr->if)) !== null) {
            return 'typephp_integer_dim(' . $probe . ')';
        }
        if ($expr instanceof Expr\Ternary && !$expr->if) {
            return $this->integerElvisTerm($expr);
        }
        if ($expr instanceof Expr\Cast\Int_) {
            $test = $expr->expr instanceof Expr\Cast\Bool_;
            $value = $test ? $expr->expr->expr : $expr->expr;
            if (!$value instanceof Expr\BinaryOp\Coalesce || $this->context->getMaterializedExpression($value) !== null
                || ($probe = $this->integerDimensionTerm($value)) === null) {
                return null;
            }
            $term = $probe[1] . '(' . $probe[0] . $probe[2] . ')';
            return $test ? 'typephp_integer_truth(' . $term . ')' : $term;
        }
        if (($expr instanceof Expr\BinaryOp\BitwiseAnd || $expr instanceof Expr\BinaryOp\BitwiseOr
            || $expr instanceof Expr\BinaryOp\BitwiseXor) && $expr->left instanceof Expr\ArrayDimFetch
            && $this->isNativeIntegerValue($expr->right)
            && ($probe = $this->integerDimensionTerm($expr->left)) !== null) {
            return '[](TypePhpIntegerTerm n, php::Int mask) { n.value ' . $expr->getOperatorSigil()
                . '= mask; return n; }(typephp_integer_dim(' . $probe[0] . '), ' . $this->parseIdentifier($expr->right) . ')';
        }
        if ($expr instanceof Expr\Match_ && $expr->cond instanceof Expr\BinaryOp\Coalesce
            && $this->context->getMaterializedExpression($expr->cond) === null
            && ($probe = $this->integerDimensionTerm($expr->cond)) !== null
            && ($values = $this->getNativeMatchCaseValues($expr, 1)) !== null) {
            $default = null;
            foreach ($expr->arms as $arm) {
                if (!$arm->body instanceof Node\Scalar\Int_ || !$this->isNativeIntegerValue($arm->body)) {
                    return null;
                }
                if ($arm->conds === null) {
                    if ($default !== null) {
                        return null;
                    }
                    $default = $arm->body;
                }
            }
            $emit = fn(Expr $body) => $this->getIndent() . 'return {' . $this->parseIdentifier($body) . ', true};' . PHP_EOL;
            return !$default ? null : '[](TypePhpIntegerTerm n) -> TypePhpIntegerTerm { if (!n.valid) return n; ' . PHP_EOL
                . $this->formatNativeMatchArms($expr, 'n.value', $values, $emit, fn() => $emit($default))
                . '}(' . $probe[1] . '(' . $probe[0] . $probe[2] . '))';
        }
        return null;
    }

    /** A failed probe retries the original predicate. Never evaluate the skipped branch. */
    private function integerPredicate(Expr $test, bool &$lookup, int $depth = 0): ?string
    {
        if ($depth > 6 || !$test instanceof Expr\BinaryOp || $this->context->getMaterializedExpression($test) !== null) {
            return null;
        }
        $op = $test->getOperatorSigil();
        if ($op === '&&' || $op === '||') {
            $left = $this->integerPredicate($test->left, $lookup, $depth + 1);
            $right = $this->integerPredicate($test->right, $lookup, $depth + 1);
            if ($left === null || $right === null) {
                return null;
            }
            $lhs = $this->genTmpVarName();
            return '[&](TypePhpIntegerTerm ' . $lhs . ') { return ' . $lhs . '.valid && '
                . ($op === '||' ? '!' : '') . $lhs . '.value ? ' . $right . ' : ' . $lhs . '; }(' . $left . ')';
        }
        if (!in_array($op, ['>', '>=', '<', '<=', '==', '!='], true)) {
            return null;
        }
        $left = $this->checkedIntegerTree($test->left, $depth, $lookup);
        $right = $this->checkedIntegerTree($test->right, $depth, $lookup);
        return $left === null || $right === null ? null
            : '[](TypePhpIntegerTerm a, TypePhpIntegerTerm b) { return TypePhpIntegerTerm{a.value '
                . $op . ' b.value, a.valid && b.valid}; }(' . $left . ', ' . $right . ')';
    }

    private function integerSelectionTerm(Expr\Ternary $expr): ?string
    {
        $test = $expr->cond;
        if ($test instanceof Expr\BinaryOp\BooleanAnd && $expr->if && $this->isNativeIntegerValue($expr->if)
            && $this->isNativeIntegerValue($expr->else) && ($present = $this->presentIntegerComparison($test)) !== null) {
            return '[](TypePhpIntegerTerm test, php::Int yes, php::Int no) -> TypePhpIntegerTerm { '
                . 'return {test.value ? yes : no, test.valid}; }(' . $present . ', '
                . $this->parseIdentifier($expr->if) . ', ' . $this->parseIdentifier($expr->else) . ')';
        }
        $empty = $test instanceof Expr\Empty_;
        $field = $empty ? $test->expr : ($test instanceof Expr\Isset_ && count($test->vars) === 1 ? $test->vars[0] : null);
        $read = $empty ? $expr->else : $expr->if;
        $default = $empty ? $expr->if : $expr->else;
        if ($field instanceof Expr\PropertyFetch && $field->name instanceof Node\Identifier
            && $read instanceof Expr\PropertyFetch && $read->name instanceof Node\Identifier
            && $field->name->name === $read->name->name && $default && $this->isNativeIntegerValue($default)
            && $this->context->getMaterializedExpression($test) === null
            && $this->context->getMaterializedExpression($field) === null
            && $this->sameIndexedReceiver($field->var, $read->var)
            && ($site = $this->indexedObjectField($read)) !== null) {
            // Only a present integer is conclusive. Replay null, hooks and magic access in PHP.
            $member = $site[0] . '.columnInteger(' . $site[1] . ')';
            return $empty ? 'typephp_elvis_integer(' . $member . ', ' . $this->parseIdentifier($default) . ')'
                : 'typephp_integer_dim(' . $member . ')';
        }
        if ($test instanceof Expr\Empty_ && $expr->if && ($local = $this->rowLocal($test->expr)) !== null
            && $local === $this->rowLocal($expr->else) && $this->isNativeIntegerValue($expr->if)
            && $this->context->getMaterializedExpression($test) === null) {
            return 'typephp_elvis_integer(' . $local . '.unwrap_ptr(), ' . $this->parseIdentifier($expr->if) . ')';
        }
        if ($test instanceof Expr\Empty_ && $test->expr instanceof Expr\ArrayDimFetch
            && $expr->else instanceof Expr\ArrayDimFetch && $this->isNativeIntegerValue($expr->if)
            && ($slot = $this->propertyDimensionProbe($test->expr)) !== null
            && $slot === $this->propertyDimensionProbe($expr->else)) {
            return 'typephp_empty_integer(' . $slot . ', ' . $this->parseIdentifier($expr->if) . ')';
        }
        if ($test instanceof Expr\Isset_ && count($test->vars) === 1 && $test->vars[0] instanceof Expr\ArrayDimFetch
            && $test->vars[0]->var instanceof Expr\Variable && $this->isStableLocalIndex($test->vars[0]->dim)
            && ($probe = $this->integerDimensionTerm($test->vars[0], truthTest: true)) !== null) {
            $lookup = false;
            $slot = $this->genTmpVarName();
            $slots = [$probe[0] => $slot];
            $present = $this->checkedIntegerTree($expr->if, 0, $lookup, $slots);
            $missing = $this->checkedIntegerTree($expr->else, 0, $lookup, $slots);
            if ($lookup && $present !== null && $missing !== null) {
                return '[&](const zval *' . $slot . ') -> TypePhpIntegerTerm { if (!' . $slot . ') return {0, false}; '
                    . 'return Z_TYPE_P(' . $slot . ') > IS_NULL ? ' . $present . ' : ' . $missing . '; }(' . $probe[0] . ')';
            }
        }
        if ($test instanceof Expr\Isset_ && count($test->vars) === 1 && $test->vars[0] instanceof Expr\ArrayDimFetch
            && $expr->if instanceof Expr\ArrayDimFetch && ($slot = $this->propertyDimensionProbe($expr->if)) !== null
            && $slot === $this->propertyDimensionProbe($test->vars[0])) {
            // A non-literal else (including a write) stays in the original expression.
            $missing = $expr->else instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->else)
                ? ', {' . $this->parseIdentifier($expr->else) . ', true}' : '';
            return 'typephp_integer_dim(' . $slot . $missing . ')';
        }
        if ($test instanceof Expr\BinaryOp\NotIdentical && $this->isNullExpr($test->right)
            && ($local = $this->rowLocal($test->left)) !== null && $local === $this->rowLocal($expr->if)
            && $expr->else instanceof Expr\BinaryOp\Coalesce && $this->context->getMaterializedExpression($expr->else) === null
            && ($other = $this->integerDimensionTerm($expr->else)) !== null) {
            return '(' . $local . '.isNull() ? ' . $other[1] . '(' . $other[0] . $other[2]
                . ') : typephp_integer_dim(' . $local . '.unwrap_ptr()))';
        }
        if ($test instanceof Expr\BinaryOp\Identical && $this->nativeBoolLiteral($test->right) === 'false'
            && ($local = $this->rowLocal($test->left)) !== null && $local === $this->rowLocal($expr->else)
            && $this->isNativeIntegerValue($expr->if)) {
            return '(' . $local . '.isFalse() ? TypePhpIntegerTerm{' . $this->parseIdentifier($expr->if)
                . ', true} : typephp_integer_dim(' . $local . '.unwrap_ptr()))';
        }
        $lookup = false;
        if ($expr->if && ($predicate = $this->integerPredicate($test, $lookup)) !== null && $lookup
            && ($yes = $this->checkedIntegerTree($expr->if, 0, $lookup)) !== null
            && ($no = $this->checkedIntegerTree($expr->else, 0, $lookup)) !== null) {
            $condition = $this->genTmpVarName();
            return '[&](TypePhpIntegerTerm ' . $condition . ') { return !' . $condition . '.valid ? '
                . $condition . ' : (' . $condition . '.value ? ' . $yes . ' : ' . $no . '); }(' . $predicate . ')';
        }
        if (!$this->isNativeIntegerValue($expr->if) || !$this->isNativeIntegerValue($expr->else)) {
            return null;
        }
        $arms = $this->parseIdentifier($expr->if) . ', ' . $this->parseIdentifier($expr->else);
        if ($test instanceof Expr\Empty_) {
            $read = $test->expr;
            if ($read instanceof Expr\BinaryOp\Coalesce && $this->isNullExpr($read->right)
                && $this->context->getMaterializedExpression($read) === null) {
                $read = $read->left;
            }
            if ($read instanceof Expr\ArrayDimFetch && ($probe = $this->integerDimensionTerm($read, truthTest: true))) {
                return 'typephp_empty_dim_select(' . $probe[0] . ', ' . $arms . ')';
            }
        }
        if ($test instanceof Expr\BinaryOp && in_array($test->getOperatorSigil(), ['>', '>=', '<', '<=', '==', '!='], true)
            && $this->isNativeIntegerValue($test->right) && ($count = $this->propertyCountTerm($test->left)) !== null) {
            return '[](TypePhpIntegerTerm n, php::Int rhs, php::Int yes, php::Int no) { n.value = n.value '
                . $test->getOperatorSigil() . ' rhs ? yes : no; return n; }(' . $count . ', '
                . $this->parseIdentifier($test->right) . ', ' . $arms . ')';
        }
        return null;
    }

    private function propertyCountTerm(Expr $term): ?string
    {
        if (!$this->rowCall($term, 'count', 1, 1)) {
            return null;
        }
        $array = $this->arrayWithEmptyDefault($term->args[0]->value);
        if ($array instanceof Expr\ArrayDimFetch && ($probe = $this->integerDimensionTerm($array)) !== null) {
            return 'typephp_array_count_term(' . $probe[0] . ')';
        }
        if ($array instanceof Expr\StaticPropertyFetch && ($site = $this->staticArrayPropertySite($array)) !== null) {
            return 'typephp_array_count_term(' . $site . ')';
        }
        if (($array instanceof Expr\PropertyFetch || $array instanceof Expr\NullsafePropertyFetch)
            && ($site = $this->chainedPropertySite($array, Type::ARRAY)) !== null) {
            return 'typephp_array_count_term(php::detail::probeChildProperty<false>(' . $site . '))';
        }
        if ($array instanceof Expr\PropertyFetch && ($site = $this->indexedObjectField($array)) !== null) {
            return 'typephp_array_count_term(' . $site[0] . '.readAt<IS_ARRAY>(' . $site[1] . '))';
        }
        $site = $this->arrayPropertySite($array);
        return $site === null ? null : 'typephp_property_count_term(' . $site . ')';
    }

    private function coalescedIntegerSlot(Expr $read): ?string
    {
        if ($read instanceof Expr\PropertyFetch && ($site = $this->nullableIntegerSite($read)) !== null) {
            return 'typephp_nullable_integer_slot(' . $site . ')';
        }
        if ($read instanceof Expr\NullsafePropertyFetch) {
            return $this->integerPropertyProbe($read);
        }
        return $read instanceof Expr\ArrayDimFetch ? ($this->integerDimensionTerm($read)[0] ?? null) : null;
    }

    /** Only the last summand may write. Both additions must fit before committing either result. */
    private function accumulatePropertyStore(Expr\BinaryOp\Plus $sum, string $target): ?string
    {
        $write = $sum->right;
        if (!$write instanceof Expr\Assign || !$write->var instanceof Expr\ArrayDimFetch
            || !$write->var->var instanceof Expr\PropertyFetch
            || !($write->var->dim instanceof Node\Scalar\Int_ || $write->var->dim instanceof Node\Scalar\String_)
            || $this->context->getMaterializedExpression($write) !== null
            || !$this->isPureNativeIntegerExpression($write->expr)
            || ($site = $this->arrayPropertyIndexSite($write->var)) === null) {
            return null;
        }
        $first = $this->propertyCountTerm($sum->left);
        if ($first === null) {
            $probe = $this->integerDimensionTerm($sum->left);
            if ($probe === null) {
                return null;
            }
            $first = $probe[1] . '(' . $probe[0] . $probe[2] . ')';
        }
        return 'typephp_try_accumulate_index(' . $target . ', ' . $first . ', ' . $site
            . ', {{php::copyValue(' . $this->parseIdentifier($write->var->dim) . ')}, {php::copyValue('
            . $this->parseExpr($write->expr) . ')}})';
    }

    private function tryAccumulateDimensions(Expr\AssignOp\Plus $expr): ?string
    {
        if (!$expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
            || (!$expr->expr instanceof Expr\BinaryOp\Plus && !$expr->expr instanceof Expr\BinaryOp\Mul
                && !$expr->expr instanceof Expr\BinaryOp\Minus && !$expr->expr instanceof Expr\ArrayDimFetch
                && !$expr->expr instanceof Expr\BinaryOp\Coalesce && !$expr->expr instanceof Expr\Ternary
                && !$expr->expr instanceof Expr\Cast\Int_ && !$expr->expr instanceof Expr\Match_
                && !$expr->expr instanceof Expr\BinaryOp\BitwiseAnd && !$expr->expr instanceof Expr\BinaryOp\BitwiseOr
                && !$expr->expr instanceof Expr\BinaryOp\BitwiseXor
                && !$this->rowCall($expr->expr, 'abs', 1, 1)
                && !$this->rowCall($expr->expr, 'strlen', 1, 1) && !$this->rowCall($expr->expr, 'count', 1, 1))
            || !$expr->var instanceof Variable
            || !is_string($expr->var->name) || $this->isWasiTarget() || $this->bigintTypes || $this->decimalTypes
            || $this->getNativeScalarOperandType($expr->var, $local = $this->parseIdentifier($expr->var)) !== Type::INT) {
            return null;
        }
        $terms = [];
        $next = $expr->expr;
        if ($next instanceof Expr\BinaryOp\Plus && $this->canOptimizeRowBuiltins()
            && $this->context->getMaterializedExpression($next) === null
            && ($store = $this->accumulatePropertyStore($next, $local)) !== null) {
            return $this->guardedAccumulation($expr, $store);
        }
        if ($next instanceof Expr\BinaryOp\Coalesce
            && $next->right instanceof Expr\FuncCall && $next->right->name instanceof Node\Name
            && !$next->right->args && $this->canOptimizeRowBuiltins()
            && $this->detectTypeOfExpr($next->right) === Type::INT
            && $this->context->getMaterializedExpression($next) === null
            && $this->context->getMaterializedExpression($next->right) === null
            && ($slot = $this->coalescedIntegerSlot($next->left)) !== null) {
            // Once the default runs we must not replay the expression, even
            // on overflow. Keep the original addition for that case.
            [$value, $pre, $post] = $this->parseExprWithCapturedStmts($next->right);
            if (!$pre && !$post) {
                return $this->guardedAccumulation($expr, 'typephp_accumulate_default(' . $local . ', '
                    . $slot . ', [&]() { return ' . $value . '; })');
            }
        }
        if ($next instanceof Expr\BinaryOp\Coalesce && $next->right instanceof Node\Scalar\Int_
            && $next->left instanceof Expr\NullsafeMethodCall && $next->left->name instanceof Node\Identifier
            && ($next->left->var instanceof Expr\NullsafePropertyFetch || $next->left->var instanceof Expr\MethodCall)
            && $this->canOptimizeRowBuiltins()
            && $this->context->getMaterializedExpression($next) === null
            && $this->context->getMaterializedExpression($next->left) === null
            && ($chain = $this->integerGetterChain($next->left)) !== null) {
            return $this->guardedAccumulation($expr, 'php::detail::tryChildInteger<false>(' . $chain . ', ' . $local . ')');
        }
        $operation = match (true) {
            $next instanceof Expr\BinaryOp\Mul => 'intMulOverflow',
            $next instanceof Expr\BinaryOp\Minus => 'intSubOverflow',
            default => null,
        };
        if ($operation !== null) {
            $terms[] = $next->right;
            $next = $next->left;
        }
        while ($operation === null && $next instanceof Expr\BinaryOp\Plus) {
            $terms[] = $next->right;
            $next = $next->left;
        }
        $terms[] = $next;
        if (count($terms) > 8) {
            return null;
        }
        if ($operation === null && $this->canOptimizeRowBuiltins() && $this->isCounterExpression($next)) {
            $updates = [];
            $staticSlot = null;
            foreach (array_reverse($terms) as $term) {
                if (!$this->isCounterExpression($term)
                    || $this->context->getMaterializedExpression($term) !== null
                    || $this->context->getMaterializedExpression($term->var) !== null) {
                    return null;
                }
                if ($term->var instanceof Expr\StaticPropertyFetch && $next->var instanceof Expr\StaticPropertyFetch
                    && ($slot = $this->staticIntegerCounterSlot($term->var)) !== null) {
                    // Resolving a second static property could run a class initializer.
                    $staticSlot ??= $slot;
                    if ($slot !== $staticSlot) {
                        return null;
                    }
                } elseif ($term->var instanceof Expr\ArrayDimFetch && $staticSlot === null
                    && $this->isStableLocalIndex($term->var->dim)
                    && ($pair = $this->getDirectArrayDimOperands($term->var)) !== null) {
                    $slot = 'typephp_counter_slot(' . $pair[0] . ', ' . $pair[1] . ')';
                } else {
                    return null;
                }
                $delta = $term instanceof Expr\PreDec || $term instanceof Expr\PostDec ? '-1' : '1';
                $post = $this->escapeBool($term instanceof Expr\PostInc || $term instanceof Expr\PostDec);
                $updates[] = '{' . $slot . ', ' . $delta . ', ' . $post . '}';
            }
            return $this->guardedAccumulation($expr, 'typephp_accumulate_counters(' . $local
                . ', {' . implode(', ', $updates) . '})');
        }
        // Keep the flat path for repeated fields. Nested products and differences
        // must stay grouped even when the accumulator itself is an integer.
        foreach ($terms as $term) {
            if (($term instanceof Expr\BinaryOp\Mul || $term instanceof Expr\BinaryOp\Minus
                || $term instanceof Expr\BinaryOp\Plus || $term instanceof Node\Scalar\Int_)
                && $this->canOptimizeRowBuiltins()) {
                $hasLookup = false;
                $tree = $this->checkedIntegerTree($expr->expr, 0, $hasLookup);
                return $hasLookup && $tree !== null ? $this->guardedAccumulation($expr,
                    'typephp_accumulate_integers(' . $local . ', ' . $tree . ')') : null;
            }
            if (!$term instanceof Expr\ArrayDimFetch && !$term instanceof Expr\BinaryOp\Coalesce
                && !$term instanceof Variable && !$term instanceof Expr\Ternary
                && !$term instanceof Expr\PropertyFetch && !$term instanceof Expr\NullsafePropertyFetch
                && !$term instanceof Expr\Cast\Int_ && !$term instanceof Expr\Match_
                && !$term instanceof Expr\BinaryOp\BitwiseAnd && !$term instanceof Expr\BinaryOp\BitwiseOr
                && !$term instanceof Expr\BinaryOp\BitwiseXor
                && !$term instanceof Expr\FuncCall && !$term instanceof Expr\MethodCall) {
                return null;
            }
        }
        $args = [];
        $slots = [];
        $hasDimension = false;
        foreach (array_reverse($terms) as $term) {
            if (count($terms) > 1 && $this->canOptimizeRowBuiltins()
                && ($term instanceof Expr\BinaryOp\BitwiseAnd || $term instanceof Expr\BinaryOp\BitwiseOr
                    || $term instanceof Expr\BinaryOp\BitwiseXor) && $this->isPureNativeIntegerExpression($term)) {
                $args[] = 'TypePhpIntegerTerm{' . $this->parseExpr($term) . ', true}';
                continue;
            }
            if ($term instanceof Expr\Ternary && $term->if instanceof Expr\BinaryOp\Coalesce
                && $term->else instanceof Expr\BinaryOp\Coalesce && $this->canOptimizeRowBuiltins()
                && $this->isPureNativeIntegerExpression($term->cond)
                && $this->context->getMaterializedExpression($term) === null
                && $this->context->getMaterializedExpression($term->if) === null
                && $this->context->getMaterializedExpression($term->else) === null
                && ($yes = $this->integerDimensionTerm($term->if)) !== null
                && ($no = $this->integerDimensionTerm($term->else)) !== null) {
                // Keep the lookup inside the selected arm, even on a hit.
                $args[] = '(' . $this->parseExpr($term->cond) . ' ? ' . $yes[1] . '(' . $yes[0] . $yes[2]
                    . ') : ' . $no[1] . '(' . $no[0] . $no[2] . '))';
                $hasDimension = true;
                continue;
            }
            if ($term instanceof Expr\FuncCall && $this->rowCall($term, 'count', 1, 1)
                && ($source = $term->args[0]->value) instanceof Variable && $this->isPureCompositionValue($source, Type::ARRAY)
                && $this->context->getMaterializedExpression($source) === null
                && $this->getTypedArrayDefinition($source) === null) {
                $args[] = 'typephp_array_count_term(' . $this->parseIdentifier($source) . ')';
                continue;
            }
            if (count($terms) > 1 && $term instanceof Variable && is_string($term->name)
                && $this->context->getMaterializedExpression($term) === null
                && ($this->isPlainMixedLocal($term, $name = $this->escapeVarName($term->name))
                    || ($this->canOptimizeRowBuiltins() && $this->hasLocalVar($name)
                        && !$this->isSuperGlobal($term->name) && $this->getRawVarType($name) === Type::REF))) {
                $hasDimension = $hasDimension || $this->getRawVarType($name) === Type::REF;
                $args[] = 'typephp_integer_dim(' . $name . '.unwrap_ptr())';
                continue;
            }
            $hasDimension = true;
            if ($term instanceof Expr\FuncCall && $this->canOptimizeRowBuiltins()
                && ($count = $this->propertyCountTerm($term)) !== null) {
                $args[] = $count;
                continue;
            }
            if ($this->canOptimizeRowBuiltins() && ($projection = $this->projectedIntegerTerm($term)) !== null) {
                $args[] = $projection;
                continue;
            }
            if (count($terms) === 1 && ($input = $term instanceof Expr\BinaryOp\Coalesce ? $term->left : $term)
                instanceof Expr\ArrayDimFetch && $input->var instanceof Expr\StaticPropertyFetch
                && $input->dim instanceof Variable && ($this->isNativeIntegerValue($input->dim)
                    || $this->isPureCompositionValue($input->dim, Type::STR))
                && ($term === $input || ($term->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($term->right)))
                && ($site = $this->staticArraySite($input)) !== null) {
                $args[] = 'typephp_integer_dim(php::detail::probeDim(' . $site . '.unwrap_ptr(), '
                    . $this->parseIdentifier($input->dim) . ')' . ($term === $input ? '' :
                        ', {' . $this->parseIdentifier($term->right) . ', true}') . ')';
                continue;
            }
            if ($term instanceof Expr\BinaryOp\Coalesce && $term->right instanceof Expr\BinaryOp\Coalesce) {
                $chain = $this->integerCoalesceChain($term);
                if ($chain === null) {
                    return null;
                }
                $args[] = $chain;
                continue;
            }
            if (($lookup = $this->integerLookupTerm($term) ?? $this->rowBoundaryIntegerTerm($term)) !== null) {
                $args[] = $lookup;
                continue;
            }
            $probe = $this->integerDimensionTerm($term, count($terms) > 1);
            if ($probe === null) {
                return null;
            }
            [$lookup, $helper, $suffix] = $probe;
            $slot = $slots[$lookup] ??= $this->genTmpVarName();
            $args[] = $helper . '(' . $slot . $suffix . ')';
        }
        if (!$hasDimension) {
            return null;
        }
        // Share repeated probes only within this pure expression. A failed
        // probe reaches the ordinary expression with all operands untouched.
        $probe = $this->withIndentedBlock(function () use ($slots, $local, $args, $operation): string {
            $code = '';
            foreach ($slots as $lookup => $slot) {
                $code .= $this->getIndent() . 'const auto *' . $slot . ' = ' . $lookup . ';' . PHP_EOL;
            }
            if ($operation !== null) {
                // Preserve the inner operation's overflow boundary before +=.
                $code .= $this->getIndent() . 'return [](php::Int &total, TypePhpIntegerTerm a, TypePhpIntegerTerm b) {'
                    . ' php::Int result; return a.valid && b.valid && !php::detail::' . $operation
                    . '(a.value, b.value, &result) && typephp_accumulate_integers(total, {result, true});'
                    . ' }(' . $local . ', ' . implode(', ', $args) . ');' . PHP_EOL;
                return $code;
            }
            return $code . $this->getIndent() . 'return typephp_accumulate_integers(' . $local . ', '
                . implode(', ', $args) . ');' . PHP_EOL;
        });
        return $this->guardedAccumulation($expr, '[&]() {' . PHP_EOL . $probe . $this->getIndent() . '}()');
    }

    private function isCounterExpression(Expr $term): bool
    {
        return $term instanceof Expr\PreInc || $term instanceof Expr\PostInc
            || $term instanceof Expr\PreDec || $term instanceof Expr\PostDec;
    }

    private function guardedAccumulation(Expr\AssignOp\Plus $expr, string $probe): string
    {
        [$fallback, $before, $after] = $this->captureStmtLines(fn() => $this->parseAssignOp($expr, '+='));
        return 'if (!' . $probe . ') {' . PHP_EOL
            . $this->withIndentedBlock(fn() => $this->formatCapturedStmtLines($before)
                . $this->getIndent() . $fallback . ';' . PHP_EOL . $this->formatCapturedStmtLines($after))
            . $this->getIndent() . '}';
    }

    /**
     * Destructuring leaves mixed locals. Read them without conversions and
     * bail out before any write if the original PHP operation is needed.
     *
     * @param list<string> $args
     * @param list<string> $steps
     */
    private function localAccumulationTerm(
        Expr $value, array &$args, array &$steps, bool &$simpleSum, int $depth = 0,
    ): ?string {
        if ($this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        if ($depth < 3 && ($value instanceof Expr\BinaryOp\Plus || $value instanceof Expr\BinaryOp\Minus
            || $value instanceof Expr\BinaryOp\Mul)) {
            if (!$value instanceof Expr\BinaryOp\Plus) {
                $simpleSum = false;
            }
            $left = $this->localAccumulationTerm($value->left, $args, $steps, $simpleSum, $depth + 1);
            $right = $this->localAccumulationTerm($value->right, $args, $steps, $simpleSum, $depth + 1);
            return $left === null || $right === null ? null
                : $this->checkedIntegerTerm($value->getOperatorSigil(), $left, $right, $steps, 'false');
        }
        $length = $value instanceof Expr\FuncCall && $this->rowCall($value, 'strlen', 1, 1);
        if ($length) {
            $simpleSum = false;
            $value = $value->args[0]->value;
        }
        if (($local = $this->rowLocal($value)) === null) {
            return null;
        }
        $slot = 'v' . count($args);
        $args[] = $local . '.unwrap_ptr()';
        $steps[] = 'if (Z_TYPE_P(' . $slot . ') != ' . ($length ? 'IS_STRING' : 'IS_LONG') . ') return false; ';
        return $length ? 'static_cast<php::Int>(Z_STRLEN_P(' . $slot . '))' : 'Z_LVAL_P(' . $slot . ')';
    }

    private function adjustedProperty(Expr\AssignOp $expr): ?string
    {
        $field = $expr->var;
        if (!$field instanceof Expr\PropertyFetch || !$field->name instanceof Node\Identifier
            || !$expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false) || !$this->canOptimizeRowBuiltins()
            || $this->class || $this->noLiteralStrings
            || $this->context->getMaterializedExpression($field) !== null
            || $this->context->getMaterializedExpression($field->var) !== null) {
            return null;
        }
        if ($field->var instanceof Variable && is_string($field->var->name)
            && $this->hasLocalVar($object = $this->parseIdentifier($field->var))
            && in_array($this->getRawVarType($object), [Type::VAR, Type::REF], true)
            && ($cache = $this->localLoopCallCache('php::IntegerPropertyCache')) !== null) {
            $args = $object . ', ' . $this->getLiteralString($field->name->name);
        } elseif (($site = $this->indexedObjectField($field)) !== null) {
            [$cache, $arguments] = $site;
            $args = (string) $arguments;
        } else {
            return null;
        }
        $prefix = '';
        $lookup = false;
        if ($this->isPureNativeIntegerExpression($expr->expr)) {
            $amount = $this->parseExpr($expr->expr);
        } elseif (($term = $this->checkedIntegerTree($expr->expr, 0, $lookup)) !== null && $lookup) {
            $slot = $this->genTmpVarName();
            $prefix = 'const auto ' . $slot . ' = ' . $term . '; !' . $slot . '.valid || ';
            $amount = $slot . '.value';
        } else {
            return null;
        }
        $subtract = $expr instanceof Expr\AssignOp\Minus;
        [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseAssignOp($expr, $subtract ? '-=' : '+='));
        return 'if (' . $prefix . '!' . $cache . '.tryAdjust<' . $this->escapeBool($subtract) . '>(' . $args
            . ', ' . $amount . ')) { '
            . $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
    }

    protected function parseAssignOpPlus(Expr\AssignOp\Plus $expr): string
    {
        if (($term = $expr->getAttribute('storedIntegerProbe')) !== null) {
            return $this->guardedAccumulation($expr, 'typephp_accumulate_integers('
                . $this->parseIdentifier($expr->var) . ', ' . $term . ')');
        }
        if (($update = $this->adjustedProperty($expr)) !== null) {
            return $update;
        }
        if (($sum = $this->tryAccumulateDimensions($expr)) !== null) {
            return $sum;
        }
        if ($expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false) && $this->canOptimizeRowBuiltins()
            && $expr->var instanceof Variable && is_string($expr->var->name)
            && !$expr->expr instanceof Expr\ArrayDimFetch) {
            $type = $this->getNativeScalarOperandType($expr->var, $target = $this->parseIdentifier($expr->var));
            if ($type === Type::INT && $expr->expr instanceof Expr\PropertyFetch
                && ($site = $this->indexedObjectField($expr->expr)) !== null) {
                return $this->guardedAccumulation($expr, 'typephp_accumulate_integers(' . $target
                    . ', typephp_integer_dim(' . $site[0] . '.columnInteger(' . $site[1] . ')))');
            }
            if ($type === Type::INT && ($probe = $this->guardedIndexedIntegerCall($expr->expr, $target)) !== null) {
                return $this->guardedAccumulation($expr, $probe);
            }
            if ($type === Type::INT && $expr->expr instanceof Expr\Assign
                && $expr->expr->var instanceof Expr\PropertyFetch && $expr->expr->expr instanceof Expr\BinaryOp\Coalesce
                && $this->context->getMaterializedExpression($expr->expr) === null
                && $this->context->getMaterializedExpression($expr->expr->expr) === null
                && $this->isPureNativeIntegerExpression($expr->expr->expr->right)
                && ($site = $this->nullableIntegerSite($expr->expr->var)) !== null
                && $site === $this->integerCoalesceSite($expr->expr->expr->left)) {
                return $this->guardedAccumulation($expr, 'typephp_try_fill_integer(' . $target . ', ' . $site . ', '
                    . '[&]() -> php::Int { return ' . $this->parseExpr($expr->expr->expr->right) . '; })');
            }
            if ($type === Type::INT && $expr->expr instanceof Expr\Ternary
                && ($selected = $this->selectedLocalOffset($expr->expr, integerTerm: true)) !== null) {
                return $this->guardedAccumulation($expr, 'typephp_accumulate_integers(' . $target . ', ' . $selected . ')');
            }
            if ($type === Type::INT && $expr->expr instanceof Expr\BinaryOp) {
                $args = $steps = [];
                $simpleSum = true;
                $term = $this->localAccumulationTerm($expr->expr, $args, $steps, $simpleSum);
                // Plain sums already use typephp_try_int_sum.
                if ($term !== null && !$simpleSum) {
                    $params = array_map(static fn(int $i): string => 'const zval *v' . $i, array_keys($args));
                    return $this->guardedAccumulation($expr, '[](php::Int &total, ' . implode(', ', $params)
                        . ') { ' . implode('', $steps) . 'return typephp_accumulate_integers(total, {'
                        . $term . ', true}); }(' . $target . ', ' . implode(', ', $args) . ')');
                }
            }
            if ($type === Type::FLOAT && ($plan = $this->floatFieldPlan($expr->expr, 'false')) !== null) {
                [$input, $reads, $term] = $plan;
                return $this->guardedAccumulation($expr, '[](const php::Var &row, php::Float &total) { '
                    . $reads . 'total += ' . $term . '; return true; }(' . $input . ', ' . $target . ')');
            }
            if ($type === Type::INT && ($expr->expr instanceof Expr\BinaryOp || $expr->expr instanceof Expr\UnaryMinus
                    || $expr->expr instanceof Expr\Ternary
                    || ($expr->expr instanceof Expr\Match_ && $this->detectTypeOfExpr($expr->expr) === Type::VAR))
                && ($plan = $this->integerFieldPlan($expr->expr, 'false')) !== null) {
                [$input, $reads, $term] = $plan;
                // The fallback already has the original operands. Do not probe
                // the same operation again when compiling the ordinary +=.
                $ordinary = clone $expr;
                $ordinary->expr = clone $expr->expr;
                $ordinary->expr->setAttribute('rowBuiltinFallback', true);
                return $this->guardedAccumulation($ordinary, '[](const php::Var &row, php::Int &total) { '
                    . $reads . 'return typephp_accumulate_integers(total, {' . $term . ', true}); }('
                    . $input . ', ' . $target . ')');
            }
        }
        return $this->parseAssignOp($expr, '+=');
    }

    protected function parseAssignOpMinus(Expr\AssignOp\Minus $expr): string
    {
        return $this->adjustedProperty($expr) ?? $this->parseAssignOp($expr, '-=');
    }

    protected function parseAssignOpMod(Expr\AssignOp\Mod $expr): string
    {
        return $this->parseAssignOp($expr, '%=');
    }

    protected function parseAssignOpMul(Expr\AssignOp\Mul $expr): string
    {
        return $this->parseAssignOp($expr, '*=');
    }

    protected function parseAssignOpDiv(Expr\AssignOp\Div $expr): string
    {
        return $this->parseAssignOp($expr, '/=');
    }

    protected function parseAssignOpBitwiseAnd(Expr\AssignOp\BitwiseAnd $expr): string
    {
        return $this->parseAssignOp($expr, '&=');
    }

    protected function parseAssignOpBitwiseOr(Expr\AssignOp\BitwiseOr $expr): string
    {
        return $this->parseAssignOp($expr, '|=');
    }

    protected function parseAssignOpPow(Expr\AssignOp\Pow $expr): string
    {
        return $this->parseAssignOp($expr, '**=');
    }

    protected function parseArrayDimStore($array, $dim, $var): string
    {
        $id = $this->parseWritableIdentifier($array);

        return $this->emitArrayDimStore($id, $dim, $var, $this->detectTypeOfExpr($array));
    }

    /**
     * PHP array writes must retain the bucket lvalue (including references),
     * whereas ArrayAccess writes must invoke write_dimension via offsetSet().
     * The caller supplies a stable container evaluated once from its AST.
     */
    private function emitArrayDimStore(string $container, ?string $key, string $value, string $type): string
    {
        $offsetSet = $container . '.offsetSet(' . ($key ?? self::VALUE_NULL) . ', ' . $value . ')';
        if ($type === Type::OBJECT || $type === Type::STR) {
            return $offsetSet;
        }
        $arrayWrite = $key === null
            ? $container . '.append(' . $value . ')'
            : 'static_cast<void>(' . $container . '.item(' . $key . ', true) = ' . $value . ')';
        if ($type === Type::ARRAY) {
            return $arrayWrite;
        }
        return '(' . $container . '.isArray() ? ' . $arrayWrite . ' : ' . $offsetSet . ')';
    }

    /**
     * Probe both integer terms without running PHP. A failed probe or
     * overflow leaves the entire RHS available for ordinary evaluation.
     * @return array{string, string, string}|null
     */
    private function arrayTotalProbe(Expr $expr): ?array
    {
        if (!($expr instanceof Expr\BinaryOp\Plus || $expr instanceof Expr\BinaryOp\Minus)
            || !$this->canOptimizeRowBuiltins() || $this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        $reverse = $expr->right instanceof Expr\BinaryOp\Coalesce;
        $read = $reverse ? $expr->right : $expr->left;
        $step = $reverse ? $expr->left : $expr->right;
        if (!$read instanceof Expr\BinaryOp\Coalesce || !$read->right instanceof Node\Scalar\Int_
            || ($bucket = $this->integerLookupTerm($read)) === null) {
            return null;
        }
        if ($this->isNativeIntegerValue($step)) {
            $operand = 'TypePhpIntegerTerm{' . $this->parseIdentifier($step) . ', true}';
        } elseif ($step instanceof Expr\ArrayDimFetch && ($field = $this->integerDimensionTerm($step, true)) !== null) {
            $operand = 'typephp_integer_dim(' . $field[0] . ')';
        } else {
            return null;
        }
        $operation = $expr instanceof Expr\BinaryOp\Plus ? 'intAddOverflow' : 'intSubOverflow';
        return $reverse ? [$operation, $operand, $bucket] : [$operation, $bucket, $operand];
    }

    /** @return array{string, list<string>, list<string>} */
    private function captureArrayOperand(Expr $expr, bool $consume): array
    {
        if ($consume && $this->isNestedFieldRead($expr)) {
            return [$this->copyNestedField($expr), [], []];
        }
        if ($consume && ($args = $this->propertyProbeArguments($expr)) !== null) {
            return ['typephp_copy_property(' . $args . ')', [], []];
        }
        if ($consume && $expr instanceof Expr\ArrayDimFetch
            && ($operands = $this->mixedStringOffsetOperands($expr)) !== null) {
            return ['typephp_detail::copyOffsetOperand(' . implode(', ', $operands) . ')', [], []];
        }
        if ($consume && $expr instanceof Expr\ArrayDimFetch
            && ($args = $this->dimensionReadArguments($expr)) !== null) {
            if ($this->context->inContinuableLoop && !$this->noLiteralStrings && $this->isExactStringKey($expr->dim)) {
                $args = $this->parseIdentifier($expr->var) . ', '
                    . $this->literalStringPointer($this->parseIdentifier($expr->dim));
            }
            return ['typephp_detail::copyOffsetOperand(' . $args . ')', [], []];
        }
        if ($consume && $expr instanceof Node\Scalar\String_ && !$this->noLiteralStrings
            && $this->context->getMaterializedExpression($expr) === null) {
            return ['php::copyValue(' . $this->literalStringPointer($this->parseIdentifier($expr)) . ')', [], []];
        }
        [$value, $before, $after] = $this->parseExprWithCapturedStmts($expr);
        return ['php::copyValue(' . $value . ')', $before, $after];
    }

    /**
     * Keep receiver, key and RHS evaluation inside the expression. Objects
     * use distinct get/set operations; arrays keep their original writable
     * storage so copying a container cannot detach a write or break references.
     * @param array{string, string, string}|null $total Checked operation and its two integer probes
     */
    private function parseArrayDimAssignment(
        Expr\ArrayDimFetch $target,
        Expr $right,
        ?string $operator = null,
        bool $consume = false,
        ?array $total = null,
    ): string {
        if ($operator !== null && $target->dim === null) {
            $this->fatalError($target, 'Cannot use [] for reading');
        }
        if ($target->dim !== null) {
            $this->assertNotNativeObjectArrayKey($target->dim);
        }
        $type = $this->detectTypeOfExpr($target->var);
        $nested = null;
        // Treat the final [] as an operation on the captured two-key path.
        // The literal inner offset is captured before the RHS, just as for a store.
        $appendNested = $consume && $target->dim === null && $target->var instanceof Expr\ArrayDimFetch
            && $target->var->var instanceof Expr\ArrayDimFetch;
        $path = $appendNested ? $target->var : $target;
        [$container, $containerBefore, $containerAfter, $containerResolve] =
            $this->parseArrayDimWriteContainer($path->var, $consume, $nested);
        if ($path->dim === null) {
            $key = self::VALUE_NULL;
            $keyBefore = $keyAfter = [];
        } else {
            [$key, $keyBefore, $keyAfter] = $this->captureArrayOperand($path->dim, $consume);
        }
        [$value, $rightBefore, $rightAfter] = $this->captureArrayOperand($right, $consume);
        if ($total !== null) {
            [$operation, $a, $b] = $total;
            $result = $this->genTmpVarName();
            $value = '[](TypePhpIntegerTerm a, TypePhpIntegerTerm b, auto fallback) -> php::Var { '
                . 'php::Int sum; if (a.valid && b.valid && !php::detail::' . $operation
                . '(a.value, b.value, &sum)) return php::copyValue(sum); return fallback(); }('
                . $a . ', ' . $b . ', [&]() { ' . $this->formatCapturedStmtLines($rightBefore)
                . 'php::Var ' . $result . '{' . $value . '}; ' . $this->formatCapturedStmtLines($rightAfter)
                . 'return ' . $result . '; })';
            $rightBefore = $rightAfter = [];
        }
        $this->assertExprCanBeUsedAsValue($right, 'array value');
        $stableContainer = $this->genTmpVarName();
        $stableKey = $this->genTmpVarName();
        $stableValue = $this->genTmpVarName();

        $code = ($consume ? '[&]() {' : '[&]() -> php::Var {') . PHP_EOL;
        $code .= $this->formatCapturedStmtLines($containerBefore);
        $storage = $consume ? 'php::detail::ValueCapture ' : 'php::Var ';
        $keyCapture = $this->formatCapturedStmtLines($keyBefore)
            . $this->getIndent() . $storage . $stableKey . '{' . $key . '};' . PHP_EOL
            . $this->formatCapturedStmtLines($keyAfter);
        $lateKey = $path->dim instanceof Variable && is_string($path->dim->name);
        if (!$lateKey && $path->dim !== null) {
            $code .= $keyCapture;
        }
        $code .= $this->formatCapturedStmtLines($rightBefore);
        // A prvalue item()/attrRef() can construct an indirect Variant directly
        // through C++ copy elision. Mutating the temporary must not write into
        // the RHS slot; callbacks resolving the LHS must not invalidate it either.
        $code .= $this->getIndent() . $storage . $stableValue . '{' . $value . '};' . PHP_EOL;
        $code .= $this->formatCapturedStmtLines($rightAfter);
        // Computed keys/receivers already own their results. Borrow slots
        // afterwards: the RHS may unset them, rehash their parent or throw.
        $code .= $this->formatCapturedStmtLines($containerResolve);
        if ($consume && $target->dim === null && !$appendNested && $nested !== null
            && $this->isRowFieldKey($target->var->dim)) {
            [$base, $index] = $nested;
            $code .= $this->getIndent() . "typephp_append_nested_dim({$base}, {$index}.get(), {$stableValue}.value);" . PHP_EOL;
            return $code . $this->formatCapturedStmtLines($containerAfter) . $this->getIndent() . '}()';
        }
        if ($appendNested) {
            [$base, $index] = $nested;
            $code .= $this->getIndent() . "typephp_append_nested_dim({$base}, {$index}.get(), "
                . "{$stableKey}.get(), {$stableValue}.value);" . PHP_EOL;
            return $code . $this->formatCapturedStmtLines($containerAfter) . $this->getIndent() . '}()';
        }
        if ($nested !== null && ($operator === '+' || $operator === '-') && $this->isRowFieldKey($target->dim)) {
            [$base, $index] = $nested;
            $operation = $operator === '+' ? 'intAddOverflow' : 'intSubOverflow';
            $code .= $this->getIndent() . 'if (typephp_try_update_nested<php::detail::' . $operation . '>('
                . $base . ', ' . $index . '.get(), ' . $stableKey . '.get(), ' . $stableValue . '.get())) return;' . PHP_EOL;
        }
        if ($consume && $operator === null && $nested !== null && $target->dim
            && ($target->var->dim instanceof Node\Scalar\Int_ || $this->isExactStringKey($target->var->dim))
            && ($target->dim instanceof Node\Scalar\Int_ || $this->isExactStringKey($target->dim))) {
            [$base, $index] = $nested;
            $code .= $this->getIndent() . "typephp_store_nested_index({$base}, {$index}.get(), "
                . "{$stableKey}.get(), {$stableValue}.value);" . PHP_EOL;
            return $code . $this->formatCapturedStmtLines($containerAfter) . $this->getIndent() . '}()';
        }
        if ($consume && $operator === null && $nested !== null && $this->isStableLocalIndex($path->dim)
            && ($this->isRowFieldKey($path->var->dim) || $this->isNativeIntegerValue($path->var->dim))
            && $this->isPureNativeIntegerExpression($right) && !$containerAfter && !$keyBefore && !$keyAfter) {
            [$base, $index] = $nested;
            $code .= $this->getIndent() . 'if (typephp_try_store_nested(' . $base . '.ptr(), ' . $index . '.get(), '
                . $this->parseIdentifier($path->dim) . ', ' . $stableValue . '.get())) return;' . PHP_EOL;
        }
        $code .= $this->getIndent() . 'auto&& ' . $stableContainer . ' = ' . $container . ';' . PHP_EOL;
        if ($lateKey) {
            // Zend reads a CV operand at ASSIGN_DIM, after FETCH_DIM_W has
            // resolved the parent. A computed key already owns a temp value.
            $code .= $keyCapture;
        }

        if ($consume && ($operator === '+' || $operator === '-')) {
            // Both operands are owned now. Reuse the normal counter update
            // for an integer step, including its COW, reference and overflow paths.
            $stableKey .= '.value';
            $stableValue .= '.value';
            $update = $operator === '+' ? 'Add' : 'Subtract';
            $arrayGuard = $target->var instanceof Expr\ArrayDimFetch ? $stableContainer . '.isArray() && ' : '';
            $code .= $this->getIndent() . 'if (' . $arrayGuard . $stableValue . '.isInt() && ('
                . $stableKey . '.isString() || ' . $stableKey . '.isInt())) { '
                . 'return typephp_update_dim<php::DimUpdate::' . $update . '>(' . $stableContainer . ', '
                . $stableKey . ', Z_LVAL_P(' . $stableValue . '.unwrap_ptr())); }' . PHP_EOL;
        } elseif ($consume) {
            // Keep computed-key and late variable captures at the same points
            // as value-producing writes. The final store owns the RHS.
            if ($target->dim === null) {
                $store = 'typephp_append_dim(' . $stableContainer;
            } else {
                $helper = $operator === '.' ? 'typephp_concat_dim' : 'typephp_store_dim';
                if ($this->isExactStringKey($target->dim)) {
                    $helper .= '<true>';
                }
                $store = $helper . '(' . $stableContainer . ', ' . $stableKey . '.get()';
            }
            return $code . $this->getIndent() . $store . ', ' . $stableValue . '.value);' . PHP_EOL
                . $this->formatCapturedStmtLines($containerAfter) . $this->getIndent() . '}()';
        }
        if ($operator !== null) {
            // Like Zend ASSIGN_DIM_OP, evaluate the RHS before offsetGet(),
            // then perform the operation and call offsetSet() exactly once.
            $currentValue = $this->genTmpVarName();
            $read = $type === Type::OBJECT
                ? $stableContainer . '.offsetGet(' . $stableKey . ')'
                : '(' . $stableContainer . '.isObject() ? ' . $stableContainer . '.offsetGet(' . $stableKey . ')'
                    . ' : ' . $stableContainer . '.item(' . $stableKey . ', false))';
            $code .= $this->getIndent() . 'php::Var ' . $currentValue . ' = ' . $read . ';' . PHP_EOL;
            $operation = $operator === '.'
                ? 'php::concat(' . $currentValue . ', ' . $stableValue . ')'
                : $this->emitDynamicBinaryOp($currentValue, $stableValue, $operator);
            $code .= $this->getIndent() . $stableValue . ' = ' . $operation . ';' . PHP_EOL;
        }
        $code .= $this->getIndent() . $this->emitArrayDimStore(
            $stableContainer,
            $target->dim === null ? null : $stableKey,
            $stableValue,
            $type,
        ) . ';' . PHP_EOL;
        $code .= $this->formatCapturedStmtLines($containerAfter);
        if (!$consume) {
            $code .= $this->getIndent() . 'return ' . $stableValue . ';' . PHP_EOL;
        }
        return $code . $this->getIndent() . '}()';
    }

    /**
     * Capture computed receiver/key values before the RHS, then resolve slots
     * from the base outwards, reading CV operands at their original fetch.
     * No borrowed bucket may span a call which can remove it. Retain temporary
     * property receivers throughout the write.
     *
     * @param array{string, string}|null $nested Resolved base and captured first key of a nested index write.
     * @return array{string, list<string>, list<string>, list<string>}
     */
    private function parseArrayDimWriteContainer(Expr $receiver, bool $direct = false, ?array &$nested = null): array
    {
        if ($receiver instanceof Expr\ArrayDimFetch) {
            if ($this->isStdContainerExpr($receiver)
                || $this->isNativeObjectClass($this->detectClassOfExpr($receiver->var))
                || $this->getTypedArrayAccessDefinition($receiver) !== null
                || $this->getTypedArrayPropertyReadDefinition($receiver) !== null) {
                // These backends have their own checked/value fetches; do not
                // turn them into an unchecked PHP array item() lookup.
                [$value, $before, $after] = $this->parseExprWithCapturedStmts($receiver);
                $stable = $this->genTmpVarName();
                $before[] = 'auto&& ' . $stable . ' = ' . $value . ';';
                return [$stable, $before, $after, []];
            }
            if ($this->isVarExpr($receiver->var) && $receiver->var->name === 'GLOBALS') {
                $before = $after = [];
                if ($receiver->dim !== null && $this->getStaticGlobalsSlot($receiver) === null
                    && !($receiver->dim instanceof Variable && is_string($receiver->dim->name))) {
                    [$key, $before, $after] = $this->parseExprWithCapturedStmts($receiver->dim);
                    $stableKey = $this->addTmpVar($this->detectTypeOfExpr($receiver->dim));
                    $before[] = $stableKey . ' = ' . $key . ';';
                    foreach ($after as $line) {
                        $before[] = $line;
                    }
                    $after = $this->arrayWriteTemporaryCleanup($stableKey);
                    $receiver = clone $receiver;
                    $receiver->dim = new Variable($stableKey);
                }
                [$container, $globalBefore, $globalAfter] = $this->parseExprWithCapturedStmts($receiver, writable: true);
                foreach ($globalBefore as $line) {
                    $before[] = $line;
                }
                foreach ($globalAfter as $line) {
                    $after[] = $line;
                }
                return [$container, $before, $after, []];
            }
            [$base, $before, $after, $resolve] = $this->parseArrayDimWriteContainer($receiver->var, $direct);
            $container = $this->genTmpVarName();
            $resolve[] = 'auto&& ' . $container . ' = ' . $base . ';';
            if ($receiver->dim === null) {
                // FETCH_DIM_W can yield an object by value: its own offsetSet()
                // can mutate it without replacing the outer ArrayAccess slot.
                // A replacement-slot API would reject this valid PHP case.
                return [$container . '.fetchAppendForWrite()', $before, $after, $resolve];
            }
            $this->assertNotNativeObjectArrayKey($receiver->dim);
            [$key, $keyBefore, $keyAfter] = $this->captureArrayOperand($receiver->dim, $direct);
            $lateKey = $receiver->dim instanceof Variable && is_string($receiver->dim->name);
            foreach ($keyBefore as $line) {
                if ($lateKey) {
                    $resolve[] = $line;
                } else {
                    $before[] = $line;
                }
            }
            $stableKey = $this->genTmpVarName();
            $capture = ($direct ? 'php::detail::ValueCapture ' : 'php::Var ') . $stableKey . '{' . $key . '};';
            if ($lateKey) {
                $resolve[] = $capture;
            } else {
                $before[] = $capture;
            }
            foreach ($keyAfter as $line) {
                if ($lateKey) {
                    $resolve[] = $line;
                } else {
                    $before[] = $line;
                }
            }
            if ($direct) {
                $nested = [$container, $stableKey];
            }
            $slot = $direct ? 'typephp_writable_dim(' . $container . ', ' . $stableKey . '.get())'
                : $container . '.item(' . $stableKey . ', true)';
            return [$slot, $before, $after, $resolve];
        }
        if ($receiver instanceof Expr\PropertyFetch) {
            if ($this->isStackArrayProperty($receiver)) {
                // The slot has a stable address. Never publish a stack pointer
                // into an object temporary registered with the native GC.
                [$container, $before, $after] = $this->parseExprWithCapturedStmts($receiver, writable: true);
                return [$container, [], $after, $before];
            }
            // $this is held by the current call frame. Keep its original AST
            // identity, which also selects a trait's active property scope.
            if ($receiver->var instanceof Variable && $receiver->var->name === 'this') {
                [$receiver, $before, $after] = $this->captureArrayWriteMemberName($receiver);
                [$container, $propertyBefore, $propertyAfter] = $this->parseExprWithCapturedStmts($receiver, writable: true);
                foreach ($propertyBefore as $line) {
                    $before[] = $line;
                }
                foreach ($propertyAfter as $line) {
                    $after[] = $line;
                }
                return [$container, $before, $after, []];
            }
            [$object, $before, $after, $resolve] = $this->parseArrayDimWriteContainer($receiver->var);
            $class = $this->detectClassOfExpr($receiver->var);
            $stableObject = $this->addObjectTmpVar($class);
            if (!$this->isNativeObjectClass($class)) {
                $object = 'php::toObject(' . $object . ')';
            }
            $resolve[] = $stableObject . ' = ' . $object . ';';
            $property = clone $receiver;
            $property->var = new Variable($stableObject, $receiver->var->getAttributes());
            [$property, $nameBefore, $nameAfter] = $this->captureArrayWriteMemberName($property);
            foreach ($nameBefore as $line) {
                $before[] = $line;
            }
            [$container, $propertyBefore, $propertyAfter] = $this->parseExprWithCapturedStmts($property, writable: true);
            foreach ($propertyBefore as $line) {
                $before[] = $line;
            }
            foreach ($nameAfter as $line) {
                $propertyAfter[] = $line;
            }
            foreach ($after as $line) {
                $propertyAfter[] = $line;
            }
            $propertyAfter[] = $this->getTemporaryCleanup($stableObject);
            return [$container, $before, $propertyAfter, $resolve];
        }
        if ($receiver instanceof Expr\StaticPropertyFetch) {
            return $this->parseStaticArrayWriteContainer($receiver);
        }
        [$container, $before, $after] = $this->parseExprWithCapturedStmts($receiver, writable: true);
        if (!$receiver instanceof Variable) {
            // Function/method receivers return a value, unlike a variable's
            // writable slot. Evaluate that value at its original position.
            $stable = $this->genTmpVarName();
            $before[] = 'auto&& ' . $stable . ' = ' . $container . ';';
            $container = $stable;
        }
        return [$container, $before, $after, []];
    }

    /** @return array{Expr\PropertyFetch, list<string>, list<string>} */
    private function captureArrayWriteMemberName(Expr\PropertyFetch $property): array
    {
        if ($property->name instanceof Node\Identifier
            || ($property->name instanceof Variable && is_string($property->name->name))) {
            return [$property, [], []];
        }
        [$name, $before, $after] = $this->parseExprWithCapturedStmts($property->name);
        $stableName = $this->addTmpVar($this->detectTypeOfExpr($property->name));
        $before[] = $stableName . ' = ' . $name . ';';
        foreach ($after as $line) {
            $before[] = $line;
        }
        $property = clone $property;
        $property->name = new Variable($stableName);
        return [$property, $before, $this->arrayWriteTemporaryCleanup($stableName)];
    }

    /** @return list<string> */
    private function arrayWriteTemporaryCleanup(string $temporary): array
    {
        [, , $after] = $this->captureStmtLines(function () use ($temporary): void {
            $this->scheduleTemporaryCleanup($temporary);
        });
        return $after;
    }

    protected function parseAssignOpShiftLeft(Expr\AssignOp\ShiftLeft $node): string
    {
        return $this->parseAssignOp($node, '<<=');
    }

    protected function parseAssignOpShiftRight(Expr\AssignOp\ShiftRight $node): string
    {
        return $this->parseAssignOp($node, '>>=');
    }

    protected function parseAssignOpBitwiseXor(Expr\AssignOp\BitwiseXor $node): string
    {
        return $this->parseAssignOp($node, '^=');
    }

    protected function parseAssignRef(Expr\AssignRef $expr): string
    {
        $this->assertImmutableMutationTarget($expr->var);
        $this->assertImmutableMutationTarget($expr->expr);
        if ($expr->var instanceof Expr\ArrayDimFetch || $expr->expr instanceof Expr\ArrayDimFetch) {
            $this->assertTypedArrayReferenceForbidden($expr->var);
            $this->assertTypedArrayReferenceForbidden($expr->expr);
        }
        if ($this->isVarExpr($expr->var) && $this->isVarExpr($expr->expr)) {
            $definition = $this->getTypedArrayDefinition($expr->expr);
            if ($definition !== null) {
                $left = $this->parseWritableIdentifier($expr->var);
                $right = $this->parseIdentifier($expr->expr);
                if ($this->hasVar($left) || $this->context->scopeLevel !== 1
                    || isset($this->context->varTypeDegradations[$left])) {
                    $this->fatalError($expr, 'Typed array aliases require a new top-level local');
                }
                $this->addTypedRefLocal($left, $right, Type::ARRAY_REF);
                $this->context->registerTypedArrayContract($left, $definition);
                return $expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false) ? '' : $left;
            }
            if ($this->getTypedArrayDefinition($expr->var) !== null) {
                $this->fatalError($expr, 'Cannot rebind a typed array to untyped storage');
            }
        }
        $this->assertTypedArrayReferenceForbidden($expr->var);
        $this->assertTypedArrayReferenceForbidden($expr->expr);
        $this->assertNativeArrayAccessReferenceForbidden($expr->var);
        $this->assertNativeArrayAccessReferenceForbidden($expr->expr);
        $this->assertNotNullsafeWriteContext($expr->var);
        $this->assertNativePropertyHookDirectWriteTarget($expr->var);
        $this->assertNativePropertyHookDirectWriteTarget($expr->expr);
        if ($expr->expr instanceof Expr\NullsafePropertyFetch) {
            $this->fatalError($expr->expr, 'Cannot take reference of a nullsafe chain');
        }

        $this->assertNativeObjectReferenceForbidden($expr->var, $expr);
        $this->assertNativeObjectReferenceForbidden($expr->expr, $expr);
        foreach ([$expr->var, $expr->expr] as $referenceOperand) {
            if ($this->isVarExpr($referenceOperand)) {
                $this->assertStdContainerDoesNotEscapeNativeObjects(
                    $referenceOperand,
                    $this->parseIdentifier($referenceOperand),
                );
            }
        }

        // A reference would outlive the constructor-only write window and
        // make later mutations invisible to the compiler. It is therefore
        // forbidden on either side even inside the declaring constructor.
        $this->assertReadonlyPropertyReferenceForbidden($expr->var, $expr, true);
        $this->assertReadonlyPropertyReferenceForbidden($expr->expr, $expr, false);

        if ($this->isVarExpr($expr->var)) {
            $existingLeft = $this->parseWritableIdentifier($expr->var);
            if ($this->hasLocalVar($existingLeft)) {
                $existingType = $this->getRawVarType($existingLeft);
                if (Type::isTypedRefType($existingType)
                    || Type::getReferenceType($existingType) !== null
                ) {
                    $this->fatalError(
                        $expr,
                        'Cannot rebind fixed or typed reference variable `$'
                            . $this->unescapeVarName($existingLeft) . '`',
                    );
                }
            }
        }

        // A new function-local alias of fixed native storage has a stable C++
        // binding and does not need a Zend reference. References are declared
        // at function scope, so only an unconditional top-level binding is
        // accepted. Value expressions continue to see the referenced base type.
        if ($this->isVarExpr($expr->var) && $this->isVarExpr($expr->expr)) {
            $leftName = $this->parseWritableIdentifier($expr->var);
            $rightName = $this->parseIdentifier($expr->expr);
            if (!$this->hasVar($leftName) && $this->hasLocalVar($rightName)) {
                $rightBindingType = $this->getRawVarType($rightName);
                $referenceType = Type::isTypedRefType($rightBindingType)
                    ? $rightBindingType
                    : Type::getReferenceType($rightBindingType);
                if ($referenceType !== null) {
                    if ($this->context->scopeLevel !== 1) {
                        $this->fatalError(
                            $expr,
                            'A typed reference local must be bound in the top-level scope of the function',
                        );
                    }
                    $this->addTypedRefLocal($leftName, $rightName, $referenceType);
                    return $expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false) ? '' : $leftName;
                }
            }
        }

        $propertyReferenceTarget = null;
        $nativeObjectProperty = $expr->var instanceof Expr\PropertyFetch
            && $this->getNativePropertyClassDef($expr->var)?->nativeObject === true;
        if ($expr->var instanceof Expr\PropertyFetch && !$nativeObjectProperty) {
            // A property reference assignment must go through Zend's property
            // metadata path. A plain Variant indirect slot cannot maintain
            // typed-property reference sources safely. Parse the complete LHS
            // before the RHS so PHP's source evaluation order is preserved.
            $object = $this->parseOrderedOperand($expr->var->var, false);
            $member = $this->isIdExpr($expr->var->name)
                ? $this->propertyNameToStr($expr->var->name, literal: true)
                : $this->parseOrderedOperand($expr->var->name, false, true);
            $scope = $this->usesTraitPropertyScope($object)
                ? 'php::FakeScopeGuard::current()'
                : ($this->class ? $this->getClassEntryPtr($this->getFullClassName()) : 'nullptr');
            $propertyReferenceTarget = [$object, $member, $scope];
            $left = '';
        } elseif ($expr->var instanceof Expr\ArrayDimFetch && !$this->isWasiTarget()) {
            $left = $this->parseNodeWithUpdateAttribute(
                $expr->var, 'aotReferenceSlot', true, fn() => $this->parseWritableIdentifier($expr->var),
            );
        } else {
            $left = $this->parseWritableIdentifier($expr->var);
        }
        // Keep this write-context form for every RHS kind. Re-parsing it as a
        // read later breaks append and missing-key targets such as
        // `$array[] =& $source`.

        if ($this->isVarExpr($expr->var)) {
            if (!$this->hasVar($left)) {
                $this->addLocalVar($left, Type::REF);
            } else {
                $type = $this->getVarType($left);
                if ($type !== Type::REF) {
                    $this->fatalError($expr, 'Cannot assign reference to variable of type ' . $type);
                }
            }
        }

        $tmpVar = $this->addTmpVar(Type::REF);
        $rightExpr = '';

        if ($this->isVarExpr($expr->expr)) {
            $rightExpr = $tmpVar . ' = ' . $this->convertToRef($expr->expr);
        } elseif ($expr->expr instanceof Expr\FuncCall && $this->isNameExpr($expr->expr->name)) {
            $name = $this->parseIdentifier($expr->expr->name);
            $function = $this->findNativeFunction($name);
            if ($function) {
                if (!$this->getFunction($function)->returnsByRef) {
                    $this->fatalError($expr, 'Cannot assign reference to a function that does not return by reference');
                }
            } else {
                $reflection = \TypePhp\Resolver\Reflection::getFunction(ltrim($this->getNamespacedFuncName($name), '\\'));
                if ($reflection === null || !$reflection->isInternal() || !$reflection->returnsReference()) {
                    $this->fatalError($expr, 'Cannot assign reference to a function that does not return by reference');
                }
            }
            $rightExpr = $tmpVar . ' = ' . $this->parseExpr($expr->expr);
        } elseif ($expr->expr instanceof Expr\FuncCall) {
            $rightExpr = $tmpVar . ' = php::toReferenceExact(' . $this->parseExpr($expr->expr) . ')';
        } elseif ($expr->expr instanceof Expr\MethodCall) {
            if (!$this->isNamedMethod($expr->expr->name) || !$this->isVarExpr($expr->expr->var)) {
                $rightExpr = $tmpVar . ' = php::toReferenceExact(' . $this->parseExpr($expr->expr) . ')';
            } else {
                $object = $this->parseIdentifier($expr->expr->var);
                $method = $this->parseIdentifier($expr->expr->name);
                $function = $this->findNativeMethod($expr->expr, $object, $method);
                if (!$function) {
                    $rightExpr = $tmpVar . ' = php::toReferenceExact(' . $this->parseExpr($expr->expr) . ')';
                } else {
                    if (!$this->getFunction($function)->returnsByRef) {
                        $this->fatalError($expr, 'Cannot assign reference to a method that does not return by reference');
                    }
                    $rightExpr = $tmpVar . ' = ' . $this->parseExpr($expr->expr);
                }
            }
        } elseif ($expr->expr instanceof Expr\StaticCall) {
            if (!$this->isNameExpr($expr->expr->class) || !$this->isIdExpr($expr->expr->name)) {
                $rightExpr = $tmpVar . ' = php::toReferenceExact(' . $this->parseExpr($expr->expr) . ')';
            } else {
                $class = $this->parseIdentifier($expr->expr->class);
                if ($class === 'self') {
                    $class = $this->getFullClassName();
                } elseif ($class === 'parent') {
                    if (!$this->classDef || !$this->classDef->extends) {
                        $this->fatalError($expr, 'Cannot use "parent" outside a class or class does not extend any class');
                    }
                    $class = $this->classDef->extends;
                } elseif ($class !== 'static') {
                    $class = $this->getNamespacedClassName($class);
                }
                $method = $this->parseIdentifier($expr->expr->name);
                $function = $class === 'static' ? false : $this->getNativeMethod($expr->expr, $class, $method);
                if (!$function) {
                    $rightExpr = $tmpVar . ' = php::toReferenceExact(' . $this->parseExpr($expr->expr) . ')';
                } else {
                    if (!$this->getFunction($function)->returnsByRef) {
                        $this->fatalError($expr, 'Cannot assign reference to a static method that does not return by reference');
                    }
                    $rightExpr = $tmpVar . ' = ' . $this->parseExpr($expr->expr);
                }
            }
        } elseif ($this->isPropertyFetch($expr->expr)) {
            $rightExpr = $tmpVar . ' = ' . $this->emitDynamicPropertyFetchRef($expr->expr, $expr);
            if ($expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false) && $expr->var instanceof Variable
                && $this->hasLocalVar($left) && $this->getRawVarType($left) === Type::REF
                && !$this->hasScopeGlobalVar($left) && !$this->hasStaticVar($left)
                && ($site = $this->arrayPropertySite($expr->expr)) !== null) {
                return 'if (!typephp_try_rebind_array(' . $left . ', ' . $tmpVar . ', ' . $site . ')) { '
                    . $rightExpr . '; ' . $left . ' = &' . $tmpVar . '; }';
            }
        } elseif ($this->isStaticPropertyFetch($expr->expr)) {
            $rightExpr = $tmpVar . ' = ' . $this->emitStaticPropertyFetchRef($expr->expr, $expr);
        } elseif ($this->isArrayDimFetch($expr->expr)) {
            $array = $this->parseWritableIdentifier($expr->expr->var);
            if ($expr->expr->dim == null) {
                $this->fatalError($expr, 'Cannot assign reference to array dim fetch without dim');
            }
            $rightExpr = $tmpVar . ' = ' . $array . '.itemRef(' . $this->parseIdentifier($expr->expr->dim) . ')';
        } else {
            $this->fatalError($expr, 'Cannot assign reference to ' . $this->parseIdentifier($expr->expr));
        }

        $this->addBeforeStmtLine($rightExpr . ';');
        if ($propertyReferenceTarget !== null) {
            [$object, $member, $scope] = $propertyReferenceTarget;
            return 'typephp_rebind_property_reference('
                . $object . ', ' . $member . ', ' . $tmpVar . ', ' . $scope . ')';
        }
        return $left . ' = &' . $tmpVar;
    }

    private function isStackArrayProperty(Expr\PropertyFetch $property): bool
    {
        if (!$property->var instanceof Variable || !is_string($property->var->name)
            || !$property->name instanceof Node\Identifier) {
            return false;
        }
        $promotion = $this->context->nativeStackPromotions[$this->escapeVarName($property->var->name)] ?? null;
        if (!$promotion || !$promotion['repeated']) {
            return false;
        }
        $field = $this->findNativeObjectProperty($promotion['class'], $property->name->toString());
        return $field && $field->type === Type::ARRAY && !$field->isStatic() && !$field->typedArray;
    }

    private function isReplayableStringWrite(Expr $value): bool
    {
        return $this->canOptimizeRowBuiltins() && !$this->noLiteralStrings
            && $this->context->getMaterializedExpression($value) === null
            && ($this->isSelectedStringKey($value) || ($value instanceof Expr\BinaryOp\Concat
                && $value->left instanceof Node\Scalar\String_ && $this->isPureNativeIntegerExpression($value->right)));
    }

    protected function parseAssignPropertyArrayDim(NodeAbstract $left, NodeAbstract $right, bool $resultUnused): string
    {
        $this->assertNativePropertyHookDirectWriteTarget($left);
        $propertyWriteTarget = $this->preparePropertyWriteTarget($left->var);
        if ($this->getNativePropertyDef($left->var)?->typedArray === null) {
            if ($resultUnused && $left instanceof Expr\ArrayDimFetch && $left->var instanceof Expr\PropertyFetch
                && $this->isRowFieldKey($left->dim) && $this->isReplayableStringWrite($right)
                && $this->context->getMaterializedExpression($left) === null
                && (($site = $this->arrayPropertySite($left->var)) !== null
                    || ($dynamic = $this->indexedObjectField($left->var)) !== null
                    || ($chain = $this->chainedPropertySite($left->var, Type::ARRAY)) !== null)) {
                $field = $site !== null ? 'php::detail::propertyArray<true>(' . $site . ')'
                    : ($dynamic !== null ? $dynamic[0] . '.writableArrayAt(' . $dynamic[1] . ')'
                        : 'php::detail::writableChildArray(' . $chain . ')');
                [$ordinary, $pre, $post] = $this->captureStmtLines(
                    fn() => $this->parseAssignPropertyArrayDim($left, $right, false),
                );
                $result = $this->addTmpVar('TypePhpIntegerTerm');
                $this->context->statements->integerStore = $left;
                $left->setAttribute('storedScalar', [$result, true]);
                return $result . ' = php::detail::tryStoreStringIndex(' . $field . ', {{php::copyValue('
                    . $this->parseIdentifier($left->dim) . ')}, {php::copyValue(' . $this->parseExpr($right)
                    . ')}}); if (!' . $result . '.valid) { '
                    . $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
            if ($resultUnused && $this->canOptimizeRowBuiltins() && $left instanceof Expr\ArrayDimFetch
                && $this->context->getMaterializedExpression($left) === null
                && ($left->dim instanceof Node\Scalar\String_ || $left->dim instanceof Node\Scalar\Int_
                    || $this->isStableLocalIndex($left->dim))
                && $this->isPureNativeIntegerExpression($right) && $left->var instanceof Expr\PropertyFetch
                && ($site = $this->integerPropertyArraySite($left->var) ?? $this->indexedObjectField($left->var)) !== null) {
                [$ordinary, $pre, $post] = $this->captureStmtLines(
                    fn() => $this->parseAssignPropertyArrayDim($left, $right, false),
                );
                $key = $this->parseIdentifier($left->dim);
                if ($left->dim instanceof Node\Scalar\String_) {
                    $key = $this->literalStringPointer($key);
                }
                $rhs = '{php::copyValue(' . $this->parseExpr($right) . ')}';
                $store = $left->dim instanceof Variable
                    ? $site[0] . '.tryStoreLateIndex(' . $site[1] . ', ' . $rhs . ', ' . $key . ')'
                    : $site[0] . '.tryStoreIndex(' . $site[1] . ', {{php::copyValue(' . $key . ')}, ' . $rhs . '})';
                $fallback = $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post);
                $this->context->statements->integerStore = $left;
                $left->setAttribute('indexedArrayStore', [$store, $fallback]);
                return 'if (!' . $store . ') { ' . $fallback . '}';
            }
            $lookup = false;
            if ($resultUnused && $left instanceof Expr\ArrayDimFetch && $left->var instanceof Expr\PropertyFetch
                && $this->canOptimizeRowBuiltins() && $this->isRowFieldKey($left->dim)
                && $this->context->getMaterializedExpression($left) === null
                && ($right instanceof Expr\BinaryOp\Coalesce || $right instanceof Expr\BinaryOp\Plus
                    || $right instanceof Expr\BinaryOp\Minus || $right instanceof Expr\BinaryOp\Mul)
                && ($amount = $this->checkedIntegerTree($right, 0, $lookup)) !== null && $lookup
                && (($chain = $this->chainedPropertySite($left->var, Type::ARRAY)) !== null
                    || ($site = $this->arrayPropertySite($left->var)) !== null
                    || ($indexed = $this->indexedObjectField($left->var)) !== null)) {
                $field = $chain !== null ? 'php::detail::writableChildArray(' . $chain . ')'
                    : ($site !== null ? 'php::detail::propertyArray<true>(' . $site . ')'
                        : $indexed[0] . '.exclusiveArrayAt(' . $indexed[1] . ')');
                [$ordinary, $pre, $post] = $this->captureStmtLines(
                    fn() => $this->parseAssignPropertyArrayDim($left, $right, false),
                );
                $slot = $this->addTmpVar('TypePhpIntegerTerm');
                $this->context->statements->integerStore = $left;
                $left->setAttribute('storedScalar', [$slot, false]);
                return $slot . ' = ' . $amount . '; if (!' . $slot
                    . '.valid || !typephp_try_store_scalar_index(' . $field . ', php::copyValue('
                    . $this->parseIdentifier($left->dim) . '), php::copyValue(' . $slot . '.value)).valid) { '
                    . $slot . '.valid = false; '
                    . $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
            if ($resultUnused && $left instanceof Expr\ArrayDimFetch && $this->isStableLocalIndex($left->dim)
                && $this->context->getMaterializedExpression($left) === null
                && ($right instanceof Expr\BinaryOp\Plus || $right instanceof Expr\BinaryOp\Minus)
                && $right->left instanceof Expr\BinaryOp\Coalesce
                && ($read = $right->left->left) instanceof Expr\ArrayDimFetch && $read->var instanceof Expr\PropertyFetch
                && $read->dim instanceof Variable && $read->dim->name === $left->dim->name
                && $this->context->getMaterializedExpression($right) === null
                && $this->context->getMaterializedExpression($right->left) === null
                && $this->context->getMaterializedExpression($read) === null && $this->isStableLocalIndex($read->dim)
                && $this->isNativeIntegerValue($right->left->right) && $this->isPureNativeIntegerExpression($right->right)
                && ($chain = $this->chainedPropertySite($left->var, Type::ARRAY)) !== null
                && $chain === $this->chainedPropertySite($read->var, Type::ARRAY)) {
                [$ordinary, $pre, $post] = $this->captureStmtLines(
                    fn() => $this->parseAssignPropertyArrayDim($left, $right, false),
                );
                return 'if (!php::detail::tryUpdateChildIndex<' . $this->escapeBool($right instanceof Expr\BinaryOp\Minus)
                    . '>(' . $chain . ', ' . $this->parseIdentifier($left->dim) . ', '
                    . $this->parseIdentifier($right->left->right) . ', ' . $this->parseExpr($right->right) . ')) { '
                    . $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
            if ($resultUnused && $left instanceof Expr\ArrayDimFetch
                && ($this->isStableLocalIndex($left->dim)
                    || ($left->dim instanceof Node\Scalar\String_ && !$this->noLiteralStrings)
                    || ($left->dim instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($left->dim)))
                && $this->context->getMaterializedExpression($left) === null
                && $this->context->getMaterializedExpression($left->dim) === null
                && ($this->isNativeIntegerValue($right) || $this->isComputedNativeInteger($right))
                && ($chain = $this->chainedPropertySite($left->var, Type::ARRAY)) !== null) {
                [$ordinary, $pre, $post] = $this->captureStmtLines(
                    fn() => $this->parseAssignPropertyArrayDim($left, $right, false),
                );
                $key = $this->parseIdentifier($left->dim);
                if ($left->dim instanceof Node\Scalar\String_) {
                    $key = $this->literalStringPointer($key);
                }
                return 'if (!php::detail::tryStoreChildIndex(' . $chain . ', {php::copyValue('
                    . $this->parseExpr($right) . ')}, ' . $key . ')) { '
                    . $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
            if ($resultUnused && $left->dim === null && $this->canOptimizeRowBuiltins()
                && $this->isPureNativeIntegerExpression($right) && ($site = $this->arrayPropertySite($left->var)) !== null) {
                [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseArrayDimAssignment($left, $right));
                return 'if (!typephp_try_append_property(' . $site . ', {php::copyValue(' . $this->parseExpr($right)
                    . ')})) { ' . $this->formatCapturedStmtLines($pre) . $ordinary . '; '
                    . $this->formatCapturedStmtLines($post) . '}';
            }
            if ($resultUnused && $left instanceof Expr\ArrayDimFetch && $this->isDimArithmetic($right)
                && $this->isNativeIntegerValue($right->left->right) && $this->isNativeIntegerValue($right->right)
                && ($index = $this->repeatedPropertyIndex($left, $right->left->left)) !== null) {
                $subtract = $right instanceof Expr\BinaryOp\Minus ? 'true' : 'false';
                [$ordinary, $before, $after] = $this->captureStmtLines(
                    fn() => $this->parseAssignPropertyArrayDim($left, $right, false),
                );
                return 'if (!typephp_try_update_property_index<' . $subtract . '>(' . $index . ', '
                    . $this->parseIdentifier($right->left->right) . ', ' . $this->parseIdentifier($right->right)
                    . ')) { ' . $this->formatCapturedStmtLines($before) . $ordinary . '; '
                    . $this->formatCapturedStmtLines($after) . '}';
            }
            if ($resultUnused && $left instanceof Expr\ArrayDimFetch
                && ($this->isNativeIntegerValue($right) || $this->isComputedNativeInteger($right)
                    || ($right instanceof Expr\Ternary && $right->if
                        && $this->context->getMaterializedExpression($right) === null
                        && $this->isPureNativeIntegerExpression($right->cond)
                        && $this->isNativeIntegerValue($right->if) && $this->isNativeIntegerValue($right->else)))
                && ($site = $this->arrayPropertyIndexSite($left)) !== null) {
                $this->context->statements->integerStore = $left;
                if ($left->dim instanceof Variable) {
                    return 'typephp_store_property_index_cv(' . $site . ', {php::copyValue(' . $this->parseExpr($right)
                        . ')}, ' . $this->parseIdentifier($left->dim) . ')';
                }
                return 'typephp_store_property_index(' . $site . ', {{php::copyValue(' . $this->parseIdentifier($left->dim)
                    . ')}, {php::copyValue(' . $this->parseExpr($right) . ')}})';
            }
            $consume = $resultUnused && !$this->isWasiTarget()
                && ($this->isPlainArrayProperty($left->var)
                    || ($left->var instanceof Expr\PropertyFetch && $this->isStackArrayProperty($left->var)));
            return $this->parseArrayDimAssignment($left, $right, null, $consume);
        }
        $code     = '';
        $value    = $this->parseExprAsValue($right);
        $typedArrayWrite = $this->prepareTypedArrayPropertyDirectWrite($left, $right, $value);
        if ($typedArrayWrite !== null) {
            $value = $typedArrayWrite->value;
        }

        $tmp = $this->genTmpVarName();
        $this->addLocalVar($tmp, Type::VAR);

        if ($left->dim === null || ($typedArrayWrite !== null && $typedArrayWrite->append)) {
            return $code . '((' . $tmp . ' = ' . $value . ', ' . $this->emitDynamicPropertyFetchAppendArray($left->var, $tmp, $propertyWriteTarget) . '), ' . $tmp . ')';
        }
        $dim = $typedArrayWrite?->key ?? $this->parseIdentifier($left->dim);

        return $code . '((' . $tmp . ' = ' . $value . ', ' . $this->emitDynamicPropertyFetchUpdateArray($left->var, $dim, $tmp, $propertyWriteTarget) . '), ' . $tmp . ')';
    }

    private function staticArraySite(Expr\ArrayDimFetch $read): ?string
    {
        if (!$read->var instanceof Expr\StaticPropertyFetch || $this->context->getMaterializedExpression($read) !== null
            || ($read->dim && $this->context->getMaterializedExpression($read->dim) !== null)) {
            return null;
        }
        return $this->staticArrayPropertySite($read->var);
    }

    private function staticArrayPropertySite(Expr\StaticPropertyFetch $field): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || !$field->class instanceof Node\Name
            || !$field->name instanceof Node\VarLikeIdentifier
            || $this->context->getMaterializedExpression($field) !== null
            || !$this->resolveNativeStaticPropertyFetch($field)?->nativeProperty
            || !($def = $this->getNativePropertyDef($field))
            || !$def->isStatic() || !$def->isPublic() || $def->type !== Type::ARRAY || $def->nullable || $def->typedArray) {
            return null;
        }
        return $this->parseNativeStaticPropertyFetch($field);
    }

    protected function parseAssignStaticPropertyArrayDim(Expr\ArrayDimFetch $left, Expr $right, bool $unused): string
    {
        if ($unused && $this->isStableLocalIndex($left->dim)
            && ($right instanceof Expr\BinaryOp\Plus || $right instanceof Expr\BinaryOp\Minus)
            && $right->left instanceof Expr\BinaryOp\Coalesce && $this->isNativeIntegerValue($right->left->right)
            && $this->isPureNativeIntegerExpression($right->right)
            && ($read = $right->left->left) instanceof Expr\ArrayDimFetch && $read->dim instanceof Variable
            && $read->dim->name === $left->dim->name && $this->context->getMaterializedExpression($right) === null
            && $this->context->getMaterializedExpression($right->left) === null
            && ($site = $this->staticArraySite($left)) !== null && $this->staticArraySite($read) === $site) {
            [$ordinary, $before, $after] = $this->captureStmtLines(fn() => $this->parseArrayDimAssignment($left, $right));
            return 'if (!typephp_try_update_property_index<' . $this->escapeBool($right instanceof Expr\BinaryOp\Minus)
                . '>(' . $site . '.direct_ptr(), ' . $this->parseIdentifier($left->dim) . ', '
                . $this->parseIdentifier($right->left->right) . ', ' . $this->parseExpr($right->right)
                . ')) { ' . $this->formatCapturedStmtLines($before) . $ordinary . '; '
                . $this->formatCapturedStmtLines($after) . '}';
        }
        if ($unused && !$left->dim && $this->isPureNativeIntegerExpression($right)
            && ($site = $this->staticArraySite($left)) !== null) {
            return '[&](php::Var value) { auto &&target = ' . $site . '; typephp_append_dim(target, value); }'
                . '(php::copyValue(' . $this->parseExpr($right) . '))';
        }
        if ($unused && (($left->dim instanceof Variable && $this->isPureCompositionValue($left->dim, Type::STR))
                || (!$this->noLiteralStrings && $left->dim instanceof Node\Scalar\String_))
            && $this->isPureNativeIntegerExpression($right) && ($site = $this->staticArraySite($left)) !== null) {
            return 'typephp_store_static_index(' . $site . ', {php::copyValue(' . $this->parseExpr($right)
                . ')}, ' . $this->parseIdentifier($left->dim) . ')';
        }
        if ($this->getNativePropertyDef($left->var)?->typedArray === null) {
            return $this->parseArrayDimAssignment($left, $right);
        }
        $value = $this->parseExprAsValue($right);
        $typedArrayWrite = $this->prepareTypedArrayPropertyDirectWrite($left, $right, $value);
        $array = $this->parseWritableIdentifier($left->var);

        $tmp = $this->genTmpVarName();
        $this->addLocalVar($tmp, Type::VAR);
        $value = $typedArrayWrite?->value ?? $value;

        if ($left->dim === null || ($typedArrayWrite !== null && $typedArrayWrite->append)) {
            return '((' . $tmp . ' = ' . $value . ', ' . $array . '.newItem() = ' . $tmp . '), ' . $tmp . ')';
        }
        $dim = $typedArrayWrite?->key ?? $this->parseIdentifier($left->dim);
        return '((' . $tmp . ' = ' . $value . ', ' . $array . '.item(' . $dim . ', true) = ' . $tmp . '), ' . $tmp . ')';
    }

    protected function parseAssignOpCoalesce(Expr\AssignOp\Coalesce $expr): string
    {
        if ($this->getTypedArrayDefinition($expr->var) !== null
            || $this->getTypedArrayAccessDefinition($expr->var) !== null) {
            $this->fatalError($expr, 'Typed array compound writes require an explicit checked element assignment');
        }
        $this->assertImmutableMutationTarget($expr->var);
        $this->assertNativeArrayAccessDirectWrite($expr->var, false);
        $this->checkLeftValue($expr->var);

        if ($expr->var instanceof Expr\ArrayDimFetch) {
            $this->declareArrayWriteRoot($expr->var);
            if ($expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
                && $expr->var->var instanceof Expr\StaticPropertyFetch && $this->isStableLocalIndex($expr->var->dim)
                && ($site = $this->staticArraySite($expr->var)) !== null) {
                [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseCoalesceAssignment($expr));
                return 'if (!typephp_isset_dim(' . $site . ', ' . $this->parseIdentifier($expr->var->dim) . ')) { '
                    . $this->formatCapturedStmtLines($pre) . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
            if ($expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
                && !$this->canOptimizeRowBuiltins()
                && $expr->expr instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->expr)
                && ($site = $this->arrayPropertyIndexSite($expr->var)) !== null) {
                $key = $this->parseIdentifier($expr->var->dim);
                $rhs = $this->parseIdentifier($expr->expr);
                [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseCoalesceAssignment($expr));
                return 'if (!typephp_try_coalesce_property_index(' . $site . ', {{php::copyValue(' . $key
                    . ')}, {php::copyValue(' . $rhs . ')}})) { ' . $this->formatCapturedStmtLines($pre)
                    . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
            if ($expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
                && ($probe = $this->propertyDimensionProbe($expr->var)) !== null) {
                [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseCoalesceAssignment($expr));
                return 'if (!typephp_dim_present(' . $probe . ')) { ' . $this->formatCapturedStmtLines($pre)
                    . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
            if ($expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false) && !$this->isWasiTarget()
                && !$this->debug && $expr->var->var instanceof Variable && is_string($expr->var->var->name)
                && !$this->isSuperGlobal($expr->var->var->name)
                && $this->context->getMaterializedExpression($expr->var) === null
                && $this->context->getMaterializedExpression($expr->var->var) === null
                && $expr->var->dim && $this->context->getMaterializedExpression($expr->var->dim) === null
                && $this->isNativeIntegerValue($expr->expr) && !$this->isStdContainerExpr($expr->var)
                && ($args = $this->getDirectArrayDimOperands($expr->var)) !== null
                && ($args[2] || $this->isNativeIntegerValue($expr->var->dim))) {
                $key = $args[2] ? $this->literalStringPointer($args[1]) : $args[1];
                $this->context->statements->integerStore = $expr->var;
                return 'typephp_coalesce_integer(' . $args[0] . ', ' . $key . ', '
                    . $this->parseIdentifier($expr->expr) . ')';
            }
            if ($expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false) && $this->canOptimizeRowBuiltins()
                && $expr->var->var instanceof Expr\ArrayDimFetch
                && ($this->isStableLocalIndex($expr->var->dim) || $this->isRowFieldKey($expr->var->dim))
                && $this->isStableLocalIndex($expr->var->var->dim)
                && ($term = $this->integerDimensionTerm($expr->var)) !== null) {
                [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseCoalesceAssignment($expr));
                return 'if (!typephp_dim_present(' . $term[0] . ')) { ' . $this->formatCapturedStmtLines($pre)
                    . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
            }
            // A hit in a plain array needs neither a materialized key nor a
            // writable bucket. The probe cannot call PHP.
            $bindings = [];
            if ($expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
                && $this->canOptimizeRowBuiltins()
                && ($this->isNativeIntegerValue($expr->expr) || ($expr->expr instanceof Expr\Array_
                    && $expr->var->var instanceof Variable && $this->isCacheableArrayLiteral($expr->expr, $bindings)))
                && !$this->isStdContainerExpr($expr->var)
                && ($lookup = $this->coalescedRowLookup($expr->var)) !== null) {
                // For a plain missing group, the normal captured store creates
                // the parent without retaining a copy of the outer table.
                $store = $expr->var->var instanceof Expr\ArrayDimFetch
                    ? $this->parseArrayDimAssignment($expr->var, $expr->expr, consume: true) : null;
                [$fallback, $before, $after] = $this->captureStmtLines(fn() => $this->parseCoalesceAssignment($expr));
                $slow = '[&]() { ' . $this->formatCapturedStmtLines($before)
                    . $fallback . '; ' . $this->formatCapturedStmtLines($after) . '}';
                if ($store !== null) {
                    return '[](const zval *slot, auto store, auto fallback) { if (!slot) fallback(); '
                        . 'else if (Z_TYPE_P(slot) <= IS_NULL) store(); }(' . $lookup . ', [&]() { ' . $store
                        . '; }, ' . $slow . ')';
                }
                return '[](const zval *slot, auto fallback) { if (!slot || Z_TYPE_P(slot) <= IS_NULL) fallback(); }('
                    . $lookup . ', ' . $slow . ')';
            }
        }
        if ($expr->var instanceof Expr\PropertyFetch && $expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
            && ($probe = $this->integerPropertyProbe($expr->var)) !== null) {
            [$ordinary, $pre, $post] = $this->captureStmtLines(fn() => $this->parseCoalesceAssignment($expr));
            return 'if (!typephp_integer_dim(' . $probe . ').valid) { ' . $this->formatCapturedStmtLines($pre)
                . $ordinary . '; ' . $this->formatCapturedStmtLines($post) . '}';
        }
        return $this->parseCoalesceAssignment($expr);
    }

    private function parseCoalesceAssignment(Expr\AssignOp\Coalesce $expr): string
    {
        // Zend evaluates the target's receiver and array keys exactly once,
        // before the isset check and regardless of its outcome. The lowering
        // below mentions the target several times (isset, read, write), so
        // side-effecting subexpressions of the target are materialized into
        // temporaries first and the target is rewritten to reference them.
        if (!$this->isVarExpr($expr->var)) {
            $expr->var = $this->stabilizeCoalesceTarget($expr->var);
        }

        $rightClass = $this->detectClassOfExpr($expr->expr);
        $nativeRight = $this->isNativeObjectClass($rightClass);

        // An undefined variable must exist before generating its isset check.
        // A Native RHS establishes a typed nullptr slot; it must never be
        // declared as Variant because boxing the raw pointer would coerce it
        // to bool. Other values retain the normal nullable Variant behavior.
        $var = $this->isVarExpr($expr->var) ? $this->parseIdentifier($expr->var) : null;
        $globalSlot = $this->getStaticGlobalsSlot($expr->var);
        if ($globalSlot !== null) {
            if (!$this->hasGlobalVar($globalSlot)) {
                $this->addGlobalVar($globalSlot, Type::VAR);
            }
            if (!$this->hasScopeGlobalVar($globalSlot)) {
                $this->addScopeGlobalVar($globalSlot, $this->globalVars[$globalSlot]);
            }
            if ($nativeRight) {
                $this->promoteGlobalOrStaticToNativeObject($globalSlot, $rightClass, $expr->expr);
            }
            $var = $globalSlot;
        } elseif ($nativeRight
            && $expr->var instanceof Expr\ArrayDimFetch
            && $this->isVarExpr($expr->var->var)
            && $expr->var->var->name === 'GLOBALS'
        ) {
            $this->fatalError(
                $expr->var,
                'Native objects cannot be stored in dynamically addressed `$GLOBALS`',
            );
        }
        if ($var !== null && !$this->hasVar($var)) {
            if ($nativeRight) {
                $this->addLocalVar($var, $this->getNativeStorageType($rightClass));
                $this->addNativeObject($var, $rightClass);
            } else {
                $this->addLocalVar($var, Type::VAR);
            }
        }
        if ($var !== null && $this->isNativeObjectVar($var)) {
            $leftClass = $this->getNativeObjectVarClass($var);
            if ($this->isNull($expr->expr)) {
                // nullptr remains a valid nullable slot value.
            } elseif (!$nativeRight) {
                $this->fatalError($expr->expr, "Native object `\${$var}` cannot be converted to var/object");
            } elseif (!$this->isObjectClassStaticallyAssignableTo($rightClass, $leftClass)) {
                $this->fatalError(
                    $expr->expr,
                    "Cannot assign native object `{$rightClass}` to `{$leftClass}`",
                );
            }
        }

        $arrayAccessTarget = $this->resolveCoalesceArrayAccessTarget($expr->var);
        $arrayAccessSelectedValue = null;
        $arrayAccessContainer = null;
        $arrayAccessKey = null;
        if ($arrayAccessTarget !== null) {
            $arrayAccessSelectedValue = $this->addTmpVar(Type::VAR);
            $arrayAccessPresence = $this->parseArrayAccessCoalescePresence(
                $arrayAccessTarget,
                $arrayAccessSelectedValue,
            );
            $isset = $arrayAccessPresence['condition'];
            $arrayAccessContainer = $arrayAccessPresence['container'];
            $arrayAccessKey = $arrayAccessPresence['key'];
        } else {
            $isset = $var !== null && $this->isNativeObjectVar($var)
                ? $var . ' != nullptr'
                : $this->parseChainedExpr($expr->var, self::OP_ISSET);
        }

        $var ??= $this->parseWritableIdentifier($expr->var);
        $propertyWriteTarget = $this->preparePropertyWriteTarget($expr->var);

        if ($propertyWriteTarget !== null) {
            $this->assertCanAssignPropertyWrite($propertyWriteTarget, $expr->expr);
        }

        [$right, $rightBefore, $rightAfter] = $this->captureStmtLines(
            fn() => $this->parseExpr($expr->expr),
        );
        if ($propertyWriteTarget !== null) {
            $right = $this->wrapPropertyWriteTypeCheck($propertyWriteTarget, $expr->expr, $right);
        }
        if ($this->isVarExpr($expr->expr) and !$this->hasVar($right)) {
            $this->errorUndefinedVariable($expr->expr);
        }

        if ($arrayAccessTarget !== null) {
            return $this->emitCoalesceArrayAccessAssignment(
                $arrayAccessTarget,
                $isset,
                $arrayAccessSelectedValue,
                $arrayAccessContainer,
                $arrayAccessKey,
                $right,
                $rightBefore,
                $rightAfter,
            );
        }

        $targetClass = $var !== null && $this->isNativeObjectVar($var)
            ? $this->getNativeObjectVarClass($var)
            : $this->detectClassOfExpr($expr->var);
        if (($rightBefore !== [] || $rightAfter !== []) && $this->isNativeObjectClass($targetClass)) {
            $tmp = $this->genTmpVarName();
            $pointerType = $this->getNativeStorageType($targetClass);
            $this->addLocalVar($tmp, $pointerType);
            $this->addNativeObject($tmp, $targetClass);
            $code = '[&]() -> ' . $pointerType . ' {' . PHP_EOL;
            $code .= $this->getIndent() . 'if (' . $isset . ') { return ' . $var . '; }' . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($rightBefore);
            $code .= $this->getIndent() . $tmp . ' = ' . $right . ';' . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($rightAfter);
            $code .= $this->getIndent() . $var . ' = ' . $tmp . ';' . PHP_EOL;
            $code .= $this->getIndent() . 'return ' . $var . ';' . PHP_EOL;
            $code .= $this->getIndent() . '}()';
            return $code;
        }
        if ($rightBefore !== [] || $rightAfter !== []) {
            // PHP evaluates the RHS of ??= only when the target is not set.
            // A compound RHS materializes captured statements (call results,
            // operand temporaries); appending them to the enclosing statement
            // would run its side effects unconditionally. Wrap the not-set
            // branch in an immediately-invoked lambda so they execute only
            // when the assignment actually happens. The RHS is completed —
            // including its deferred write-backs (a postfix ++ on the RHS
            // must finish before the outer assignment, which a set hook on
            // the target can observe) — into a temporary before the target
            // is written, and the assignment expression itself is returned
            // so the target is not read again afterwards.
            $rhsTmp = $this->genTmpVarName();
            $code = '[&]() {' . PHP_EOL;
            $code .= $this->getIndent() . 'if (' . $isset . ') { return ' . $var . '; }' . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($rightBefore);
            $code .= $this->getIndent() . 'auto ' . $rhsTmp . ' = ' . $right . ';' . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($rightAfter);
            $code .= $this->getIndent() . 'return (' . $var . ' = ' . $rhsTmp . ');' . PHP_EOL;
            $code .= $this->getIndent() . '}()';
            return $code;
        }
        if ($expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false) && !$this->isWasiTarget()
            && $this->isPlainMixedLocal($expr->var, $var) && $this->isNativeIntegerValue($expr->expr)) {
            return 'if (!(' . $isset . ')) { typephp_assign_field(' . $var . ', ' . $right . '); }';
        }
        return '(' . $isset . '?' . $var . ':(' . $var . ' = ' . $right . '))';
    }

    /**
     * Use the separated ArrayAccess read/write path only when the dimension
     * container may be an object at runtime. Fixed arrays keep their existing
     * bucket-lvalue path.
     */
    private function resolveCoalesceArrayAccessTarget(Expr $target): ?Expr\ArrayDimFetch
    {
        if (!$target instanceof Expr\ArrayDimFetch
            || $target->dim === null
            || $this->isStdContainerExpr($target)
            || $this->isNativeObjectClass($this->detectClassOfExpr($target->var))
        ) {
            return null;
        }

        return in_array(
            $this->detectTypeOfExpr($target->var),
            [Type::OBJECT, Type::VAR, Type::REF],
            true,
        ) ? $target : null;
    }

    /**
     * Resolve nested ArrayAccess presence from outermost to innermost. This
     * avoids assigning to the value returned by offsetGet() and avoids the
     * generic exists() chain invoking offsetExists() more than once.
     *
     * @return array{condition: string, container: string, key: string}
     */
    private function parseArrayAccessCoalescePresence(
        Expr\ArrayDimFetch $target,
        string $selectedValue,
    ): array {
        if ($target->var instanceof Expr\ArrayDimFetch
            && $this->isVarExpr($target->var->var)
            && $target->var->var->name === 'GLOBALS'
        ) {
            // GLOBALS is not a local C++ container. Start a nested probe at
            // its resolved slot, just like the corresponding write path.
            $container = $this->parseGlobalsArrayDimFetch($target->var);
            $containerPresence = null;
        } elseif ($this->isVarExpr($target->var)) {
            $container = $this->parseIdentifier($target->var);
            $this->checkVarMustExist($target->var, $container);
            $containerPresence = null;
        } elseif ($target->var instanceof Expr\ArrayDimFetch && $target->var->dim !== null) {
            $container = $this->addTmpVar(Type::VAR);
            $outerPresence = $this->parseArrayAccessCoalescePresence(
                $target->var,
                $container,
            );
            $containerPresence = $outerPresence['condition'];
        } else {
            $container = $this->parseIdentifier($target->var);
            $containerPresence = null;
        }

        $key = $this->parseIdentifier($target->dim);
        $stableContainer = $this->addTmpVar(Type::VAR);
        $stableKey = $this->addTmpVar(Type::VAR);
        $objectPresence = '(' . $stableContainer . '.offsetExists(' . $stableKey . ')'
            . ' && ((' . $selectedValue . ' = ' . $stableContainer . '.offsetGet(' . $stableKey . ')),'
            . ' !' . $selectedValue . '.isNull()))';
        $otherPresence = 'php::exists(' . $stableContainer . ', '
            . '{{php::ArrayDimFetch, ' . Type::VAR . '(' . $stableKey . ')}}, '
            . $selectedValue . ')';
        if ($containerPresence !== null) {
            // An absent outer dimension must not skip the inner key: the
            // eventual write still needs it. Reset the container to null on
            // that path as well, since loop iterations reuse these temporaries
            // and a previous offsetGet() may have selected an object.
            $container = '(' . $containerPresence . ' ? ' . $container
                . ' : ' . Type::VAR . '(' . self::VALUE_NULL . '))';
        }
        $probe = '((' . $stableContainer . ' = ' . $container . '), ('
            . $stableKey . ' = ' . $key . '), (' . $stableContainer . '.isObject() ? '
            . $objectPresence . ' : ' . $otherPresence . '))';

        return [
            'condition' => $probe,
            'container' => $stableContainer,
            'key' => $stableKey,
        ];
    }

    /**
     * Arrays expose a writable bucket. Every other supported dynamic receiver
     * goes through PHPX offsetSet(); unsupported scalars fail there with one
     * stable PHPX error rather than silently discarding the write.
     */
    private function parseArrayAccessCoalesceStore(
        Expr\ArrayDimFetch $target,
        string $stableContainer,
        string $stableKey,
        string $value,
    ): string {
        $array = $this->parseWritableIdentifier($target->var);

        return '(' . $stableContainer . '.isObject()'
            . ' ? (' . $stableContainer . '.offsetSet(' . $stableKey . ', ' . $value . '), ' . $value . ')'
            . ' : (' . $array . '.item(' . $stableKey . ', true) = ' . $value . '))';
    }

    /**
     * @param list<string> $rightBefore
     * @param list<string> $rightAfter
     */
    private function emitCoalesceArrayAccessAssignment(
        Expr\ArrayDimFetch $target,
        string $isset,
        string $selectedValue,
        string $stableContainer,
        string $stableKey,
        string $right,
        array $rightBefore,
        array $rightAfter,
    ): string {
        $rhs = $this->addTmpVar(Type::VAR);
        $store = $this->parseArrayAccessCoalesceStore(
            $target,
            $stableContainer,
            $stableKey,
            $rhs,
        );

        if ($rightBefore === [] && $rightAfter === []) {
            return '(' . $isset . ' ? ' . $selectedValue
                . ' : ((' . $rhs . ' = ' . $right . '), ' . $store . '))';
        }

        $code = '[&]() -> php::Var {' . PHP_EOL;
        $code .= $this->getIndent() . 'if (' . $isset . ') { return ' . $selectedValue . '; }' . PHP_EOL;
        $code .= $this->formatCapturedStmtLines($rightBefore);
        $code .= $this->getIndent() . $rhs . ' = ' . $right . ';' . PHP_EOL;
        $code .= $this->formatCapturedStmtLines($rightAfter);
        $code .= $this->getIndent() . 'return ' . $store . ';' . PHP_EOL;
        return $code . $this->getIndent() . '}()';
    }

    /**
     * Rewrite a coalesce-assignment target so that every side-effecting
     * subexpression is evaluated exactly once, in PHP source order —
     * container/receiver first, then a dynamic property name, then the array
     * dimension — before the target is mentioned. Containers of an array
     * write keep their original node when they are plain variables (writing
     * through a copied temporary would write to the copy), while a
     * value-producing container is itself the temporary PHP writes into;
     * object receivers are handles, so a temporary preserves identity.
     */
    private function stabilizeCoalesceTarget(Expr $target): Expr
    {
        if ($target instanceof Expr\PropertyFetch || $target instanceof Expr\NullsafePropertyFetch) {
            if (!$this->isCoalesceTargetTrivialSubexpr($target->var)) {
                $target->var = $this->materializeCoalesceTargetSubexpr($target->var, true);
            }
            if ($target->name instanceof Expr && !$this->isCoalesceTargetTrivialSubexpr($target->name)) {
                $target->name = $this->materializeCoalesceTargetSubexpr($target->name, false);
            }
            return $target;
        }
        if ($target instanceof Expr\StaticPropertyFetch) {
            if ($target->class instanceof Expr && !$this->isCoalesceTargetTrivialSubexpr($target->class)) {
                $target->class = $this->materializeCoalesceTargetSubexpr($target->class, false);
            }
            if ($target->name instanceof Expr && !$this->isCoalesceTargetTrivialSubexpr($target->name)) {
                $target->name = $this->materializeCoalesceTargetSubexpr($target->name, false);
            }
            return $target;
        }
        if ($target instanceof Expr\ArrayDimFetch) {
            if ($target->var instanceof Expr\PropertyFetch
                || $target->var instanceof Expr\NullsafePropertyFetch
                || $target->var instanceof Expr\StaticPropertyFetch
                || $target->var instanceof Expr\ArrayDimFetch
            ) {
                $target->var = $this->stabilizeCoalesceTarget($target->var);
            } elseif (!$this->isCoalesceTargetTrivialSubexpr($target->var)) {
                $target->var = $this->materializeCoalesceTargetSubexpr(
                    $target->var,
                    isReceiver: false,
                    writableContainer: true,
                );
            }
            // An object container is a handle, so copying it into a temporary
            // preserves identity and lets ArrayAccess presence/read/write all
            // use the same property or nested-dimension result. Do not do this
            // for arrays: their write must continue through the original
            // bucket/property lvalue.
            if (!$this->isVarExpr($target->var)
                && $this->detectTypeOfExpr($target->var) === Type::OBJECT
                && !$this->isNativeObjectClass($this->detectClassOfExpr($target->var))
            ) {
                $target->var = $this->materializeCoalesceTargetSubexpr(
                    $target->var,
                    isReceiver: true,
                    writableContainer: true,
                );
            }
            if ($target->dim !== null && !$this->isCoalesceTargetTrivialSubexpr($target->dim)) {
                $target->dim = $this->materializeCoalesceTargetSubexpr($target->dim, false);
            }
            return $target;
        }
        return $target;
    }

    private function isCoalesceTargetTrivialSubexpr(Expr $expr): bool
    {
        return $expr instanceof Variable
            || $expr instanceof Node\Scalar
            || $expr instanceof Expr\ConstFetch
            || $expr instanceof Expr\ClassConstFetch;
    }

    private function materializeCoalesceTargetSubexpr(
        Expr $sub,
        bool $isReceiver,
        bool $writableContainer = false,
    ): Variable {
        [$code, $before, $after] = $this->parseExprWithCapturedStmts($sub);
        $this->appendCapturedStmtLinesToContext($before);

        $class = $isReceiver ? $this->detectClassOfExpr($sub) : '';
        if ($isReceiver && $this->isNativeObjectClass($class)) {
            // Boxing a raw Native pointer in a Variant would coerce it to
            // bool; keep the typed pointer slot instead.
            $tmp = $this->addObjectTmpVar($class);
        } elseif ($writableContainer && $this->resolveRefReturningCall($sub) !== false) {
            // A call result used as an array write target may be a reference to
            // external storage. Boxing it in a Variant applies normal PHP value
            // semantics and dereferences it, so the later write would modify a
            // detached array copy. A Reference temporary preserves known
            // by-reference returns as well as runtime-resolved dynamic calls;
            // assigning a normal value to it still provides the disposable
            // temporary container required by PHP.
            $tmp = $this->addTmpVar(Type::REF);
        } else {
            // Keep the value in a Variant: the rewritten target then goes
            // through the generic Zend handlers, which also covers receivers
            // whose concrete class is known only at runtime.
            $tmp = $this->addTmpVar(Type::VAR);
        }
        // The temporary must not outlive the statement: PHP destroys the
        // target's receiver/container at the end of the statement, and a
        // function-scoped Variant would defer destructors to function exit.
        $this->materializeStatementTemporary($tmp, $code, $after);
        return new Variable($tmp, $sub->getAttributes());
    }

    protected function getNormalAssignType(string $type): string
    {
        return $type === Type::REF || $type === Type::VOID ? Type::VAR : $type;
    }
}
