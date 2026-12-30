<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Analysis\CharacterMask;
use TypePhp\Analysis\PrintfFormat;
use TypePhp\Type;

/** Consume short arrays in loops without constructing intermediate arrays. */
trait RowBuiltinOptimizer
{
    private function rowLocal(Expr $source): ?string
    {
        if (!$source instanceof Expr\Variable || !is_string($source->name)
            || $this->getTypedArrayDefinition($source) !== null || $this->isSuperGlobal($source->name)) {
            return null;
        }
        $local = $this->parseIdentifier($source);
        return $this->isPlainMixedLocal($source, $local) ? $local : null;
    }

    /** Borrow a slot only for reads that may be replayed on a guard miss. */
    private function rowValueSlot(Expr $arg, string &$reads): ?string
    {
        if (($local = $this->rowLocal($arg)) !== null) {
            return $local . '.unwrap_ptr()';
        }
        if ($arg instanceof Expr\Variable || $arg instanceof Expr\ArrayDimFetch
            || ($arg instanceof Expr\BinaryOp\Coalesce && $arg->right instanceof Node\Scalar\String_)) {
            return $this->filterOperand($arg, $reads, allowArray: true);
        }
        return null;
    }

    private function canOptimizeRowBuiltins(): bool
    {
        return $this->context->inContinuableLoop && !$this->isWasiTarget() && !$this->isNanoMode()
            && !$this->debug && !$this->bigintTypes && !$this->decimalTypes && $this->usesNativeScalarStorage(Type::INT);
    }

    private function rowCall(Expr $call, string $name, int $min, int $max): bool
    {
        return !$call->getAttribute('typephpAsync') && $this->context->getMaterializedExpression($call) === null
            && $this->isContextBuiltinCall($call, $name, $min, $max);
    }

    /**
     * The probe must not invoke PHP or modify a value. Compile the normal
     * expression once, including its ordered temporaries, for all misses.
     */
    private function rowBuiltinFallback(
        Expr\FuncCall|Expr\BinaryOp|Expr\ArrayDimFetch|Node\Scalar\InterpolatedString $call, string $type, bool $convert,
    ): string {
        $ordinary = clone $call;
        $ordinary->setAttribute('rowBuiltinFallback', true);
        [$result, $before, $after] = $this->parseExprWithCapturedStmts($ordinary);
        if ($call instanceof Expr\ArrayDimFetch) {
            // An item view must not outlive the temporary array returned by the call.
            $result = 'php::copyValue(' . $result . ')';
        }
        if ($convert) {
            $result = $this->convertExprFromType($type, $result);
        }
        $tmp = $this->genTmpVarName();
        $call->setAttribute(self::ATTR_LOWERED_TYPE, $type);
        return '[&]() -> ' . $type . ' {' . PHP_EOL
            . $this->formatCapturedStmtLines($before)
            . $this->getIndent() . $type . ' ' . $tmp . ' = ' . $result . ';' . PHP_EOL
            . $this->formatCapturedStmtLines($after)
            . $this->getIndent() . 'return ' . $tmp . '; }';
    }

    private function guardedRowResult(
        Expr\FuncCall|Expr\BinaryOp $call, string $type, string $input, string $body, string $inputType = Type::ARRAY,
    ): string
    {
        $fallback = $this->rowBuiltinFallback($call, $type,
            $type === Type::BOOL || $type === Type::FLOAT || ($inputType !== Type::ARRAY && $type !== Type::VAR));
        $guard = match ($inputType) {
            Type::INT => 'if (!row.isInt()) return fallback(); php::Int n = Z_LVAL_P(row.unwrap_ptr()); ',
            Type::FLOAT => 'if (!row.isFloat()) return fallback(); php::Float n = Z_DVAL_P(row.unwrap_ptr()); ',
            Type::ARRAY => 'if (!row.isArray()) return fallback(); [[maybe_unused]] auto *table = row.array(); ',
        };
        $storage = Type::VAR;
        if ($inputType === Type::ARRAY && $this->getRawVarType($input) === Type::ARRAY) {
            $storage = Type::ARRAY;
            $guard = '';
        }
        return '[](const ' . $storage . ' &row, auto fallback) -> ' . $type . ' { ' . $guard . $body
            . ' }(' . $input . ', ' . $fallback . ')';
    }

    /** Use the same predicate metadata as typephp_field_is on a borrowed zval. */
    private function slotTypeTest(string $test, string $slot = 'slot'): string
    {
        return $test === 'php::fn::is_numeric_value'
            ? $test . '(' . $slot . ')' : '((' . $test . ') & (1U << Z_TYPE_P(' . $slot . '))) != 0';
    }

    /** @return array{string, string}|null Resolved builtin and its exact zval test. */
    private function rowTypeCheck(Expr $condition): ?array
    {
        if (!$condition instanceof Expr\FuncCall || !$condition->name instanceof Node\Name) {
            return null;
        }
        $name = $this->resolveStaticFunctionCallTarget($condition->name)['lower'];
        if (!str_starts_with($name, 'is_') || !$this->rowCall($condition, $name, 1, 1)) {
            return null;
        }
        $config = $this->getFuncCallConfig()[$name] ?? [];
        $test = $config['fieldTest'] ?? $this->predicateMask($config);
        return $test === null ? null : [$name, $test];
    }

