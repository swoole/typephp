<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Arrays whose keys come from the values of a single input. */
trait ValueSetOptimizer
{
    private function rowValueSet(Expr\FuncCall $call): ?array
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')) {
            return null;
        }
        $init = '';
        $fill = null;
        if ($this->rowCall($call, 'array_fill_keys', 2, 2)) {
            $name = 'array_fill_keys';
            if (($fill = $this->filterLiteral($call->args[1]->value, $init)) === null) {
                return null;
            }
        } elseif ($this->rowCall($call, 'array_count_values', 1, 1)) {
            $name = 'array_count_values';
        } elseif ($this->rowCall($call, 'array_flip', 1, 1)) {
            $name = 'array_flip';
        } else {
            return null;
        }
        return $this->rowArrayArguments($call, [$name, $fill, $init], 1);
    }

    private function rowValueSetResult(Expr\FuncCall $call, bool $count = false): ?string
    {
        if (($binding = $this->rowValueSet($call)) === null) {
            return null;
        }
        [[$name, $fill, $reads], $inputs, $ordinary] = $binding;
        $fallback = $this->genTmpVarName();
        $miss = $count ? 'php::fn::count(' . $fallback . '())' : $fallback . '()';
        $operand = $this->callbackArrayOperand($call->args[0]->value, $inputs, $miss, $reads);
        if ($operand === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        if ($name === 'array_flip') {
            $body = 'return typephp_array_flip(' . $this->builtinResolver($name) . ', php::Var(' . $slot . '));';
        } else {
            // Only null or a previous copy of this same literal can be in a
            // fill bucket. Duplicate keys need no additional copy.
            $update = $fill !== null
                ? 'if (Z_TYPE_P(bucket) == IS_NULL) ZVAL_COPY(bucket, ' . $fill . '); '
                : 'if (Z_TYPE_P(bucket) == IS_LONG) ++Z_LVAL_P(bucket); else ZVAL_LONG(bucket, 1); ';
            $body = 'auto *source = Z_ARRVAL_P(' . $slot . '); '
                . 'auto *table = zend_new_array(zend_hash_num_elements(source)); '
                . 'zval *entry; ZEND_HASH_FOREACH_VAL(source, entry) { ZVAL_DEREF(entry); '
                . 'if (UNEXPECTED(Z_TYPE_P(entry) != IS_LONG && Z_TYPE_P(entry) != IS_STRING)) '
                . '{ zend_array_destroy(table); return ' . $fallback . '(); } '
                . 'auto *bucket = php::detail::lookupWritableDim(table, entry); ' . $update
                . '} ZEND_HASH_FOREACH_END(); return php::Array::adoptArray(table);';
        }
        if ($count) {
            $body = $this->rowDistinctValueCount($slot, $body);
        } else {
            $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            $call->setAttribute(self::ATTR_OWNED_RESULT, true);
        }
        $empty = $count ? '0' : 'php::Array::emptyValue()';
        return '[&](auto ' . $fallback . ') -> ' . ($count ? 'php::Int' : 'php::Array') . ' { ' . $reads
            . ($optional ? 'if (Z_TYPE_P(' . $slot . ') <= IS_NULL) return ' . $empty . '; ' : '')
            . $body . ' }(' . $ordinary . ')';
    }

    /** Short sets fit in a stack table. A collision between unequal keys
     * takes the same materialization path as a larger input. */
    private function rowDistinctValueCount(string $slot, string $materialize): string
    {
        return 'auto full = [&] { return php::fn::count([&]() -> php::Array { ' . $materialize . ' }()); }; '
            . 'auto *values = Z_ARRVAL_P(' . $slot . '); if (zend_hash_num_elements(values) > 32) return full(); '
            . $this->rowDistinctValueScan('++size;', 'full()') . 'return size;';
    }

    /** On integer and string inputs, PHP string equality is equivalent to
     * equality after normalizing canonical decimal keys. Keep the original
     * bucket available to consumers which must preserve its key or reference. */
    private function rowDistinctValueScan(string $first, string $miss, bool $withKeys = false): string
    {
        $loop = $withKeys
            ? '[[maybe_unused]] zend_ulong pos; [[maybe_unused]] zend_string *label; zval *original; '
                . 'ZEND_HASH_FOREACH_KEY_VAL(values, pos, label, original) { auto *entry = original; '
            : 'zval *entry; ZEND_HASH_FOREACH_VAL(values, entry) { ';
        return 'struct SetKey { zend_ulong hash; zend_string *name; }; SetKey keys[32]; '
            . 'uint32_t seen = 0; ' . ($withKeys ? '' : 'php::Int size = 0; ')
            . $loop . $this->rowSetKeyProbe($miss)
            . 'if (!(seen & bit)) { key = {hash, name}; seen |= bit; ' . $first . ' } '
            . 'else if (' . $this->rowSetKeyMismatch() . ') '
            . 'return ' . $miss . '; } ZEND_HASH_FOREACH_END(); ';
    }

    private function rowSetKeyProbe(string $miss): string
    {
        return 'ZVAL_DEREF(entry); zend_ulong hash; zend_string *name = nullptr; '
            . 'if (Z_TYPE_P(entry) == IS_LONG) hash = Z_LVAL_P(entry); '
            . 'else if (Z_TYPE_P(entry) == IS_STRING) { if (!ZEND_HANDLE_NUMERIC(Z_STR_P(entry), hash)) '
            . '{ name = Z_STR_P(entry); hash = zend_string_hash_val(name); } } else return ' . $miss . '; '
            . 'auto &key = keys[hash & 31]; const auto bit = uint32_t{1} << (hash & 31); ';
    }

    private function rowSetKeyMismatch(): string
    {
        return 'key.hash != hash || (key.name != name && (!key.name || !name || !zend_string_equals(key.name, name)))';
    }

    /** Only the default string comparison admits the same key normalization
     * as the value set operations. Replay the complete projection on a miss. */
    private function rowUniqueBinding(Expr\FuncCall $call): ?array
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')) {
            return null;
        }
        $unique = $call;
        $projection = null;
        if (($call->args[0]->value ?? null) instanceof Expr\FuncCall) {
            if ($this->rowCall($call, 'array_values', 1, 1)) {
                $projection = 'array_values';
            } elseif ($this->rowCall($call, 'array_keys', 1, 1)) {
                $projection = 'array_keys';
            } else {
                return null;
            }
            $unique = $call->args[0]->value;
        }
        if (!$this->rowCall($unique, 'array_unique', 1, 1) || $unique->getAttribute('rowBuiltinFallback')
            || ($binding = $this->rowArrayArguments($unique, ['array_unique'], 1)) === null) {
            return null;
        }
        [, $inputs, $ordinary] = $binding;
        if ($projection !== null) {
            $ordinary = '[&] { return php::fn::' . $projection . '((' . $ordinary . ')()); }';
        }
        return [['array_unique', $unique->args[0]->value, $projection], $inputs, $ordinary];
    }

    private function rowUniqueResult(Expr\FuncCall $call, bool $count = false): ?string
    {
        if (($binding = $this->rowUniqueBinding($call)) === null) {
            return null;
        }
        [[, $source, $projection], $inputs, $ordinary] = $binding;
        $reads = '';
        $fallback = $this->genTmpVarName();
        $miss = $count ? 'php::fn::count(' . $fallback . '())' : $fallback . '()';
        if (($operand = $this->callbackArrayOperand($source, $inputs, $miss, $reads)) === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        if ($count) {
            return '[&](auto ' . $fallback . ') -> php::Int { ' . $reads
                . ($optional ? 'if (Z_TYPE_P(' . $slot . ') <= IS_NULL) return 0; ' : '')
                . 'auto *values = Z_ARRVAL_P(' . $slot . '); '
                . $this->rowDistinctValueScan('++size;', $miss) . 'return size; }(' . $ordinary . ')';
        }
        $insert = match ($projection) {
            'array_keys' => 'zval item; if (label) ZVAL_STR_COPY(&item, label); else ZVAL_LONG(&item, pos); '
                . 'zend_hash_next_index_insert_new(table, &item);',
            'array_values' => 'zend_hash_next_index_insert_new(table, php::fn::detail::copyArrayEntry(original));',
            default => 'auto *item = php::fn::detail::copyArrayEntry(original); '
                . 'if (label) zend_hash_add_new(table, label, item); else zend_hash_index_add_new(table, pos, item);',
        };
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        $call->setAttribute(self::ATTR_OWNED_RESULT, true);
        // Zend returns a copy of the input for zero or one element, including
        // the next append index after deletions. Projections always reindex.
        return '[&](auto ' . $fallback . ') -> php::Array { ' . $reads
            . ($optional ? 'if (Z_TYPE_P(' . $slot . ') <= IS_NULL) return php::Array::emptyValue(); ' : '')
            . 'auto *values = Z_ARRVAL_P(' . $slot . '); auto length = zend_hash_num_elements(values); '
            . ($projection === null ? 'if (length <= 1) return php::Array(' . $slot . '); ' : '')
            . 'if (length > 32) return ' . $miss . '; auto *table = zend_new_array(length); '
            . 'auto full = [&] { zend_array_destroy(table); return ' . $miss . '; }; '
            . $this->rowDistinctValueScan($insert, 'full()', true)
            . 'return php::Array::adoptArray(table); }(' . $ordinary . ')';
    }

    /** Keep scanning after a match so a later conversion still runs in Zend. */
    private function rowUniqueItem(
        Expr\ArrayDimFetch $read, string $key, array $plan, array $inputs, string $miss, string &$reads,
    ): ?string {
        [, $source, $projection] = $plan;
        $integer = $read->dim instanceof Node\Scalar\Int_;
        if ($projection === 'array_keys' || ($projection && !$integer)
            || ($operand = $this->callbackArrayOperand($source, $inputs, $miss, $reads)) === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        $item = $this->genTmpVarName();
        $match = $projection ? 'size++ == ' . $key : ($integer
            ? '!label && pos == static_cast<zend_ulong>(' . $key . ')'
            : 'label && zend_string_equals(label, ' . $key . ')');
        $reads .= 'const zval *' . $item . ' = php::undef(); '
            . ($optional ? 'if (Z_TYPE_P(' . $slot . ') == IS_ARRAY) ' : '')
            . '{ auto *values = Z_ARRVAL_P(' . $slot . '); '
            . $this->rowDistinctValueScan('if (' . $match . ') ' . $item . ' = entry;', $miss, !$projection)
            . '} ';
        return $item;
    }

    /** Compare a string or integer entry under Zend array key normalization. */
    private function rowKeyMatch(Expr\ArrayDimFetch $read, string $key): string
    {
        return $read->dim instanceof Node\Scalar\Int_
            ? 'zend_ulong number; bool match = Z_TYPE_P(entry) == IS_LONG ? Z_LVAL_P(entry) == ' . $key
                . ' : (ZEND_HANDLE_NUMERIC(Z_STR_P(entry), number) && number == static_cast<zend_ulong>(' . $key . ')); '
            : 'bool match = Z_TYPE_P(entry) == IS_STRING && zend_string_equals(Z_STR_P(entry), ' . $key . '); ';
    }

    /** Scan every element even after a hit. A later value may warn or invoke __toString. */
    private function rowValueSetItem(
        Expr\ArrayDimFetch $read, string $key, array $plan, array $inputs, string $miss, string &$reads,
    ): ?string {
        [$name, $fill, $init] = $plan;
        $reads .= $init;
        $operand = $this->callbackArrayOperand($read->var->args[0]->value, $inputs, $miss, $reads);
        if ($operand === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        $matches = $this->rowKeyMatch($read, $key);
        $item = $this->genTmpVarName();
        $value = $this->genTmpVarName();
        $table = 'Z_ARRVAL_P(' . $slot . ')';
        if ($name === 'array_flip') {
            // Borrow the last matching key until rowArrayPresence snapshots it.
            $loop = 'zend_ulong pos; zend_string *label; ZEND_HASH_FOREACH_KEY_VAL(' . $table . ', pos, label, entry)';
            $hit = 'if (label) ZVAL_STR(&' . $value . ', label); else ZVAL_LONG(&' . $value . ', pos); ';
        } else {
            $loop = 'ZEND_HASH_FOREACH_VAL(' . $table . ', entry)';
            $hit = $fill === null ? '++hits; ' : $item . ' = ' . $fill . '; ';
        }
        $frequency = $name === 'array_count_values';
        $reads .= ($fill === null ? 'zval ' . $value . '{}; ' : '')
            . 'const zval *' . $item . ' = php::undef(); '
            . ($optional ? 'if (Z_TYPE_P(' . $slot . ') == IS_ARRAY) ' : '')
            . '{ zval *entry; ' . ($frequency ? 'php::Int hits = 0; ' : '') . $loop . ' { ZVAL_DEREF(entry); '
            . 'if (UNEXPECTED(Z_TYPE_P(entry) != IS_LONG && Z_TYPE_P(entry) != IS_STRING)) return ' . $miss . '; '
            . $matches . 'if (match) { ' . $hit . '} } ZEND_HASH_FOREACH_END(); '
            . ($frequency ? 'if (hits) ZVAL_LONG(&' . $value . ', hits); ' : '')
            . ($fill === null ? $item . ' = &' . $value . '; ' : '') . '} ';
        return $item;
    }
}
