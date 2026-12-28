<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Borrow the first or last live entry without moving the array's internal cursor. */
trait RowBoundaryOptimizer
{
    /** A failed probe leaves the sum and both operands untouched for ordinary evaluation. */
    private function rowBoundaryIntegerTerm(Expr $term): ?string
    {
        if (!$term instanceof Expr\BinaryOp\Coalesce || !$term->right instanceof Node\Scalar\Int_
            || !($call = $term->left) instanceof Expr\FuncCall || !$this->canOptimizeRowBuiltins()
            || $this->context->getMaterializedExpression($term) !== null
            || $this->context->getMaterializedExpression($term->right) !== null
            || !$this->isNativeIntegerValue($term->right)
            || !(($last = $this->rowCall($call, 'array_last', 1, 1)) || $this->rowCall($call, 'array_first', 1, 1))) {
            return null;
        }
        $name = $last ? 'array_last' : 'array_first';
        if (($binding = $this->rowArrayArguments($call, [$name], 1, false)) === null) {
            return null;
        }
        $reads = '';
        $miss = '{0, false}';
        if (($operand = $this->callbackArrayOperand($call->args[0]->value, $binding[1], $miss, $reads)) === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        $default = '{' . $this->parseIdentifier($term->right) . ', true}';
        $select = 'return typephp_integer_dim(subject, ' . $default . ');';
        $loop = $this->rowBoundaryScan('Z_ARRVAL_P(' . $slot . ')', $last, false, null, null, $select, $miss);
        return '[&]() -> TypePhpIntegerTerm { ' . $reads
            . ($optional ? 'if (Z_TYPE_P(' . $slot . ') == IS_ARRAY) ' : '')
            . $loop . 'return ' . $default . '; }()';
    }

    /** Store the owned result once, leaving the default in the normal short-circuit branch. */
    private function rowBoundaryCoalesce(Expr\FuncCall $call, string $result): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || !$call->name instanceof Node\Name) {
            return null;
        }
        $name = $this->resolveStaticFunctionCallTarget($call->name)['lower'];
        if (!in_array($name, ['array_first', 'array_last'], true)
            || ($value = $this->rowBoundaryValue($name, $call)) === null) {
            return null;
        }
        return 'Z_TYPE_P((' . $result . ' = ' . $value . ').unwrap_ptr()) > IS_NULL';
    }

    private function rowBoundaryValue(string $name, Expr\FuncCall $call): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')
            || !$this->rowCall($call, $name, 1, 1)) {
            return null;
        }
        $source = $call->args[0]->value;
        $last = $name === 'array_last' || $name === 'array_key_last';
        $keys = $name === 'array_key_first' || $name === 'array_key_last';
        $test = null;
        $slice = null;
        if ($source instanceof Expr\FuncCall) {
            if ($keys || ($binding = $this->rowArrayView($source)) === null) {
                return null;
            }
            [[$operation, $test], $inputs, $inner] = $binding;
            $ordinary = '[&] { return php::call(' . $this->getFuncPtr($name) . ', php::VarList{(' . $inner . ')()}); }';
            $keys = $operation === 'array_keys';
            $slice = $operation === 'array_slice' ? $source : null;
            // Reindexing leaves value order unchanged. Reversal flips the requested end.
            if ($operation === 'array_reverse') {
                $last = !$last;
            }
            $source = $source->args[0]->value;
        } else {
            if (($binding = $this->rowArrayArguments($call, [$name], 1, false)) === null) {
                return null;
            }
            [, $inputs, $ordinary] = $binding;
        }
        $fallback = $this->genTmpVarName();
        $miss = $fallback . '()';
        $reads = '';
        if ($slice !== null) {
            $captures = null;
            $plan = $this->callbackSliceRange($slice, $inputs, null, $miss, $reads, $captures);
            if ($plan === null) {
                return null;
            }
            [$table, $range] = $plan;
            $reads .= 'if (!' . $range . '.length) return nullptr; ';
            // Direct access is valid only for lists without holes. In a sparse
            // table count live entries from the requested end instead.
            [$index, $skip] = $this->boundarySlicePositions($table, $range, $last);
            $reads .= 'if (HT_IS_PACKED(' . $table . ') && HT_IS_WITHOUT_HOLES(' . $table . ')) { '
                . 'auto *entry = &' . $table . '->arPacked[' . $index . ']; ZVAL_DEREF(entry); '
                . 'return php::copyValue(*entry); } ';
        } else {
            if (($operand = $this->callbackArrayOperand($source, $inputs, $miss, $reads)) === null) {
                return null;
            }
            [$slot, $optional] = $operand;
            if ($optional) {
                $reads .= 'if (Z_TYPE_P(' . $slot . ') <= IS_NULL) return nullptr; ';
            }
            $table = 'Z_ARRVAL_P(' . $slot . ')';
            $skip = null;
        }
        $select = $keys
            ? 'return key ? php::Var(php::Str(key)) : php::Var(static_cast<php::Int>(index));'
            : 'return php::copyValue(*subject);';
        $loop = $this->rowBoundaryScan($table, $last, $keys, $test, $skip, $select, $miss);
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        // Every branch returns a snapshot, so a discarded append can consume it directly.
        $call->setAttribute(self::ATTR_OWNED_RESULT, true);
        return '[&](auto ' . $fallback . ') -> php::Var { ' . $reads . $loop . 'return nullptr; }(' . $ordinary . ')';
    }

    /** @return array{string, string} Packed index and live entries to skip in iteration order. */
    private function boundarySlicePositions(string $table, string $range, bool $last): array
    {
        if (!$last) {
            return [$range . '.start', $range . '.start'];
        }
        return [$range . '.start + ' . $range . '.length - 1',
            'zend_hash_num_elements(' . $table . ') - ' . $range . '.start - ' . $range . '.length'];
    }

    private function callbackBoundaryValue(Expr $call): ?string
    {
        if ($this->rowCall($call, 'array_first', 1, 1)) {
            return 'array_first';
        }
        return $this->rowCall($call, 'array_last', 1, 1) ? 'array_last' : null;
    }

    private function isCallbackBoundary(Expr $call): bool
    {
        return $this->callbackBoundaryKey($call) !== null || $this->callbackBoundaryValue($call) !== null;
    }

    /**
     * Empty inputs and unmatched key filters produce a real null, distinct from
     * a failed probe. Both the key and the value stay borrowed until consumed.
     */
    private function callbackEndpointProbe(
        Expr\FuncCall $call, bool $last, array $inputs, ?string $keyParam, string $miss, string &$reads,
        ?array &$captures,
    ): ?string {
        $source = $call->args[0]->value;
        $storage = $this->genTmpVarName();
        $item = $this->genTmpVarName();
        $reads .= 'zval ' . $storage . '{}; ZVAL_NULL(&' . $storage . '); const zval *' . $item . ' = &' . $storage . '; ';
        $select = $item . ' = subject; break;';
        if ($this->rowCall($source, 'array_slice', 2, 4)) {
            $plan = $this->callbackSliceRange($source, $inputs, $keyParam, $miss, $reads, $captures);
            if ($plan === null) {
                return null;
            }
            [$table, $range] = $plan;
            [$index, $skip] = $this->boundarySlicePositions($table, $range, $last);
            $reads .= 'if (' . $range . '.length) { if (HT_IS_PACKED(' . $table . ') && HT_IS_WITHOUT_HOLES('
                . $table . ')) { ' . $item . ' = &' . $table . '->arPacked[' . $index . ']; ZVAL_DEREF(' . $item
                . '); } else ' . $this->rowBoundaryScan($table, $last, false, null, $skip, $select, $miss) . '} ';
            return $item;
        }
        $keys = false;
        $test = null;
        if (($plan = $this->callbackArrayTransform($source)) !== null) {
            [$operation, $test] = $plan;
            $source = $source->args[0]->value;
            if ($operation === 'array_reverse') {
                $last = !$last;
            } elseif ($operation === 'array_keys') {
                $keys = true;
                $select = 'if (key) { ZVAL_STR(&' . $storage . ', key); } else { ZVAL_LONG(&' . $storage
                    . ', static_cast<php::Int>(index)); } break;';
            }
        }
        if (($operand = $this->callbackArrayOperand($source, $inputs, $miss, $reads)) === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        $reads .= ($optional ? 'if (Z_TYPE_P(' . $slot . ') == IS_ARRAY) ' : '')
            . $this->rowBoundaryScan('Z_ARRVAL_P(' . $slot . ')', $last, $keys, $test, null, $select, $miss);
        return $item;
    }

    /** Skip live entries only. A strict key filter compares the dereferenced value. */
    private function rowBoundaryScan(
        string $table, bool $last, bool $keys, ?string $test, ?string $skip, string $select, string $miss,
    ): string {
        $loop = $last ? 'ZEND_HASH_REVERSE_FOREACH_' : 'ZEND_HASH_FOREACH_';
        return '{ ' . ($skip === null ? '' : 'auto skip = ' . $skip . '; ')
            . ($keys ? 'zend_ulong index; zend_string *key; ' : '') . 'zval *subject; '
            . $loop . ($keys ? 'KEY_VAL' : 'VAL') . '(' . $table . ($keys ? ', index, key' : '') . ', subject) { '
            . ($skip === null ? '' : 'if (skip) { --skip; continue; } ')
            . 'if (UNEXPECTED(Z_TYPE_P(subject) == IS_INDIRECT)) return ' . $miss . '; ZVAL_DEREF(subject); '
            . ($test === null ? '' : 'if (!(' . $test . ')) continue; ')
            . $select . ' } ZEND_HASH_FOREACH_END(); } ';
    }

    /** Only identical stable paths can collapse the two source reads into one. */
    private function rowBoundaryPresence(Expr\ArrayDimFetch $read, bool $getValue, ?string $result): ?string
    {
        $call = $read->dim;
        if (!$this->canOptimizeRowBuiltins() || $this->isArrayDimFetchUpdate($read)
            || $this->context->getMaterializedExpression($read) !== null
            || ($name = $this->callbackBoundaryKey($call)) === null
            || ($binding = $this->rowArrayArguments($call, [$name], 1, false)) === null) {
            return null;
        }
        [, $inputs, $ordinary] = $binding;
        $source = $call->args[0]->value;
        $probe = $this->callbackFieldProbe($source, $inputs, true);
        if ($probe === null || $probe !== $this->callbackFieldProbe($read->var, $inputs, true)) {
            return null;
        }
        if ($read->var instanceof Expr\ArrayDimFetch) {
            if (($base = $this->callbackTypeOperand($read->var, true)) === null) {
                return null;
            }
        } else {
            $base = $this->parseIdentifier($read->var);
        }
        $fallback = $this->genTmpVarName();
        $miss = $fallback . '()';
        $reads = '';
        if (($operand = $this->callbackArrayOperand($source, $inputs, $miss, $reads)) === null) {
            return null;
        }
        $select = 'if (Z_TYPE_P(subject) <= IS_NULL) return false; ';
        if ($getValue) {
            $result ??= $this->addTmpVar(Type::VAR);
            $read->setAttribute('chainOpResult', $result);
            $select .= $result . ' = php::copyValue(*subject); ';
        }
        $fetch = $this->boundaryLookupRead('(' . $ordinary . ')()', $base, 'BP_VAR_IS', !$getValue);
        if ($getValue) {
            $fetch = '(' . $result . ' = ' . $fetch . ')';
        }
        $loop = $this->rowBoundaryScan('Z_ARRVAL_P(' . $operand[0] . ')', $name === 'array_key_last', false,
            null, null, $select . 'return true;', $miss);
        // An empty array produces a null offset. Replay the key expression before
        // the silent receiver read, including any ArrayAccess calls and warnings.
        return '[&](auto ' . $fallback . ') -> bool { ' . $reads . $loop . 'return ' . $miss . '; }('
            . '[&] { return Z_TYPE_P(' . $fetch . '.unwrap_ptr()) > IS_NULL; })';
    }
}
