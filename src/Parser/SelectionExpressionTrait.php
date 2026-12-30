<?php
/**
 * This file is part of TypePHP.
 *
 * Lowers ternary, match, coalesce-style value selection, and branch temporaries.
 */

namespace TypePhp\Parser;

use TypePhp\Generator\StringLiteralGenerator;
use TypePhp\Type;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeAbstract;

trait SelectionExpressionTrait
{
    protected function getCoalesceObjectClass(Expr\BinaryOp\Coalesce $expr): string
    {
        $common = '';
        foreach ([$expr->left, $expr->right] as $branch) {
            if ($this->isNull($branch)) {
                continue;
            }
            $class = $this->detectDeclaredClassOfExpr($branch);
            if ($class === '') {
                $property = $this->findReadablePropertyDefinition($branch);
                if ($property?->type === Type::OBJECT) {
                    $class = $property->class;
                }
            }
            if ($class === '') {
                return '';
            }
            if ($common === '') {
                $common = $class;
            } elseif ($this->isNativeObjectClass($common) || $this->isNativeObjectClass($class)) {
                if (!$this->isNativeObjectClass($common) || !$this->isNativeObjectClass($class)) {
                    return '';
                }
                $common = $this->getCommonNativeObjectClass($common, $class);
                if ($common === '') {
                    return '';
                }
            } elseif ($this->isObjectClassStaticallyAssignableTo($class, $common)) {
                continue;
            } elseif ($this->isObjectClassStaticallyAssignableTo($common, $class)) {
                $common = $class;
            } else {
                return '';
            }
        }
        return $common;
    }

    protected function getCoalesceResultType(Expr\BinaryOp\Coalesce $expr): string
    {
        if ($this->getCoalesceObjectClass($expr) !== '') {
            return Type::OBJECT;
        }
        $left = $this->getNonNullSelectionType($expr->left);
        // A normal hop in a nullsafe chain can also be skipped.
        $right = $this->containsNullsafeChain($expr->right)
            ? Type::VAR : $this->detectTypeOfExpr($expr->right);
        if ($this->isNull($expr->left)) {
            $left = $right;
        }
        if ($left !== $right || !in_array($left, [Type::INT, Type::FLOAT, Type::BOOL, Type::STR, Type::ARRAY], true)) {
            return Type::VAR;
        }
        if ($this->varIntTypes && $left === Type::INT) {
            return Type::VAR;
        }
        return $left;
    }