    private function rowTypePredicate(Expr\FuncCall $call, Expr $value, string $test): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->noLiteralStrings || $call->getAttribute('rowBuiltinFallback')
            || $call->getAttribute('typephpAsync') || $this->context->getMaterializedExpression($call) !== null
            || !($value instanceof Expr\BinaryOp\Coalesce
                || ($value instanceof Expr\ArrayDimFetch && $value->var instanceof Expr\ArrayDimFetch))) {
            return null;
        }
        $code = '';
        if (($slot = $this->filterOperand($value, $code)) === null) {
            return null;
        }
        return '[&]() { ' . $code . 'return [](const zval *slot, auto fallback) -> bool { '
            . 'if (UNEXPECTED(!slot || Z_ISUNDEF_P(slot))) return fallback(); '
            . 'return ' . $this->slotTypeTest($test) . '; }(' . $slot . ', '
            . $this->rowBuiltinFallback($call, Type::BOOL, true) . '); }()';
    }

    /** Read the slot afresh. A getter, subclass or reference must run the entire original call. */
    private function arrayWithEmptyDefault(Expr $value): Expr
    {
        if ($value instanceof Expr\BinaryOp\Coalesce && $value->right instanceof Expr\Array_ && !$value->right->items
            && $this->context->getMaterializedExpression($value) === null) {
            return $value->left;
        }
        return $value;
    }

    private function propertyArrayProbe(Expr $value): ?string
    {
        $field = $this->arrayWithEmptyDefault($value);
        if ($field instanceof Expr\StaticPropertyFetch && ($site = $this->staticArrayPropertySite($field)) !== null) {
            return $site . '.unwrap_ptr()';
        }
        if ($field instanceof Expr\ArrayDimFetch) {
            return $this->propertyDimensionProbe($field);
        }
        if ($field instanceof Expr\PropertyFetch && $field->var instanceof Expr\PropertyFetch
            && ($site = $this->chainedPropertySite($field, Type::ARRAY)) !== null) {
            return 'php::detail::probeChildProperty<false>(' . $site . ')';
        }
        if ($field instanceof Expr\PropertyFetch && ($site = $this->indexedObjectField($field)) !== null) {
            return $site[0] . '.readAt<IS_ARRAY>(' . $site[1] . ')';
        }
        $site = $this->arrayPropertySite($field);
        return $site === null ? null : 'php::detail::propertyArray<false>(' . $site . ')';
    }

    private function propertyArrayLookup(string $name, Expr\FuncCall $call): ?string
    {
        if (!$this->rowCall($call, $name, 2, 3)) {
            return null;
        }
        $strict = isset($call->args[2]) ? $this->nativeBoolLiteral($call->args[2]->value) : 'false';
        $source = $call->args[1]->value;
        $values = $this->rowCall($source, 'array_values', 1, 1);
        $probe = $this->propertyArrayProbe($values ? $source->args[0]->value : $source);
        if ($strict === null || $probe === null) {
            return null;
        }
        $needle = $call->args[0]->value;
        $search = $name === 'array_search';
        $type = $search ? Type::VAR : Type::BOOL;
        $checks = '';
        $miss = $this->genTmpVarName();
        // The decimal representation of an integer compares equal to exactly
        // that integer. A non-integer element requires the original string.
        $decimalString = false;
        if ($needle instanceof Expr\Cast\String_
            && $this->context->getMaterializedExpression($needle) === null
            && $this->isPureNativeIntegerExpression($needle->expr)) {
            $decimalString = $strict === 'true';
            $needle = $needle->expr;
        }
        if ($this->isPureNativeIntegerExpression($needle)) {
            $arg = $this->parseExpr($needle);
        } elseif (!$this->noLiteralStrings
            && ($str = $this->borrowedStringOperand($needle, $checks, $miss)) !== null) {
            $arg = (string) $str;
        } else {
            return null;
        }
        return '[&](auto ' . $miss . ') -> ' . $type . ' { ' . $checks . 'return typephp_array_lookup<'
            . $this->escapeBool($search) . ', ' . $strict . ', ' . $this->escapeBool($values)
            . ($decimalString ? ', true' : '') . '>('
            . $probe . ', ' . $arg . ', ' . $miss . '); }(' . $this->rowBuiltinFallback($call, $type, !$search) . ')';
    }

    private function propertyArrayBuiltin(string $name, Expr\FuncCall $call): ?string
    {
        $slice = $name === 'array_slice';
        $filtered = $name === 'array_keys' && count($call->args) > 1;
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')
            || !$this->rowCall($call, $name, $slice ? 2 : 1, $slice || $filtered ? 3 : 1)
            || ($probe = $this->propertyArrayProbe($call->args[0]->value)) === null) {
            return null;
        }
        $arguments = '';
        $stringNeedle = false;
        if ($filtered) {
            $strict = isset($call->args[2]) ? $this->nativeBoolLiteral($call->args[2]->value) : 'false';
            $needle = $call->args[1]->value;
            if ($strict === 'false' && $needle instanceof Expr\Cast\String_
                && $this->context->getMaterializedExpression($needle) === null) {
                $stringNeedle = true;
                $needle = $needle->expr;
            }
            if ($strict === null) {
                return null;
            }
            if (!$this->isPureNativeIntegerExpression($needle)) {
                $checks = '';
                $miss = $this->genTmpVarName();
                if ($stringNeedle || $this->noLiteralStrings
                    || ($text = $this->borrowedStringOperand($needle, $checks, $miss)) === null) {
                    return null;
                }
                return '[&](const zval *field, auto ' . $miss . ') -> php::Array { ' . $checks
                    . 'return field && Z_TYPE_P(field) == IS_ARRAY ? php::detail::keysForScalarValue('
                    . 'php::Array(field), php::String(' . $text . '), ' . $strict . ') : ' . $miss . '(); }('
                    . $probe . ', ' . $this->rowBuiltinFallback($call, Type::ARRAY, false) . ')';
            }
            $arguments = ', ' . $this->parseExpr($needle) . ', ' . $strict;
        } elseif ($slice) {
            foreach (array_slice($call->args, 1) as $arg) {
                if (!$this->isPureNativeIntegerExpression($arg->value)) {
                    return null;
                }
                $arguments .= ', ' . $this->parseExpr($arg->value);
            }
        }
        if ($name === 'array_key_first' || $name === 'array_key_last') {
            return $this->propertyBoundaryKey($call, $probe, $name === 'array_key_last', false);
        }
        $type = $name === 'array_sum' || $name === 'array_product' ? Type::VAR : Type::ARRAY;
        $body = match ($name) {
            // Pin the array before a loose comparison can invoke user code.
            'array_keys' => $filtered ? 'php::detail::keysForIntegerValue' . ($stringNeedle ? '<true>' : '')
                . '(php::Array(field)' . $arguments . ')'
                : 'typephp_collect_keys(Z_ARRVAL_P(field))',
            'array_flip' => 'typephp_array_flip(' . $this->builtinResolver($name) . ', php::Array(field))',
            'array_filter' => 'typephp_filter_truthy(field, fallback)',
            'array_reverse', 'array_slice' => 'typephp_' . $name . '(' . $this->builtinResolver($name)
                . ', php::Array(field)' . $arguments . ')',
            default => 'typephp_array_reduce_int<' . $this->escapeBool($name === 'array_product')
                . '>(' . $this->builtinResolver($name) . ', php::Array(field))',
        };
        return '[&](const zval *field, auto fallback) -> ' . $type . ' { return field && Z_TYPE_P(field) == IS_ARRAY ? ' . $body
            . ' : fallback(); }(' . $probe . ', '
            . $this->rowBuiltinFallback($call, $type, false) . ')';
    }

    private function propertyBoundaryKey(Expr\FuncCall $call, string $probe, bool $last, bool $length, int $empty = 0): string
    {
        $type = $length ? Type::INT : Type::VAR;
        $select = $length
            ? 'return key ? static_cast<php::Int>(ZSTR_LEN(key)) : typephp_integer_length(static_cast<php::Int>(index));'
            : 'return key ? php::Var(key) : php::Var(static_cast<php::Int>(index));';
        return '[](const zval *field, auto fallback) -> ' . $type . ' { if (!field || Z_TYPE_P(field) != IS_ARRAY) return fallback(); '
            . $this->rowBoundaryScan('Z_ARRVAL_P(field)', $last, true, null, null, $select, 'fallback()')
            . 'return ' . ($length ? $this->genIntegerLiteral($empty) : 'php::Var(nullptr)') . '; }('
            . $probe . ', ' . $this->rowBuiltinFallback($call, $type, $length) . ')';
    }

    private function propertyConcatLength(Expr\FuncCall $call, Expr\BinaryOp\Concat $concat): ?string
    {
        $parts = [];
        $this->flattenConcatExpr($concat, $parts);
        $bytes = 0;
        $fields = [];
        $lengths = [];
        $repeat = false;
        foreach ($parts as $part) {
            if ($part instanceof Node\Scalar\String_) {
                $bytes += strlen($part->value);
            } elseif ($this->rowCall($part, 'str_repeat', 2, 2) && !$repeat
                && $part->args[0]->value instanceof Node\Scalar\String_
                && $this->isPureNativeIntegerExpression($part->args[1]->value)) {
                $repeat = true;
                $lengths[] = 'typephp_repeat_length(' . $this->parseIdentifier($part->args[0]->value)
                    . ', ' . $this->parseExpr($part->args[1]->value) . ')';
            } elseif ($this->isPureNativeIntegerExpression($part)) {
                $lengths[] = 'typephp_integer_length(' . $this->parseExpr($part) . ')';
            } elseif ($part instanceof Expr\PropertyFetch
                && ($site = $this->plainLoopPropertySite($part, Type::STR) ?? $this->plainLoopPropertySite($part, Type::INT)) !== null) {
                $fields[] = 'typephp_cast_length(php::detail::probeScalarProperty(' . $site . '))';
            } elseif ($part instanceof Expr\BinaryOp\Coalesce && $part->left instanceof Expr\PropertyFetch
                && $part->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($part->right)
                && $this->context->getMaterializedExpression($part) === null
                && ($probe = $this->integerDimensionTerm($part)) !== null) {
                $fields[] = 'typephp_cast_length(' . $probe[0] . ', {' . strlen((string) $part->right->value) . ', true})';
            } elseif ($part instanceof Expr\BinaryOp\Coalesce && $part->left instanceof Expr\ArrayDimFetch
                && ($part->right instanceof Node\Scalar\Int_ || $part->right instanceof Node\Scalar\String_)
                && $this->context->getMaterializedExpression($part) === null
                && ($slot = $this->propertyDimensionProbe($part->left)) !== null) {
                $fields[] = 'typephp_cast_length(' . $slot . ', {' . strlen((string) $part->right->value) . ', true})';
            } else {
                return null;
            }
        }
        if ($lengths) {
            // Only one repeat may throw. The remaining parts have no side effects.
            if ($fields || !$repeat) {
                return null;
            }
            $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return '(' . $bytes . ' + ' . implode(' + ', $lengths) . ')';
        }
        return !$fields ? null : 'typephp_property_concat_length(' . $bytes . ', {'
            . implode(', ', $fields) . '}, ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
    }

    private function integerPropertyWalk(Expr\FuncCall $call): ?string
    {
        if ($call->getAttribute('rowBuiltinFallback') || !$this->canOptimizeRowBuiltins()
            || !$this->rowCall($call, 'array_walk', 2, 2)
            || !$call->args[0]->value instanceof Expr\PropertyFetch
            || !$call->args[1]->value instanceof Node\Scalar\String_
            || ($native = $this->literalLocalCallback($call->args[1]->value->value)) === null
            || ($update = $this->getFunction($native)->walkReferenceUpdate) === null
            || !in_array($update[0], ['intAddOverflow', 'intSubOverflow'], true)
            || ($site = $this->arrayPropertySite($call->args[0]->value)) === null) {
            return null;
        }
        return '(typephp_try_walk_property<' . $this->escapeBool($update[0] === 'intSubOverflow') . '>('
            . $site . ', ' . $this->genIntegerLiteral($update[1]) . ') || ('
            . $this->rowBuiltinFallback($call, Type::BOOL, true) . ')())';
    }

    private function rowBuiltin(string $name, Expr\FuncCall $call): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')
            || !$this->rowCall($call, $name, 1, 3)) {
            return null;
        }
        if ($name === 'strpos' && count($call->args) === 2 && !$this->noLiteralStrings
            && ($needle = $call->args[1]->value) instanceof Node\Scalar\String_ && strlen($needle->value) === 1
            && $this->rowCall($join = $call->args[0]->value, 'implode', 2, 2)
            && ($glue = $join->args[0]->value) instanceof Node\Scalar\String_
            && ($probe = $this->reindexedPropertyProbe($join->args[1]->value)) !== null) {
            return 'typephp_find_join_byte(' . $probe . ', ' . $this->literalStringPointer($this->parseIdentifier($glue))
                . ', ' . ord($needle->value) . ', ' . $this->rowBuiltinFallback($call, Type::VAR, false) . ')';
        }
        if ($name === 'strlen' && count($call->args) === 1 && $call->args[0]->value instanceof Expr\BinaryOp\Concat) {
            return $this->propertyConcatLength($call, $call->args[0]->value);
        }
        if (in_array($name, ['substr_count', 'strpos', 'strrpos', 'stripos', 'strripos', 'strstr', 'strrchr'], true)
            && (count($call->args) === 2 || ($name === 'strpos' && count($call->args) === 3
                && $this->isPureNativeIntegerExpression($call->args[2]->value))) && !$this->noLiteralStrings
            && $call->args[1]->value instanceof Expr\ArrayDimFetch) {
            $miss = $this->genTmpVarName();
            $checks = '';
            $source = $this->stringConsumerInput($call->args[0]->value, $checks, $miss);
            $needle = $this->borrowedStringOperand($call->args[1]->value, $checks, $miss);
            if ($source !== null && $needle !== null) {
                if (isset($call->args[2])) {
                    return '[&](auto ' . $miss . ') -> php::Var { ' . $checks
                        . 'return typephp_find_string_at(' . $source . ', ' . $needle . ', '
                        . $this->parseExpr($call->args[2]->value) . ', ' . $miss . '); }('
                        . $this->rowBuiltinFallback($call, Type::VAR, false) . ')';
                }
                if ($name === 'strstr' || $name === 'strrchr') {
                    return '[&](auto ' . $miss . ') -> php::Var { ' . $checks
                        . 'return typephp_search_suffix<' . $this->escapeBool($name === 'strrchr') . '>('
                        . $source . ', ' . $needle . '); }(' . $this->rowBuiltinFallback($call, Type::VAR, false) . ')';
                }
                if ($name === 'stripos' || $name === 'strripos') {
                    return '[&](auto ' . $miss . ') -> php::Var { ' . $checks
                        . 'if (ZSTR_LEN(' . $needle . ') != 1 || static_cast<unsigned char>(ZSTR_VAL('
                        . $needle . ')[0]) >= 128) return ' . $miss . '(); '
                        . 'return typephp_find_ascii_byte<' . $this->escapeBool($name === 'strripos') . '>('
                        . $source . ', ZSTR_VAL(' . $needle . ')[0]); }(' . $this->rowBuiltinFallback($call, Type::VAR, false) . ')';
                }
                if ($name !== 'substr_count') {
                    return '[&](auto ' . $miss . ') -> php::Var { ' . $checks
                        . 'return typephp_find_string<' . $this->escapeBool($name === 'strrpos') . '>('
                        . $source . ', ' . $needle . '); }(' . $this->rowBuiltinFallback($call, Type::VAR, false) . ')';
                }
                return '[&](auto ' . $miss . ') -> php::Int { ' . $checks
                    . 'if (!ZSTR_LEN(' . $needle . ')) return ' . $miss . '(); '
                    . 'return php::detail::countSubstring(' . $source . ', php::Str(' . $needle . ')); }('
                    . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
            }
        }
        if ($name === 'array_is_list' && count($call->args) === 1
            && ($site = $this->arrayPropertySite($this->arrayWithEmptyDefault($call->args[0]->value))) !== null) {
            return '[](const zval *field, auto fallback) { return field ? zend_array_is_list(Z_ARRVAL_P(field))'
                . ' : fallback(); }(php::detail::propertyArray<false>(' . $site . '), '
                . $this->rowBuiltinFallback($call, Type::BOOL, true) . ')';
        }
        if (in_array($name, ['array_sum', 'array_product', 'array_key_first', 'array_key_last'], true)
            && $this->arrayWithEmptyDefault($call->args[0]->value) instanceof Expr\PropertyFetch) {
            return $this->propertyArrayBuiltin($name, $call);
        }
        if ($name === 'array_key_exists' && $this->rowCall($call, $name, 2, 2)
            && ($this->isStableLocalIndex($key = $call->args[0]->value) || $this->isRowFieldKey($key))
            && ($probe = $this->propertyArrayProbe($call->args[1]->value)) !== null) {
            return '[](const zval *field, const auto &key, auto fallback) -> bool { '
                . 'if (!field || Z_TYPE_P(field) != IS_ARRAY) return fallback(); '
                . 'return php::detail::findDim(Z_ARRVAL_P(field), key) != nullptr; }(' . $probe . ', ' . $this->parseIdentifier($key)
                . ', ' . $this->rowBuiltinFallback($call, Type::BOOL, true) . ')';
        }
        if ($name === 'in_array' || $name === 'array_search' || $name === 'array_key_exists') {
            if ($name === 'array_key_exists' && count($call->args) === 2
                && ($field = $call->args[1]->value) instanceof Expr\StaticPropertyFetch
                && ($key = $call->args[0]->value) instanceof Expr\Variable
                && ($this->isPureCompositionValue($key, Type::STR) || $this->isNativeIntegerValue($key))
                && ($site = $this->staticArrayPropertySite($field)) !== null) {
                return 'typephp_array_key_exists(' . $this->builtinResolver($name) . ', '
                    . $this->parseIdentifier($key) . ', ' . $site . ')';
            }
            if ($name === 'in_array' && count($call->args) === 3
                && $this->nativeBoolLiteral($call->args[2]->value) === 'true'
                && ($field = $this->arrayWithEmptyDefault($call->args[1]->value)) instanceof Expr\StaticPropertyFetch
                && ($site = $this->staticArrayPropertySite($field)) !== null) {
                $needle = $call->args[0]->value;
                if ($this->isPureNativeIntegerExpression($needle)
                    || ($needle instanceof Expr\Ternary && $needle->if
                        && $this->context->getMaterializedExpression($needle) === null
                        && $this->isPureNativeIntegerExpression($needle->cond)
                        && $this->isNativeIntegerValue($needle->if) && $this->isNativeIntegerValue($needle->else))) {
                    return '[](const php::Var &table, php::Int value, auto fallback) { const auto *slot = table.unwrap_ptr(); '
                        . 'return Z_TYPE_P(slot) == IS_ARRAY ? typephp_array_contains_int(slot, value) : fallback(); }('
                        . $site . ', ' . $this->parseExpr($needle) . ', ' . $this->rowBuiltinFallback($call, Type::BOOL, true) . ')';
                }
            }
            if ($name === 'in_array' && count($call->args) === 3
                && $this->nativeBoolLiteral($call->args[2]->value) === 'true'
                && ($values = $call->args[1]->value) instanceof Expr\ClassConstFetch
                && $this->context->getMaterializedExpression($values) === null
                && $this->isHoistSafeClassConstFetch($values)
                && ($table = $values->getAttribute('nativeArrayConstant')) !== null
                && $this->isPureNativeIntegerExpression($call->args[0]->value)) {
                return 'typephp_array_contains_int(' . $table . '.const_ptr(), '
                    . $this->parseExpr($call->args[0]->value) . ')';
            }
            if ($name !== 'array_key_exists' && ($lookup = $this->propertyArrayLookup($name, $call)) !== null) {
                return $lookup;
            }
            if ($name !== 'array_key_exists' && count($call->args) === 3
                && $this->rowCall($call->args[1]->value, 'array_column', 2, 2)) {
                return $this->strictColumnLookup($call, $name);
            }
            if (($call->args[1]->value ?? null) instanceof Expr\ArrayDimFetch) {
                return $this->rowArrayLookup($call, $name);
            }
            return $name === 'in_array'
                ? $this->strictRowMembership($call, $name) ?? $this->localTableMembership($call)
                : null;
        }
        if ($name === 'array_key_first' || $name === 'array_key_last') {
            $source = $call->args[0]->value;
            if ($source instanceof Expr\BinaryOp\Coalesce) {
                return $this->rowBoundaryValue($name, $call);
            }
            return count($call->args) === 1 && $source instanceof Expr\ArrayDimFetch
                ? $this->rowArrayResult($call, Type::VAR, $source, 'return php::fn::' . $name . '(php::Array(field));')
                : null;
        }
        if (in_array($name, ['strspn', 'strcspn', 'strcmp', 'strcasecmp'], true)) {
            if (($name === 'strcmp' || $name === 'strcasecmp') && count($call->args) === 2
                && ($pair = $this->rowStringPair($call, $call, $name)) !== null) {
                return $pair;
            }
            return $this->rowStringScan($call, $name);
        }
        if ($name === 'intdiv') {
            // Positive divisors exclude zero and PHP_INT_MIN / -1. Preserve
            // Zend's argument checks and coercions for every non-integer.
            if (count($call->args) !== 2 || !($divisor = $call->args[1]->value) instanceof Node\Scalar\Int_
                || $divisor->value <= 0 || !$this->isNativeIntegerValue($divisor)) {
                return null;
            }
            $source = $call->args[0]->value;
            $body = 'return n / ' . $this->parseIdentifier($divisor) . ';';
            if ($source instanceof Expr\BinaryOp\Coalesce && $source->right instanceof Node\Scalar\Int_
                && $this->isNativeIntegerValue($source->right) && $this->context->getMaterializedExpression($source) === null
                && ($probe = $this->integerDimensionTerm($source)) !== null) {
                $term = $probe[1] . '(' . $probe[0] . $probe[2] . ')';
                $fallback = $this->rowBuiltinFallback($call, Type::INT, true);
                return '[](TypePhpIntegerTerm input, auto fallback) -> php::Int { if (!input.valid) return fallback(); '
                    . 'php::Int n = input.value; ' . $body . ' }(' . $term . ', ' . $fallback . ')';
            }
            if (($local = $this->rowLocal($source)) !== null) {
                return $this->guardedRowResult($call, Type::INT, $local, $body, Type::INT);
            }
            return $this->integerFieldResult($call, $source, $body, Type::INT);
        }
        if (in_array($name, ['floor', 'ceil', 'sqrt', 'log', 'round', 'is_finite'], true)) {
            $source = $call->args[0]->value;
            $type = $name === 'is_finite' ? Type::BOOL : Type::FLOAT;
            if ($name === 'round') {
                // Use PHP's rounding rules. Explicit modes and dynamic precision
                // still need normal argument checks and evaluation order.
                $precision = $call->args[1]->value ?? null;
                if (count($call->args) > 2 || ($precision !== null
                    && (!$precision instanceof Node\Scalar\Int_ || !$this->isNativeIntegerValue($precision)
                        || $precision->value > 2147483647))) {
                    return null;
                }
                $body = 'return php::fn::round(n' . ($precision ? ', ' . $this->parseIdentifier($precision) : '') . ');';
            } elseif (count($call->args) === 1) {
                $body = 'return std::' . ($name === 'is_finite' ? 'isfinite' : $name) . '(n);';
            } else {
                return null;
            }
            if (($input = $this->rowLocal($source)) !== null) {
                return $this->guardedRowResult($call, $type, $input, $body, Type::FLOAT);
            }
            if (!$source instanceof Expr\ArrayDimFetch && !$this->isArithmeticValue($source)) {
                return null;
            }
            return $this->floatFieldResult($call, $type, $source, $body);
        }
        if ($name === 'abs' || (($name === 'min' || $name === 'max') && count($call->args) === 2)) {
            return $this->rowFieldMath($call, $name);
        }
        if (count($call->args) !== 1) {
            return null;
        }
        $arg = $call->args[0]->value;
        if ($this->context->getMaterializedExpression($arg) !== null) {
            return null;
        }
        if ($arg instanceof Expr\FuncCall && ($name === 'array_sum' || $name === 'count')
            && ($reduced = $this->propertyReduction($call, $name, $arg)) !== null) {
            return $reduced;
        }
        if ($name === 'array_sum' && $this->rowCall($arg, 'array_pad', 3, 3)
            && ($width = $arg->args[1]->value) instanceof Node\Scalar\Int_ && $width->value <= 1048576
            && $this->isNativeIntegerValue($width) && $this->isNativeIntegerValue($arg->args[2]->value)
            && ($probe = $this->propertyArrayProbe($arg->args[0]->value)) !== null) {
            return '[](TypePhpIntegerTerm sum, auto miss) { return sum.valid ? php::Var(sum.value) : miss(); }('
                . 'typephp_sum_pad_term(' . $probe . ', ' . $this->parseIdentifier($width) . ', '
                . $this->parseIdentifier($arg->args[2]->value) . '), ' . $this->rowBuiltinFallback($call, Type::VAR, false) . ')';
        }
        if ($name === 'array_sum' && $this->rowCall($arg, 'array_values', 1, 1)
            && ($probe = $this->propertyArrayProbe($arg->args[0]->value)) !== null) {
            return '[](TypePhpIntegerTerm sum, auto fallback) -> php::Var { return sum.valid ? php::Var(sum.value)'
                . ' : fallback(); }(typephp_array_sum_term(' . $probe . '), '
                . $this->rowBuiltinFallback($call, Type::VAR, false) . ')';
        }
        if (($name === 'count' || $name === 'array_sum') && $arg instanceof Expr\FuncCall
            && ($column = $this->rowColumnResult($arg, $name)) !== null) {
            $call->setAttribute(self::ATTR_LOWERED_TYPE, $name === 'count' ? Type::INT : Type::VAR);
            return $column;
        }
        if ($name === 'count') {
            if (($this->rowCall($arg, 'array_unique', 1, 1) || $this->rowCall($arg, 'array_count_values', 1, 1))
                && ($probe = $this->reindexedPropertyProbe($arg->args[0]->value)) !== null) {
                return '[](const zval *input, auto miss) -> php::Int { if (!typephp_array_count_term(input).valid) return miss(); '
                    . 'auto *values = Z_ARRVAL_P(input); ' . $this->rowDistinctValueScan('++size;', 'miss()')
                    . 'return size; }(' . $probe . ', ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
            }
            if ($this->rowCall($arg, 'array_unique', 1, 1)
                && $this->rowCall($column = $arg->args[0]->value, 'array_column', 2, 2)
                && !$this->class && !$this->noLiteralStrings && $this->isExactStringKey($column->args[1]->value)
                && ($probe = $this->propertyArrayProbe($column->args[0]->value)) !== null
                && ($cache = $this->localLoopCallCache('php::IntegerPropertyCache')) !== null) {
                return $cache . '.countDistinctColumn(' . $probe . ', ' . $this->parseIdentifier($column->args[1]->value)
                    . ', ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
            }
            if ($arg instanceof Expr\FuncCall
                && ($size = $this->rowValueSetResult($arg, true) ?? $this->rowUniqueResult($arg, true)
                    ?? $this->rowValueFilterResult($arg, true) ?? $this->rowShapeResult($arg, true)) !== null) {
                $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return $size;
            }
            if ($arg instanceof Expr\ArrayDimFetch && !$arg->var instanceof Expr\ArrayDimFetch) {
                return null; // genCountContext already reads a single field directly.
            }
            return $this->rowCall($arg, 'explode', 2, 3)
                ? $this->rowSplitLength($call, $arg) : $this->rowCount($call, $arg);
        }
        if ($name === 'strlen') {
            if ($arg instanceof Expr\FuncCall
                && ($length = $this->rowTransformLength($call, $arg) ?? $this->borrowedTransformLength($call, $arg)) !== null) {
                return $length;
            }
            if ($arg instanceof Expr\Ternary && !$arg->if && $arg->else instanceof Node\Scalar\String_
                && $this->rowCall($arg->cond, 'strstr', 2, 2)) {
                $checks = '';
                $miss = $this->genTmpVarName();
                $source = $this->stringConsumerInput($arg->cond->args[0]->value, $checks, $miss);
                $needle = $this->borrowedStringOperand($arg->cond->args[1]->value, $checks, $miss);
                if ($source !== null && $needle !== null) {
                    return '[&](auto ' . $miss . ') -> php::Int { ' . $checks . 'return typephp_suffix_length('
                        . $source . ', ' . $needle . ', ' . strlen($arg->else->value) . '); }('
                        . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
                }
            }
            $token = $arg instanceof Expr\BinaryOp\Coalesce ? $arg->left : $arg;
            // Keep the direct byte-offset probe for strlen($row['text'][0] ?? '').
            if ($token instanceof Expr\ArrayDimFetch && $token->dim instanceof Expr\ArrayDimFetch) {
                return $this->rowStringResult($call, $arg, 'return ZSTR_LEN(s);');
            }
            if ($token instanceof Expr\ArrayDimFetch && $token->var instanceof Expr\ArrayDimFetch
                && !($token !== $arg && $token->dim instanceof Node\Scalar\Int_
                    && $token->var->var instanceof Expr\Variable)) {
                return $this->rowStringResult($call, $arg, 'return ZSTR_LEN(s);');
            }
            if ($token instanceof Expr\ArrayDimFetch && $this->rowCall($token->var, 'explode', 2, 3)
                && $this->context->getMaterializedExpression($token) === null
                && $token->dim instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($token->dim)) {
                if ($token->dim->value === 0 && $token === $arg) {
                    return $this->rowSplitLength($call, $token->var, 0);
                }
                if ($token !== $arg && $arg->right instanceof Node\Scalar\String_
                    && $this->context->getMaterializedExpression($arg->right) === null) {
                    return $this->rowSplitLength($call, $token->var, $token->dim->value, strlen($arg->right->value));
                }
            }
            return $this->rowKeyLength($call, $arg);
        }
        return in_array($name, ['array_sum', 'array_product', 'min', 'max'], true)
            ? $this->rowReduction($call, $name, $arg) : null;
    }

    /** Borrow a string only while its consumer cannot re-enter PHP. */
    private function rowStringResult(
        Expr\FuncCall|Expr\BinaryOp $call, Expr $source, string $body, string $type = Type::INT,
    ): ?string {
        $default = null;
        if ($source instanceof Expr\BinaryOp\Coalesce && $source->right instanceof Node\Scalar\String_
            && $this->context->getMaterializedExpression($source) === null
            && $this->context->getMaterializedExpression($source->right) === null
            && $this->getCoalesceResultType($source) === Type::VAR) {
            $default = $source->right;
            $source = $source->left;
        }
        $input = null;
        $key = $this->rowFieldPath($source, $input, allowArray: true);
        if ($key === null && ($call->getAttribute('rowBuiltinFallback')
            || ($lookup = $this->rowLookupRead($source)) === null)) {
            return null;
        }
        // A null probe needs the ordinary read (including ArrayAccess).
        // Only an absent bucket or an explicit null selects the default.
        $read = $default === null
            ? 'if (!field || Z_TYPE_P(field) != IS_STRING) return fallback(); auto *s = Z_STR_P(field); '
            : 'if (!field || (Z_TYPE_P(field) > IS_NULL && Z_TYPE_P(field) != IS_STRING)) return fallback(); '
                . 'auto *s = Z_TYPE_P(field) <= IS_NULL ? (' . $this->parseIdentifier($default) . ').str() : Z_STR_P(field); ';
        if ($key === null) {
            return '[](const zval *field, auto fallback) -> ' . $type . ' { ' . $read . $body
                . ' }(' . $lookup . ', ' . $this->rowBuiltinFallback($call, $type, true) . ')';
        }
        return $this->guardedRowResult($call, $type, $input,
            'const auto *field = php::detail::probeDim(row.unwrap_ptr(), ' . $key . '); ' . $read . $body);
    }

    /** Sequential replacements preserve length if every pair preserves byte width. */
    private function equalWidthReplacementList(Expr\Array_ $search, Expr\Array_ $replace): bool
    {
        $needles = $this->literalReplacementList($search);
        $replacements = $this->literalReplacementList($replace);
        if ($needles === null || $replacements === null || count($needles) !== count($replacements)) {
            return false;
        }
        foreach ($needles as $index => $needle) {
            if (strlen($needle->value) !== strlen($replacements[$index]->value)) {
                return false;
            }
        }
        return true;
    }

    /** Only decimal integers and literal bytes have a known, conversion-free width. */
    private function decimalFormatLength(Expr\FuncCall $call, Expr\FuncCall $format): ?string
    {
        $literal = $format->args[0]->value;
        if (!$literal instanceof Node\Scalar\String_ || $this->context->getMaterializedExpression($literal) !== null
            || ($parts = PrintfFormat::parse($literal->value, count($format->args) - 1)) === null) {
            return null;
        }
        $bytes = 0;
        $lengths = [];
        $checks = '';
        $miss = $this->genTmpVarName();
        foreach ($parts as $part) {
            if (is_string($part)) {
                $bytes += strlen($part);
                continue;
            }
            $value = $format->args[1 + $part['index']]->value;
            if ($part['code'] === 's' && !$part['width']
                && ($string = $this->stringConsumerInput($value, $checks, $miss)) !== null) {
                $lengths[] = 'static_cast<php::Int>(ZSTR_LEN(' . $string . '))';
                continue;
            }
            if ($part['code'] !== 'd' || $part['width']) {
                return null;
            }
            if ($this->isPureNativeIntegerExpression($value)) {
                $number = $this->parseExpr($value);
            } elseif ($value instanceof Expr\BinaryOp\Coalesce && ($term = $this->integerDimensionTerm($value)) !== null) {
                $local = $this->genTmpVarName();
                $checks .= 'const auto ' . $local . ' = ' . $term[1] . '(' . $term[0] . $term[2] . '); '
                    . 'if (!' . $local . '.valid) return ' . $miss . '(); ';
                $number = $local . '.value';
            } else {
                return null;
            }
            $lengths[] = 'typephp_integer_length(' . $number . ')';
        }
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
        $size = '(' . $this->genIntegerLiteral($bytes) . ' + ' . implode(' + ', $lengths) . ')';
        return $checks === '' ? $size : '[&](auto ' . $miss . ') -> php::Int { ' . $checks . 'return ' . $size
            . '; }(' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
    }

    /** Fuse a reduction only for inputs where the intermediate result cannot escape. */
    private function propertyReduction(Expr\FuncCall $call, string $name, Expr\FuncCall $input): ?string
    {
        if ($name === 'count') {
            if ($this->rowCall($input, 'array_chunk', 2, 2)
                && ($width = $input->args[1]->value) instanceof Node\Scalar\Int_ && $width->value > 0
                && $this->isNativeIntegerValue($width)
                && ($probe = $this->reindexedPropertyProbe($input->args[0]->value)) !== null) {
                return '[](TypePhpIntegerTerm n, auto miss) -> php::Int { return !n.valid ? miss() : '
                    . '(n.value ? 1 + (n.value - 1) / ' . $this->parseIdentifier($width) . ' : 0); }('
                    . 'typephp_array_count_term(' . $probe . '), ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
            }
            if (!$this->rowCall($input, 'array_filter', 1, 1)
                || !$this->rowCall($pad = $input->args[0]->value, 'array_pad', 3, 3)
                || !($size = $pad->args[1]->value) instanceof Node\Scalar\Int_ || $size->value > 1048576
                || !$this->isNativeIntegerValue($size) || !$this->isNativeIntegerValue($pad->args[2]->value)
                || ($probe = $this->propertyArrayProbe($pad->args[0]->value)) === null) {
                return null;
            }
            return '[](TypePhpIntegerTerm n, auto miss) { return n.valid ? n.value : miss(); }('
                . 'typephp_count_filtered_pad(' . $probe . ', ' . $this->parseIdentifier($size) . ', '
                . $this->parseIdentifier($pad->args[2]->value) . '), ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
        }
        $predicate = '';
        if ($this->rowCall($input, 'array_map', 2, 2) && $input->args[0]->value instanceof Node\Scalar\String_
            && $input->args[0]->value->value === 'intval' && $this->isInternalFunction('intval')
            && !$this->findNativeFunction('\intval')) {
            $source = $input->args[1]->value;
        } elseif (($diff = $this->rowCall($input, 'array_diff', 2, 2)) || $this->rowCall($input, 'array_intersect', 2, 2)) {
            $source = $input->args[0]->value;
            $set = $input->args[1]->value;
            if (!$set instanceof Expr\Array_ || count($set->items) > 8 || !$set->items
                || $this->context->getMaterializedExpression($set) !== null) {
                return null;
            }
            $tests = [];
            foreach ($set->items as $item) {
                if (!$item || $item->key || $item->byRef || $item->unpack || !$item->value instanceof Node\Scalar\Int_
                    || !$this->isNativeIntegerValue($item->value)) {
                    return null;
                }
                $tests[] = 'n == ' . $this->parseIdentifier($item->value);
            }
            // Decimal string equality and integer equality agree on integers.
            $predicate = ', 0, [](php::Int n) { return ' . ($diff ? '!' : '') . '(' . implode(' || ', $tests) . '); }';
        } else {
            return null;
        }
        if (($probe = $this->reindexedPropertyProbe($source)) === null) {
            return null;
        }
        return '[](TypePhpIntegerTerm sum, auto miss) { return sum.valid ? php::Var(sum.value) : miss(); }('
            . 'typephp_array_sum_term(' . $probe . $predicate . '), ' . $this->rowBuiltinFallback($call, Type::VAR, false) . ')';
    }

    /** A consumer of values in iteration order cannot observe discarded keys. */
    private function reindexedPropertyProbe(Expr $source): ?string
    {
        if ($this->rowCall($source, 'array_values', 1, 1)) {
            return $this->propertyArrayProbe($source->args[0]->value);
        }
        return $this->propertyArrayProbe($source);
    }

    private function implodeLength(Expr\FuncCall $call, Expr\FuncCall $join): ?string
    {
        $separator = $join->args[0]->value;
        $values = $join->args[1]->value;
        if ($this->context->getMaterializedExpression($separator) !== null) {
            return null;
        }
        if (!$separator instanceof Node\Scalar\String_) {
            $miss = $this->genTmpVarName();
            $checks = '';
            if (($probe = $this->reindexedPropertyProbe($values)) === null
                || ($glue = $this->stringConsumerInput($separator, $checks, $miss)) === null) {
                return null;
            }
            return '[&](auto ' . $miss . ') -> php::Int { ' . $checks
                . 'return typephp_implode_length(ZSTR_LEN(' . $glue . '), ' . $probe . ', ' . $miss . '); }('
                . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
        }
        $width = strlen($separator->value);
        if ($this->rowCall($values, 'array_slice', 3, 3)
            && ($start = $values->args[1]->value) instanceof Node\Scalar\Int_ && $start->value >= 0 && $start->value <= 0xffffffff
            && ($limit = $values->args[2]->value) instanceof Node\Scalar\Int_ && $limit->value >= 0 && $limit->value <= 0xffffffff
            && $this->isNativeIntegerValue($start) && $this->isNativeIntegerValue($limit)
            && ($probe = $this->reindexedPropertyProbe($values->args[0]->value)) !== null) {
            return 'typephp_implode_length(' . $width . ', ' . $probe . ', '
                . $this->rowBuiltinFallback($call, Type::INT, true) . ', 0, 0, ' . $start->value . ', ' . $limit->value . ')';
        }
        if ($this->rowCall($values, 'array_keys', 1, 1)
            && ($probe = $this->propertyArrayProbe($values->args[0]->value)) !== null) {
            return 'typephp_implode_length<true>(' . $width . ', ' . $probe . ', '
                . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
        }
        // Reindexing never changes the order. Left and right padding add
        // exactly the same number of bytes, including the separators.
        $padding = '';
        if ($this->rowCall($values, 'array_values', 1, 1)) {
            $values = $values->args[0]->value;
        } elseif ($this->rowCall($values, 'array_pad', 3, 3)) {
            $size = $values->args[1]->value;
            $fill = $values->args[2]->value;
            if ($size instanceof Expr\UnaryMinus && $this->context->getMaterializedExpression($size) === null) {
                $size = $size->expr;
            }
            if (!$size instanceof Node\Scalar\Int_ || $size->value < 0 || $size->value > 1024
                || $this->context->getMaterializedExpression($size) !== null
                || !$this->isRowFieldKey($fill) || $this->context->getMaterializedExpression($fill) !== null) {
                return null;
            }
            $padding = ', ' . $size->value . ', ' . strlen((string) $fill->value);
            $values = $values->args[0]->value;
        }
        $input = $this->reindexedPropertyProbe($values);
        if ($input !== null) {
            return 'typephp_implode_length(' . $width . ', ' . $input . ', '
                . $this->rowBuiltinFallback($call, Type::INT, true) . $padding . ')';
        }
        if ($padding === '' && $values instanceof Expr\Array_ && $values->items && count($values->items) <= 16
            && $this->context->getMaterializedExpression($values) === null) {
            $terms = [];
            foreach ($values->items as $item) {
                if (!$item || $item->key || $item->unpack || $item->byRef) {
                    return null;
                }
                $value = $item->value;
                if ($this->isNativeIntegerValue($value)) {
                    $terms[] = '{typephp_integer_length(' . $this->parseIdentifier($value) . '), true}';
                } elseif ($value instanceof Expr\BinaryOp\Coalesce && $value->left instanceof Expr\ArrayDimFetch
                    && $this->context->getMaterializedExpression($value) === null && $this->isRowFieldKey($value->right)
                    && ($slot = $this->integerDimensionTerm($value->left)) !== null) {
                    $terms[] = 'typephp_cast_length(' . $slot[0] . ', {' . strlen((string) $value->right->value) . ', true})';
                } else {
                    return null;
                }
            }
            $input = '{' . implode(', ', $terms) . '}';
        } else {
            return null;
        }
        return 'typephp_implode_length(' . $width . ', ' . $input . ', '
            . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
    }

    private function rowTransformLength(Expr\FuncCall $call, Expr\FuncCall $transform): ?string
    {
        if ($this->rowCall($transform, 'json_encode', 1, 1)
            && $this->rowCall($values = $transform->args[0]->value, 'array_values', 1, 1)
            && ($probe = $this->propertyArrayProbe($values->args[0]->value)) !== null) {
            // Keep the encoder and its error state, including strict strlen(false).
            return '[](const zval *input, auto length, auto miss) -> php::Int { '
                . 'if (!typephp_array_count_term(input).valid) return miss(); '
                . 'auto list = php::fn::array_values(php::Array(input)); '
                . 'return typephp_mixed_strlen(length, php::fn::json_encode(list)); }('
                . $probe . ', ' . $this->builtinResolver('strlen') . ', ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
        }
        if ($this->rowCall($transform, 'substr', 2, 3)
            && ($offset = $transform->args[1]->value) instanceof Node\Scalar\Int_ && $offset->value >= 0
            && $this->isNativeIntegerValue($offset)
            && (!isset($transform->args[2]) || ($transform->args[2]->value instanceof Node\Scalar\Int_
                && $transform->args[2]->value->value >= 0 && $this->isNativeIntegerValue($transform->args[2]->value)))) {
            $inner = $transform->args[0]->value;
            // A constant slice only observes the byte length, including on fallback.
            $full = clone $call;
            $full->args = [new Node\Arg($inner)];
            $bytes = null;
            if ($this->rowCall($inner, 'implode', 2, 2)) {
                $bytes = $this->implodeLength($full, $inner);
            } elseif ($this->rowCall($inner, 'str_pad', 2, 4)) {
                $bytes = $this->paddedStringLength($full, $inner);
            }
            if ($bytes !== null) {
                $size = 'std::max<php::Int>(0, (' . $bytes . ') - ' . $this->parseIdentifier($offset) . ')';
                return isset($transform->args[2]) ? 'std::min<php::Int>(' . $size . ', '
                    . $this->parseIdentifier($transform->args[2]->value) . ')' : $size;
            }
        }
        if ($this->rowCall($transform, 'sprintf', 2, PrintfFormat::MAX_PARTS + 1)) {
            return $this->decimalFormatLength($call, $transform);
        }
        if ($this->rowCall($transform, 'implode', 2, 2)) {
            return $this->implodeLength($call, $transform);
        }
        if (($length = $this->consumeStringChain($call, $transform, 'strlen')) !== null) {
            return $length;
        }
        if ($this->rowCall($transform, 'str_replace', 3, 3)) {
            [$search, $replace, $source] = $transform->args;
            if ($search->value instanceof Expr\Array_ && $replace->value instanceof Expr\Array_
                && $source->value instanceof Expr\Variable && $this->isPureCompositionValue($source->value, Type::STR)
                && $this->context->getMaterializedExpression($source->value) === null
                && $this->equalWidthReplacementList($search->value, $replace->value)) {
                $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return 'static_cast<php::Int>(' . $this->parseIdentifier($source->value) . '.length())';
            }
            if (!$search->value instanceof Node\Scalar\String_ || !$replace->value instanceof Node\Scalar\String_
                || $this->context->getMaterializedExpression($search->value) !== null
                || $this->context->getMaterializedExpression($replace->value) !== null) {
                return null;
            }
            return $this->rowStringResult($call, $source->value,
                'return typephp_replace_length(' . $this->parseIdentifier($search->value) . ', '
                . $this->parseIdentifier($replace->value) . ', php::Str(s));');
        }
        foreach (['trim' => 3, 'ltrim' => 1, 'rtrim' => 2] as $name => $mode) {
            if ($this->rowCall($transform, $name, 2, 2)
                && ($characters = $transform->args[1]->value) instanceof Node\Scalar\String_
                && $this->context->getMaterializedExpression($characters) === null
                && ($mask = CharacterMask::parse($characters->value)) !== null) {
                return $this->rowStringResult($call, $transform->args[0]->value,
                    'static constexpr php::fn::TrimMask mask(' . $this->trimMaskWords($mask) . '); '
                    . 'return php::fn::trimLength(php::Str(s), ' . $mode . ', mask);');
            }
        }
        return null;
    }

    private function rowStringScan(Expr\FuncCall $call, string $name): ?string
    {
        if (count($call->args) !== 2
            || !($literal = $call->args[1]->value) instanceof Node\Scalar\String_
            || $this->context->getMaterializedExpression($literal) !== null) {
            return null;
        }
        $body = 'const auto &text = ' . $this->parseIdentifier($literal) . '; ';
        if ($name === 'strcmp' || $name === 'strcasecmp') {
            $body .= 'return zend_binary_' . $name . '(ZSTR_VAL(s), ZSTR_LEN(s), text.data(), text.length());';
        } else {
            $find = $name === 'strspn' ? 'find_first_not_of' : 'find_first_of';
            $body .= 'std::string_view bytes(ZSTR_VAL(s), ZSTR_LEN(s)); auto pos = bytes.' . $find
                . '(text.data(), 0, text.length()); return pos == std::string_view::npos ? bytes.size() : pos;';
        }
        $source = $call->args[0]->value;
        if (($local = $this->rowLocal($source)) !== null) {
            return '[](const php::Var &input, auto fallback) -> php::Int { '
                . 'if (!input.isString()) return fallback(); auto *s = Z_STR_P(input.unwrap_ptr()); ' . $body
                . ' }(' . $local . ', ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
        }
        return $this->rowStringResult($call, $source, $body);
    }

    /** Skip complete separators without allocating the preceding tokens. */
    private function skipSplitTokens(string $view, int $count, string $missing): string
    {
        if ($count === 0) {
            return '';
        }
        return 'for (php::Int left = ' . $count . '; left > 0; --left) { '
            . 'auto pos = ' . $view . '.find(sep.data(), 0, sep.length()); '
            . 'if (pos == std::string_view::npos) return ' . $missing . '; '
            . $view . '.remove_prefix(pos + sep.length()); } ';
    }

    /** Count tokens or scan only as far as the requested token. */
    private function rowSplitLength(
        Expr\FuncCall $call, Expr\FuncCall $split, ?int $index = null, int $missing = 0,
    ): ?string
    {
        if (!($delimiter = $split->args[0]->value) instanceof Node\Scalar\String_
            || $delimiter->value === '' || $this->context->getMaterializedExpression($delimiter) !== null) {
            return null;
        }
        $limit = $split->args[2]->value ?? null;
        if ($index === null && $limit === null && $split->args[1]->value instanceof Expr\FuncCall) {
            return $this->consumeStringChain($call, $split->args[1]->value, 'explode', $delimiter);
        }
        if ($limit !== null && (!$limit instanceof Node\Scalar\Int_ || !$this->isNativeIntegerValue($limit))) {
            return null;
        }
        $sep = $this->parseIdentifier($delimiter);
        if ($index === null) {
            $body = 'return php::fn::explodeCount(' . $sep . ', php::Str(s)'
                . ($limit ? ', ' . $this->parseIdentifier($limit) : '') . ');';
        } elseif (($index === 0 && ($limit === null || $limit->value >= 2))
            || ($index === 1 && $limit?->value === 2)) {
            $body = 'std::string_view bytes(ZSTR_VAL(s), ZSTR_LEN(s)); const auto &sep = ' . $sep . '; '
                . 'auto pos = bytes.find(sep.data(), 0, sep.length()); return pos == std::string_view::npos ? '
                . ($index === 0 ? 'bytes.size() : pos' : $missing . ' : bytes.size() - pos - sep.length()') . ';';
        } elseif ($index > 0 && ($limit === null || $index < $limit->value)) {
            // A positive index is only optimized with an explicit ?? default.
            // The last token of a limited split includes the entire remainder.
            $body = 'std::string_view bytes(ZSTR_VAL(s), ZSTR_LEN(s)); const auto &sep = ' . $sep . '; '
                . $this->skipSplitTokens('bytes', $index, (string)$missing);
            if ($limit === null || $index < $limit->value - 1) {
                $body .= 'return bytes.substr(0, bytes.find(sep.data(), 0, sep.length())).size();';
            } else {
                $body .= 'return bytes.size();';
            }
        } else {
            return null;
        }
        // A length probe already tested the source. Its fallback needs the ordinary read.
        if ($index !== null) {
            $split->setAttribute('rowSplitConsumed', true);
        }
        $result = $this->rowStringResult($call, $split->args[1]->value, $body);
        if ($index !== null && $result === null) {
            $split->setAttribute('rowSplitConsumed', false);
        }
        return $result;
    }

    /**
     * Share a table consumer between a mixed local and a literal field.
     * Only a real array can be probed without invoking user code. A missing
     * or null field supplies an empty result only for an explicit ?? [].
     */
    private function rowArrayResult(
        Expr\FuncCall $call, string $type, Expr $source, string $body, ?int $emptyResult = null,
    ): ?string
    {
        if (($local = $this->rowLocal($source)) !== null) {
            return $this->guardedRowResult($call, $type, $local, $body);
        }
        $missing = '';
        if ($emptyResult !== null && $source instanceof Expr\BinaryOp\Coalesce
            && $source->right instanceof Expr\Array_ && !$source->right->items
            && $this->context->getMaterializedExpression($source) === null
            && $this->context->getMaterializedExpression($source->right) === null) {
            $missing = 'if (field && Z_TYPE_P(field) <= IS_NULL) return php::Int{' . $emptyResult . '}; ';
            $source = $source->left;
        }
        $input = null;
        $nested = $source instanceof Expr\ArrayDimFetch && $source->var instanceof Expr\ArrayDimFetch;
        if (($key = $this->rowFieldPath($source, $input, allowArray: $nested)) === null) {
            return null;
        }
        $table = $this->getRawVarType($input) === Type::ARRAY ? '[[maybe_unused]] auto *table' : 'table';
        return $this->guardedRowResult($call, $type, $input,
            'const auto *field = php::detail::probeDim(row.unwrap_ptr(), ' . $key . '); ' . $missing
            . 'if (!field || Z_TYPE_P(field) != IS_ARRAY) return fallback(); '
            . $table . ' = Z_ARRVAL_P(field); ' . $body);
    }

    /**
     * The scan returns -1 before any comparison that may call PHP.
     * The caller can then replay the original call or the entire count.
     *
     * @return array{string, string}|null Local table and read-only scan.
     */
    private function packedMembershipScan(Expr\FuncCall $call): ?array
    {
        if (!$this->rowCall($call, 'in_array', 2, 3)
            || !($source = $call->args[1]->value) instanceof Expr\Variable
            || !is_string($source->name) || $this->isSuperGlobal($source->name)
            || $this->getTypedArrayDefinition($source) !== null
            || $this->context->getMaterializedExpression($source) !== null
            || $this->getDirectArrayOperandType($source, $table = $this->parseIdentifier($source)) !== Type::ARRAY
            || ($scan = $this->packedMembershipPredicate($call)) === null) {
            return null;
        }
        return [$table, $scan];
    }

    /** Callers validate in_array and supply a borrowed array or a by-value capture. */
    private function packedMembershipPredicate(Expr\FuncCall $call): ?string
    {
        $flag = $call->args[2]->value ?? null;
        $mode = $flag === null ? 'false' : $this->nativeBoolLiteral($flag);
        if ($mode === null || ($flag !== null && $this->context->getMaterializedExpression($flag) !== null)) {
            return null;
        }
        $strict = $mode === 'true';
        $different = $strict ? 'if (Z_TYPE_P(item) < IS_REFERENCE) continue; ' : '';
        $compare = $strict ? 'zend_string_equals' : 'zend_fast_equal_strings';
        $scan = static fn(string $type, string $test): string =>
            'if (Z_TYPE_P(needle) == ' . $type . ') { '
            . 'for (uint32_t i = 0; i < table->nNumUsed; ++i) { const auto *item = &table->arPacked[i]; '
            . 'if (UNEXPECTED(Z_TYPE_P(item) != ' . $type . ')) { ' . $different . 'return -1; } '
            . 'if (' . $test . ') return 1; } return 0; } ';
        return '[](const zval *needle, const zval *values) -> int { '
            . 'if (!needle || Z_TYPE_P(values) != IS_ARRAY || EG(exception)) return -1; '
            . 'const auto *table = Z_ARRVAL_P(values); if (!HT_IS_PACKED(table)) return -1; '
            . $scan('IS_LONG', 'Z_LVAL_P(needle) == Z_LVAL_P(item)')
            . $scan('IS_STRING', $compare . '(Z_STR_P(needle), Z_STR_P(item))')
            . 'return -1; }';
    }

    private function localTableMembership(Expr\FuncCall $call): ?string
    {
        $needle = $call->args[0]->value;
        $reads = '';
        if ($this->noLiteralStrings
            || ($plan = $this->packedMembershipScan($call)) === null
            || ($slot = $this->rowValueSlot($needle, $reads)) === null) {
            return null;
        }
        [$table, $scan] = $plan;
        $result = $this->genTmpVarName();
        return '[&]() -> bool { ' . $reads . 'const int ' . $result . ' = ' . $scan . '(' . $slot . ', '
            . $table . '.const_ptr()); if (' . $result . ' >= 0) return ' . $result . ' != 0; return '
            . $this->rowBuiltinFallback($call, Type::BOOL, true) . '(); }()';
    }

    /** Search a sequential projection without allocating the intermediate PHP array. */
    private function strictColumnLookup(Expr\FuncCall $call, string $name): ?string
    {
        $needle = $call->args[0]->value;
        $column = $call->args[1]->value;
        $source = $column->args[0]->value;
        $field = $column->args[1]->value;
        if ($this->noLiteralStrings || $this->nativeBoolLiteral($call->args[2]->value) !== 'true'
            || $this->context->getMaterializedExpression($source) !== null
            || !$this->isRowFieldKey($field) || ($key = $this->arrayProbeKey($field)) === null
            || $this->context->getMaterializedExpression($needle) !== null) {
            return null;
        }
        if ($this->isPureNativeIntegerExpression($needle)) {
            $param = Type::INT;
            $test = 'Z_TYPE_P(value) == IS_LONG && Z_LVAL_P(value) == needle';
        } elseif (($needle instanceof Node\Scalar\String_ || $needle instanceof Expr\Variable)
            && $this->isPureCompositionValue($needle, Type::STR)) {
            $param = 'const php::Str &';
            $test = 'Z_TYPE_P(value) == IS_STRING && zend_string_equals(Z_STR_P(value), needle.str())';
        } else {
            return null;
        }
        $read = 'php::detail::probeDim(row, ' . $key . ')';
        if ($source instanceof Expr\Variable && $this->isPureCompositionValue($source, Type::ARRAY)) {
            $input = $this->parseIdentifier($source) . '.const_ptr()';
        } elseif (($probe = $this->propertyArrayProbe($source)) !== null) {
            $input = (string) $probe;
            if (!$this->class && $this->isExactStringKey($field) && !str_contains($field->value, "\0")
                && ($cache = $this->localLoopCallCache('php::IntegerPropertyCache')) !== null) {
                $member = $this->loopStringLiteral($this->parseIdentifier($field));
                $read = 'Z_TYPE_P(row) == IS_OBJECT ? ' . $cache . '.columnInteger(row, ' . $member . ') : ' . $read;
            }
        } else {
            return null;
        }
        $search = $name === 'array_search';
        $type = $search ? Type::VAR : Type::BOOL;
        $result = $search ? 'match < 0 ? php::Var(false) : php::Var(match)' : 'match >= 0';
        // array_column finishes before the search. Even after finding a match,
        // a later object may run a getter. Only missing fields are skipped.
        return '[&](const zval *rows, ' . $param . ' needle, auto miss) -> ' . $type . ' { '
            . 'if (!typephp_array_count_term(rows).valid || EG(exception)) return miss(); php::Int match = -1, index = 0; zval *row; '
            . 'ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(rows), row) { ZVAL_DEREF(row); '
            . 'const auto *value = ' . $read . '; '
            . 'if (!value) return miss(); if (value == php::undef()) continue; '
            . 'if (match < 0 && ' . $test . ') match = index; ++index; '
            . '} ZEND_HASH_FOREACH_END(); return ' . $result . '; }(' . $input
            . ', ' . $this->parseExprAsValue($needle) . ', ' . $this->rowBuiltinFallback($call, $type, true) . ')';
    }

    private function rowArrayLookup(Expr\FuncCall $call, string $name): ?string
    {
        [$needle, $source] = [$call->args[0]->value, $call->args[1]->value];
        if ($this->context->getMaterializedExpression($needle) !== null) {
            return null;
        }
        $integer = $needle instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($needle);
        if ($name === 'array_key_exists') {
            if (count($call->args) === 2 && ($integer || ($needle instanceof Expr\Variable
                && $this->isPureCompositionValue($needle, Type::STR)))
                && ($slot = $this->propertyDimensionProbe($source)) !== null) {
                return '[](const zval *slot, const auto &key, auto fallback) { return slot && Z_TYPE_P(slot) == IS_ARRAY'
                    . ' ? php::detail::findDim(Z_ARRVAL_P(slot), key) != nullptr : fallback(); }(' . $slot
                    . ', ' . $this->parseIdentifier($needle) . ', ' . $this->rowBuiltinFallback($call, Type::BOOL, true) . ')';
            }
            if (count($call->args) !== 2 || (!$integer && !$needle instanceof Node\Scalar\String_)) {
                return null;
            }
            $literal = $this->parseIdentifier($needle);
            return $this->rowArrayResult($call, Type::BOOL, $source, $integer
                ? 'return zend_hash_index_exists(table, ' . $literal . ');'
                : 'return zend_symtable_exists(table, (' . $literal . ').str());');
        }
        if (count($call->args) !== 3 || $this->nativeBoolLiteral($call->args[2]->value) !== 'true') {
            return null;
        }
        $setup = '';
        if ($integer) {
            $test = 'Z_TYPE_P(item) == IS_LONG && Z_LVAL_P(item) == ' . $this->parseIdentifier($needle);
        } elseif ($needle instanceof Node\Scalar\String_) {
            $setup = 'auto *needle = (' . $this->parseIdentifier($needle) . ').str(); ';
            $test = 'Z_TYPE_P(item) == IS_STRING && zend_string_equals(Z_STR_P(item), needle)';
        } else {
            // Both reads must be plain buckets of the same row. On a miss
            // replay the original arguments in order, before any callbacks.
            $input = null;
            if (($key = $this->rowFieldPath($needle, $input)) === null || $this->rowFieldPath($source, $input) === null) {
                return null;
            }
            $setup = 'const auto *needle = php::detail::probeDim(row.unwrap_ptr(), ' . $key . '); '
                . 'if (!needle || (Z_TYPE_P(needle) != IS_LONG && Z_TYPE_P(needle) != IS_STRING)) return fallback(); ';
            $test = 'zend_is_identical(needle, item)';
        }
        $search = $name === 'array_search';
        $loop = $search ? 'zend_ulong index; zend_string *key; ZEND_HASH_FOREACH_KEY_VAL(table, index, key, item)'
            : 'ZEND_HASH_FOREACH_VAL(table, item)';
        $hit = $search ? 'key ? php::Var(php::Str(key)) : php::Var(static_cast<php::Int>(index))' : 'true';
        return $this->rowArrayResult($call, $search ? Type::VAR : Type::BOOL, $source,
            $setup . 'zval *item; ' . $loop . ' { if (Z_TYPE_P(item) == IS_INDIRECT) return fallback(); '
            . 'ZVAL_DEREF(item); if (' . $test . ') return ' . $hit . '; } ZEND_HASH_FOREACH_END(); return false;');
    }

    private function rowReduction(Expr\FuncCall $call, string $name, Expr $arg): ?string
    {
        [$source, $loop, $emptyResult] = $this->integerReductionPlan($name, $arg, 'fallback()');
        return $this->rowArrayResult($call, Type::VAR, $source, $loop . 'return total;', $emptyResult);
    }

    /** @return array{Expr, string, ?int} Input, loop over table and result for an empty array. */
    private function integerReductionPlan(string $name, Expr $arg, string $miss): array
    {
        $absolute = $name === 'array_sum' && $this->rowCall($arg, 'array_map', 2, 2)
            && $arg->args[0]->value instanceof Node\Scalar\String_ && $arg->args[0]->value->value === 'abs'
            && $this->context->getMaterializedExpression($arg->args[0]->value) === null
            && $this->isInternalFunction('abs') && !$this->findNativeFunction('\abs');
        $source = $absolute ? $arg->args[1]->value : $arg;
        $reject = 'return ' . $miss . ';';
        [$initial, $step, $emptyResult] = match ($name) {
            'array_sum' => ['0', 'if (php::detail::intAddOverflow(total, n, &total)) ' . $reject, 0],
            'array_product' => ['1', 'if (php::detail::intMulOverflow(total, n, &total)) ' . $reject, 1],
            'min' => ['ZEND_LONG_MAX', 'if (n < total) total = n;', null],
            'max' => ['ZEND_LONG_MIN', 'if (n > total) total = n;', null],
        };
        $check = $emptyResult === null ? 'if (!zend_hash_num_elements(table)) ' . $reject . ' ' : '';
        $normalize = $absolute ? 'if (n == ZEND_LONG_MIN) ' . $reject . ' if (n < 0) n = -n; ' : '';
        $loop = $check
            . 'php::Int total = ' . $initial . '; zval *item; ZEND_HASH_FOREACH_VAL(table, item) { '
            . 'ZVAL_DEREF(item); if (Z_TYPE_P(item) != IS_LONG) ' . $reject . ' php::Int n = Z_LVAL_P(item); '
            . $normalize . $step . ' } ZEND_HASH_FOREACH_END(); ';
        return [$source, $loop, $emptyResult];
    }

    /**
     * Bind the same borrowed inputs as a callback, but only for stable locals
     * and literal paths. The generated probes run before any user code.
     * @return array{array{string, Expr, Expr}, array<string, string>, string}|null
     */
    private function rowArrayPair(Expr\FuncCall $call): ?array
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')
            || ($plan = $this->callbackMergePlan($call)) === null) {
            return null;
        }
        return $this->rowArrayArguments($call, $plan, 2);
    }

    /** Only literal options can be replayed after the guarded source lookup. */
    private function rowArrayView(Expr\FuncCall $call): ?array
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')) {
            return null;
        }
        if ($this->rowCall($call, 'array_slice', 2, 4)) {
            foreach (array_slice($call->args, 1, 2) as $i => $arg) {
                $bound = $arg->value;
                if ($i === 1 && $this->isNull($bound) && $this->context->getMaterializedExpression($bound) === null) {
                    continue;
                }
                if (!($bound instanceof Node\Scalar\Int_ || $bound instanceof Expr\UnaryMinus)
                    || !$this->isSimpleIntegerOperand($bound)) {
                    return null;
                }
            }
            $flag = $call->args[3]->value ?? null;
            $keep = $flag === null ? 'false' : $this->nativeBoolLiteral($flag);
            if ($keep === null || ($flag && $this->context->getMaterializedExpression($flag) !== null)) {
                return null;
            }
            return $this->rowArrayArguments($call, ['array_slice', null, $keep === 'true'], 1);
        }
        $plan = $this->callbackArrayTransform($call);
        return $plan === null ? null : $this->rowArrayArguments($call, $plan, 1);
    }

    private function rowArrayArguments(Expr\FuncCall $call, array $plan, int $sources, bool $arrayResult = true): ?array
    {
        $inputs = [];
        $arguments = [];
        $hasProperty = false;
        foreach ($call->args as $i => $arg) {
            $operand = $arg->value;
            if ($i >= $sources) {
                $arguments[] = $this->parseExpr($operand);
                continue;
            }
            $optional = $operand instanceof Expr\BinaryOp\Coalesce;
            if ($optional && (!$operand->right instanceof Expr\Array_ || $operand->right->items)) {
                return null;
            }
            $root = $optional ? $operand->left : $operand;
            if ($arrayResult && ($root instanceof Expr\PropertyFetch || $root instanceof Expr\ArrayDimFetch)
                && in_array($plan[0], ['array_merge', 'array_replace', 'array_unique', 'array_count_values', 'array_diff', 'array_intersect', 'array_diff_assoc',
                    'array_intersect_assoc', 'array_intersect_key', 'array_diff_key'], true)
                && ($probe = $this->propertyArrayProbe($operand)) !== null) {
                $inputs[spl_object_id($root)] = $probe;
                $hasProperty = true;
                continue;
            }
            $local = null;
            $value = null;
            if ($root instanceof Expr\ArrayDimFetch) {
                if ($this->rowFieldPath($root, $local, allowArray: true) === null
                    || ($value = $this->callbackTypeOperand($root, $optional)) === null) {
                    return null;
                }
                while ($root instanceof Expr\ArrayDimFetch) {
                    $root = $root->var;
                }
            } elseif ($root instanceof Expr\Variable && is_string($root->name)
                && $this->getTypedArrayDefinition($root) === null && !$this->isSuperGlobal($root->name)) {
                $local = $this->rowLocal($root);
                if ($local === null && $this->isPureCompositionValue($root, Type::ARRAY)) {
                    $local = $this->parseIdentifier($root);
                }
            }
            if ($local === null || !$root instanceof Expr\Variable || !is_string($root->name)) {
                return null;
            }
            $inputs[$root->name] = $local . '.unwrap_ptr()';
            $value = 'php::copyValue(' . ($value ?? $local) . ')';
            // Only an explicit ?? [] makes a source lookup silent. Keep any
            // other invalid value for the builtin's normal type check.
            $arguments[] = $optional
                ? '[](php::Var v) -> php::Var { if (Z_TYPE_P(v.unwrap_ptr()) <= IS_NULL) return php::Array::emptyValue(); '
                    . 'return v; }(' . $value . ')'
                : $value;
        }
        if ($hasProperty) {
            // Fallback-only coalesce temporaries must not mark the original
            // operands materialized while the consumer is still being lowered.
            $ordinary = clone $call;
            foreach ($call->args as $i => $arg) {
                $ordinary->args[$i] = clone $arg;
                $ordinary->args[$i]->value = clone $arg->value;
            }
            return [$plan, $inputs, $this->rowBuiltinFallback($ordinary, Type::ARRAY, false)];
        }
        // Braced arguments snapshot each read before the next can run a getter.
        $invoke = $arrayResult ? 'php::callArray' : 'php::call';
        $fallback = '[&] { return ' . $invoke . '(' . $this->getFuncPtr($plan[0]) . ', php::VarList{'
            . implode(', ', $arguments) . '}); }';
        return [$plan, $inputs, $fallback];
    }

    /** Project plain records with literal keys. No user code runs before a guard miss. */
    private function rowColumnResult(Expr\FuncCall $call, ?string $consumer = null): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')
            || !$this->rowCall($call, 'array_column', 2, 3)) {
            return null;
        }
        $keys = [1 => null, 2 => null];
        foreach ($keys as $i => $_) {
            if (!isset($call->args[$i])) {
                continue;
            }
            $key = $call->args[$i]->value;
            if ($this->context->getMaterializedExpression($key) !== null) {
                return null;
            }
            if (!$this->isNull($key) && (!$this->isRowFieldKey($key)
                || ($keys[$i] = $this->arrayProbeKey($key)) === null)) {
                return null;
            }
        }
        // Duplicate indices can replace earlier values. Reduce only sequential
        // projections and leave the existing sumColumn helper for plain locals.
        if ($consumer !== null && ($keys[2] !== null || $keys[1] === null
            || ($consumer === 'array_sum' && $call->args[0]->value instanceof Expr\Variable))) {
            return null;
        }
        if (($binding = $this->rowArrayArguments($call, ['array_column'], 1)) === null) {
            return null;
        }
        $reads = '';
        $fallback = $this->genTmpVarName();
        $operand = $this->callbackArrayOperand($call->args[0]->value, $binding[1], $fallback . '()', $reads);
        if ($operand === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        $loop = 'zval *record; ZEND_HASH_FOREACH_VAL(rows, record) { ZVAL_DEREF(record); '
            . 'if (UNEXPECTED(Z_TYPE_P(record) != IS_ARRAY)) return miss(); '
            . ($keys[1] === null ? 'const zval *field = record; '
                : 'auto *field = php::detail::probeDim(record, ' . $keys[1] . '); '
                    . 'if (UNEXPECTED(!field)) return miss(); if (field == php::undef()) continue; ');
        if ($consumer !== null) {
            $count = $consumer === 'count';
            $ordinary = $count ? 'php::fn::count((' . $binding[2] . ')())'
                : 'php::call(' . $this->getFuncPtr('array_sum') . ', php::VarList{(' . $binding[2] . ')()})';
            return '[&](auto ' . $fallback . ') -> ' . ($count ? 'php::Int' : 'php::Var') . ' { ' . $reads
                . ($optional ? 'if (Z_TYPE_P(' . $slot . ') <= IS_NULL) return 0L; ' : '')
                . 'auto *rows = Z_ARRVAL_P(' . $slot . '); php::Int total = 0; auto &miss = ' . $fallback . '; '
                . $loop . ($count ? '++total; '
                    : 'if (Z_TYPE_P(field) != IS_LONG || php::detail::intAddOverflow(total, Z_LVAL_P(field), &total)) '
                        . 'return miss(); ')
                . '} ZEND_HASH_FOREACH_END(); return total; }([&] { return ' . $ordinary . '; })';
        }
        $insert = 'zval value; ZVAL_COPY(&value, field); zend_hash_next_index_insert_new(table, &value); ';
        if ($keys[2] !== null) {
            // A missing index appends. Updates preserve the position of the first
            // occurrence and symtable handles canonical decimal string indices.
            $insert = 'auto *index = php::detail::probeDim(record, ' . $keys[2] . '); '
                . 'if (UNEXPECTED(!index)) return miss(); zval value; ZVAL_COPY(&value, field); '
                . 'if (Z_TYPE_P(index) == IS_LONG) zend_hash_index_update(table, Z_LVAL_P(index), &value); '
                . 'else if (Z_TYPE_P(index) == IS_STRING) zend_symtable_update(table, Z_STR_P(index), &value); '
                . 'else if (index != php::undef() || !zend_hash_next_index_insert(table, &value)) '
                . '{ zval_ptr_dtor(&value); return miss(); } ';
        }
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        $call->setAttribute(self::ATTR_OWNED_RESULT, true);
        $objects = '';
        if (!$this->class && !$this->noLiteralStrings && count($call->args) === 2
            && ($member = $call->args[1]->value) instanceof Node\Scalar\String_ && $this->isExactStringKey($member)
            && ($cache = $this->localLoopCallCache('php::IntegerPropertyCache')) !== null) {
            $objects = 'if (HT_IS_PACKED(rows) && rows->nNumUsed && HT_IS_WITHOUT_HOLES(rows)'
                . ' && Z_TYPE(rows->arPacked[0]) == IS_OBJECT) return ' . $cache . '.integerColumn(rows, '
                . $this->parseIdentifier($member) . ', ' . $fallback . '); ';
        }
        // Destroy any partial copies before invoking getters or handling errors.
        return '[&](auto ' . $fallback . ') -> php::Array { ' . $reads
            . ($optional ? 'if (Z_TYPE_P(' . $slot . ') <= IS_NULL) return php::Array::emptyValue(); ' : '')
            . 'auto *rows = Z_ARRVAL_P(' . $slot . '); ' . $objects . 'auto *table = zend_new_array(zend_hash_num_elements(rows)); '
            . 'auto result = php::Array::adoptArray(table); auto miss = [&] { result.unset(); return ' . $fallback . '(); }; '
            . $loop . $insert
            . '} ZEND_HASH_FOREACH_END(); return result; }(' . $binding[2] . ')';
    }

    /** A conditional between local arrays is a borrowed input, never an owned result. */
    private function selectedKeySet(Expr\FuncCall $call): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')
            || (!$this->rowCall($call, 'array_intersect_key', 2, 2) && !$this->rowCall($call, 'array_diff_key', 2, 2))
            || !($left = $call->args[0]->value) instanceof Expr\Variable
            || !($choice = $call->args[1]->value) instanceof Expr\Ternary || !$choice->if
            || !$this->isPureNativeIntegerExpression($choice->cond)
            || $this->context->getMaterializedExpression($choice) !== null) {
            return null;
        }
        foreach ([$left, $choice->if, $choice->else] as $base) {
            if (!$base instanceof Expr\Variable || !$this->isPureCompositionValue($base, Type::ARRAY)
                || $this->getTypedArrayDefinition($base) || $this->context->getMaterializedExpression($base) !== null) {
                return null;
            }
        }
        $op = $this->rowCall($call, 'array_diff_key', 2, 2) ? 'array_diff_key' : 'array_intersect_key';
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        $call->setAttribute(self::ATTR_OWNED_RESULT, true);
        return '[](const php::Array &a, const php::Array &b, auto miss) { if (!a.isArray() || !b.isArray()) return miss(); '
            . 'auto *first = a.array(); auto *second = b.array(); ' . $this->copyKeySetEntries($op)
            . 'return php::Array::adoptArray(out); }(' . $this->parseIdentifier($left) . ', ('
            . $this->parseExpr($choice->cond) . ' ? ' . $this->parseIdentifier($choice->if) . ' : '
            . $this->parseIdentifier($choice->else) . '), ' . $this->rowBuiltinFallback($call, Type::ARRAY, true) . ')';
    }

    /** Combining two complete columns does not require two intermediate arrays. */
    private function combineColumns(Expr\FuncCall $call): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->noLiteralStrings || $call->getAttribute('rowBuiltinFallback')
            || !$this->rowCall($call, 'array_combine', 2, 2)) {
            return null;
        }
        $keys = $call->args[0]->value;
        $values = $call->args[1]->value;
        if ($this->rowCall($keys, 'array_keys', 1, 1) && $this->rowCall($values, 'array_values', 1, 1)
            && ($left = $this->propertyArrayProbe($keys->args[0]->value)) !== null
            && ($right = $this->propertyArrayProbe($values->args[0]->value)) !== null) {
            $call->setAttribute(self::ATTR_OWNED_RESULT, true);
            return 'typephp_combine_keys_values(' . $left . ', ' . $right . ', '
                . $this->rowBuiltinFallback($call, Type::ARRAY, true) . ')';
        }
        $source = null;
        $fields = [];
        foreach ($call->args as $arg) {
            $column = $arg->value;
            if (!$this->rowCall($column, 'array_column', 2, 2)
                || $this->context->getMaterializedExpression($column) !== null
                || !($rows = $column->args[0]->value) instanceof Expr\Variable
                || !$this->isPureCompositionValue($rows, Type::ARRAY) || $this->getTypedArrayDefinition($rows)
                || $this->context->getMaterializedExpression($rows) !== null
                || ($source !== null && $source !== $rows->name)
                || !$this->isRowFieldKey($column->args[1]->value)
                || ($field = $this->arrayProbeKey($column->args[1]->value)) === null) {
                return null;
            }
            $source = $rows->name;
            $fields[] = $field;
        }
        $call->setAttribute(self::ATTR_OWNED_RESULT, true);
        return 'typephp_combine_columns(' . $this->parseIdentifier($call->args[0]->value->args[0]->value)
            . ', ' . implode(', ', $fields) . ', ' . $this->rowBuiltinFallback($call, Type::ARRAY, true) . ')';
    }

    private function integerArrayPatch(Expr $patch): ?string
    {
        if (!$patch instanceof Expr\Array_ || !$patch->items || count($patch->items) > 8
            || $this->context->getMaterializedExpression($patch) !== null || $this->noLiteralStrings) {
            return null;
        }
        $pairs = [];
        foreach ($patch->items as $item) {
            if (!$item || $item->byRef || $item->unpack || !$item->key || !$this->isExactStringKey($item->key)
                || isset($pairs[$item->key->value]) || $this->context->getMaterializedExpression($item->key) !== null
                || !($this->isNativeIntegerValue($item->value) || $this->isNativeBitwiseExpression($item->value))) {
                return null;
            }
            $key = $this->literalStringPointer($this->parseIdentifier($item->key));
            $pairs[$item->key->value] = '{' . $key . ', ' . $this->parseExpr($item->value) . '}';
        }
        return '{' . implode(', ', $pairs) . '}';
    }

    private function rowArrayPairResult(Expr\FuncCall $call): ?string
    {
        if (!$call->getAttribute('rowBuiltinFallback') && $this->canOptimizeRowBuiltins()
            && $this->rowCall($call, 'array_replace', 2, 2)
            && ($input = $this->propertyArrayProbe($call->args[0]->value)) !== null
            && ($entries = $this->integerArrayPatch($call->args[1]->value)) !== null) {
            $call->setAttribute(self::ATTR_OWNED_RESULT, true);
            return 'typephp_replace_array_patch(' . $input . ', ' . $entries . ', '
                . $this->rowBuiltinFallback($call, Type::ARRAY, true) . ')';
        }
        if (($direct = $this->selectedKeySet($call) ?? $this->combineColumns($call)) !== null) {
            return $direct;
        }
        if (($pair = $this->rowArrayPair($call)) === null) {
            return null;
        }
        [$plan, $inputs, $ordinary] = $pair;
        $reads = '';
        $captures = null;
        $fallback = $this->genTmpVarName();
        $slots = $this->callbackMergeInputs($plan, $inputs, null, $fallback . '()', $reads, $captures);
        if ($slots === null) {
            return null;
        }
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        $call->setAttribute(self::ATTR_OWNED_RESULT, true);
        $body = match ($plan[0]) {
            'array_merge' => 'return php::fn::detail::mergeArrayPair(' . $slots[0] . ', ' . $slots[1] . ');',
            'array_replace' => 'auto out = php::Array::adoptArray(zend_array_dup(Z_ARRVAL_P(' . $slots[0] . '))); '
                . 'zend_hash_merge(out.array(), Z_ARRVAL_P(' . $slots[1] . '), zval_add_ref, true); '
                . 'php::throwErrorIfOccurred(); return out;',
            default => 'auto *first = Z_ARRVAL_P(' . $slots[0] . '); auto *second = Z_ARRVAL_P(' . $slots[1] . '); '
                . $this->copyKeySetEntries($plan[0]) . 'return php::Array::adoptArray(out);',
        };
        return '[&](auto ' . $fallback . ') -> php::Array { ' . $reads . $body . ' }(' . $ordinary . ')';
    }

    private function rowArrayViewResult(string $name, Expr\FuncCall $call): ?string
    {
        if (isset($call->args[0]) && $name !== 'array_values'
            && ($this->arrayWithEmptyDefault($call->args[0]->value) instanceof Expr\PropertyFetch
                || ($name === 'array_keys' && $this->arrayWithEmptyDefault($call->args[0]->value) instanceof Expr\StaticPropertyFetch))) {
            return $this->propertyArrayBuiltin($name, $call);
        }
        // Keep the existing helpers for local arrays and simple reversals.
        $input = $call->args[0]->value ?? null;
        $optional = $input instanceof Expr\BinaryOp\Coalesce;
        if (count($call->args) === 1 && !$optional
            && ($name === 'array_reverse' || !$input instanceof Expr\ArrayDimFetch)) {
            return null;
        }
        if (($binding = $this->rowArrayView($call)) === null) {
            return null;
        }
        [$plan, $inputs, $ordinary] = $binding;
        if ($name === 'array_slice' && !$plan[2] && !$optional) {
            return null;
        }
        // Bind outside the writer so its result parameter cannot shadow a PHP local.
        $source = $this->genTmpVarName();
        $bound = [array_key_first($inputs) => $source];
        $captures = [];
        $writer = $name === 'array_slice' ? $this->mapSlice($call, $bound, $captures)
            : $this->mapArrayTransform($call, $plan, $bound);
        if ($writer === null) {
            return null;
        }
        return $this->rowArrayWriter($call, $inputs, $bound, $ordinary, $writer);
    }

    /** Bind roots outside the writer so its C++ locals cannot hide a PHP variable. */
    private function rowArrayWriter(
        Expr\FuncCall $call, array $inputs, array $bound, string $ordinary, string $writer,
    ): string {
        $fallback = $this->genTmpVarName();
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        $call->setAttribute(self::ATTR_OWNED_RESULT, true);
        // Keep the complete zval, including immutable empty-array flags.
        return '[&](const zval *' . implode(', const zval *', $bound) . ', auto ' . $fallback . ') -> php::Array { '
            . 'auto value = php::Array::emptyValue(); if (![&](zval *result) -> bool { ' . $writer
            . 'return true; }(value.ptr())) return ' . $fallback . '(); return value; }(' . implode(', ', $inputs) . ', '
            . $ordinary . ')';
    }

    private function rowShapeBinding(Expr\FuncCall $call): ?array
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')) {
            return null;
        }
        $name = match (true) {
            $this->rowCall($call, 'array_chunk', 2, 3) => 'array_chunk',
            $this->rowCall($call, 'array_pad', 3, 3) => 'array_pad',
            $this->rowCall($call, 'array_combine', 2, 2) => 'array_combine',
            default => null,
        };
        if ($name === null) {
            return null;
        }
        $combine = $name === 'array_combine';
        // rowArrayArguments emits the fallback expressions. Never parse an
        // effectful option speculatively before the writer validates it.
        if (!$combine) {
            foreach (array_slice($call->args, 1) as $arg) {
                $option = $arg->value;
                if ($this->context->getMaterializedExpression($option) !== null
                    || (!$option instanceof Node\Scalar\Int_ && !$option instanceof Node\Scalar\String_
                        && $this->nativeBoolLiteral($option) === null && !$this->isNull($option)
                        && !($option instanceof Expr\UnaryMinus && $this->isSimpleIntegerOperand($option)))) {
                    return null;
                }
            }
        }
        return $this->rowArrayArguments($call, [$name], $combine ? 2 : 1);
    }

    /** Share callback projections and their size-only paths with ordinary row loops. */
    private function rowShapeResult(Expr\FuncCall $call, bool $countOnly = false): ?string
    {
        // Let genArrayPad use the dense-list writer for a direct array input.
        if (!$countOnly && $this->rowCall($call, 'array_pad', 3, 3)
            && $call->args[0]->value instanceof Expr\Variable
            && $this->isPureCompositionValue($call->args[0]->value, Type::ARRAY)) {
            return null;
        }
        if (($binding = $this->rowShapeBinding($call)) === null) {
            return null;
        }
        [$operation, $inputs, $ordinary] = $binding;
        $bound = $inputs;
        if (!$countOnly) {
            foreach ($inputs as $root => $_) {
                $bound[$root] = $this->genTmpVarName();
            }
        }
        $reads = '';
        $captures = null;
        $fallback = $countOnly ? $this->genTmpVarName() : null;
        $miss = $countOnly ? 'php::fn::count(' . $fallback . '())' : 'false';
        if ($operation[0] === 'array_combine') {
            $code = $this->callbackCombine($call, $bound, null, $miss, $reads, $captures, $countOnly);
            if ($code === null) {
                return null;
            }
        } else {
            if (($plan = $this->callbackSizedArray($call, $bound, $miss, $reads, $countOnly)) === null) {
                return null;
            }
            $code = $countOnly ? $this->callbackSizedCount($plan) : $reads . $this->mapSizedArray($call, $plan);
        }
        if ($countOnly) {
            return '[&](auto ' . $fallback . ') -> php::Int { ' . $reads . 'return ' . $code . '; }(' . $ordinary . ')';
        }
        return $this->rowArrayWriter($call, $inputs, $bound, $ordinary, $code);
    }

    /** A chunk is always non-null. For a padded list select the original bucket or the fill. */
    private function rowSizedItem(
        Expr\ArrayDimFetch $read, string $key, array $inputs, bool $getValue, string $miss, string &$reads,
    ): ?string {
        if (!$read->dim instanceof Node\Scalar\Int_ || $read->dim->value < 0
            || ($plan = $this->callbackSizedArray($read->var, $inputs, $miss, $reads)) === null) {
            return null;
        }
        [$slot, $optional, $width, $fill] = $plan;
        $item = $this->genTmpVarName();
        if ($fill === null) {
            if ($getValue) {
                return null;
            }
            $present = $this->genTmpVarName();
            $reads .= 'zval ' . $present . '{}; ZVAL_TRUE(&' . $present . '); const zval *' . $item
                . ' = ' . $key . ' < ' . $this->callbackSizedCount($plan) . ' ? &' . $present . ' : php::undef(); ';
            return $item;
        }
        $size = $this->callbackArraySize($slot, $optional);
        $index = $width < 0 ? $key . ' - (' . abs($width) . ' - size)' : $key;
        $reads .= 'const zval *' . $item . ' = php::undef(); { const php::Int size = ' . $size . '; '
            . 'if (size >= ' . abs($width) . ') { ' . $item . ' = php::detail::probeDim(' . $slot . ', ' . $key . '); } '
            . 'else if (' . $key . ' < ' . abs($width) . ') { '
            . 'if (size && (!HT_IS_PACKED(Z_ARRVAL_P(' . $slot . ')) || !HT_IS_WITHOUT_HOLES(Z_ARRVAL_P('
            . $slot . ')))) return ' . $miss . '; const php::Int index = ' . $index . '; '
            . $item . ' = index < 0 || index >= size ? ' . $fill . ' : php::detail::probeDim(' . $slot . ', index); } } ';
        return $item;
    }

    /** Scan every key even after a hit. A later key may overwrite it or require a PHP conversion. */
    private function rowCombinedItem(
        Expr\ArrayDimFetch $read, string $key, array $inputs, string $miss, string &$reads,
    ): ?string {
        $captures = null;
        $plan = ['array_combine', $read->var->args[0]->value, $read->var->args[1]->value];
        if (($slots = $this->callbackMergeInputs($plan, $inputs, null, $miss, $reads, $captures)) === null) {
            return null;
        }
        $item = $this->genTmpVarName();
        $reads .= 'const zval *' . $item . ' = php::undef(); { auto *keys = Z_ARRVAL_P(' . $slots[0] . '); '
            . 'auto *values = Z_ARRVAL_P(' . $slots[1] . '); '
            . 'if (zend_hash_num_elements(keys) != zend_hash_num_elements(values)) return ' . $miss . '; '
            . 'uint32_t pos = 0; zval *entry; ZEND_HASH_FOREACH_VAL(keys, entry) { ZVAL_DEREF(entry); '
            . 'if (Z_TYPE_P(entry) != IS_LONG && Z_TYPE_P(entry) != IS_STRING) return ' . $miss . '; '
            . $this->rowKeyMatch($read, $key)
            . 'zval *value; do { if (pos >= values->nNumUsed) return ' . $miss . '; '
            . 'value = ZEND_HASH_ELEMENT(values, pos); ++pos; } while (Z_ISUNDEF_P(value)); '
            . 'if (UNEXPECTED(Z_TYPE_P(value) == IS_INDIRECT)) return ' . $miss . '; '
            . 'if (match) { ZVAL_DEREF(value); ' . $item . ' = value; } } ZEND_HASH_FOREACH_END(); } ';
        return $item;
    }

    /** Slice bounds count live entries. Only numeric keys consume a reindexed position. */
    private function rowSliceItem(
        Expr\ArrayDimFetch $read, string $key, array $inputs, string $miss, string &$reads,
    ): ?string {
        $captures = null;
        if (($slice = $this->callbackSliceRange($read->var, $inputs, null, $miss, $reads, $captures)) === null) {
            return null;
        }
        [$table, $range, $preserve] = $slice;
        $item = $this->genTmpVarName();
        $named = $read->dim instanceof Node\Scalar\String_;
        $condition = $named ? 'name && zend_string_equals(name, ' . $key . ')'
            : ($preserve ? '!name && pos == static_cast<zend_ulong>(' . $key . ')' : '!name && seen++ == ' . $key);
        $reads .= 'const zval *' . $item . ' = php::undef(); if (' . $range . '.length) { ';
        if (!$named) {
            $index = $preserve ? $key : $range . '.start + ' . $key;
            $within = $preserve ? $key . ' >= ' . $range . '.start && ' . $key . ' - ' . $range . '.start < '
                . $range . '.length' : $key . ' < ' . $range . '.length';
            $reads .= 'if (HT_IS_PACKED(' . $table . ') && HT_IS_WITHOUT_HOLES(' . $table . ')) { '
                . 'if (' . $within . ') ' . $item . ' = &' . $table . '->arPacked[' . $index . ']; } else ';
        }
        $reads .= '{ auto skip = ' . $range . '.start, left = ' . $range . '.length; '
            . ($named || $preserve ? '' : 'php::Int seen = 0; ')
            . '[[maybe_unused]] zend_ulong pos; zend_string *name; zval *entry; '
            . 'ZEND_HASH_FOREACH_KEY_VAL(' . $table . ', pos, name, entry) { if (skip) { --skip; continue; } '
            . 'if (' . $condition . ') { ' . $item . ' = entry; break; } if (!--left) break; } ZEND_HASH_FOREACH_END(); } '
            . 'if (Z_TYPE_P(' . $item . ') == IS_INDIRECT) return ' . $miss . '; ZVAL_DEREF(' . $item . '); } ';
        return $item;
    }

    /** Only the final lookup is silent. Invalid operands replay the original function call. */
    private function rowArrayPresence(Expr\ArrayDimFetch $read, bool $getValue, ?string $result): ?string
    {
        if (!$this->isRowFieldKey($read->dim) || $this->isArrayDimFetchUpdate($read)
            || $this->context->getMaterializedExpression($read) !== null
            || ($binding = $this->rowArrayPair($read->var) ?? $this->rowArrayView($read->var)
                ?? $this->rowValueSet($read->var) ?? $this->rowUniqueBinding($read->var)
                ?? $this->rowValueFilter($read->var) ?? $this->rowShapeBinding($read->var)) === null
            || ($key = $this->arrayProbeKey($read->dim)) === null) {
            return null;
        }
        [$plan, $inputs, $ordinary] = $binding;
        $reads = '';
        $captures = null;
        $fallback = $this->genTmpVarName();
        $fetch = 'typephp_isset_dim(';
        if ($getValue) {
            $result ??= $this->addTmpVar(Type::VAR);
            $fetch = 'typephp_fetch_dim(' . $result . ', ';
        }
        $miss = $fetch . $fallback . '(), ' . $key . ')';
        $item = match ($plan[0]) {
            'array_chunk', 'array_pad' => $this->rowSizedItem($read, $key, $inputs, $getValue, $miss, $reads),
            'array_combine' => $this->rowCombinedItem($read, $key, $inputs, $miss, $reads),
            'array_diff', 'array_intersect', 'array_diff_assoc', 'array_intersect_assoc' =>
                $this->rowValueFilterItem($read, $key, $plan, $inputs, $miss, $reads),
            'array_unique' => $this->rowUniqueItem($read, $key, $plan, $inputs, $miss, $reads),
            'array_flip', 'array_fill_keys', 'array_count_values' =>
                $this->rowValueSetItem($read, $key, $plan, $inputs, $miss, $reads),
            'array_slice' => $this->rowSliceItem($read, $key, $inputs, $miss, $reads),
            'array_reverse', 'array_keys', 'array_values' =>
                $this->callbackTransformItem($read, $plan, $inputs, $miss, $reads),
            default => $this->callbackMergeItem($read, $plan, $inputs, null, $miss, $reads, $captures),
        };
        if ($item === null) {
            return null;
        }
        if ($getValue) {
            $read->setAttribute('chainOpResult', $result);
        }
        // Snapshot before overwriting the previous result. Its destructor can
        // invalidate the bucket, so nothing may read the slot after the copy.
        return '[&](auto ' . $fallback . ') -> bool { ' . $reads
            . 'if (UNEXPECTED(!' . $item . ')) return ' . $miss . '; '
            . 'if (Z_TYPE_P(' . $item . ') <= IS_NULL) return false; '
            . ($getValue ? $result . ' = php::copyValue(*' . $item . '); ' : '')
            . 'return true; }(' . $ordinary . ')';
    }

    /** Only compute the output size when every omitted argument is side-effect free. */
    private function propertyTransformCount(Expr\FuncCall $call, Expr\FuncCall $arg): ?string
    {
        $args = $arg->args;
        $body = null;
        if ($this->rowCall($arg, 'array_reverse', 1, 2)
            && (!isset($args[1]) || $this->nativeBoolLiteral($args[1]->value) !== null)) {
            $body = 'return n;';
        } elseif ($this->rowCall($arg, 'array_pad', 3, 3) && $args[1]->value instanceof Node\Scalar\Int_
            && $args[1]->value->value >= 0 && $args[1]->value->value <= 1048576 && $this->isNativeIntegerValue($args[2]->value)) {
            $body = 'return std::max<php::Int>(n, ' . $this->parseIdentifier($args[1]->value) . ');';
        } elseif ($this->rowCall($arg, 'array_chunk', 2, 3)
            && (!isset($args[2]) || $this->nativeBoolLiteral($args[2]->value) !== null)
            && $args[1]->value instanceof Node\Scalar\Int_ && $args[1]->value->value > 0 && $this->isNativeIntegerValue($args[1]->value)) {
            $body = 'return n ? 1 + (n - 1) / ' . $this->parseIdentifier($args[1]->value) . ' : 0;';
        } elseif ($this->rowCall($arg, 'array_slice', 2, 4)
            && (!isset($args[3]) || $this->nativeBoolLiteral($args[3]->value) !== null)
            && $args[1]->value instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($args[1]->value)) {
            $bounds = $this->parseIdentifier($args[1]->value);
            if (isset($args[2]) && !$this->isNullExpr($args[2]->value)) {
                if (!$args[2]->value instanceof Node\Scalar\Int_ || !$this->isNativeIntegerValue($args[2]->value)) {
                    return null;
                }
                $bounds .= ', ' . $this->parseIdentifier($args[2]->value);
            }
            $body = 'return typephp_detail::sliceRange(n, ' . $bounds . ').length;';
        } elseif ($this->rowCall($arg, 'array_filter', 2, 2) && $args[1]->value instanceof Node\Scalar\String_
            && $args[1]->value->value === 'strlen') {
            $body = 'return typephp_count_nonempty_strings(table, fallback);';
        } elseif ($this->rowCall($arg, 'array_replace', 2, 2) || $this->rowCall($arg, 'array_replace_recursive', 2, 2)
            || $this->rowCall($arg, 'array_intersect_assoc', 2, 2) || $this->rowCall($arg, 'array_diff_assoc', 2, 2)) {
            $operation = match (true) {
                $this->rowCall($arg, 'array_diff_assoc', 2, 2) => 'Difference',
                $this->rowCall($arg, 'array_intersect_assoc', 2, 2) => 'Intersection',
                default => 'Replace',
            };
            $input = $this->propertyArrayProbe($args[0]->value);
            return $input === null || ($entries = $this->integerArrayPatch($args[1]->value)) === null
                ? null : 'typephp_count_array_patch<TypePhpArrayPatch::' . $operation . '>('
                    . $input . ', ' . $entries . ', ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
        }
        if ($body === null || ($probe = $this->propertyArrayProbe($args[0]->value)) === null) {
            return null;
        }
        return '[&](const zval *input, auto fallback) -> php::Int { if (!input || Z_TYPE_P(input) != IS_ARRAY'
            . ' || (HT_FLAGS(Z_ARRVAL_P(input)) & HASH_FLAG_HAS_EMPTY_IND)) return fallback(); '
            . 'auto *table = Z_ARRVAL_P(input); [[maybe_unused]] const php::Int n = zend_hash_num_elements(table); '
            . $body . ' }(' . $probe . ', ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
    }

    private function rowCount(Expr\FuncCall $call, Expr $arg): ?string
    {
        if ($arg instanceof Expr\FuncCall && ($size = $this->propertyTransformCount($call, $arg)) !== null) {
            return $size;
        }
        // Keep the existing direct size expressions for simple slices and projections.
        if ($arg instanceof Expr\FuncCall && !$this->rowCall($arg, 'array_slice', 2, 3)
            && !$this->rowCall($arg, 'array_keys', 1, 1) && !$this->rowCall($arg, 'array_values', 1, 1)
            && ($binding = $this->rowArrayPair($arg) ?? $this->rowArrayView($arg)) !== null) {
            [$plan, $inputs, $ordinary] = $binding;
            $reads = '';
            $captures = null;
            $fallback = $this->genTmpVarName();
            $miss = 'php::fn::count(' . $fallback . '())';
            $count = match ($plan[0]) {
                'array_slice' => $this->callbackSliceNumber($arg, 'count', $inputs, null, $miss, $reads, $captures),
                'array_reverse', 'array_keys', 'array_values' =>
                    $this->callbackTransformCount($arg, $plan[1], $inputs, $miss, $reads),
                default => $this->callbackMergeCount($plan, $inputs, null, $miss, $reads, $captures),
            };
            if ($count !== null) {
                $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return '[&](auto ' . $fallback . ') -> php::Int { ' . $reads . 'return ' . $count . '; }('
                    . $ordinary . ')';
            }
        }
        if ($this->arrayWithEmptyDefault($arg) instanceof Expr\StaticPropertyFetch
            && ($probe = $this->propertyArrayProbe($arg)) !== null) {
            return '[](TypePhpIntegerTerm size, auto fallback) -> php::Int { return size.valid ? size.value : fallback(); }('
                . 'typephp_array_count_term(' . $probe . '), ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
        }
        $size = 'zend_hash_num_elements(table)';
        $source = $arg;
        $extra = null;
        if ($this->rowCall($arg, 'array_keys', 1, 1) || $this->rowCall($arg, 'array_values', 1, 1)) {
            $source = $arg->args[0]->value;
        } elseif ($this->rowCall($arg, 'array_filter', 1, 1)) {
            // Retain a snapshot across object casts and NaN diagnostics.
            $source = $arg->args[0]->value;
            if (($probe = $this->propertyArrayProbe($source)) !== null) {
                return '[](const zval *input, auto fallback) -> php::Int { return input && Z_TYPE_P(input) == IS_ARRAY '
                    . '? php::fn::countFilteredValues(' . $this->getFuncPtr('array_filter') . ', php::Array(input)) '
                    . ': fallback(); }(' . $probe . ', ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
            }
            $value = $source instanceof Expr\Variable ? 'row.unwrap_ptr()' : 'field';
            return $this->rowArrayResult($call, Type::INT, $source, 'return php::fn::countFilteredValues('
                . $this->getFuncPtr('array_filter') . ', php::Array(' . $value . '));', 0);
        } elseif ($this->rowCall($arg, 'array_slice', 2, 3)) {
            $source = $arg->args[0]->value;
            $bounds = [];
            foreach (array_slice($arg->args, 1) as $bound) {
                if (!$this->isSimpleIntegerOperand($bound->value)
                    || !($bound->value instanceof Node\Scalar\Int_ || $bound->value instanceof Expr\UnaryMinus)) {
                    return null;
                }
                $bounds[] = $this->parseExpr($bound->value);
            }
            $size = 'typephp_detail::sliceRange(' . $size . ', ' . implode(', ', $bounds) . ').length';
        } elseif ($arg instanceof Expr\BinaryOp\Plus) {
            $source = $arg->left;
            $extra = $arg->right;
        } elseif ($this->rowCall($arg, 'array_merge', 2, 2)) {
            $source = $arg->args[0]->value;
            $extra = $arg->args[1]->value;
        }
        if ($extra !== null) {
            // With one exact string key, both union and merge add one entry
            // iff it was absent. A computed value could have side effects.
            if (!$extra instanceof Expr\Array_ || count($extra->items) !== 1
                || $this->context->getMaterializedExpression($extra) !== null
                || !($item = $extra->items[0]) || $item->unpack || $item->byRef || !$item->key
                || !$this->isExactStringKey($item->key)
                || !($item->value instanceof Node\Scalar\Int_ || $item->value instanceof Node\Scalar\String_)) {
                return null;
            }
            $size .= ' + !zend_hash_exists(table, (' . $this->parseIdentifier($item->key) . ').str())';
        }
        return $this->rowArrayResult($call, Type::INT, $source, 'return ' . $size . ';', $extra === null ? 0 : 1);
    }

    /** Compare the key in place. A local cursor skips holes without moving PHP's array cursor. */
    private function strictRowBoundaryKey(Expr\FuncCall $call, Node\Scalar\String_ $literal): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->context->getMaterializedExpression($literal) !== null
            || !(($last = $this->rowCall($call, 'array_key_last', 1, 1)) || $this->rowCall($call, 'array_key_first', 1, 1))
            || $this->context->getMaterializedExpression($call->args[0]->value) !== null
            || ($input = $this->rowLocal($call->args[0]->value)) === null) {
            return null;
        }
        $name = $last ? 'array_key_last' : 'array_key_first';
        $cursor = $last ? 'zend_hash_internal_pointer_end_ex' : 'zend_hash_internal_pointer_reset_ex';
        return '[](const php::Var &row, const php::Str &expected) -> bool {'
            . ' if (!row.isArray()) return php::sameString(php::call(' . $this->getFuncPtr($name)
            . ', php::VarList{row}), expected); auto *table = row.array();'
            . ' if (HT_IS_PACKED(table) || !zend_hash_num_elements(table)) return false;'
            . ' HashPosition pos; ' . $cursor . '(table, &pos); zend_string *key; zend_ulong index;'
            . ' return zend_hash_get_current_key_ex(table, &key, &index, &pos) == HASH_KEY_IS_STRING'
            . ' && zend_string_equals(key, expected.str()); }(' . $input . ', ' . $this->parseIdentifier($literal) . ')';
    }

    /** Both strict membership and a search compared to false need only a hit. */
    private function strictRowMembership(Expr\FuncCall $call, string $name): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || count($call->args) !== 3
            || $this->nativeBoolLiteral($call->args[2]->value) !== 'true'
            || ($input = $this->rowLocal($call->args[1]->value)) === null) {
            return null;
        }
        $needle = $call->args[0]->value;
        if ($this->context->getMaterializedExpression($needle) !== null) {
            return null;
        }
        if ($needle instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($needle)) {
            $type = 'php::Int';
            $test = 'Z_TYPE_P(item) == IS_LONG && Z_LVAL_P(item) == needle';
        } elseif ($needle instanceof Node\Scalar\String_) {
            $type = 'const php::Str &';
            $test = 'Z_TYPE_P(item) == IS_STRING && zend_string_equals(Z_STR_P(item), needle.str())';
        } else {
            return null;
        }
        if ($name === 'in_array') {
            $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
        }
        $fallback = 'php::call(' . $this->getFuncPtr($name) . ', php::VarList{needle, row, true})';
        $fallback = $name === 'in_array' ? $fallback . '.toBool()' : '!' . $fallback . '.isFalse()';
        return '[](' . $type . ' needle, const php::Var &row) -> bool { if (!row.isArray()) return ' . $fallback
            . '; zval *item; ZEND_HASH_FOREACH_VAL(row.array(), item) { ZVAL_DEREF(item); if (' . $test
            . ') return true; } ZEND_HASH_FOREACH_END(); return false; }(' . $this->parseIdentifier($needle)
            . ', ' . $input . ')';
    }

    /** Only literal keys can be replayed without evaluating an offset twice. */
    private function isRowFieldKey(?Expr $key): bool
    {
        return $key instanceof Node\Scalar\Int_ ? $this->isNativeIntegerValue($key)
            : $key !== null && $this->isExactStringKey($key);
    }

    /** Only probeDim accepts a path. The byte-offset helper takes exactly one field key. */
    private function rowFieldPath(Expr $field, ?string &$input, bool $allowArray = false): ?string
    {
        $keys = [];
        while ($field instanceof Expr\ArrayDimFetch && $field->var instanceof Expr\ArrayDimFetch) {
            if (count($keys) >= 3 || !$this->isRowFieldKey($field->dim)
                || $this->context->getMaterializedExpression($field) !== null
                || $this->getTypedArrayAccessDefinition($field) !== null
                || ($key = $this->arrayProbeKey($field->dim)) === null) {
                return null;
            }
            $keys[] = $key;
            $field = $field->var;
        }
        $root = $this->rowFieldKey($field, $input, $allowArray);
        if ($root === null || !$keys) {
            return $root;
        }
        $keys[] = $root;
        return implode(', ', array_reverse($keys));
    }

    /** Resolve only literal offsets of the same local, without invoking ArrayAccess. */
    private function rowFieldKey(Expr $field, ?string &$input, bool $allowArray = false): ?string
    {
        if (!$field instanceof Expr\ArrayDimFetch || !$this->isRowFieldKey($field->dim)
            || $this->noLiteralStrings || $this->mixedDimensionReadArguments($field, allowArray: $allowArray) === null
            || ($key = $this->arrayProbeKey($field->dim)) === null) {
            return null;
        }
        $local = $this->rowLocal($field->var);
        if ($local === null && $allowArray && $this->isPureCompositionValue($field->var, Type::ARRAY)
            && $this->getTypedArrayDefinition($field->var) === null) {
            $local = $this->parseIdentifier($field->var);
        }
        if ($local === null || ($input !== null && $input !== $local)) {
            return null;
        }
        $input = $local;
        return $key;
    }

    /**
     * Only read literal keys on one local. A failed check must leave every
     * operand untouched so the original operation can run in PHP order.
     * @param list<string> $steps
     */
    private function integerFieldTerm(
        Expr $value, ?string &$input, array &$steps, string $miss, int $depth = 0,
    ): ?string {
        if ($this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        if ($value instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($value)) {
            return $this->parseIdentifier($value);
        }
        if ($value instanceof Expr\BitwiseNot && $value->expr instanceof Node\Scalar\Int_
            && $this->isNativeIntegerValue($value->expr)) {
            return '(~static_cast<php::Int>(' . $this->parseIdentifier($value->expr) . '))';
        }
        if ($depth < 3 && $value instanceof Expr\Ternary) {
            return $this->integerFieldChoice($value, $input, $steps, $miss, $depth + 1);
        }
        if ($depth < 3 && $value instanceof Expr\Match_) {
            return $this->integerFieldMatch($value, $input, $steps, $miss, $depth + 1);
        }
        $missing = '';
        if ($value instanceof Expr\BinaryOp\Coalesce && $value->right instanceof Node\Scalar\Int_
            && $this->isNativeIntegerValue($value->right)) {
            $missing = ', {' . $this->parseIdentifier($value->right) . ', true}';
            $value = $value->left;
            if (!$value instanceof Expr\ArrayDimFetch) {
                return null;
            }
        }
        if ($value instanceof Expr\ArrayDimFetch) {
            if (($key = $this->rowFieldPath($value, $input)) === null) {
                return null;
            }
            $slot = 'field' . count($steps);
            $steps[] = 'auto ' . $slot . ' = typephp_integer_dim(php::detail::probeDim(row.unwrap_ptr(), '
                . $key . ')' . $missing . '); if (!' . $slot . '.valid) return ' . $miss . '; ';
            return $slot . '.value';
        }
        if ($depth < 3 && $value instanceof Expr\UnaryMinus) {
            $term = $this->integerFieldTerm($value->expr, $input, $steps, $miss, $depth + 1);
            if ($term === null) {
                return null;
            }
            $steps[] = 'if (' . $term . ' == ZEND_LONG_MIN) return ' . $miss . '; ';
            return '(-' . $term . ')';
        }
        if ($depth >= 3 || !$value instanceof Expr\BinaryOp) {
            return null;
        }
        $op = $value->getOperatorSigil();
        // Keep shift counts valid on 32-bit targets too. Positive constant
        // divisors rule out both division by zero and MIN % -1.
        if (!in_array($op, ['+', '-', '*', '%', '<<', '>>', '&', '|', '^'], true)
            || ($op === '%' && (!$value->right instanceof Node\Scalar\Int_ || $value->right->value <= 0))
            || (($op === '<<' || $op === '>>') && (!$value->right instanceof Node\Scalar\Int_
                || $value->right->value < 0 || $value->right->value >= 32))) {
            return null;
        }
        if (($left = $this->integerFieldTerm($value->left, $input, $steps, $miss, $depth + 1)) === null
            || ($right = $this->integerFieldTerm($value->right, $input, $steps, $miss, $depth + 1)) === null) {
            return null;
        }
        return $this->checkedIntegerTerm($op, $left, $right, $steps, $miss);
    }

    /** @param list<string> $steps */
    private function checkedIntegerTerm(string $op, string $left, string $right, array &$steps, string $miss): string
    {
        // Overflow changes the type of this subexpression, even if the final
        // mask or division would fit in a native integer.
        $check = match ($op) {
            '+' => 'intAddOverflow', '-' => 'intSubOverflow', '*' => 'intMulOverflow', default => null,
        };
        if ($check !== null) {
            $tmp = 'number' . count($steps);
            $steps[] = 'php::Int ' . $tmp . '; if (php::detail::' . $check . '(' . $left . ', ' . $right
                . ', &' . $tmp . ')) return ' . $miss . '; ';
            return $tmp;
        }
        if ($op === '<<') {
            $left = 'static_cast<zend_ulong>(' . $left . ')';
        }
        return 'static_cast<php::Int>(' . $left . ' ' . $op . ' ' . $right . ')';
    }

    /**
     * Only the selected arm may read fields or check arithmetic. A miss
     * replays the complete expression before the accumulator is touched.
     * @param list<string> $steps
     */
    private function integerFieldMatch(
        Expr\Match_ $match, ?string &$input, array &$steps, string $miss, int $depth,
    ): ?string {
        if (($path = $this->rowFieldPath($match->cond, $input)) === null
            || ($tests = $this->literalMatchTests($match)) === null) {
            return null;
        }
        $slot = 'selected' . count($steps);
        $steps[] = 'php::Int ' . $slot . '; { const auto *subject = php::detail::probeDim(row.unwrap_ptr(), ' . $path
            . '); if (!subject || subject == php::undef()) return ' . $miss . '; ';
        foreach ($tests as $index => $test) {
            $steps[] = 'if (' . $test . ') { ';
            $term = $this->integerFieldTerm($match->arms[$index]->body, $input, $steps, $miss, $depth);
            if ($term === null) {
                return null;
            }
            $steps[] = $slot . ' = ' . $term . '; } else ';
        }
        $steps[] = '{ ';
        foreach ($match->arms as $arm) {
            if ($arm->conds === null) {
                $term = $this->integerFieldTerm($arm->body, $input, $steps, $miss, $depth);
                if ($term === null) {
                    return null;
                }
                $steps[] = $slot . ' = ' . $term . '; } } ';
                return $slot;
            }
        }
        // Let the ordinary match throw UnhandledMatchError.
        $steps[] = 'return ' . $miss . '; } } ';
        return $slot;
    }

    /**
     * Keep reads and arithmetic checks inside the selected branch. In the
     * short form the tested integer is also the value of the true branch.
     * @param list<string> $steps
     */
    private function integerFieldChoice(
        Expr\Ternary $choice, ?string &$input, array &$steps, string $miss, int $depth,
    ): ?string {
        if ($choice->if instanceof Node\Scalar\Int_ && $choice->else instanceof Node\Scalar\Int_) {
            // The existing boolean field cast already selects literals directly.
            return null;
        }
        $short = $choice->if === null;
        $test = $short
            ? $this->integerFieldTerm($choice->cond, $input, $steps, $miss, $depth)
            : $this->integerFieldPredicate($choice->cond, $input, $steps, $miss, $depth);
        if ($test === null) {
            return null;
        }
        $slot = 'selected' . count($steps);
        $steps[] = 'php::Int ' . $slot . '; if (' . $test . ') { ';
        $yes = $short ? $test : $this->integerFieldTerm($choice->if, $input, $steps, $miss, $depth);
        if ($yes === null) {
            return null;
        }
        $steps[] = $slot . ' = ' . $yes . '; } else { ';
        $no = $this->integerFieldTerm($choice->else, $input, $steps, $miss, $depth);
        if ($no === null) {
            return null;
        }
        $steps[] = $slot . ' = ' . $no . '; } ';
        return $slot;
    }

    /** @param list<string> $steps */
    private function integerFieldPredicate(
        Expr $condition, ?string &$input, array &$steps, string $miss, int $depth = 0,
    ): ?string {
        if ($depth > 3 || $this->context->getMaterializedExpression($condition) !== null) {
            return null;
        }
        $nullTest = ($condition instanceof Expr\BinaryOp\Identical || $condition instanceof Expr\BinaryOp\NotIdentical)
            && $this->isNull($condition->right);
        $field = $nullTest ? $condition->left : $condition;
        if ($field instanceof Expr\ArrayDimFetch) {
            if (($key = $this->rowFieldPath($field, $input)) === null) {
                return null;
            }
            $slot = 'flag' . count($steps);
            $steps[] = 'const auto *' . $slot . ' = php::detail::probeDim(row.unwrap_ptr(), ' . $key . '); '
                . 'if (!' . $slot . ' || ' . $slot . ' == php::undef()) return ' . $miss . '; ';
            if ($nullTest) {
                return '(Z_TYPE_P(' . $slot . ') ' . ($condition instanceof Expr\BinaryOp\Identical ? '==' : '!=') . ' IS_NULL)';
            }
            // Only null, booleans and integers have this direct truth test.
            $steps[] = 'if (Z_TYPE_P(' . $slot . ') > IS_LONG) return ' . $miss . '; ';
            return '(Z_TYPE_P(' . $slot . ') == IS_TRUE || (Z_TYPE_P(' . $slot . ') == IS_LONG && Z_LVAL_P(' . $slot . ')))';
        }
        if ($condition instanceof Expr\BinaryOp) {
            $op = $condition->getOperatorSigil();
            if (in_array($op, ['===', '!==', '<', '<=', '>', '>='], true)) {
                $left = $this->integerFieldTerm($condition->left, $input, $steps, $miss, $depth);
                $right = $this->integerFieldTerm($condition->right, $input, $steps, $miss, $depth);
                $compare = match ($op) { '===' => '==', '!==' => '!=', default => $op };
                return $left !== null && $right !== null ? '(' . $left . ' ' . $compare . ' ' . $right . ')' : null;
            }
            if ($op === '&&' || $op === '||') {
                $left = $this->integerFieldPredicate($condition->left, $input, $steps, $miss, $depth + 1);
                if ($left === null) {
                    return null;
                }
                $slot = 'test' . count($steps);
                $steps[] = 'bool ' . $slot . ' = ' . $left . '; if (' . ($op === '||' ? '!' : '') . $slot . ') { ';
                $right = $this->integerFieldPredicate($condition->right, $input, $steps, $miss, $depth + 1);
                if ($right === null) {
                    return null;
                }
                $steps[] = $slot . ' = ' . $right . '; } ';
                return $slot;
            }
        }
        $value = $this->integerFieldTerm($condition, $input, $steps, $miss, $depth);
        return $value === null ? null : '(' . $value . ' != 0)';
    }

    /** @return array{string, string, string}|null Receiver, checked reads and integer result. */
    private function integerFieldPlan(Expr $source, string $miss): ?array
    {
        $input = null;
        $steps = [];
        $term = $this->integerFieldTerm($source, $input, $steps, $miss);
        if ($term === null || $input === null) {
            return null;
        }
        return [$input, implode('', $steps), $term];
    }

    private function integerFieldResult(
        Expr\FuncCall|Expr\BinaryOp $expr, Expr $source, string $body, string $type = Type::VAR,
    ): ?string
    {
        if (($plan = $this->integerFieldPlan($source, 'fallback()')) === null) {
            return null;
        }
        [$input, $reads, $term] = $plan;
        return $this->guardedRowResult($expr, $type, $input, $reads . 'php::Int n = ' . $term . '; ' . $body);
    }

    private function floatFieldResult(Expr\FuncCall $call, string $type, Expr $source, string $body): ?string
    {
        $plan = $this->floatFieldPlan($source, 'fallback()');
        if ($plan === null) {
            return null;
        }
        [$input, $reads, $term] = $plan;
        return $this->guardedRowResult($call, $type, $input, $reads . 'php::Float n = ' . $term . '; ' . $body);
    }

    private function rowFieldMath(Expr\FuncCall $call, string $name): ?string
    {
        $input = null;
        if ($name === 'abs') {
            $diff = $call->args[0]->value;
            if (count($call->args) === 1 && ($this->isArithmeticValue($diff) || $diff instanceof Expr\Ternary)
                && !($diff instanceof Expr\BinaryOp\Minus && $diff->left instanceof Expr\ArrayDimFetch
                    && $diff->right instanceof Expr\ArrayDimFetch)) {
                return $this->integerFieldResult($call, $diff,
                    'if (n == ZEND_LONG_MIN) return fallback(); return n < 0 ? -n : n;');
            }
            if (count($call->args) !== 1 || !$diff instanceof Expr\BinaryOp\Minus
                || $this->context->getMaterializedExpression($diff) !== null
                || ($left = $this->rowFieldPath($diff->left, $input)) === null
                || ($right = $this->rowFieldPath($diff->right, $input)) === null) {
                return null;
            }
            return $this->guardedRowResult($call, Type::VAR, $input,
                'const auto *lhs = php::detail::probeDim(row.unwrap_ptr(), ' . $left . '); '
                . 'const auto *rhs = php::detail::probeDim(row.unwrap_ptr(), ' . $right . '); '
                . 'if (lhs && rhs && (Z_TYPE_P(lhs) == IS_DOUBLE || Z_TYPE_P(rhs) == IS_DOUBLE) '
                . '&& (Z_TYPE_P(lhs) == IS_LONG || Z_TYPE_P(lhs) == IS_DOUBLE) '
                . '&& (Z_TYPE_P(rhs) == IS_LONG || Z_TYPE_P(rhs) == IS_DOUBLE)) '
                . 'return std::fabs(zval_get_double(lhs) - zval_get_double(rhs)); '
                . 'auto a = typephp_integer_dim(lhs); auto b = typephp_integer_dim(rhs); '
                . 'php::Int delta; if (!a.valid || !b.valid || php::detail::intSubOverflow(a.value, b.value, &delta) '
                . '|| delta == ZEND_LONG_MIN) return fallback(); return delta < 0 ? -delta : delta;');
        }
        // Each level has exactly one literal bound and one live operand.
        $node = $call;
        $steps = [];
        $boundType = null;
        while ($node instanceof Expr\FuncCall && count($steps) < 2) {
            $min = $this->rowCall($node, 'min', 2, 2);
            if (!$min && !$this->rowCall($node, 'max', 2, 2)) {
                return null;
            }
            [$bound, $value] = [$node->args[0]->value, $node->args[1]->value];
            if (!$bound instanceof Node\Scalar\Int_ && !$bound instanceof Node\Scalar\Float_) {
                [$bound, $value] = [$value, $bound];
            }
            if (!$this->isLoopNumberLiteral($bound)) {
                return null;
            }
            $type = $bound instanceof Node\Scalar\Float_ ? Type::FLOAT : Type::INT;
            $boundType ??= $type;
            if ($type !== $boundType) {
                return null;
            }
            $limit = $this->parseIdentifier($bound);
            if ($type === Type::FLOAT && PHP_VERSION_ID >= 80400) {
                // Zend's two-argument frameless calls select the RHS for
                // unordered doubles. Keep the operand order for signed zeros.
                [$lhs, $rhs] = $bound === $node->args[0]->value ? [$limit, 'n'] : ['n', $limit];
                $steps[] = 'n = ' . $lhs . ($min ? ' < ' : ' >= ') . $rhs . ' ? ' . $lhs . ' : ' . $rhs . '; ';
            } else {
                $steps[] = 'if (n ' . ($min ? '>' : '<') . ' ' . $limit . ') n = ' . $limit . '; ';
            }
            $node = $value;
        }
        $bounds = implode('', array_reverse($steps)) . 'return n;';
        if ($boundType === Type::FLOAT && PHP_VERSION_ID < 80400) {
            $bounds = 'if (n == 0.0 || std::isnan(n)) return fallback(); ' . $bounds;
        }
        if (($local = $this->rowLocal($node)) !== null) {
            return $this->guardedRowResult($call, Type::VAR, $local, $bounds, $boundType);
        }
        if ($boundType === Type::FLOAT && ($node instanceof Expr\ArrayDimFetch || $this->isArithmeticValue($node))) {
            return $this->floatFieldResult($call, Type::VAR, $node, $bounds);
        }
        if ($boundType === Type::INT && ($this->isArithmeticValue($node) || $node instanceof Expr\Ternary)) {
            return $this->integerFieldResult($call, $node, $bounds);
        }
        if ($boundType !== Type::INT || ($key = $this->rowFieldPath($node, $input)) === null) {
            return null;
        }
        return $this->guardedRowResult($call, Type::VAR, $input,
            'auto field = typephp_integer_dim(php::detail::probeDim(row.unwrap_ptr(), ' . $key . ')); '
            . 'if (!field.valid) return fallback(); php::Int n = field.value; '
            . $bounds);
    }

    private function rowKeyLength(Expr\FuncCall $call, Expr $arg): ?string
    {
        if (!$arg instanceof Expr\ArrayDimFetch || !$arg->dim instanceof Node\Scalar\Int_
            || $arg->dim->value < 0 || !$this->isNativeIntegerValue($arg->dim)
            || !$this->rowCall($arg->var, 'array_keys', 1, 1)
            || $this->context->getMaterializedExpression($arg) !== null
            || $this->context->getMaterializedExpression($source = $arg->var->args[0]->value) !== null) {
            return null;
        }
        $input = $this->rowLocal($source);
        $setup = '';
        if ($input === null) {
            if (!$source instanceof Expr\Variable || !$this->isPureCompositionValue($source, Type::ARRAY)
                || $this->getTypedArrayDefinition($source) !== null) {
                return null;
            }
            $input = $this->parseIdentifier($source);
            $setup = 'if (!row.isArray()) return fallback(); auto *table = row.array(); ';
        }
        $index = $this->parseIdentifier($arg->dim);
        // Physical bucket order equals array_keys order only without holes.
        return $this->guardedRowResult($call, Type::INT, $input,
            $setup . 'if (HT_IS_PACKED(table) || !HT_IS_WITHOUT_HOLES(table) || ' . $index
            . ' >= table->nNumUsed) return fallback(); auto *key = table->arData[' . $index . '].key; '
            . 'return key ? static_cast<php::Int>(ZSTR_LEN(key)) : fallback();');
    }
}
