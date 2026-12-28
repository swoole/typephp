<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Two-array operations shared by replayable callbacks and loop expressions. */
trait ArrayMergeCallbackOptimizer
{
    /** @return array{string, Expr, Expr}|null */
    private function callbackMergePlan(Expr $expr): ?array
    {
        if ($expr instanceof Expr\FuncCall) {
            foreach (['array_merge', 'array_replace', 'array_intersect_key', 'array_diff_key'] as $name) {
                if ($this->rowCall($expr, $name, 2, 2)) {
                    return [$name, $expr->args[0]->value, $expr->args[1]->value];
                }
            }
        }
        if (!$expr instanceof Expr\Array_ || count($expr->items) !== 2
            || $this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        foreach ($expr->items as $item) {
            if (!$item || !$item->unpack || $item->byRef || $item->key !== null) {
                return null;
            }
        }
        return ['spread', $expr->items[0]->value, $expr->items[1]->value];
    }

    /** @return array{string, string}|null Borrowed, checked zvals in source order. */
    private function callbackMergeInputs(
        array $plan, array $inputs, ?string $keyParam, string $miss, string &$reads, ?array &$captures,
    ): ?array {
        $slots = [];
        foreach ([$plan[1], $plan[2]] as $value) {
            if (($operand = $this->callbackArrayOperand($value, $inputs, $miss, $reads)) === null) {
                if (!$value instanceof Expr\Variable || $this->getTypedArrayDefinition($value) !== null
                    || ($capture = $this->callbackCapture($value, Type::ARRAY, $inputs, $keyParam, $captures)) === null) {
                    return null;
                }
                $reads .= 'if (UNEXPECTED(!' . $capture . '.isArray())) return ' . $miss . '; ';
                $slots[] = $capture . '.unwrap_ptr()';
                continue;
            }
            [$slot, $optional] = $operand;
            if ($optional) {
                $empty = $this->genTmpVarName();
                $reads .= 'zval ' . $empty . '; if (Z_TYPE_P(' . $slot . ') <= IS_NULL) { ZVAL_EMPTY_ARRAY(&'
                    . $empty . '); ' . $slot . ' = &' . $empty . '; } ';
            }
            $slots[] = $slot;
        }
        return $slots;
    }

    /** Keep the first table's iteration order and references. Null mask values still match. */
    private function copyKeySetEntries(string $operation): string
    {
        $skip = $operation === 'array_intersect_key' ? '!present' : 'present';
        return 'auto *out = zend_new_array(0); zend_ulong pos; zend_string *key; zval *value; '
            . 'ZEND_HASH_FOREACH_KEY_VAL(first, pos, key, value) { '
            . 'bool present = key ? zend_hash_exists(second, key) : zend_hash_index_exists(second, pos); '
            . 'if (' . $skip . ') continue; auto *copy = php::fn::detail::copyArrayEntry(value); '
            . 'if (key) zend_hash_add_new(out, key, copy); else zend_hash_index_add_new(out, pos, copy); '
            . '} ZEND_HASH_FOREACH_END(); ';
    }

    private function mapMergedArray(array $plan, array $inputs, array &$captures): ?string
    {
        $reads = '';
        if (($slots = $this->callbackMergeInputs($plan, $inputs, null, 'false', $reads, $captures)) === null) {
            return null;
        }
        [$left, $right] = $slots;
        if ($plan[0] === 'array_merge') {
            return $reads . 'php::fn::detail::mergeArrayPair(' . $left . ', ' . $right . ').returnValueTo(result); ';
        }
        $reads .= '{ auto *first = Z_ARRVAL_P(' . $left . '); auto *second = Z_ARRVAL_P(' . $right . '); ';
        if ($plan[0] === 'array_intersect_key' || $plan[0] === 'array_diff_key') {
            return $reads . $this->copyKeySetEntries($plan[0]) . 'ZVAL_ARR(result, out); } ';
        }
        if ($plan[0] === 'array_replace') {
            return $reads . 'auto out = php::Array::adoptArray(zend_array_dup(first)); '
                . 'zend_hash_merge(out.array(), second, zval_add_ref, true); php::throwErrorIfOccurred(); '
                . 'out.returnValueTo(result); } ';
        }
        // Unpacking always starts at zero, even if one operand is empty and
        // the other has an old next insertion index after an unset.
        return $reads . 'size_t size = size_t(zend_hash_num_elements(first)) + zend_hash_num_elements(second); '
            . 'if (UNEXPECTED(size >= HT_MAX_SIZE)) return false; '
            . 'auto *out = zend_new_array(static_cast<uint32_t>(size)); zend_hash_real_init(out, HT_IS_PACKED(first)); '
            . 'php_array_merge(out, first); php_array_merge(out, second); ZVAL_ARR(result, out); } ';
    }

    private function callbackMergeCount(
        array $plan, array $inputs, ?string $keyParam, string $miss, string &$reads, ?array &$captures,
    ): ?string {
        if (($slots = $this->callbackMergeInputs($plan, $inputs, $keyParam, $miss, $reads, $captures)) === null) {
            return null;
        }
        [$left, $right] = $slots;
        $count = $this->genTmpVarName();
        $reindex = $plan[0] === 'array_merge' || $plan[0] === 'spread';
        $initial = match ($plan[0]) {
            'array_intersect_key' => '0; ',
            'array_diff_key' => 'zend_hash_num_elements(a); ',
            default => 'php::Int(zend_hash_num_elements(a)) + zend_hash_num_elements(b); '
                . 'if (UNEXPECTED(' . $count . ' >= HT_MAX_SIZE)) return ' . $miss . '; ',
        };
        // Each shared key adds one to an intersection, or removes one from
        // a difference or union. Reindexed numeric keys never collide.
        $reads .= 'php::Int ' . $count . '; { auto *a = Z_ARRVAL_P(' . $left . '); auto *b = Z_ARRVAL_P(' . $right . '); '
            . $count . ' = ' . $initial
            . ($reindex ? 'if (!HT_IS_PACKED(a) && !HT_IS_PACKED(b)) ' : '')
            . '{ if (a->nNumUsed > b->nNumUsed) std::swap(a, b); zend_string *key; '
            . ($reindex ? 'ZEND_HASH_FOREACH_STR_KEY(a, key) { if (key && zend_hash_exists(b, key)) '
                : 'zend_ulong pos; ZEND_HASH_FOREACH_KEY(a, pos, key) { '
                . 'if (key ? zend_hash_exists(b, key) : zend_hash_index_exists(b, pos)) ')
            . ($plan[0] === 'array_intersect_key' ? '++' : '--') . $count . '; } ZEND_HASH_FOREACH_END(); } } ';
        return $count;
    }

    private function callbackMergeItem(
        Expr\ArrayDimFetch $read, array $plan, array $inputs, ?string $keyParam, string $miss, string &$reads,
        ?array &$captures,
    ): ?string {
        $dim = $read->dim;
        if (!$this->isRowFieldKey($dim) || $this->context->getMaterializedExpression($read) !== null
            || ($key = $this->arrayProbeKey($dim)) === null
            || ($slots = $this->callbackMergeInputs($plan, $inputs, $keyParam, $miss, $reads, $captures)) === null) {
            return null;
        }
        [$left, $right] = $slots;
        $item = $this->genTmpVarName();
        if ($plan[0] === 'array_intersect_key' || $plan[0] === 'array_diff_key') {
            $test = $dim instanceof Node\Scalar\String_
                ? 'zend_hash_exists(Z_ARRVAL_P(' . $right . '), ' . $key . ')'
                : 'zend_hash_index_exists(Z_ARRVAL_P(' . $right . '), static_cast<zend_ulong>(' . $key . '))';
            $reads .= 'const zval *' . $item . ' = ' . ($plan[0] === 'array_diff_key' ? '!' : '') . $test
                . ' ? php::detail::probeDim(' . $left . ', ' . $key . ') : php::undef(); ';
        } elseif ($plan[0] === 'array_replace' || $dim instanceof Node\Scalar\String_) {
            // A null in the second array still overwrites the first value.
            $reads .= 'const zval *' . $item . ' = php::detail::probeDim(' . $right . ', ' . $key . '); '
                . 'if (' . $item . ' == php::undef()) ' . $item . ' = php::detail::probeDim(' . $left . ', ' . $key . '); ';
        } else {
            $reads .= 'const zval *' . $item . ' = php::undef(); { php::Int seen = 0; '
                . 'for (auto *part : {Z_ARRVAL_P(' . $left . '), Z_ARRVAL_P(' . $right . ')}) { '
                . 'zend_string *key; zval *entry; ZEND_HASH_FOREACH_STR_KEY_VAL(part, key, entry) { '
                . 'if (key || seen++ != ' . $key . ') continue; '
                . 'if (UNEXPECTED(Z_TYPE_P(entry) == IS_INDIRECT)) return ' . $miss . '; '
                . 'ZVAL_DEREF(entry); ' . $item . ' = entry; break; } ZEND_HASH_FOREACH_END(); '
                . 'if (' . $item . ' != php::undef()) break; } } ';
        }
        return $item;
    }
}
