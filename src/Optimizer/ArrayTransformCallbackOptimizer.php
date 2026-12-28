<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;

/** Array projections and their consumers inside replayable callbacks. */
trait ArrayTransformCallbackOptimizer
{
    /**
     * A count consumer needs only the size of a chunked or padded array.
     * Restrict the other arguments to literals so skipping construction
     * cannot suppress conversions or side effects.
     * @return array{string, bool, int, ?string}|null Source, optional, signed size and fill slot (null for chunks).
     */
    private function callbackSizedArray(
        Expr $call, array $inputs, string $miss, string &$reads, bool $countOnly = false,
    ): ?array {
        $chunk = $this->rowCall($call, 'array_chunk', 2, 3);
        if (!$chunk && !$this->rowCall($call, 'array_pad', 3, 3)) {
            return null;
        }
        $size = $call->args[1]->value;
        if ((!$size instanceof Node\Scalar\Int_ && !$size instanceof Expr\UnaryMinus)
            || !$this->isSimpleIntegerOperand($size) || ($width = $this->constantIntValue($size)) === null
            || ($chunk && $width <= 0)
            || ($source = $this->callbackArrayOperand($call->args[0]->value, $inputs, $miss, $reads)) === null) {
            return null;
        }
        $arg = $call->args[2]->value ?? null;
        $fill = null;
        if ($chunk) {
            if ($arg && ($this->context->getMaterializedExpression($arg) !== null
                || $this->nativeBoolLiteral($arg) === null)) {
                return null;
            }
        } else {
            if ($width <= -PHP_INT_MAX || $width >= PHP_INT_MAX) {
                return null;
            }
            $reads .= 'if (' . abs($width) . ' >= HT_MAX_SIZE) return ' . $miss . '; ';
            if ($arg instanceof Expr\UnaryMinus && $this->isSimpleIntegerOperand($arg)) {
                $arg = new Node\Scalar\Int_(-$arg->expr->value);
            }
            $init = '';
            if (($fill = $this->filterLiteral($arg, $init)) === null) {
                return null;
            }
            if (!$countOnly) {
                $reads .= $init;
            }
        }
        return [$source[0], $source[1], $width, $fill];
    }

    private function callbackSizedCount(array $plan): string
    {
        [$slot, $optional, $width, $fill] = $plan;
        $size = $this->callbackArraySize($slot, $optional);
        // Round up unsigned to avoid overflow, then restore PHP's signed comparison semantics.
        return $fill === null ? 'static_cast<php::Int>((' . $size . ' + ' . ($width - 1) . 'ULL) / ' . $width . 'ULL)'
            : 'std::max<php::Int>(' . $size . ', ' . abs($width) . ')';
    }

