<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Filter one array by the string representations of values in a second array. */
trait ValueFilterOptimizer
{
    private function rowValueFilter(Expr\FuncCall $call): ?array
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')) {
            return null;
        }
        $reindex = $this->rowCall($call, 'array_values', 1, 1);
        $filter = $reindex ? $call->args[0]->value : $call;
        if (!$filter instanceof Expr\FuncCall || $filter->getAttribute('rowBuiltinFallback')) {
            return null;
        }
        $name = match (true) {
            $this->rowCall($filter, 'array_diff', 2, 2) => 'array_diff',
            $this->rowCall($filter, 'array_intersect', 2, 2) => 'array_intersect',
            $this->rowCall($filter, 'array_diff_assoc', 2, 2) => 'array_diff_assoc',
            $this->rowCall($filter, 'array_intersect_assoc', 2, 2) => 'array_intersect_assoc',
            default => null,
        };
        if ($name === null) {
            return null;
        }
        $plan = [$name, $filter->args[0]->value, $filter->args[1]->value, $reindex];
        $binding = $this->rowArrayArguments($filter, $plan, 2);
        if ($reindex && $binding !== null) {
            $binding[2] = '[&] { return php::fn::array_values((' . $binding[2] . ')()); }';
        }
        return $binding;
    }

    /** Associative comparisons can probe the original table by key. */
    private function rowValueFilterInputs(array $plan, array $inputs, string $miss, string &$reads): bool
    {
        $captures = null;
        $slots = $this->callbackMergeInputs($plan, $inputs, null, $miss, $reads, $captures);
        if ($slots === null) {
            return false;
        }
        $reads .= 'auto *left = ' . $slots[0] . '; auto *first = Z_ARRVAL_P(left); auto *values = Z_ARRVAL_P(' . $slots[1] . '); ';
        if (!str_ends_with($plan[0], '_assoc')) {
            $reads .= $this->rowDistinctValueScan('', $miss, true);
        }
        return true;
    }

    /** Compare scalar values as strings. Replay before any conversion that
     * could issue a diagnostic or call user code. */
    private function rowAssocFilterProbe(string $miss): string
    {
        return 'ZVAL_DEREF(entry); if (UNEXPECTED(Z_TYPE_P(entry) > IS_STRING)) return ' . $miss . '; '
            . 'auto *other = field ? zend_hash_find(values, field) : zend_hash_index_find(values, index); '
            . 'bool present = false; if (other) { ZVAL_DEREF(other); '
            . 'if (UNEXPECTED(Z_TYPE_P(other) > IS_STRING)) return ' . $miss . '; '
            . 'if (Z_TYPE_P(entry) == IS_LONG && Z_TYPE_P(other) == IS_LONG) '
            . 'present = Z_LVAL_P(entry) == Z_LVAL_P(other); '
            . 'else if (Z_TYPE_P(entry) == IS_STRING && Z_TYPE_P(other) == IS_STRING) '
            . 'present = zend_string_equals(Z_STR_P(entry), Z_STR_P(other)); '
            . 'else present = string_compare_function(entry, other) == 0; } ';
    }

    /** The left side retains its iteration order, original keys and duplicates. */
    private function rowValueFilterLoop(array $plan, string $miss, string $action, bool $remove = false): string
    {
        $match = str_starts_with($plan[0], 'array_intersect') && !$remove ? 'present' : '!present';
        $probe = str_ends_with($plan[0], '_assoc')
            ? $this->rowAssocFilterProbe($miss)
            : $this->rowSetKeyProbe($miss) . 'bool present = (seen & bit) && !(' . $this->rowSetKeyMismatch() . '); ';
        return '[[maybe_unused]] zend_ulong index; [[maybe_unused]] zend_string *field; zval *value; '
            . 'ZEND_HASH_FOREACH_KEY_VAL(first, index, field, value) { auto *entry = value; '
            . $probe . 'if (' . $match . ') { ' . $action . ' }'
            . ' } ZEND_HASH_FOREACH_END(); ';
    }

    private function rowValueFilterResult(Expr\FuncCall $call, bool $count = false): ?string
    {
        if (($binding = $this->rowValueFilter($call)) === null) {
            return null;
        }
        [$plan, $inputs, $ordinary] = $binding;
        $fallback = $this->genTmpVarName();
        $reads = '';
        $miss = $count ? 'php::fn::count(' . $fallback . '())' : $fallback . '()';
        if (!$this->rowValueFilterInputs($plan, $inputs, $miss, $reads)) {
            return null;
        }
        if ($count) {
            return '[&](auto ' . $fallback . ') -> php::Int { ' . $reads . 'php::Int total = 0; '
                . $this->rowValueFilterLoop($plan, $miss, '++total;') . 'return total; }(' . $ordinary . ')';
        }
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        $call->setAttribute(self::ATTR_OWNED_RESULT, true);
        $create = 'auto *out = zend_new_array(zend_hash_num_elements(first)); ';
        $remove = false;
        if ($plan[3]) {
            $action = 'zend_hash_next_index_insert_new(out, php::fn::detail::copyArrayEntry(value));';
        } elseif ($plan[0] === 'array_intersect') {
            // Deletions from a duplicate preserve the cursor and next append index.
            $create = 'auto *out = zend_array_dup(first); ';
            $remove = true;
            $action = 'if (field) zend_hash_del(out, field); else zend_hash_index_del(out, index);';
        } else {
            // Only array_diff reuses a nonempty input with an empty exclusion
            // set. Both associative operations always rebuild the append index.
            if ($plan[0] === 'array_diff') {
                $create = 'if (!zend_hash_num_elements(first)) return php::Array::emptyValue(); '
                    . 'if (!seen) return php::Array(left); ' . $create;
            }
            $action = 'auto *copy = php::fn::detail::copyArrayEntry(value); '
                . 'if (field) zend_hash_add_new(out, field, copy); else zend_hash_index_add_new(out, index, copy);';
        }
        return '[&](auto ' . $fallback . ') -> php::Array { ' . $reads . $create
            . 'auto full = [&] { zend_array_destroy(out); return ' . $miss . '; }; '
            . $this->rowValueFilterLoop($plan, 'full()', $action, $remove)
            . 'return php::Array::adoptArray(out); }(' . $ordinary . ')';
    }

    /** Do not stop at a hit. Later element conversions can invoke PHP. */
    private function rowValueFilterItem(
        Expr\ArrayDimFetch $read, string $key, array $plan, array $inputs, string $miss, string &$reads,
    ): ?string {
        $integer = $read->dim instanceof Node\Scalar\Int_;
        if (($plan[3] && !$integer) || !$this->rowValueFilterInputs($plan, $inputs, $miss, $reads)) {
            return null;
        }
        $item = $this->genTmpVarName();
        $match = $plan[3] ? 'kept++ == ' . $key : ($integer
            ? '!field && index == static_cast<zend_ulong>(' . $key . ')'
            : 'field && zend_string_equals(field, ' . $key . ')');
        $reads .= 'const zval *' . $item . ' = php::undef(); ' . ($plan[3] ? 'php::Int kept = 0; ' : '')
            . $this->rowValueFilterLoop($plan, $miss, 'if (' . $match . ') ' . $item . ' = entry;');
        return $item;
    }
}
