<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use TypePhp\Syntax\GenericLowering;

/** Predicts bounded capacity only; PHP writes and their evaluation order stay intact. */
final class ArrayCapacityAnalyzer
{
    private const DISTINCT = 'distinct';
    private const ESTIMATE = 'estimate';

    public function annotate(array $statements): void
    {
        $pending = null;
        $skipped = [];
        foreach ($statements as $statement) {
            $assign = $statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Assign
                ? $statement->expr : null;
            $name = $assign ? $this->variable($assign->var) : null;
            if ($pending !== null) {
                [$target, $init] = $pending;
                $map = $init instanceof Expr\StaticCall;
                // Independent scalar initializers often set up a counter.
                // Do not read a loop bound before its own initialization.
                if ($map && $name !== null && $name !== $target && ($assign->expr instanceof Node\Scalar\Int_
                    || $assign->expr instanceof Node\Scalar\String_ || $assign->expr instanceof Node\Scalar\Float_)) {
                    $skipped[$name] = true;
                    continue;
                }
                $hint = $this->loopHint($statement, $target, $map);
                if ($hint && isset($skipped[$hint['source'] ?? $hint['bound']])) {
                    $hint = null;
                }
                $init->setAttribute($map ? 'aotMapCapacityHint' : 'aotArrayCapacityHint', $hint);
                $pending = null;
                $skipped = [];
            }
            if ($name === null) {
                continue;
            }
            $init = $assign->expr;
            if (($init instanceof Expr\Array_ && $init->items === [])
                || ($init instanceof Expr\StaticCall && !$init->args && $init->hasAttribute(GenericLowering::FACTORY)
                    && $init->name instanceof Node\Identifier && strtolower($init->name->name) === 'map')) {
                $pending = [$name, $init];
            }
        }
    }

    private function loopHint(Node $loop, string $target, bool $map): ?array
    {
        // Keep nullable storage when bootstrapping. An array local would coerce null to [].
        $hint = null;
        if ($loop instanceof Stmt\Foreach_) {
            $source = $this->variable($loop->expr);
            $value = $this->variable($loop->valueVar);
            $key = $loop->keyVar === null ? '' : $this->variable($loop->keyVar);
            if ($loop->byRef || $source === null || $source === $target || $value === null || $key === null
                || in_array($value, [$source, $target], true) || in_array($key, [$source, $target], true)) {
                return null;
            }
            $hint = ['kind' => 'foreach', 'source' => $source, 'target' => $target];
            $iterations = [$value => self::ESTIMATE];
            if ($key !== '' && $key !== $value) {
                $iterations[$key] = self::DISTINCT;
            }
        } elseif ($loop instanceof Stmt\For_) {
            $hint = $this->forHint($loop, $target);
            if ($hint === null) {
                return null;
            }
            // Repeated passes over the same input share the same key space.
            // Never multiply the two bounds or execute the loop body early.
            if ($map && is_int($hint['bound']) && $hint['bound'] > 0 && count($loop->stmts) === 1
                && $loop->stmts[0] instanceof Stmt\Foreach_
                && $this->variable($loop->stmts[0]->expr) !== $hint['counter']) {
                return $this->loopHint($loop->stmts[0], $target, true);
            }
            $iterations = [$hint['counter'] => self::DISTINCT];
        } else {
            return null;
        }

        if (!$map) {
            $stmt = $loop->stmts[0] ?? null;
            if (count($loop->stmts) !== 1 || !$stmt instanceof Stmt\Expression
                || !$stmt->expr instanceof Expr\Assign || !$stmt->expr->var instanceof Expr\ArrayDimFetch
                || $this->variable($stmt->expr->var->var) !== $target
                || !$this->readOnlyValue($stmt->expr->expr, $target, isset($hint['source']))) {
                return null;
            }
            // A projection retaining the foreach key has one slot per input
            // entry, even when keys are strings or sparse integers.
            $dim = $stmt->expr->var->dim;
            if ($dim !== null && (!$loop instanceof Stmt\Foreach_ || $key === $value
                || $this->variable($dim) !== $key)) {
                return null;
            }
            return $hint;
        }
        $mode = $this->mapWrites($loop->stmts, $target, $iterations, $hint['source'] ?? null);
        return $mode === null ? null : $hint + ['estimate' => $mode === self::ESTIMATE];
    }

    private function forHint(Stmt\For_ $loop, string $target): ?array
    {
        if (count($loop->init) !== 1 || count($loop->cond) !== 1 || count($loop->loop) !== 1
            || !($init = $loop->init[0]) instanceof Expr\Assign
            || ($counter = $this->variable($init->var)) === null || $counter === $target
            || !$init->expr instanceof Node\Scalar\Int_ || $init->expr->value !== 0
            || !($condition = $loop->cond[0]) instanceof Expr\BinaryOp\Smaller
            || $this->variable($condition->left) !== $counter
            || !(($step = $loop->loop[0]) instanceof Expr\PreInc || $step instanceof Expr\PostInc)
            || $this->variable($step->var) !== $counter) {
            return null;
        }
        $bound = $condition->right;
        if ($bound instanceof Node\Scalar\Int_) {
            return ['kind' => 'for', 'bound' => $bound->value, 'counter' => $counter, 'target' => $target];
        }
        $name = $this->variable($bound);
        return $name !== null && !in_array($name, [$target, $counter], true)
            ? ['kind' => 'for', 'bound' => $name, 'counter' => $counter, 'target' => $target] : null;
    }