    /** Read a single nullable contract; heterogeneous unions stay dynamic. */
    protected function getNonNullSelectionType(Expr $expr): string
    {
        if ($expr instanceof Expr\NullsafeMethodCall) {
            $expr = new Expr\MethodCall($expr->var, $expr->name, $expr->args, $expr->getAttributes());
        } elseif ($expr instanceof Expr\NullsafePropertyFetch) {
            $expr = new Expr\PropertyFetch($expr->var, $expr->name, $expr->getAttributes());
        }
        $type = $this->detectTypeOfExpr($expr);
        if ($type !== Type::VAR && $type !== Type::REF) {
            return $type;
        }
        $property = $this->findReadablePropertyDefinition($expr);
        $check = $property?->typeCheck;
        if ($property !== null && $property->type !== Type::VAR) {
            return $property->type;
        }
        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            $class = $this->detectDeclaredClassOfExpr($expr->var);
            if ($class !== '' && $this->hasInaccessibleDeclaredMethod($class, $expr->name->toString())) {
                return Type::VAR;
            }
        }
        $function = $this->resolveCalledFunctionDef($expr);
        if ($function !== null) {
            if ($function->returnType !== Type::VAR && $function->returnType !== Type::VOID) {
                return $function->returnType;
            }
            $check = $function->returnTypeCheck;
        } elseif ($expr instanceof Expr\Variable && is_string($expr->name)) {
            foreach ($this->functionDef?->argInfoList ?? [] as $argument) {
                if ($argument->name === $this->parseVariable($expr)) {
                    $check = $argument->typeCheck;
                    break;
                }
            }
        }
        $result = Type::VAR;
        foreach ($check ?? [] as $entry) {
            if (($entry['kind'] ?? '') === 'isNull') {
                continue;
            }
            $candidate = match ($entry['kind'] ?? '') {
                'isInt' => Type::INT, 'isFloat' => Type::FLOAT, 'isBool' => Type::BOOL,
                'isString' => Type::STR, 'isArray' => Type::ARRAY, default => Type::VAR,
            };
            if ($candidate === Type::VAR || ($result !== Type::VAR && $result !== $candidate)) {
                return Type::VAR;
            }
            $result = $candidate;
        }
        return $result;
    }

    protected function parsePropertyPresenceValue(Expr\PropertyFetch $expr): string
    {
        $class = $this->detectDeclaredClassOfExpr($expr->var);
        if ($this->isNativeObjectClass($class)) {
            return $this->parseIdentifier($expr);
        }
        $receiver = $this->parseOrderedOperand($expr->var, false);
        $this->checkVarMustExist($expr->var, $receiver);
        $receiverType = $this->getLoweredExpressionType($expr->var) ?? $this->detectTypeOfExpr($expr->var);
        if ($this->isNativeType($receiverType)) {
            $receiver = 'php::Var(' . $receiver . ')';
        }
        $property = $this->findReadablePropertyDefinition($expr);
        $name = $expr->name instanceof Node\Identifier
            ? $this->getLiteralString($expr->name->toString())
            : $this->parseOrderedOperand($expr->name, false, true);
        if ($property !== null && $this->isFinalClass($class)
            && $this->getClass($class)->extends === '' && $property->getter === null
            && !$this->objectTypeDeclaresMethod($class, '__get')
            && !$this->objectTypeDeclaresMethod($class, '__isset')) {
            $resolution = $this->resolveNativeInstanceProperty($expr, $expr->name->toString(), $class);
            $offset = $this->applyNativePropertyAccessResult($expr, $resolution);
            $value = $receiver . '.attr(' . $offset . ', php::AttrMode::Isset)';
        } else {
            $scope = $this->classDef ? $this->getClassEntryPtr($this->getFullClassName()) : 'nullptr';
            $value = 'typephp_read_property_scoped(' . $receiver . ', ' . $name
                . ', ' . $scope . ', php::AttrMode::Isset)';
        }
        return '(' . $receiver . '.isObject() ? ' . $value . ' : php::Var{})';
    }

    /** @return array{string, string, string}|null Leaf kind, key and intermediate BP_VAR_IS arguments. */
    private function nestedPresenceArguments(NodeAbstract $expr): ?array
    {
        if ((!$expr instanceof Expr\PropertyFetch && !$expr instanceof Expr\ArrayDimFetch)
            || (!$expr->var instanceof Expr\PropertyFetch && !$expr->var instanceof Expr\ArrayDimFetch)
            || $this->classDef?->trait || $this->classDef?->nativeObject || $this->isWasiTarget()
            || $this->context->getMaterializedExpression($expr) !== null
            || $this->context->getMaterializedExpression($expr->var) !== null
            || $this->getTypedArrayReadDefinition($expr) !== null) {
            return null;
        }
        $parent = $expr->var;
        // A declared array can be probed through the same BP_VAR_IS site
        // as a mixed property. Never cache the property or its array across calls.
        if ($expr instanceof Expr\ArrayDimFetch && $parent instanceof Expr\PropertyFetch
            && $parent->var instanceof Expr\Variable && $parent->var->name === 'this'
            && $parent->name instanceof Node\Identifier && !$this->context->inClosure
            && $this->context->getMaterializedExpression($parent->var) === null
            && ($field = $this->findReadablePropertyDefinition($parent)) !== null
            && $field->type === Type::ARRAY && !$field->typedArray && !$field->isStatic()
            && !$field->virtual && !$field->getter && !$field->setter
            && ($key = $this->arrayProbeKey($expr->dim)) !== null) {
            return ['dim', $key, $this->parseIdentifier($parent->var) . ', ' . $this->propertyProbeMember($parent->name)];
        }
        if ($this->detectTypeOfExpr($parent) !== Type::VAR || $this->detectDeclaredClassOfExpr($parent) !== '') {
            return null;
        }
        if ($expr instanceof Expr\ArrayDimFetch) {
            if (!$parent instanceof Expr\PropertyFetch || ($key = $this->arrayProbeKey($expr->dim)) === null
                || ($source = $this->propertyProbeArguments($parent)) === null) {
                return null;
            }
            $kind = 'dim';
        } else {
            if (!$expr->name instanceof Node\Identifier) {
                return null;
            }
            if ($parent instanceof Expr\ArrayDimFetch) {
                if (!$parent->var instanceof Expr\Variable || $parent->dim instanceof Expr\PropertyFetch
                    || $this->context->getMaterializedExpression($parent->var) !== null) {
                    return null;
                }
                $source = $this->getArrayProbeArguments($parent);
            } else {
                $source = $this->propertyProbeArguments($parent);
            }
            if ($source === null) {
                return null;
            }
            $key = $this->propertyProbeMember($expr->name);
            $kind = 'property';
        }
        return [$kind, $key, $source];
    }

    protected function parseNestedFieldPresence(NodeAbstract $expr, bool $empty, ?string $result = null): ?string
    {
        $operands = $this->nestedPresenceArguments($expr);
        if ($operands === null) {
            return null;
        }
        [$kind, $key, $source] = $operands;
        $args = $key . ', ' . $source;
        if ($result !== null) {
            return 'typephp_fetch_nested_' . $kind . '(' . $result . ', ' . $args . ')';
        }
        $op = $empty ? 'php::PROP_EMPTY' : 'php::PROP_ISSET';
        return ($empty ? '!' : '') . 'typephp_has_nested_' . $kind . '(' . $op . ', ' . $args . ')';
    }

    /** In a coalesce probe, a non-object stops a literal property chain without evaluating user code. */
    private function nullsafeProbeArguments(NodeAbstract $leaf): ?string
    {
        $nodes = [];
        $base = $leaf;
        while ($base instanceof Expr\PropertyFetch || $base instanceof Expr\NullsafePropertyFetch) {
            if (count($nodes) === 2 || !$base->name instanceof Node\Identifier
                || $this->context->getMaterializedExpression($base) !== null) {
                return null;
            }
            $nodes[] = $base;
            $base = $base->var;
        }
        if (!$base instanceof Expr\Variable || !is_string($base->name) || $this->isSuperGlobal($base->name)
            || $this->classDef?->trait || $this->classDef?->isNative()
            || $this->context->getMaterializedExpression($base) !== null) {
            return null;
        }
        $receiver = $this->parseIdentifier($base);
        $class = $this->detectDeclaredClassOfExpr($base);
        if (!($class === '' && $this->isPlainMixedLocal($base, $receiver))
            && !(strcasecmp(ltrim($class, '\\'), 'stdClass') === 0 && $this->isPureCompositionValue($base, Type::OBJECT))) {
            return null;
        }
        $this->checkNullsafePropertyAccesses($base, array_reverse($nodes));
        $source = $receiver . ', ' . $this->propertyProbeMember(array_pop($nodes)->name);
        return $nodes ? $this->propertyProbeMember($leaf->name) . ', ' . $source : $source;
    }

    /** Only stable local receivers and keys may be passed to a single BP_VAR_IS read. */
    private function coalesceReadArguments(Expr\BinaryOp\Coalesce $expr): ?string
    {
        if ($this->isWasiTarget() || $this->context->getMaterializedExpression($expr) !== null
            || $this->getCoalesceResultType($expr) !== Type::VAR) {
            return null;
        }
        $left = $expr->left;
        if (($left instanceof Expr\PropertyFetch || $left instanceof Expr\NullsafePropertyFetch)
            && $this->containsNullsafeChain($left)) {
            return $this->nullsafeProbeArguments($left);
        }
        if ($left instanceof Expr\ArrayDimFetch) {
            if ($left->var instanceof Expr\ClassConstFetch && $this->isStableLocalIndex($left->dim)
                && !$this->debug && !$this->isWasiTarget() && !$this->isNanoMode()
                && $this->context->getMaterializedExpression($left) === null
                && $this->context->getMaterializedExpression($left->var) === null
                && $this->isHoistSafeClassConstFetch($left->var)
                && ($constant = $left->var->getAttribute('nativeArrayConstant')) !== null) {
                return $constant . ', ' . $this->parseIdentifier($left->dim);
            }
            return $this->mixedDimensionReadArguments($left, exactStringKey: true);
        }
        if ($left instanceof Expr\Variable && is_string($left->name) && !$this->isSuperGlobal($left->name)) {
            $name = $this->parseIdentifier($left);
            return $this->isPlainMixedLocal($left, $name) && $this->detectTypeOfExpr($left) === Type::VAR
                ? $name : null;
        }
        if ($left instanceof Expr\PropertyFetch
            && ($nested = $this->nestedPresenceArguments($left)) !== null) {
            [, $member, $source] = $nested;
            return $member . ', ' . $source;
        }
        return $this->propertyProbeArguments($left);
    }

    private function tryLiteralCoalesce(Expr\BinaryOp\Coalesce $expr, string $type = Type::VAR): ?string
    {
        $right = $expr->right;
        // A truth test can fold a literal default without converting the selected value twice.
        // The value form must preserve the type of either selected operand.
        $literal = match (true) {
            $right instanceof Node\Scalar\String_ => Type::STR,
            $this->isScalarBool($right) => Type::BOOL,
            $this->isNull($right) => Type::VAR,
            $right instanceof Expr\Array_ && !$right->items => Type::ARRAY,
            $right instanceof Node\Scalar\Int_ && $this->getNativeType(Type::INT) === Type::INT
                && $this->detectTypeOfExpr($right) === Type::INT => Type::INT,
            default => null,
        };
        if ($literal === null || $this->context->getMaterializedExpression($right) !== null
            || ($type !== Type::VAR && $type !== Type::BOOL && $type !== $literal)
            || ($args = $this->coalesceReadArguments($expr)) === null) {
            return null;
        }
        if ($type === Type::BOOL) {
            $fallback = match ($literal) {
                Type::BOOL => $this->nativeBoolLiteral($right),
                Type::STR, Type::INT => $this->escapeBool((bool) $right->value),
                default => 'false', // null or []
            };
            return 'typephp_field_or<php::Bool>(' . $fallback . ', ' . $args . ')';
        }
        $fallback = match ($literal) {
            Type::VAR => 'nullptr',
            Type::BOOL => $this->nativeBoolLiteral($right),
            Type::ARRAY => 'php::Array::emptyValue()',
            default => $this->parseExpr($right),
        };
        $target = $type === Type::VAR ? 'typephp_field_or' : 'typephp_field_or<' . $type . '>';
        return $target . '(' . $fallback . ', ' . $args . ')';
    }

    /** Guard only direct public integer fields. A miss keeps the complete original selection. */
    private function integerCoalesceSite(Expr $read): ?string
    {
        if ((!$read instanceof Expr\PropertyFetch && !$read instanceof Expr\NullsafePropertyFetch)
            || !$read->name instanceof Node\Identifier || !$read->var instanceof Expr\Variable
            || !$this->context->inContinuableLoop || $this->context->inClosure || $this->functionDef?->generator
            || !$this->allowLocalClassEntryHoisting || $this->debug || $this->isWasiTarget()
            || !$this->usesNativeScalarStorage(Type::INT) || !$this->isPureCompositionValue($read->var, Type::OBJECT)
            || $this->context->getMaterializedExpression($read) !== null
            || $this->context->getMaterializedExpression($read->var) !== null) {
            return null;
        }
        $class = $this->detectDeclaredClassOfExpr($read->var);
        $field = $this->findReadablePropertyDefinition($read);
        if (!$field || !$field->isPublic() || $field->isStatic() || $field->virtual || $field->getter !== null
            || $field->setter !== null || !in_array($field->type, [Type::INT, Type::VAR], true)
            || $field->typedArray || !$this->hasClass($class)
            || $this->isNativeObjectClass($class)) {
            return null;
        }
        return $this->parseIdentifier($read->var) . ', ' . $this->loopPropertySite($class, $read);
    }

    protected function parseCoalesceSelection(Expr\BinaryOp\Coalesce $expr, string $type): string
    {
        if ($type === Type::INT && $expr->left instanceof Expr\NullsafeMethodCall
            && $this->canOptimizeRowBuiltins() && $this->context->getMaterializedExpression($expr->left) === null
            && $expr->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->right)
            && $expr->left->name instanceof Node\Identifier && !$expr->left->getAttribute('typephpAsync')
            && !$this->hasUnpackCallArg($expr->left->getRawArgs())) {
            $method = new Expr\MethodCall($expr->left->var, $expr->left->name, $expr->left->args);
            $function = $this->resolveCalledFunctionDef($method);
            if ($function && !$function->stub && !$function->returnsByRef && !$function->returnNullable
                && $function->returnType === Type::INT && !$function->hasMultiReturn()
                && !$this->isNativeObjectClass($this->detectClassOfExpr($method->var))) {
                return $this->parseNullsafeExpr($expr->left, false, $this->parseIdentifier($expr->right));
            }
        }
        if ($type === Type::INT && $expr->left instanceof Expr\FuncCall && $this->canOptimizeRowBuiltins()
            && $expr->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->right)
            && $this->getNonNullSelectionType($expr->left) === Type::INT
            && ($function = $this->resolveCalledFunctionDef($expr->left)) !== null
            && !$function->stub && !$function->returnsByRef && $function->returnType === Type::VAR
            && $function->returnTypeCheck && !$function->hasMultiReturn()) {
            return '[](const php::Var &value) -> php::Int { return value.isNull() ? '
                . $this->parseIdentifier($expr->right) . ' : php::toInt(value); }(' . $this->parseExpr($expr->left) . ')';
        }
        if ($type === Type::VAR && ($token = $this->rowSplitValue($expr)) !== null) {
            return $token;
        }
        if ($type === Type::VAR && !$expr->getAttribute('rowBuiltinFallback')
            && (($expr->left instanceof Expr\ArrayDimFetch && ($expr->left->var instanceof Expr\PropertyFetch
                    || $expr->left->var instanceof Expr\ArrayDimFetch))
                || $expr->left instanceof Expr\PropertyFetch)
            && $expr->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->right)
            && $this->canOptimizeRowBuiltins() && ($probe = $this->integerDimensionTerm($expr)) !== null) {
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            return '[](TypePhpIntegerTerm term, auto fallback) { return term.valid ? php::Var(term.value) : fallback(); }('
                . 'typephp_integer_dim(' . $probe[0] . ', {' . $this->parseIdentifier($expr->right) . ', true}), '
                . $this->rowBuiltinFallback($expr, Type::VAR, false) . ')';
        }
        if ($type === Type::VAR && ($value = $this->tryLiteralCoalesce($expr)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            return $value;
        }
        $result = $this->addTmpVar($type);
        $objectClass = $type === Type::OBJECT ? $this->getCoalesceObjectClass($expr) : '';
        if ($objectClass !== '') {
            $this->addObject($result, $objectClass);
        }
        $presence = null;
        [$left, $before, $after] = $this->captureStmtLines(function () use ($expr, $type, $result, &$presence): string {
            $left = $expr->left;
            if ($type === Type::VAR && $left instanceof Expr\FuncCall
                && ($presence = $this->rowBoundaryCoalesce($left, $result)) !== null) {
                return $result;
            }
            if ($type === Type::VAR && ($presence = $this->parseDirectArrayPresence($left, true, $result)) !== null) {
                return $result;
            }
            if ($type === Type::VAR && ($args = $this->propertyProbeArguments($left)) !== null) {
                $presence = 'typephp_fetch_property(' . $result . ', ' . $args . ')';
                return $result;
            }
            if ($type === Type::VAR && ($presence = $this->parseNestedFieldPresence($left, false, $result)) !== null) {
                if ($left instanceof Expr\ArrayDimFetch && $left->var instanceof Expr\PropertyFetch
                    && ($site = $this->arrayPropertyIndexSite($left)) !== null) {
                    $presence = 'typephp_fetch_property_index(' . $result . ', ' . $site . ', '
                        . $this->parseIdentifier($left->dim) . ', [&]() { return ' . $presence . '; })';
                }
                return $result;
            }
            if ($left instanceof Expr\ArrayDimFetch
                || ($left instanceof Expr\PropertyFetch
                    && !$this->containsNullsafeChain($left)
                    && ($left->var instanceof Expr\PropertyFetch || $left->var instanceof Expr\ArrayDimFetch))) {
                $presence = $this->parseChainedExpr($left, self::OP_ISSET, true);
                $value = $left->getAttribute('chainOpResult');
                if ($value !== null) {
                    if ($type === Type::VAR && $left instanceof Expr\ArrayDimFetch
                        && $this->isStableLocalIndex($left->dim)
                        && ($site = $this->arrayPropertyIndexSite($left)) !== null) {
                        $presence = 'typephp_fetch_property_index(' . $value . ', ' . $site . ', '
                            . $this->parseIdentifier($left->dim) . ', [&]() { return ' . $presence . '; })';
                    }
                    return $value;
                }
                $presence = null;
                return $this->parseIdentifier($left);
            }
            if ($left instanceof Expr\NullsafePropertyFetch
                || ($left instanceof Expr\PropertyFetch && $this->containsNullsafeChain($left))) {
                return $this->parseNullsafeExpr($left, true);
            }
            if ($left instanceof Expr\PropertyFetch && !$this->containsNullsafeChain($left)) {
                return $this->parsePropertyPresenceValue($left);
            }
            return $this->parseIdentifier($left);
        });
        $this->checkVarMustExist($expr->left, $left);
        $site = $type === Type::INT ? $this->integerCoalesceSite($expr->left) : null;
        $this->appendCapturedStmtLinesToContext($before);
        foreach ($after as $line) {
            $this->addAfterStmtLine($line);
        }
        [$right, $rightBefore, $rightAfter] = $this->parseExprWithCapturedStmts($expr->right);
        $this->checkVarMustExist($expr->right, $right);
        $format = fn(string $value): string => $type === Type::OBJECT
            ? 'php::Object(' . $value . ')'
            : $this->convertExprFromType($type, $value);
        if ($presence !== null && $left === $result) {
            // The presence helper already captured the selected value. Reuse
            // that owned snapshot and evaluate only the missing/null fallback.
            $code = 'if (!(' . $presence . ')) {' . PHP_EOL;
            $code .= $this->withIndentedBlock(fn() => $this->formatCapturedStmtLines($rightBefore)
                . $this->getIndent() . $result . ' = ' . $format($right) . ';' . PHP_EOL
                . $this->formatCapturedStmtLines($rightAfter));
            $code .= $this->getIndent() . '}';
            if ($expr->left instanceof Expr\ArrayDimFetch && $expr->left->var instanceof Expr\Variable
                && $expr->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->right)
                && $this->canOptimizeRowBuiltins() && $before === [] && $after === []
                && ($args = $this->getDirectArrayDimOperands($expr->left)) !== null) {
                $code = 'if (!typephp_try_snapshot_integer(' . $result . ', ' . $args[0] . ', ' . $args[1]
                    . ', ' . $right . ')) { ' . $code . ' }';
            }
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, $type);
            $this->context->registerMaterializedExpression($expr, $result, $code);
            return $result;
        }
        if (!$expr->left instanceof Expr\PropertyFetch && !$expr->left instanceof Expr\StaticPropertyFetch
            && !$expr->left instanceof Expr\ArrayDimFetch && !$this->containsNullsafeChain($expr->left)
            && in_array($this->detectTypeOfExpr($expr->left), [Type::INT, Type::FLOAT, Type::BOOL, Type::STR, Type::ARRAY], true)) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, $type);
            $this->context->registerMaterializedExpression($expr, $result, $result . ' = ' . $format($left) . ';');
            return $result;
        }
        $probe = $presence !== null || $this->isVarExpr($expr->left)
            ? $left : $this->addTmpVar($type === Type::OBJECT ? Type::OBJECT : Type::VAR);
        $selected = $probe;
        $propertyArray = $this->getTypedArrayPropertyReadDefinition($expr->left);
        if ($propertyArray !== null) {
            $selected = $this->checkedGenericValue(
                $propertyArray['type'], $propertyArray['class'] ?? '', $probe,
            );
        }
        $code = $probe !== $left ? $probe . ' = ' . $left . ';' . PHP_EOL : '';
        $code .= 'if (' . ($presence ?? 'php::exists(' . $probe . ')') . ') {' . PHP_EOL;
        $code .= $this->withIndentedBlock(fn() => $this->getIndent() . $result . ' = ' . $format($selected) . ';' . PHP_EOL);
        $code .= $this->getIndent() . '} else {' . PHP_EOL;
        $code .= $this->withIndentedBlock(fn() => $this->formatCapturedStmtLines($rightBefore)
            . $this->getIndent() . $result . ' = ' . $format($right) . ';' . PHP_EOL
            . $this->formatCapturedStmtLines($rightAfter));
        $code .= $this->getIndent() . '}';
        if ($site !== null) {
            $fallback = $expr->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->right)
                ? ', ' . $right : '';
            $code = 'if (!typephp_try_read_integer(' . $result . ', ' . $site . $fallback . ')) {' . PHP_EOL
                . $this->getIndent(2) . $code . PHP_EOL . $this->getIndent() . '}';
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $type);
        $this->context->registerMaterializedExpression($expr, $result, $code);
        if ($probe !== $left) {
            $this->scheduleTemporaryCleanup($probe);
        }
        return $result;
    }

    /** A stable local offset needs one lookup. array_key_exists also selects stored nulls. */
    private function selectedLocalOffset(Expr\Ternary $expr, bool $integerTerm = false): ?string
    {
        $read = $expr->if;
        $test = $expr->cond;
        if ($integerTerm && $test instanceof Expr\BinaryOp\Identical && $test->left instanceof Expr\Variable
            && $this->isNull($test->right) && $read instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($read)
            && $expr->else instanceof Expr\Variable && $expr->else->name === $test->left->name
            && $this->context->getMaterializedExpression($test) === null
            && $this->context->getMaterializedExpression($expr->else) === null
            && ($local = $this->rowLocal($test->left)) !== null) {
            return 'typephp_integer_dim(' . $local . '.unwrap_ptr(), {' . $this->parseIdentifier($read) . ', true})';
        }
        if ($integerTerm && $read instanceof Expr\ArrayDimFetch && $read->var instanceof Expr\ConstFetch
            && $read->dim instanceof Expr\Variable && $test instanceof Expr\Isset_ && count($test->vars) === 1
            && ($check = $test->vars[0]) instanceof Expr\ArrayDimFetch && $check->var instanceof Expr\ConstFetch
            && $check->var->name->getType() === $read->var->name->getType()
            && $check->var->name->toString() === $read->var->name->toString()
            && $check->dim instanceof Expr\Variable && $check->dim->name === $read->dim->name
            && $this->isHoistSafeConstFetch($read->var)
            && ($name = $this->resolveGlobalFoldableConstantName($read->var)) !== null && $this->hasConstant($name)
            && $this->getConstantType($name) === Type::VAR
            && $expr->else instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->else)
            && ($this->isNativeIntegerValue($read->dim) || $this->isPureCompositionValue($read->dim, Type::STR))) {
            foreach ([$test, $read, $read->var, $read->dim, $check, $check->var, $check->dim] as $node) {
                if ($this->context->getMaterializedExpression($node) !== null) {
                    return null;
                }
            }
            return 'typephp_integer_dim(php::detail::probeDim(' . $this->parseIdentifier($read->var)
                . '.unwrap_ptr(), ' . $this->parseIdentifier($read->dim) . '), {'
                . $this->parseIdentifier($expr->else) . ', true})';
        }
        if ($integerTerm && $read instanceof Expr\ArrayDimFetch && $test instanceof Expr\Isset_
            && count($test->vars) === 1 && $expr->else instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->else)
            && $this->context->getMaterializedExpression($test) === null
            && ($index = $this->repeatedPropertyIndex($read, $test->vars[0])) !== null) {
            return 'typephp_integer_dim(php::detail::probePropertyIndex(' . $index . '), {'
                . $this->parseIdentifier($expr->else) . ', true})';
        }
        if (!$read instanceof Expr\ArrayDimFetch || !$read->var instanceof Expr\Variable
            || !$read->dim instanceof Expr\Variable || !$this->isPureCompositionValue($read->var, Type::ARRAY)
            || !$expr->else instanceof Node\Scalar\Int_ || !$this->isNativeIntegerValue($expr->else)
            || $this->isWasiTarget() || $this->debug || $this->getTypedArrayAccessDefinition($read) !== null
            || $this->context->getMaterializedExpression($test) !== null
            || ($args = $this->mixedDimensionReadArguments($read, allowArray: true)) === null) {
            return null;
        }
        if ($test instanceof Expr\Isset_ && count($test->vars) === 1 && $test->vars[0] instanceof Expr\ArrayDimFetch) {
            $base = $test->vars[0]->var;
            $key = $test->vars[0]->dim;
            $keepNull = 'false';
        } elseif ($this->isContextBuiltinCall($test, 'array_key_exists', 2, 2) && !$test->getAttribute('typephpAsync')) {
            $base = $test->args[1]->value;
            $key = $test->args[0]->value;
            $keepNull = 'true';
        } else {
            return null;
        }
        if (!$base instanceof Expr\Variable || $base->name !== $read->var->name
            || !$key instanceof Expr\Variable || $key->name !== $read->dim->name
            || $this->context->getMaterializedExpression($key) !== null
            || $this->context->getMaterializedExpression($base) !== null) {
            return null;
        }
        if ($integerTerm) {
            // Only isset treats a present null like a missing key. Leave
            // array_key_exists to the ordinary value selection and conversion.
            if ($keepNull === 'true') {
                return null;
            }
            return 'typephp_integer_dim(php::detail::probeDim(' . $this->parseIdentifier($base)
                . '.const_ptr(), ' . $this->parseIdentifier($key) . '), {'
                . $this->parseIdentifier($expr->else) . ', true})';
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        return 'typephp_select_dim<' . $keepNull . '>(' . $args . ', ' . $this->parseIdentifier($expr->else) . ')';
    }

    protected function parseTernary(Expr\Ternary $expr): string
    {
        // Boxing a Native pointer as a Zend value can silently select the
        // C++ bool constructor. Require a common pointer type before lowering.
        $nativeClass = $this->detectClassOfExpr($expr);
        $nativeSelection = $this->isNativeObjectClass($nativeClass);
        if (!$nativeSelection && ($this->isNativeObjectClass($this->detectClassOfExpr($expr->if ?? $expr->cond))
            || $this->isNativeObjectClass($this->detectClassOfExpr($expr->else)))) {
            $this->fatalError($expr, 'Native object ternary branches require a common Native class or null');
        }
        if ($expr->if === null) {
            return $this->parseValueSelection($expr, $expr->cond, $expr->else, self::OP_NOT_EMPTY);
        }
        $this->assertExprCanBeUsedAsCondition($expr->cond, 'ternary condition');
        $this->assertExprCanBeUsedAsValue($expr->if, 'ternary branch');
        $this->assertExprCanBeUsedAsValue($expr->else, 'ternary branch');
        if (($selected = $this->selectedLocalOffset($expr)) !== null) {
            return $selected;
        }
        $ifType = $this->detectTypeOfExpr($expr->if);
        $elseType = $this->detectTypeOfExpr($expr->else);
        $typeChanged = !$nativeSelection && $ifType !== $elseType;
        [$cond, $condBeforeStmts, $condAfterStmts] = $this->captureStmtLines(
            fn() => $this->tryFieldCast($expr->cond, Type::BOOL) ?? $this->parseExprAsValue($expr->cond),
        );
        [$if, $ifBeforeStmts, $ifAfterStmts] = $this->context->withStdBindings(
            $this->stdGuardBindings($expr->cond, true),
            fn() => $this->parseExprWithCapturedStmts($expr->if),
        );
        [$else, $elseBeforeStmts, $elseAfterStmts] = $this->context->withStdBindings(
            $this->stdGuardBindings($expr->cond, false),
            fn() => $this->parseExprWithCapturedStmts($expr->else),
        );

        if ($nativeSelection) {
            $pointerType = $this->getNativeStorageType($nativeClass);
            if ($this->isNull($expr->if)) {
                $if = $this->nativeNull($nativeClass);
            } else {
                $if = 'static_cast<' . $pointerType . '>(' . $if . ')';
            }
            if ($this->isNull($expr->else)) {
                $else = $this->nativeNull($nativeClass);
            } else {
                $else = 'static_cast<' . $pointerType . '>(' . $else . ')';
            }
        }

        $hasBranchStmts = $condBeforeStmts || $condAfterStmts || $ifBeforeStmts || $ifAfterStmts || $elseBeforeStmts || $elseAfterStmts;
        $ifStorageType = $this->getLoweredExpressionType($expr->if);
        $elseStorageType = $this->getLoweredExpressionType($expr->else);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $nativeSelection
            ? $this->getNativeStorageType($nativeClass)
            : ($typeChanged ? Type::VAR : ($ifStorageType === $elseStorageType ? $ifStorageType : null)));
        if (!$hasBranchStmts && $typeChanged) {
            // Box a literal from its stable zend_string directly, without
            // copying through a second Variant on each iteration.
            if (!$this->isWasiTarget() && !$this->noLiteralStrings && $this->context->inContinuableLoop) {
                if ($expr->if instanceof Node\Scalar\String_ && str_starts_with($if, self::LITERAL_STRING_GETTER . '(')) {
                    $if = $this->literalStringPointer($if);
                }
                if ($expr->else instanceof Node\Scalar\String_ && str_starts_with($else, self::LITERAL_STRING_GETTER . '(')) {
                    $else = $this->literalStringPointer($else);
                }
            }
            $if = 'php::Var(' . $if . ')';
            $else = 'php::Var(' . $else . ')';
        } elseif (!$hasBranchStmts && !$nativeSelection && $ifType === $elseType
            && $ifType === Type::STR && $ifStorageType !== $elseStorageType) {
            $if = $this->convertExprFromType(Type::STR, $if, $ifStorageType);
            $else = $this->convertExprFromType(Type::STR, $else, $elseStorageType);
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        }
        if ($hasBranchStmts) {
            // REF and VOID are expression implementation types, not valid
            // by-value result types for the materializing lambda.
            $ternaryType = $nativeSelection
                ? $this->getNativeStorageType($nativeClass)
                : $this->getSelectionStorageType($this->getNormalAssignType($typeChanged ? Type::VAR : $ifType));
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, $ternaryType);
            $code = '[&]() -> ' . $ternaryType . ' {' . PHP_EOL;
            $this->indentLevel++;
            $code .= $this->formatCapturedStmtLines($condBeforeStmts);
            if ($condAfterStmts) {
                $condTmpVar = $this->addTmpVar(Type::VAR);
                $code .= $this->getIndent() . "{$condTmpVar} = {$cond};" . PHP_EOL;
                $code .= $this->formatCapturedStmtLines($condAfterStmts);
                $cond = $condTmpVar;
            }
            $cond = $this->convertConditionExpr($expr->cond, $cond);
            $code .= $this->getIndent() . 'if (' . $cond . ') {' . PHP_EOL;
            $this->indentLevel++;
            $code .= $this->formatTernaryReturn($expr->if, $if, $ifBeforeStmts, $ifAfterStmts, $ternaryType, $ifType, $nativeClass);
            $this->indentLevel--;
            $code .= $this->getIndent() . '} else {' . PHP_EOL;
            $this->indentLevel++;
            $code .= $this->formatTernaryReturn($expr->else, $else, $elseBeforeStmts, $elseAfterStmts, $ternaryType, $elseType, $nativeClass);
            $this->indentLevel--;
            $code .= $this->getIndent() . '}' . PHP_EOL;
            $this->indentLevel--;
            $code .= $this->getIndent() . '}()';
            return $code;
        }
        // A native scalar selected by value can be appended without a
        // Variant temporary. PHP type declarations alone cannot prove this.
        if (!$typeChanged && $this->isNativeType($ifType)
            && $this->getNativeScalarOperandType($expr->if, $if) === $ifType
            && $this->getNativeScalarOperandType($expr->else, $else) === $ifType) {
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        }
        $cond = $this->convertConditionExpr($expr->cond, $cond);
        return '(' . $cond . ') ? (' . $if . ') : (' . $else . ')';
    }

    protected function formatTernaryReturn(
        NodeAbstract $valueExpr,
        string $value,
        array $beforeStmts,
        array $afterStmts,
        string $returnType,
        string $valueType,
        string $nativeClass = '',
    ): string
    {
        $code = $this->formatCapturedStmtLines($beforeStmts);
        $returnsReference = $valueType === Type::REF
            || ($valueExpr instanceof Expr\CallLike && $this->resolveRefReturningCall($valueExpr) !== false);
        // A captured condition can force a typed lambda even when its branches
        // emit no statements. Typed Zend properties may still lower to Variant;
        // only a proven C++ storage type can cross this return boundary directly.
        // Object's converting constructor preserves null at the return
        // boundary; a PHP object cast would replace it with stdClass.
        if ($nativeClass === '' && $returnType !== Type::VAR && $returnType !== Type::OBJECT
            && ($beforeStmts || $afterStmts || $this->getLoweredExpressionType($valueExpr) !== $returnType)) {
            $value = $this->convertExprFromType($returnType, $value, $this->getLoweredExpressionType($valueExpr));
        }
        if ($afterStmts || $returnsReference) {
            if ($nativeClass !== '') {
                $tmpVar = $this->genTmpVarName();
                $this->addLocalVar($tmpVar, $returnType);
                $this->addNativeObject($tmpVar, $nativeClass);
            } else {
                $tmpVar = $this->addTmpVar($returnType);
            }
            $code .= $this->getIndent() . "{$tmpVar} = {$value};" . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($afterStmts);
            $code .= $this->getIndent() . 'return ' . $tmpVar . ';' . PHP_EOL;
        } else {
            $code .= $returnType === Type::VAR
                ? $this->getIndent() . 'return php::Var(' . $value . ');' . PHP_EOL
                : $this->getIndent() . 'return ' . $value . ';' . PHP_EOL;
        }
        return $code;
    }

    protected function parseMatch(Expr\Match_ $expr, ?array $callback = null, ?callable $writeArm = null): string
    {
        $nativeClass = $writeArm === null ? $this->detectClassOfExpr($expr) : '';
        $nativeSelection = $this->isNativeObjectClass($nativeClass);
        $conditionNativeClass = $this->detectClassOfExpr($expr->cond);
        $nativeCondition = $this->isNativeObjectClass($conditionNativeClass);
        if ($writeArm === null && $this->nativeEnumDeclarations && !$nativeSelection) {
            foreach ($expr->arms as $arm) {
                if ($this->isNativeEnum($this->detectClassOfExpr($arm->body))) {
                    $this->fatalError($arm->body, 'Native enum match arms must have a common enum type or null');
                }
            }
        }
        if ($writeArm !== null) {
            $returnType = Type::VOID;
        } elseif ($callback !== null) {
            $returnType = $this->nativeCallbackType($callback);
        } elseif ($nativeSelection) {
            $returnType = $this->getNativeStorageType($nativeClass);
        } else {
            $inferredType = $this->detectTypeOfExpr($expr);
            $returnType = $this->getSelectionStorageType($this->getNormalAssignType($inferredType));
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $returnType);
        $this->assertExprCanBeUsedAsValue($expr->cond, 'match condition');
        [$var, $subjectBefore, $subjectAfter] = $this->parseExprWithCapturedStmts($expr->cond);
        $this->appendCapturedStmtLinesToContext($subjectBefore);
        $conditionType = $this->getMatchScalarStorageType($expr->cond);
        $local = $this->isVarExpr($expr->cond);
        if ($local && !$this->hasVar($var)) {
            $this->errorUndefinedVariable($expr->cond);
        }
        $caseValues = null;
        if (!$nativeCondition && $conditionType === Type::VAR && !$subjectBefore && !$subjectAfter
            && $this->canOptimizeRowBuiltins() && ($plan = $this->literalMatchDispatch($expr, $var)) !== null) {
            [$var, $caseValues] = $plan;
        } elseif (!$local) {
            if ($nativeCondition) {
                $tmpVar = $this->genTmpVarName();
                $this->addLocalVar($tmpVar, $this->getNativeStorageType($conditionNativeClass));
                $this->addNativeObject($tmpVar, $conditionNativeClass);
            } else {
                $tmpVar = $this->addTmpVar($conditionType);
            }
            $this->addBeforeStmtLine($tmpVar . ' = ' . $var . ';');
            $var = $tmpVar;
        }
        $this->appendCapturedStmtLinesToContext($subjectAfter);
        if ($conditionType === Type::INT) {
            $caseValues = $this->getNativeMatchCaseValues($expr);
        }

        if ($this->isNativeEnum($conditionNativeClass)) {
            $caseValues = $this->nativeEnumMatchCases($expr, $conditionNativeClass);
        }
        $emitArm = $writeArm ?? fn(Expr $body) => $callback !== null
            ? $this->nativeCallbackArm($body, $callback)
            : $this->formatMatchReturn($body, $nativeClass, $returnType);
        $code = '[&]() -> ' . $returnType . ' {' . PHP_EOL;
        $code .= $this->withIndentedBlock(function () use (
            $expr, $var, $nativeCondition, $conditionNativeClass, $emitArm,
            $nativeSelection, $returnType, $conditionType, $caseValues,
        ): string {
            $code = '';
            $default = null;
            foreach ($expr->arms as $arm) {
                if ($arm->conds === null) {
                    $default = $arm->body;
                    continue;
                }
                if ($caseValues !== null) {
                    continue;
                }
                $matched = $this->genTmpVarName();
                $code .= $this->getIndent() . 'bool ' . $matched . ' = false;' . PHP_EOL;
                foreach ($arm->conds as $cond) {
                    $this->assertExprCanBeUsedAsValue($cond, 'match arm condition');
                    [$condValue, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($cond);
                    $code .= $this->getIndent() . 'if (!' . $matched . ') {' . PHP_EOL;
                    $code .= $this->withIndentedBlock(function () use (
                        $cond, $condValue, $beforeStmts, $afterStmts,
                        $nativeCondition, $conditionNativeClass, $var, $matched, $conditionType,
                    ): string {
                        $code = $this->formatCapturedStmtLines($beforeStmts);
                        $armType = $this->getMatchScalarStorageType($cond);
                        // A CV subject is read after the arm condition executes.
                        // C++ == and function arguments do not enforce that order.
                        if ($afterStmts || ($conditionType !== Type::VAR
                            && !$this->isVarExpr($cond)
                            && !$cond instanceof Node\Scalar && !$cond instanceof Expr\ConstFetch)) {
                            $condClass = $this->detectClassOfExpr($cond);
                            if ($nativeCondition && $this->isNativeObjectClass($condClass)) {
                                $condTmpVar = $this->genTmpVarName();
                                $this->addLocalVar($condTmpVar, $this->getNativeStorageType($condClass));
                                $this->addNativeObject($condTmpVar, $condClass);
                            } else {
                                $condTmpVar = $this->addTmpVar($armType);
                            }
                            $code .= $this->getIndent() . "{$condTmpVar} = {$condValue};" . PHP_EOL;
                            $code .= $this->formatCapturedStmtLines($afterStmts);
                            $condValue = $condTmpVar;
                        }
                        if ($nativeCondition) {
                            $condClass = $this->detectClassOfExpr($cond);
                            if ($this->isNull($cond)) {
                                $comparison = $var . ' == ' . $this->nativeNull($conditionNativeClass);
                            } elseif ($this->isNativeObjectClass($condClass)
                                && ($this->isObjectClassStaticallyAssignableTo($condClass, $conditionNativeClass)
                                    || $this->isObjectClassStaticallyAssignableTo($conditionNativeClass, $condClass))
                            ) {
                                $comparison = $var . ' == ' . $condValue;
                            } else {
                                // PHP match uses strict identity. An unrelated Native
                                // pointer or a Zend value can never be identical, but
                                // its expression must still be evaluated for effects.
                                $comparison = '(static_cast<void>(' . $condValue . '), false)';
                            }
                            $code .= $this->getIndent() . $matched . ' = (' . $comparison . ');' . PHP_EOL;
                        } else {
                            if ($conditionType !== Type::VAR && $armType !== Type::VAR) {
                                // PHP strict identity never promotes int/float/bool.
                                // Retain evaluation of a mismatched arm for effects.
                                $comparison = $conditionType === $armType
                                    ? '(' . $var . ') == (' . $condValue . ')'
                                    : '(static_cast<void>(' . $condValue . '), false)';
                            } else {
                                $comparison = 'php::same(' . $var . ', ' . $condValue . ')';
                            }
                            $code .= $this->getIndent() . $matched . ' = ' . $comparison . ';' . PHP_EOL;
                        }
                        return $code;
                    });
                    $code .= $this->getIndent() . '}' . PHP_EOL;
                }
                $code .= $this->getIndent() . 'if (' . $matched . ') {' . PHP_EOL;
                $code .= $this->withIndentedBlock(
                    fn() => $emitArm($arm->body),
                );
                $code .= $this->getIndent() . '}' . PHP_EOL;
            }

            $emitDefault = function () use ($default, $emitArm, $nativeSelection, $returnType): string {
                if ($default !== null) {
                    return $emitArm($default);
                }
                $throw = 'php::throwException("UnhandledMatchError", "Unhandled match case");' . PHP_EOL;
                if ($returnType === Type::VOID) {
                    return $this->getIndent() . $throw;
                }
                if (!$nativeSelection && $returnType === Type::VAR) {
                    return $this->getIndent() . 'return ' . $throw;
                }
                return $this->getIndent() . $throw . $this->getIndent() . 'return {};' . PHP_EOL;
            };
            if ($caseValues !== null) {
                return $this->formatNativeMatchArms($expr, $var, $caseValues, $emitArm, $emitDefault);
            }
            return $code . $this->getIndent() . '{' . PHP_EOL
                . $this->withIndentedBlock($emitDefault)
                . $this->getIndent() . '}' . PHP_EOL;
        });
        $code .= $this->getIndent() . '}()';

        return $code;
    }

    /** Strict scalar comparison shared by match arms and literal membership tests. */
    private function literalIdentityTest(Expr $label): ?string
    {
        if ($this->context->getMaterializedExpression($label) !== null) {
            return null;
        }
        if ($label instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($label)) {
            return '(Z_TYPE_P(subject) == IS_LONG && Z_LVAL_P(subject) == ' . $this->parseIdentifier($label) . ')';
        }
        if ($label instanceof Node\Scalar\String_ && StringLiteralGenerator::fitsLiteral($label->value)) {
            return '(Z_TYPE_P(subject) == IS_STRING && zend_string_equals_literal(Z_STR_P(subject), '
                . $this->genCharPtr($label->value, true) . '))';
        }
        if ($this->isNull($label)) {
            return 'Z_TYPE_P(subject) == IS_NULL';
        }
        if (($bool = $this->nativeBoolLiteral($label)) !== null) {
            return 'Z_TYPE_P(subject) == ' . ($bool === 'true' ? 'IS_TRUE' : 'IS_FALSE');
        }
        return null;
    }

    /**
     * Only literal conditions may be tested on a borrowed slot. Keep source
     * order for duplicate labels. The default is evaluated after every test.
     * @return array<int, string>|null Tests by arm index, excluding default.
     */
    private function literalMatchTests(Expr\Match_ $expr): ?array
    {
        $conditions = [];
        foreach ($expr->arms as $index => $arm) {
            if ($arm->conds === null) {
                continue;
            }
            $tests = [];
            foreach ($arm->conds as $label) {
                if (($test = $this->literalIdentityTest($label)) === null) {
                    return null;
                }
                $tests[] = $test;
            }
            $conditions[$index] = implode(' || ', $tests);
        }
        return $conditions ?: null;
    }

    /** @return array{string, array<int, list<int>>}|null */
    private function literalMatchDispatch(Expr\Match_ $expr, string $read): ?array
    {
        $source = $expr->cond;
        $input = null;
        $path = null;
        if ($this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        if ($source instanceof Expr\ArrayDimFetch) {
            if (($path = $this->rowFieldPath($source, $input)) === null) {
                return null;
            }
        } elseif (!$this->isPlainMixedLocal($source, $read)) {
            return null;
        }
        if (($tests = $this->literalMatchTests($expr)) === null) {
            return null;
        }
        $cases = [];
        $dispatch = '';
        foreach ($tests as $index => $test) {
            $dispatch .= 'if (' . $test . ') return ' . $index . '; ';
            $cases[$index] = [$index];
        }
        // Save only the index before an arm can call PHP or change the row.
        $indexVar = $this->addTmpVar(Type::INT);
        $dispatch .= 'return -1;';
        if ($path === null) {
            $this->addBeforeStmtLine($indexVar . ' = [](const zval *subject) { ' . $dispatch
                . ' }(' . $read . '.unwrap_ptr());');
        } else {
            // Non-array receivers need the ordinary read. Retain objects and
            // arrays through the arm, including temporary ArrayAccess results.
            if ($source->var instanceof Expr\Variable && ($args = $this->mixedDimensionReadArguments($source)) !== null) {
                $read = $this->selectionOffsetRead($source, $args, false) ?? $read;
            }
            $owned = $this->addTmpVar(Type::VAR);
            $this->addBeforeStmtLine($indexVar . ' = [](const zval *subject, auto fallback) { '
                . 'if (UNEXPECTED(!subject || subject == php::undef() || Z_TYPE_P(subject) >= IS_ARRAY)) subject = fallback(); '
                . $dispatch . ' }(php::detail::probeDim(' . $input . '.unwrap_ptr(), ' . $path . '), '
                . '[&]() { ' . $owned . ' = ' . $read . '; return ' . $owned . '.unwrap_ptr(); });');
            $this->addAfterStmtLine('if (UNEXPECTED(Z_REFCOUNTED_P(' . $owned . '.ptr()))) '
                . $this->getTemporaryCleanup($owned));
        }
        return [$indexVar, $cases];
    }

    private function getMatchScalarStorageType(NodeAbstract $expr): string
    {
        $type = $this->getLoweredExpressionType($expr);
        // Use emitted storage, not inferred PHP types: Zend calls, references,
        // varint arithmetic and Big-number payloads must retain boxed identity.
        return in_array($type, [Type::INT, Type::FLOAT, Type::BOOL], true) ? $type : Type::VAR;
    }

    /** @return array<int, list<int>>|null */
    private function getNativeMatchCaseValues(Expr\Match_ $expr, int $minimum = 3): ?array
    {
        $values = [];
        $seen = [];
        foreach ($expr->arms as $index => $arm) {
            if ($arm->conds === null) {
                continue;
            }
            foreach ($arm->conds as $condition) {
                $value = $this->nativeSwitchCaseValue($condition);
                if ($value === null || isset($seen[$value])) {
                    return null;
                }
                $seen[$value] = true;
                $values[$index][] = $value;
            }
        }
        // Tiny groups already inline into cheap comparisons. A switch can
        // inhibit their simplification when nested inside another match.
        return count($seen) >= $minimum ? $values : null;
    }

    /** @return array<int, list<string>>|null */
    private function nativeEnumMatchCases(Expr\Match_ $expr, string $class): ?array
    {
        $values = $seen = [];
        foreach ($expr->arms as $index => $arm) {
            foreach ($arm->conds ?? [] as $condition) {
                if (!$condition instanceof Expr\ClassConstFetch || !$condition->name instanceof Node\Identifier
                    || strcasecmp($this->nativeEnumTarget($condition->class), $class) !== 0
                    || !array_key_exists($name = $condition->name->name, $this->getClass($class)->enumCases)
                    || isset($seen[$name])) {
                    return null;
                }
                $values[$index][] = $this->nativeEnumCase($class, $name);
                $seen[$name] = true;
            }
        }
        return $values ?: null;
    }

    /** @param array<int, list<int|string>> $caseValues */
    private function formatNativeMatchArms(
        Expr\Match_ $expr,
        string $var,
        array $caseValues,
        callable $emitArm,
        callable $emitDefault,
    ): string {
        $code = $this->getIndent() . 'switch (' . $var . ') {' . PHP_EOL;
        $code .= $this->withIndentedBlock(function () use ($expr, $caseValues, $emitArm, $emitDefault): string {
            $code = '';
            foreach ($caseValues as $index => $values) {
                foreach ($values as $value) {
                    $code .= $this->getIndent() . 'case ' . (is_int($value) ? $this->genIntegerLiteral($value) : $value) . ':' . PHP_EOL;
                }
                $code .= $this->getIndent() . '{' . PHP_EOL;
                $code .= $this->withIndentedBlock(
                    fn() => $emitArm($expr->arms[$index]->body),
                );
                $code .= $this->getIndent() . '}' . PHP_EOL;
            }
            // Both explicit defaults and UnhandledMatchError cover the remaining enum cases.
            return $code . $this->getIndent() . 'default: {' . PHP_EOL
                . $this->withIndentedBlock($emitDefault)
                . $this->getIndent() . '}' . PHP_EOL;
        });
        return $code . $this->getIndent() . '}' . PHP_EOL;
    }

    protected function formatMatchReturn(NodeAbstract $body, string $nativeClass = '', string $returnType = Type::VAR): string
    {
        $this->assertExprCanBeUsedAsValue($body, 'match arm');
        if ($body instanceof Expr\Throw_) {
            // parseThrow materializes its operand before cleaning up temporaries.
            [$value, $beforeStmts] = $this->parseExprWithCapturedStmts($body);
            $code = $this->formatCapturedStmtLines($beforeStmts);
            if ($nativeClass !== '') {
                $code .= $this->getIndent() . $value . ';' . PHP_EOL;
                $code .= $this->getIndent() . 'return {};' . PHP_EOL;
            } elseif ($returnType === Type::VAR) {
                $code .= $this->getIndent() . 'return ' . $value . ';' . PHP_EOL;
            } else {
                $code .= $this->getIndent() . $value . ';' . PHP_EOL;
                $code .= $this->getIndent() . 'return {};' . PHP_EOL;
            }
            return $code;
        }
        [$value, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($body);
        if ($nativeClass !== '' && $this->isNull($body)) {
            $value = $this->nativeNull($nativeClass);
        } elseif ($nativeClass === '' && $returnType !== Type::VAR && $returnType !== Type::OBJECT) {
            $provenType = $this->getLoweredExpressionType($body);
            if ($provenType === null && $this->isVarExpr($body) && is_string($body->name) && $this->hasVar($body->name)) {
                $provenType = $this->getVarType($body->name);
            }
            if ($provenType !== $returnType) {
                $value = $this->convertExprFromType($returnType, $value);
            }
        }
        $code = $this->formatCapturedStmtLines($beforeStmts);
        if ($afterStmts) {
            if ($nativeClass !== '') {
                $tmpVar = $this->genTmpVarName();
                $this->addLocalVar($tmpVar, $this->getNativeStorageType($nativeClass));
                $this->addNativeObject($tmpVar, $nativeClass);
            } else {
                $tmpVar = $this->addTmpVar($returnType);
            }
            $code .= $this->getIndent() . "{$tmpVar} = {$value};" . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($afterStmts);
            $code .= $this->getIndent() . 'return ' . $tmpVar . ';' . PHP_EOL;
        } else {
            $code .= $this->getIndent() . 'return ' . $value . ';' . PHP_EOL;
        }
        return $code;
    }


    /** Ordinary callback reads must report missing keys when a guarded loop falls back. */
    private function callbackOffsetRead(Expr\ArrayDimFetch $field): ?string
    {
        if ($this->noLiteralStrings || $this->isArrayDimFetchUpdate($field) || !$this->isRowFieldKey($field->dim)
            || ($args = $this->mixedDimensionReadArguments($field, allowArray: true)) === null) {
            return null;
        }
        return $this->selectionOffsetRead($field, $args, false);
    }

    /**
     * A direct read must distinguish a missing bucket from a stored null.
     * Never keep a borrowed slot across a call to the error handler.
     */
    private function selectionOffsetRead(Expr\ArrayDimFetch $field, string $args, bool $nullTest): ?string
    {
        if (!$field->var instanceof Expr\Variable || !$this->isRowFieldKey($field->dim)) {
            return null;
        }
        $key = $this->parseIdentifier($field->dim);
        $warning = $field->dim instanceof Node\Scalar\Int_
            ? '"Undefined array key " ZEND_LONG_FMT, static_cast<php::Int>(' . $key . ')'
            : '"Undefined array key \"%s\"", (' . $key . ').data()';
        return 'typephp_detail::consumeValue([](const zval *slot) { '
            . 'if (UNEXPECTED(slot == php::undef())) { zend_error(E_WARNING, ' . $warning . '); '
            . 'php::throwErrorIfOccurred(); return ' . ($nullTest ? 'true' : 'php::Var(nullptr)') . '; } '
            . 'return ' . ($nullTest ? 'Z_TYPE_P(slot) == IS_NULL' : 'php::copyValue(*slot)') . '; }, ' . $args . ')';
    }

    private function lazyOffsetSelection(NodeAbstract $expr, Expr $left, Expr $right, string $op): ?string
    {
        if (!$left instanceof Expr\ArrayDimFetch || !$this->isRowFieldKey($left->dim)
            || !$left->var instanceof Expr\Variable || !$this->isPureCompositionValue($left->var, Type::ARRAY)
            || $this->noLiteralStrings || $this->isWasiTarget() || $this->functionDef?->generator
            || $right instanceof Expr\Throw_ || $this->context->getMaterializedExpression($left->dim) !== null
            || ($args = $this->mixedDimensionReadArguments($left, exactStringKey: true, allowArray: true)) === null) {
            return null;
        }
        // Keep fallback statements inside the lazy branch, and snapshot
        // their value before any temporary receiver is released.
        [$other, $before, $after] = $this->parseExprWithCapturedStmts($right);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        $body = $this->formatCapturedStmtLines($before);
        if ($after) {
            $tmp = $this->genTmpVarName();
            $body .= 'auto ' . $tmp . ' = php::copyValue(' . $other . '); '
                . $this->formatCapturedStmtLines($after) . 'return ' . $tmp . ';';
        } elseif ($right->getAttribute(self::ATTR_OWNED_RESULT, false) && $this->getLoweredExpressionType($right) === Type::VAR) {
            $body .= 'return ' . $other . ';';
        } else {
            $body .= 'return php::copyValue(' . $other . ');';
        }
        $helper = $op === self::OP_NOT_EMPTY ? 'typephp_truthy_dim' : 'typephp_coalesced_dim';
        return $helper . '(' . $args . ', [&]() { ' . $body . ' })';
    }

    protected function parseValueSelection(NodeAbstract $expr, Expr $left, Expr $right, string $op): string
    {
        $this->assertExprCanBeUsedAsValue($left, 'selection value');
        $this->assertExprCanBeUsedAsValue($right, 'selection value');
        $nativeClass = $this->detectClassOfExpr($expr);
        if ($this->isNativeObjectClass($nativeClass)) {
            return $this->parseNativeValueSelection($left, $right, $nativeClass);
        }
        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            $type = $this->getCoalesceResultType($expr);
            $nativeProperty = $left instanceof Expr\PropertyFetch
                && $this->isNativeObjectClass($this->detectClassOfExpr($left->var));
            if (!$nativeProperty) {
                if ($type === Type::VAR && $right instanceof Expr\Ternary
                    && ($selection = $this->lazyOffsetSelection($expr, $left, $right, $op)) !== null) {
                    return $selection;
                }
                return $this->parseCoalesceSelection($expr, $type);
            }
        } elseif ($op === self::OP_NOT_EMPTY
            && ($selection = $this->lazyOffsetSelection($expr, $left, $right, $op)) !== null) {
            return $selection;
        }
        $leftType = $this->detectTypeOfExpr($left);
        $propertyArray = $this->getTypedArrayPropertyReadDefinition($left);
        $simpleShorthand = $op === self::OP_NOT_EMPTY
            && ($this->isVarExpr($left) || $propertyArray !== null)
            && $leftType !== Type::REF;
        if ($simpleShorthand) {
            $leftExpr = $this->parseIdentifier($left);
            if ($propertyArray !== null) {
                $temporary = $this->addTmpVar($propertyArray['type']);
                $this->materializeStatementTemporary($temporary, $leftExpr);
                $leftExpr = $temporary;
            } else {
                $this->checkVarMustExist($left, $leftExpr);
            }
            // A local variable is already a stable value. Avoid routing it
            // through the generic operation-chain walker, which otherwise
            // copies the value into a Variant result before testing it.
            $condExpr = $this->convertConditionExpr($left, $leftExpr);
        } elseif ($op === self::OP_NOT_EMPTY && $left instanceof Expr\ArrayDimFetch
            && ($args = $this->mixedDimensionReadArguments($left)) !== null) {
            // Shorthand ?: reads the offset once. A presence probe would call
            // ArrayAccess::offsetExists() instead of offsetGet().
            $leftExpr = $this->addTmpVar(Type::VAR);
            $read = $this->selectionOffsetRead($left, $args, false) ?? $this->parseExprAsValue($left);
            $this->materializeStatementTemporary($leftExpr, $read);
            $condExpr = $this->convertBoolExpr($leftExpr, Type::VAR);
        } else {
            // The presence check already evaluates the receiver and keys.
            // Lower the value separately only for a direct slot without a result.
            $condExpr = $this->parseChainedExpr($left, $op, true);
            $leftExpr = $left->getAttribute('chainOpResult') ?? $this->parseIdentifier($left);
            if ($op === self::OP_NOT_EMPTY
                && in_array($leftType, [Type::BIGINT, Type::BIGFLOAT, Type::DECIMAL], true)) {
                $condExpr = '((' . $condExpr . '), ' . $this->convertBoolExpr($leftExpr, $leftType) . ')';
            }
        }

        [$rightExpr, $rightBeforeStmts, $rightAfterStmts] = $this->captureStmtLines(
            fn() => $this->parseIdentifier($right),
        );
        $this->checkVarMustExist($right, $rightExpr);

        if ($simpleShorthand && !$rightBeforeStmts && !$rightAfterStmts) {
            // C++'s conditional operator evaluates the condition first and
            // only the selected branch. Explicit Variant materialization is
            // needed when the PHP branch types differ; otherwise C++ could
            // choose a common scalar type (for example bool -> int).
            $rightType = $this->detectTypeOfExpr($right);
            if ($leftType !== $rightType) {
                $leftExpr = 'php::Var(' . $leftExpr . ')';
                $rightExpr = 'php::Var(' . $rightExpr . ')';
            }
            return '(' . $condExpr . ') ? (' . $leftExpr . ') : (' . $rightExpr . ')';
        }

        $tmpVar = $this->addTmpVar(Type::VAR);
        $comment = $this->debug
            ? $this->formatCppLineComment('Expr: ', $this->printer->prettyPrintExpr($expr)) . PHP_EOL
            : '';
        if ($rightBeforeStmts || $rightAfterStmts) {
            $code = $comment .
                'if (' . $condExpr . ') {' . PHP_EOL .
                $this->getIndent() . $tmpVar . ' = ' . $leftExpr . ';' . PHP_EOL .
                '} else {' . PHP_EOL;
            if ($rightBeforeStmts) {
                $code .= $this->getIndent() . implode(PHP_EOL . $this->getIndent(), $rightBeforeStmts) . PHP_EOL;
            }
            if ($rightAfterStmts) {
                $rightTmpVar = $this->addTmpVar(Type::VAR);
                $code .= $this->getIndent() . $rightTmpVar . ' = ' . $rightExpr . ';' . PHP_EOL;
                $code .= $this->getIndent() . implode(PHP_EOL . $this->getIndent(), $rightAfterStmts) . PHP_EOL;
                $code .= $this->getIndent() . $tmpVar . ' = ' . $rightTmpVar . ';' . PHP_EOL;
            } else {
                $code .= $this->getIndent() . $tmpVar . ' = ' . $rightExpr . ';' . PHP_EOL;
            }
            $code .= '}';
        } else {
            // This path materializes a Variant result. Both operands must
            // have that C++ type: Variant and const String (empty_string)
            // otherwise admit conversions in both directions for ?:.
            $code = $comment .
                $tmpVar . ' = ' . $condExpr . ' ? php::Var(' . $leftExpr . ') : php::Var(' . $rightExpr . ');';
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        $this->context->registerMaterializedExpression($expr, $tmpVar, $code);

        return $tmpVar;
    }

    protected function parseNativeValueSelection(Expr $left, Expr $right, string $nativeClass): string
    {
        $pointerType = $this->getNativeStorageType($nativeClass);
        [$leftValue, $leftBefore, $leftAfter] = $this->parseExprWithCapturedStmts($left);
        [$rightValue, $rightBefore, $rightAfter] = $this->parseExprWithCapturedStmts($right);
        if ($this->isNull($left)) {
            $leftValue = $this->nativeNull($nativeClass);
        }
        if ($this->isNull($right)) {
            $rightValue = $this->nativeNull($nativeClass);
        }

        $leftTmp = $this->genTmpVarName();
        $this->addLocalVar($leftTmp, $pointerType);
        $this->addNativeObject($leftTmp, $nativeClass);

        $code = '[&]() -> ' . $pointerType . ' {' . PHP_EOL;
        $this->indentLevel++;
        $code .= $this->formatCapturedStmtLines($leftBefore);
        $code .= $this->getIndent() . $leftTmp . ' = ' . $leftValue . ';' . PHP_EOL;
        $code .= $this->formatCapturedStmtLines($leftAfter);
        $code .= $this->getIndent() . 'if (' . $leftTmp . ' != ' . $this->nativeNull($nativeClass) . ') {' . PHP_EOL;
        $this->indentLevel++;
        $code .= $this->getIndent() . 'return ' . $leftTmp . ';' . PHP_EOL;
        $this->indentLevel--;
        $code .= $this->getIndent() . '}' . PHP_EOL;
        $code .= $this->formatCapturedStmtLines($rightBefore);
        if ($rightAfter) {
            $rightTmp = $this->genTmpVarName();
            $this->addLocalVar($rightTmp, $pointerType);
            $this->addNativeObject($rightTmp, $nativeClass);
            $code .= $this->getIndent() . $rightTmp . ' = ' . $rightValue . ';' . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($rightAfter);
            $rightValue = $rightTmp;
        }
        $code .= $this->getIndent() . 'return ' . $rightValue . ';' . PHP_EOL;
        $this->indentLevel--;
        return $code . $this->getIndent() . '}()';
    }

    protected function getSelectionStorageType(string $type): string
    {
        return match ($type) {
            Type::BIGINT,
            Type::BIGFLOAT,
            Type::DECIMAL,
            Type::STREAM,
            Type::BOX => Type::VAR,
            default => $type,
        };
    }

}
