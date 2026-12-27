<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Analysis\CharacterMask;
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

    private function rowBuiltin(string $name, Expr\FuncCall $call): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')
            || !$this->rowCall($call, $name, 1, 3)) {
            return null;
        }
        if ($name === 'in_array' || $name === 'array_search' || $name === 'array_key_exists') {
            if (($call->args[1]->value ?? null) instanceof Expr\ArrayDimFetch) {
                return $this->rowArrayLookup($call, $name);
            }
            return $name === 'in_array'
                ? $this->strictRowMembership($call, $name) ?? $this->localTableMembership($call)
                : null;
        }
        if ($name === 'array_key_first' || $name === 'array_key_last') {
            $source = $call->args[0]->value;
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
        if ($name === 'count') {
            if ($arg instanceof Expr\ArrayDimFetch && !$arg->var instanceof Expr\ArrayDimFetch) {
                return null; // genCountContext already reads a single field directly.
            }
            return $this->rowCall($arg, 'explode', 2, 3)
                ? $this->rowSplitLength($call, $arg) : $this->rowCount($call, $arg);
        }
        if ($name === 'strlen') {
            if ($arg instanceof Expr\FuncCall && ($length = $this->rowTransformLength($call, $arg)) !== null) {
                return $length;
            }
            $token = $arg instanceof Expr\BinaryOp\Coalesce ? $arg->left : $arg;
            // Keep the direct byte-offset probe for strlen($row['text'][0] ?? '').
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
        return $this->rowReduction($call, $name, $arg);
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
        if (($key = $this->rowFieldPath($source, $input, allowArray: true)) === null) {
            return null;
        }
        // A null probe needs the ordinary read (including ArrayAccess).
        // Only an absent bucket or an explicit null selects the default.
        $read = $default === null
            ? 'if (!field || Z_TYPE_P(field) != IS_STRING) return fallback(); auto *s = Z_STR_P(field); '
            : 'if (!field || (Z_TYPE_P(field) > IS_NULL && Z_TYPE_P(field) != IS_STRING)) return fallback(); '
                . 'auto *s = Z_TYPE_P(field) <= IS_NULL ? (' . $this->parseIdentifier($default) . ').str() : Z_STR_P(field); ';
        return $this->guardedRowResult($call, $type, $input,
            'const auto *field = php::detail::probeDim(row.unwrap_ptr(), ' . $key . '); ' . $read . $body);
    }

    private function rowTransformLength(Expr\FuncCall $call, Expr\FuncCall $transform): ?string
    {
        if (($length = $this->consumeStringChain($call, $transform, 'strlen')) !== null) {
            return $length;
        }
        if ($this->rowCall($transform, 'str_replace', 3, 3)) {
            [$search, $replace, $source] = $transform->args;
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
        if (($key = $this->rowFieldPath($source, $input)) === null) {
            return null;
        }
        return $this->guardedRowResult($call, $type, $input,
            'const auto *field = php::detail::probeDim(row.unwrap_ptr(), ' . $key . '); ' . $missing
            . 'if (!field || Z_TYPE_P(field) != IS_ARRAY) return fallback(); table = Z_ARRVAL_P(field); ' . $body);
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
            || $this->getDirectArrayOperandType($source, $table = $this->parseIdentifier($source)) !== Type::ARRAY) {
            return null;
        }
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
        return [$table, '[](const zval *needle, const zval *values) -> int { '
            . 'if (!needle || Z_TYPE_P(values) != IS_ARRAY || EG(exception)) return -1; '
            . 'const auto *table = Z_ARRVAL_P(values); if (!HT_IS_PACKED(table)) return -1; '
            . $scan('IS_LONG', 'Z_LVAL_P(needle) == Z_LVAL_P(item)')
            . $scan('IS_STRING', $compare . '(Z_STR_P(needle), Z_STR_P(item))')
            . 'return -1; }'];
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

    private function rowArrayLookup(Expr\FuncCall $call, string $name): ?string
    {
        [$needle, $source] = [$call->args[0]->value, $call->args[1]->value];
        if ($this->context->getMaterializedExpression($needle) !== null) {
            return null;
        }
        $integer = $needle instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($needle);
        if ($name === 'array_key_exists') {
            if (count($call->args) !== 2 || (!$integer && !$needle instanceof Node\Scalar\String_)) {
                return null;
            }
            $key = $this->parseIdentifier($needle);
            return $this->rowArrayResult($call, Type::BOOL, $source, $integer
                ? 'return zend_hash_index_exists(table, ' . $key . ');'
                : 'return zend_symtable_exists(table, (' . $key . ').str());');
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
        $absolute = $name === 'array_sum' && $this->rowCall($arg, 'array_map', 2, 2)
            && $arg->args[0]->value instanceof Node\Scalar\String_ && $arg->args[0]->value->value === 'abs'
            && $this->isInternalFunction('abs') && !$this->findNativeFunction('\abs');
        $source = $absolute ? $arg->args[1]->value : $arg;
        [$initial, $step, $emptyResult] = match ($name) {
            'array_sum' => ['0', 'if (php::detail::intAddOverflow(total, n, &total)) return fallback();', 0],
            'array_product' => ['1', 'if (php::detail::intMulOverflow(total, n, &total)) return fallback();', 1],
            'min' => ['ZEND_LONG_MAX', 'if (n < total) total = n;', null],
            'max' => ['ZEND_LONG_MIN', 'if (n > total) total = n;', null],
        };
        $check = $emptyResult === null ? 'if (!zend_hash_num_elements(table)) return fallback(); ' : '';
        $normalize = $absolute ? 'if (n == ZEND_LONG_MIN) return fallback(); if (n < 0) n = -n; ' : '';
        return $this->rowArrayResult($call, Type::VAR, $source, $check
            . 'php::Int total = ' . $initial . '; zval *item; ZEND_HASH_FOREACH_VAL(table, item) { '
            . 'ZVAL_DEREF(item); if (Z_TYPE_P(item) != IS_LONG) return fallback(); php::Int n = Z_LVAL_P(item); '
            . $normalize . $step . ' } ZEND_HASH_FOREACH_END(); return total;', $emptyResult);
    }

    private function rowCount(Expr\FuncCall $call, Expr $arg): ?string
    {
        $size = 'zend_hash_num_elements(table)';
        $source = $arg;
        $extra = null;
        if ($this->rowCall($arg, 'array_keys', 1, 1) || $this->rowCall($arg, 'array_values', 1, 1)) {
            $source = $arg->args[0]->value;
        } elseif ($this->rowCall($arg, 'array_filter', 1, 1)) {
            // Retain a snapshot across object casts and NaN diagnostics.
            $source = $arg->args[0]->value;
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
            || ($input = $this->rowLocal($arg->var->args[0]->value)) === null) {
            return null;
        }
        $index = $this->parseIdentifier($arg->dim);
        // Physical bucket order equals array_keys order only without holes.
        return $this->guardedRowResult($call, Type::INT, $input,
            'if (HT_IS_PACKED(table) || !HT_IS_WITHOUT_HOLES(table) || ' . $index
            . ' >= table->nNumUsed) return fallback(); auto *key = table->arData[' . $index . '].key; '
            . 'return key ? static_cast<php::Int>(ZSTR_LEN(key)) : fallback();');
    }
}
