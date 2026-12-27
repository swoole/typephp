<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Specialize side-effect-free comparisons of literal paths in ordinary PHP arrays. */
trait SortCallbackOptimizer
{
    private function genRowSort(string $name, Expr\FuncCall $call): string|false
    {
        if ($this->debug || $this->isWasiTarget() || $this->isNanoMode() || $this->noLiteralStrings
            || $this->bigintTypes || $this->decimalTypes || !$this->usesNativeScalarStorage(Type::INT)
            || $call->getAttribute('rowBuiltinFallback') || !$this->rowCall($call, $name, 2, 2)
            || !($source = $call->args[0]->value) instanceof Expr\Variable
            || !$this->isPureCompositionValue($source, Type::ARRAY) || $this->getTypedArrayDefinition($source) !== null
            || $this->context->getMaterializedExpression($source) !== null
            || ($body = $this->rowCallbackExpression($callback = $call->args[1]->value)) === null
            || count($callback->params) !== 2
            || ($callback->returnType && (!$callback->returnType instanceof Node\Identifier
                || !in_array($callback->returnType->toLowerString(), ['int', 'mixed'], true)))) {
            return false;
        }
        $params = [];
        foreach ($callback->params as $param) {
            if ($param->byRef || $param->variadic || $param->default || $param->attrGroups
                || !$param->var instanceof Expr\Variable || !is_string($param->var->name)
                || ($param->type && (!$param->type instanceof Node\Identifier
                    || !in_array($param->type->toLowerString(), ['array', 'mixed'], true)))) {
                return false;
            }
            $params[] = $param->var->name;
        }

        $terms = [$body];
        if ($body instanceof Expr\Ternary && $body->if === null && $this->context->getMaterializedExpression($body) === null) {
            $terms = [$body->cond, $body->else];
        }
        $fields = $check = $compare = '';
        foreach ($terms as $i => $term) {
            $part = $this->rowSortTerm($term, $params[0], $params[1], $i);
            if ($part === null) {
                return false;
            }
            [$accessor, $guard, $order] = $part;
            $fields .= $accessor;
            $check .= $guard;
            $compare .= $order;
        }

        // Probe before duplicating or sorting. Even a miss on the secondary
        // key must leave the original comparison order and warnings to PHP.
        // The duplicate is private and the guarded comparator cannot call user code.
        // zend_hash_sort preserves the original positions in u2 for stable ties
        // and is exported on PHP 8.4, unlike zend_array_sort_ex.
        return '[](php::Array &source, auto fallback) -> php::Bool { '
            . 'if (UNEXPECTED(EG(exception) || Z_TYPE_P(source.ptr()) != IS_ARRAY)) return fallback(); '
            . 'auto *table = source.array(); if (!table->nNumOfElements) return true; '
            . 'struct Order { ' . $fields
            . 'static int compare(Bucket *a, Bucket *b) { ' . $compare
            . 'return (Z_EXTRA(a->val) > Z_EXTRA(b->val)) - (Z_EXTRA(a->val) < Z_EXTRA(b->val)); } }; '
            . 'zval *row; ZEND_HASH_FOREACH_VAL(table, row) { ' . $check . '} ZEND_HASH_FOREACH_END(); '
            . 'auto sorted = php::Array::adoptArray(zend_array_dup(table)); '
            . 'zend_hash_sort(sorted.array(), Order::compare, ' . $this->escapeBool($name === 'usort') . '); '
            . 'typephp_assign_field(source, std::move(sorted)); return true; }('
            . $this->parseIdentifier($source) . ', ' . $this->rowBuiltinFallback($call, Type::BOOL, true) . ')';
    }

    /** @return array{string, string, string}|null Field accessor, preflight and comparison. */
    private function rowSortTerm(Expr $term, string $a, string $b, int $index): ?array
    {
        if ($this->context->getMaterializedExpression($term) !== null) {
            return null;
        }
        if ($term instanceof Expr\BinaryOp\Spaceship) {
            $left = $term->left;
            $right = $term->right;
            $test = null;
        } elseif (($binary = $this->rowCall($term, 'strcmp', 2, 2)) || $this->rowCall($term, 'strcasecmp', 2, 2)) {
            $left = $term->args[0]->value;
            $right = $term->args[1]->value;
            $test = $binary ? 'strcmp' : 'strcasecmp';
        } else {
            return null;
        }
        // Both operands must use the same path, rooted in different arguments.
        $path = $this->callbackFieldProbe($left, $a);
        $reverse = $path === null;
        if ($reverse) {
            $path = $this->callbackFieldProbe($left, $b);
        }
        if ($path === null || $this->callbackFieldProbe($right, $reverse ? $a : $b) !== $path) {
            return null;
        }
        $field = 'field' . $index;
        $accessor = 'static const zval *' . $field . '(const zval *row) { return ' . $path . '; } ';
        $guard = '{ const auto *v = Order::' . $field . '(row); if (UNEXPECTED(!v || '
            . ($test === null ? '(Z_TYPE_P(v) != IS_LONG && Z_TYPE_P(v) != IS_STRING)' : 'Z_TYPE_P(v) != IS_STRING')
            . ')) return fallback(); } ';
        $first = $field . ($reverse ? '(&b->val)' : '(&a->val)');
        $second = $field . ($reverse ? '(&a->val)' : '(&b->val)');
        if ($test === null) {
            // Use PHP ordering for numeric strings and mixed integer/string keys.
            $order = 'int cmp = zend_compare(const_cast<zval *>(' . $first . '), const_cast<zval *>(' . $second . ')); ';
        } else {
            $order = 'auto *s = Z_STR_P(' . $first . '); auto *t = Z_STR_P(' . $second . '); '
                . 'int cmp = ' . $this->rowStringPairResult($test) . '; ';
        }
        return [$accessor, $guard, '{ ' . $order . 'if (cmp) return cmp; } '];
    }
}
