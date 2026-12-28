<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Share the same clamped range across slice consumers in array callbacks. */
trait SliceCallbackOptimizer
{
    /**
     * Read the source and bounds in PHP order. A null table denotes an optional
     * field with an empty array default and therefore a zero-length range.
     * @return array{string, string, bool}|null Table, range and whether to preserve numeric keys.
     */
    private function callbackSliceRange(
        Expr\FuncCall $slice, array $inputs, ?string $keyParam, string $miss, string &$reads, ?array &$captures,
    ): ?array {
        $args = $slice->args;
        $preserve = false;
        if (isset($args[3])) {
            $flag = $args[3]->value;
            if ($this->context->getMaterializedExpression($flag) !== null
                || ($literal = $this->nativeBoolLiteral($flag)) === null) {
                return null;
            }
            $preserve = $literal === 'true';
        }
        if (($operand = $this->callbackArrayOperand($args[0]->value, $inputs, $miss, $reads)) === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        $bounds = [];
        foreach (array_slice($args, 1, 2) as $i => $arg) {
            $value = $arg->value;
            if ($this->context->getMaterializedExpression($value) !== null) {
                return null;
            }
            if ($i === 1 && $this->isNull($value)) {
                continue;
            }
            if (($value instanceof Node\Scalar\Int_ || $value instanceof Expr\UnaryMinus)
                && $this->isSimpleIntegerOperand($value)) {
                $bounds[] = $this->parseExpr($value);
            } elseif (($capture = $this->callbackCapture($value, Type::INT, $inputs, $keyParam, $captures)) !== null) {
                $bounds[] = $capture;
            } elseif (($bound = $this->callbackSubject($value, $inputs, $keyParam, $reads)) !== null) {
                $reads .= 'if (UNEXPECTED(!' . $bound . ' || Z_TYPE_P(' . $bound . ') != IS_LONG)) return ' . $miss . '; ';
                $bounds[] = 'Z_LVAL_P(' . $bound . ')';
            } else {
                return null;
            }
        }
        $table = $this->genTmpVarName();
        $range = $this->genTmpVarName();
        $reads .= 'auto *' . $table . ' = ' . ($optional ? 'Z_TYPE_P(' . $slot . ') <= IS_NULL ? nullptr : ' : '')
            . 'Z_ARRVAL_P(' . $slot . '); const auto ' . $range . ' = typephp_detail::sliceRange('
            . ($optional ? '!' . $table . ' ? 0 : ' : '') . 'zend_hash_num_elements(' . $table . '), '
            . implode(', ', $bounds) . '); ';
        return [$table, $range, $preserve];
    }

    private function callbackSliceNumber(
        Expr\FuncCall $slice, string $name, array $inputs, ?string $keyParam, string $miss, string &$reads,
        ?array &$captures,
    ): ?string {
        if (($plan = $this->callbackSliceRange($slice, $inputs, $keyParam, $miss, $reads, $captures)) === null) {
            return null;
        }
        [$table, $range] = $plan;
        if ($name === 'count' || $name === 'sizeof') {
            return 'static_cast<php::Int>(' . $range . '.length)';
        }
        $product = $name === 'array_product';
        $total = $this->genTmpVarName();
        $reads .= 'php::Int ' . $total . ' = ' . ($product ? '1' : '0') . '; '
            . 'if (' . $range . '.length && (!HT_IS_PACKED(' . $table . ') || !HT_IS_WITHOUT_HOLES(' . $table . ') '
            . '|| !typephp_detail::reduceIntegers<' . $this->escapeBool($product) . '>('
            . $table . ', ' . $range . ', ' . $total . '))) return ' . $miss . '; ';
        return $total;
    }

    /** A reindexed packed slice can borrow an element directly from the original list. */
    private function callbackSliceItem(
        Expr\ArrayDimFetch $read, array $inputs, ?string $keyParam, string $miss, string &$reads, ?array &$captures,
    ): ?string {
        $key = $read->dim;
        if (!$key instanceof Node\Scalar\Int_ || $key->value < 0 || !$this->isNativeIntegerValue($key)
            || $this->context->getMaterializedExpression($read) !== null
            || ($plan = $this->callbackSliceRange($read->var, $inputs, $keyParam, $miss, $reads, $captures)) === null
            || $plan[2]) {
            return null;
        }
        [$table, $range] = $plan;
        $index = $this->parseIdentifier($key);
        $item = $this->genTmpVarName();
        $reads .= 'const zval *' . $item . ' = php::undef(); if (' . $range . '.length > ' . $index . ') { '
            . 'if (!HT_IS_PACKED(' . $table . ') || !HT_IS_WITHOUT_HOLES(' . $table . ')) return ' . $miss . '; '
            . $item . ' = &' . $table . '->arPacked[' . $range . '.start + ' . $index . ']; '
            . 'ZVAL_DEREF(' . $item . '); } ';
        return $item;
    }

    private function mapSlice(Expr\FuncCall $slice, array $inputs, array &$captures): ?string
    {
        $reads = '';
        if (($plan = $this->callbackSliceRange($slice, $inputs, null, 'false', $reads, $captures)) === null) {
            return null;
        }
        [$table, $range, $preserve] = $plan;
        return $reads . $this->mapArrayRange($table, $range, $preserve, false);
    }

    /** Copy the selected range in the iteration order requested by slice or reverse. */
    private function mapArrayRange(string $table, string $range, bool $preserve, bool $reverse): string
    {
        $code = 'if (!' . $range . '.length) { ZVAL_EMPTY_ARRAY(result); } ';
        if (!$preserve) {
            $code .= 'else if (HT_IS_PACKED(' . $table . ') && HT_IS_WITHOUT_HOLES(' . $table . ')) { '
                . 'typephp_detail::copyPackedRange<' . $this->escapeBool($reverse) . '>(' . $table . ', ' . $range . '.start, '
                . $range . '.length).returnValueTo(result); } ';
        }
        // A sparse offset counts live entries. String keys always survive reindexing.
        $loop = $reverse ? 'ZEND_HASH_REVERSE_FOREACH_KEY_VAL' : 'ZEND_HASH_FOREACH_KEY_VAL';
        $insert = $preserve ? 'zend_hash_index_add_new(out.array(), index, copy)'
            : 'zend_hash_next_index_insert_new(out.array(), copy)';
        return $code . 'else { php::Array out(static_cast<size_t>(' . $range . '.length)); '
            . 'auto skip = ' . $range . '.start, left = ' . $range . '.length; '
            . '[[maybe_unused]] zend_ulong index; zend_string *key; zval *item; '
            . $loop . '(' . $table . ', index, key, item) { '
            . 'if (skip) { --skip; continue; } if (Z_TYPE_P(item) == IS_INDIRECT) return false; '
            . 'auto *copy = php::fn::detail::copyArrayEntry(item); '
            . 'if (key) zend_hash_add_new(out.array(), key, copy); else ' . $insert . '; '
            . 'if (!--left) break; } ZEND_HASH_FOREACH_END(); out.returnValueTo(result); } ';
    }
}