    private function mapSizedArray(Expr\FuncCall $call, array $plan): string
    {
        [$slot, $optional, $width, $fill] = $plan;
        $body = '{ ' . ($optional ? 'zval empty; if (Z_TYPE_P(' . $slot . ') <= IS_NULL) { '
            . 'ZVAL_EMPTY_ARRAY(&empty); ' . $slot . ' = &empty; } ' : '')
            . 'auto *input = Z_ARRVAL_P(' . $slot . '); const auto size = zend_hash_num_elements(input); ';
        if ($fill === null) {
            $keep = isset($call->args[2]) && $this->nativeBoolLiteral($call->args[2]->value) === 'true';
            return $body . 'const auto width = std::min<php::Int>(size, ' . $width . '); '
                . 'php::Array out(static_cast<size_t>(size ? (size + width - 1) / width : 0)); '
                . 'zend_array *chunk = nullptr; zval *entry; '
                . ($keep ? 'zend_ulong pos; zend_string *key; ZEND_HASH_FOREACH_KEY_VAL(input, pos, key, entry) '
                    : 'ZEND_HASH_FOREACH_VAL(input, entry) ')
                . '{ if (UNEXPECTED(Z_TYPE_P(entry) >= IS_REFERENCE)) return false; '
                . 'if (!chunk || zend_hash_num_elements(chunk) == width) { chunk = zend_new_array(width); '
                . 'zval part; ZVAL_ARR(&part, chunk); zend_hash_next_index_insert_new(out.array(), &part); } '
                . 'Z_TRY_ADDREF_P(entry); '
                . ($keep ? 'if (key) zend_hash_add_new(chunk, key, entry); else zend_hash_index_add_new(chunk, pos, entry); '
                    : 'zend_hash_next_index_insert_new(chunk, entry); ')
                . '} ZEND_HASH_FOREACH_END(); out.returnValueTo(result); } ';
        }
        // With no padding PHP keeps the original keys. Otherwise numeric
        // keys are reindexed while string keys retain their position.
        $pad = 'for (auto i = size; i < ' . abs($width) . '; ++i) { zval item; ZVAL_COPY(&item, ' . $fill . '); '
            . 'zend_hash_next_index_insert_new(out.array(), &item); } ';
        return $body . 'if (size >= ' . abs($width) . ') { ZVAL_ARR(result, input); Z_TRY_ADDREF_P(result); } else { '
            . 'php::Array out(static_cast<size_t>(' . abs($width) . ')); ' . ($width < 0 ? $pad : '')
            . 'zend_string *key; zval *entry; ZEND_HASH_FOREACH_STR_KEY_VAL(input, key, entry) { '
            . 'if (UNEXPECTED(Z_TYPE_P(entry) >= IS_REFERENCE)) return false; Z_TRY_ADDREF_P(entry); '
            . 'if (key) zend_hash_add_new(out.array(), key, entry); else zend_hash_next_index_insert_new(out.array(), entry); '
            . '} ZEND_HASH_FOREACH_END(); ' . ($width > 0 ? $pad : '') . 'out.returnValueTo(result); } } ';
    }

    /**
     * Pair by iteration order, skipping holes in either table. Even a count
     * needs the normalized key set because "7" and 7 share a bucket.
     * @return string|null Count expression or map result writer.
     */
    private function callbackCombine(
        Expr\FuncCall $call, array $inputs, ?string $keyParam, string $miss, string &$reads, ?array &$captures,
        bool $countOnly,
    ): ?string {
        $plan = ['array_combine', $call->args[0]->value, $call->args[1]->value];
        if (($slots = $this->callbackMergeInputs($plan, $inputs, $keyParam, $miss, $reads, $captures)) === null) {
            return null;
        }
        $count = $countOnly ? $this->genTmpVarName() : null;
        $reads .= ($countOnly ? 'php::Int ' . $count . '; ' : '')
            . '{ auto *keys = Z_ARRVAL_P(' . $slots[0] . '); auto *values = Z_ARRVAL_P(' . $slots[1] . '); '
            . 'const auto size = zend_hash_num_elements(keys); '
            . 'if (UNEXPECTED(size != zend_hash_num_elements(values))) return ' . $miss . '; '
            . 'php::Array out(static_cast<size_t>(size)); '
            . ($countOnly ? 'zval marker{}; ZVAL_TRUE(&marker); auto *value = &marker; ' : 'uint32_t pos = 0; ')
            . 'zval *key; ZEND_HASH_FOREACH_VAL(keys, key) { '
            . 'if (UNEXPECTED(Z_TYPE_P(key) != IS_LONG && Z_TYPE_P(key) != IS_STRING)) return ' . $miss . '; '
            . ($countOnly ? '' : 'zval *value; do { if (UNEXPECTED(pos >= values->nNumUsed)) return false; '
                . 'value = ZEND_HASH_ELEMENT(values, pos); ++pos; } while (Z_ISUNDEF_P(value)); '
                . 'if (UNEXPECTED(Z_TYPE_P(value) >= IS_REFERENCE)) return false; Z_TRY_ADDREF_P(value); ')
            . 'if (Z_TYPE_P(key) == IS_LONG) zend_hash_index_update(out.array(), Z_LVAL_P(key), value); '
            . 'else zend_symtable_update(out.array(), Z_STR_P(key), value); } ZEND_HASH_FOREACH_END(); '
            . ($countOnly ? $count . ' = zend_hash_num_elements(out.array()); ' : 'out.returnValueTo(result); ') . '} ';
        return $countOnly ? $count : $reads;
    }