    /** Follow local key aliases. Only a loop index or an unchanged source key is distinct. */
    private function mapWrites(array $statements, string $target, array $iterations, ?string $source): ?string
    {
        $last = array_pop($statements);
        if ($source === null && $statements) {
            return null;
        }
        $locals = [];
        foreach ($statements as $statement) {
            if (!$statement instanceof Stmt\Expression || !$statement->expr instanceof Expr\Assign
                || ($name = $this->variable($statement->expr->var)) === null
                || $name === $target || $name === $source || isset($iterations[$name]) || isset($locals[$name])
                || !$this->readOnlyValue($statement->expr->expr, $target, false)) {
                return null;
            }
            $locals[$name] = true;
            $mode = $this->iterationKey($statement->expr->expr, $iterations);
            if ($mode !== null) {
                $iterations[$name] = $mode;
            }
        }
        if ($last instanceof Stmt\If_) {
            if ($last->elseifs || count($last->stmts) !== 1 || ($last->else && count($last->else->stmts) !== 1)) {
                return null;
            }
            $test = $last->cond instanceof Expr\BooleanNot ? $last->cond->expr : $last->cond;
            if (!$this->readOnlyValue($test, $target, false)
                && !($test instanceof Expr\Isset_ && count($test->vars) === 1
                    && $this->mapKey($test->vars[0], $target, $iterations) !== null)) {
                return null;
            }
            foreach ([$last->stmts[0], ...($last->else->stmts ?? [])] as $arm) {
                if ($this->mapWrite($arm, $target, $iterations, $source) === null) {
                    return null;
                }
            }
            return self::ESTIMATE;
        }
        return $this->mapWrite($last, $target, $iterations, $source);
    }

    private function mapWrite(?Stmt $stmt, string $target, array $iterations, ?string $source): ?string
    {
        if (!$stmt instanceof Stmt\Expression || !($stmt->expr instanceof Expr\Assign
            || $stmt->expr instanceof Expr\AssignOp\Plus)) {
            return null;
        }
        $mode = $this->mapKey($stmt->expr->var, $target, $iterations);
        if ($mode === null) {
            return null;
        }
        $value = $stmt->expr->expr;
        if ($source !== null && ($value instanceof Expr\PreInc || $value instanceof Expr\PostInc)) {
            $counter = $this->variable($value->var);
            return $counter !== null && $counter !== $target && $counter !== $source
                && !isset($iterations[$counter]) ? $mode : null;
        }
        if ($source !== null && $value instanceof Expr\New_ && $value->class instanceof Node\Name) {
            foreach ($value->args as $arg) {
                if (!$arg instanceof Node\Arg || $arg->unpack || !$this->readOnlyValue($arg, $target, false)) {
                    return null;
                }
            }
            return $mode;
        }
        return $this->readOnlyValue($value, $target, false) ? $mode : null;
    }

    private function mapKey(Expr $slot, string $target, array $iterations): ?string
    {
        return $slot instanceof Expr\ArrayDimFetch && $slot->dim !== null && $this->variable($slot->var) === $target
            ? $this->iterationKey($slot->dim, $iterations) : null;
    }

    private function iterationKey(Expr $key, array $variables): ?string
    {
        if ($key instanceof Expr\BinaryOp\Concat) {
            if ($key->left instanceof Node\Scalar\String_) {
                $key = $key->right;
            } elseif ($key->right instanceof Node\Scalar\String_) {
                $key = $key->left;
            }
        }
        $lossy = $key instanceof Expr\Cast\Int_;
        if ($lossy || $key instanceof Expr\Cast\String_) {
            $key = $key->expr;
        }
        if (($key instanceof Expr\PropertyFetch && $key->name instanceof Node\Identifier)
            || ($key instanceof Expr\ArrayDimFetch && $key->dim instanceof Node\Scalar\String_)) {
            $key = $key->var;
            $lossy = true;
        }
        $name = $this->variable($key);
        $mode = $name === null ? null : ($variables[$name] ?? null);
        return $lossy && $mode !== null ? self::ESTIMATE : $mode;
    }

    private function variable(Node $node): ?string
    {
        return $node instanceof Expr\Variable && is_string($node->name) ? $node->name : null;
    }

    private function readOnlyValue(Node $node, string $target, bool $allowCalls): bool
    {
        if ($node instanceof Expr\Assign || $node instanceof Expr\AssignRef || $node instanceof Expr\AssignOp
            || $node instanceof Expr\PreInc || $node instanceof Expr\PostInc
            || $node instanceof Expr\PreDec || $node instanceof Expr\PostDec
            || $node instanceof Expr\Yield_ || $node instanceof Expr\YieldFrom || $node instanceof Expr\Throw_
            || $node instanceof Expr\Exit_ || $node instanceof Expr\Eval_ || $node instanceof Expr\Include_
            || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction || $node instanceof Expr\New_
            || ($node instanceof Node\ArrayItem && $node->byRef)
            || ($node instanceof Node\Arg && $node->byRef)
            || ($node instanceof Expr\Variable && (!is_string($node->name) || $node->name === $target))
            || ($node instanceof Expr\CallLike && (!$allowCalls || !$node instanceof Expr\FuncCall
                || !$node->name instanceof Node\Name))) {
            return false;
        }
        foreach ($node->getSubNodeNames() as $field) {
            foreach (is_array($node->{$field}) ? $node->{$field} : [$node->{$field}] as $child) {
                if ($child instanceof Node && !$this->readOnlyValue($child, $target, $allowCalls)) {
                    return false;
                }
            }
        }
        return true;
    }
}