    /** @return array{string, ?string, bool}|null Operation, strict value test and numeric key preservation. */
    private function callbackArrayTransform(Expr $call): ?array
    {
        if (!$call instanceof Expr\FuncCall) {
            return null;
        }
        if ($this->rowCall($call, 'array_values', 1, 1)) {
            return ['array_values', null, false];
        }
        if ($this->rowCall($call, 'array_keys', 1, 1)) {
            return ['array_keys', null, false];
        }
        if ($this->rowCall($call, 'array_keys', 3, 3)
            && $this->context->getMaterializedExpression($call->args[2]->value) === null
            && $this->nativeBoolLiteral($call->args[2]->value) === 'true'
            && ($test = $this->literalIdentityTest($call->args[1]->value)) !== null) {
            return ['array_keys', $test, false];
        }
        if ($this->rowCall($call, 'array_reverse', 1, 2)) {
            $flag = $call->args[1]->value ?? null;
            if ($flag === null) {
                return ['array_reverse', null, false];
            }
            if ($this->context->getMaterializedExpression($flag) === null
                && ($literal = $this->nativeBoolLiteral($flag)) !== null) {
                return ['array_reverse', null, $literal === 'true'];
            }
        }
        return null;
    }

    private function callbackTransformCount(
        Expr\FuncCall $call, ?string $test, array $inputs, string $miss, string &$reads,
    ): ?string {
        if (($operand = $this->callbackArrayOperand($call->args[0]->value, $inputs, $miss, $reads)) === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        if ($test === null) {
            return $this->callbackArraySize($slot, $optional);
        }
        $count = $this->genTmpVarName();
        $reads .= 'php::Int ' . $count . ' = 0; '
            . ($optional ? 'if (Z_TYPE_P(' . $slot . ') == IS_ARRAY) ' : '')
            . '{ zval *subject; ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(' . $slot . '), subject) { '
            . 'ZVAL_DEREF(subject); if (' . $test . ') ++' . $count . '; } ZEND_HASH_FOREACH_END(); } ';
        return $count;
    }

    /** Borrow a selected entry until it is copied or compared. A missing index stays distinct from null. */
    private function callbackTransformItem(
        Expr\ArrayDimFetch $read, array $plan, array $inputs, string $miss, string &$reads,
    ): ?string {
        $dim = $read->dim;
        // Reversal never changes string keys. Preserved integer keys also
        // identify the same bucket regardless of iteration order.
        if ($plan[0] === 'array_reverse' && ($plan[2] || $dim instanceof Node\Scalar\String_)) {
            if (!$this->isRowFieldKey($dim) || $this->context->getMaterializedExpression($read) !== null
                || ($key = $this->arrayProbeKey($dim)) === null
                || ($operand = $this->callbackArrayOperand($read->var->args[0]->value, $inputs, $miss, $reads)) === null) {
                return null;
            }
            [$slot, $optional] = $operand;
            $item = $this->genTmpVarName();
            $reads .= 'const auto *' . $item . ' = '
                . ($optional ? 'Z_TYPE_P(' . $slot . ') <= IS_NULL ? php::undef() : ' : '')
                . 'php::detail::probeDim(' . $slot . ', ' . $key . '); ';
            return $item;
        }
        if (!$dim instanceof Node\Scalar\Int_ || $dim->value < 0 || !$this->isNativeIntegerValue($dim)
            || $this->context->getMaterializedExpression($read) !== null
            || ($operand = $this->callbackArrayOperand($read->var->args[0]->value, $inputs, $miss, $reads)) === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        [$name, $test] = $plan;
        $reverse = $name === 'array_reverse';
        $keys = $name === 'array_keys';
        $item = $this->genTmpVarName();
        $index = $this->parseIdentifier($dim);
        $loop = $reverse ? 'ZEND_HASH_REVERSE_FOREACH_KEY_VAL' : 'ZEND_HASH_FOREACH_KEY_VAL';
        // Reversing reindexes numeric keys only.
        $skip = $reverse ? 'if (key) continue; ' : '';
        $skip .= 'if (seen++ != ' . $index . ') continue; ';
        if ($keys) {
            $key = $this->genTmpVarName();
            $reads .= 'zval ' . $key . '{}; ';
            $select = 'if (key) { ZVAL_STR(&' . $key . ', key); } else { ZVAL_LONG(&' . $key
                . ', static_cast<php::Int>(pos)); } ' . $item . ' = &' . $key . '; ';
        } else {
            $select = $item . ' = subject; ';
        }
        $reads .= 'const zval *' . $item . ' = php::undef(); '
            . ($optional ? 'if (Z_TYPE_P(' . $slot . ') == IS_ARRAY) ' : '')
            . '{ php::Int seen = 0; '
            . '[[maybe_unused]] zend_ulong pos; [[maybe_unused]] zend_string *key; zval *subject; '
            . $loop . '(Z_ARRVAL_P(' . $slot . '), pos, key, subject) { '
            . 'if (Z_TYPE_P(subject) == IS_INDIRECT) return ' . $miss . '; ZVAL_DEREF(subject); '
            . ($test !== null ? 'if (!(' . $test . ')) continue; ' : '')
            . $skip . $select . 'break; } ZEND_HASH_FOREACH_END(); } ';
        return $item;
    }

    private function mapArrayTransform(Expr\FuncCall $call, array $plan, array $inputs): ?string
    {
        $reads = '';
        if (($operand = $this->callbackArrayOperand($call->args[0]->value, $inputs, 'false', $reads)) === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        [$name, $test, $preserve] = $plan;
        if ($name === 'array_reverse') {
            $table = $this->genTmpVarName();
            $range = $this->genTmpVarName();
            $reads .= 'auto *' . $table . ' = ' . ($optional ? 'Z_TYPE_P(' . $slot . ') <= IS_NULL ? nullptr : ' : '')
                . 'Z_ARRVAL_P(' . $slot . '); const typephp_detail::SliceRange ' . $range . '{0, '
                . ($optional ? '!' . $table . ' ? 0 : ' : '') . 'zend_hash_num_elements(' . $table . ')}; ';
            return $reads . $this->mapArrayRange($table, $range, $preserve, true);
        }
        if ($optional) {
            $reads .= 'if (Z_TYPE_P(' . $slot . ') <= IS_NULL) { ZVAL_EMPTY_ARRAY(result); } else ';
        }
        if ($test === null) {
            return $reads . 'php::fn::' . $name . '(php::Array(' . $slot . ')).returnValueTo(result); ';
        }
        return $reads . '{ php::Array out(static_cast<size_t>(zend_hash_num_elements(Z_ARRVAL_P(' . $slot . ')))); '
            . 'zend_ulong pos; zend_string *key; zval *subject; ZEND_HASH_FOREACH_KEY_VAL(Z_ARRVAL_P(' . $slot . '), '
            . 'pos, key, subject) { ZVAL_DEREF(subject); if (!(' . $test . ')) continue; zval entry; '
            . 'if (key) { ZVAL_STR_COPY(&entry, key); } else { ZVAL_LONG(&entry, static_cast<php::Int>(pos)); } '
            . 'zend_hash_next_index_insert_new(out.array(), &entry); } ZEND_HASH_FOREACH_END(); out.returnValueTo(result); } ';
    }
}
