<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** Predicts bounded capacity only; PHP writes and their evaluation order stay intact. */
final class ArrayCapacityAnalyzer
{
    public function annotate(array $statements): void
    {
        $previous = null;
        foreach ($statements as $statement) {
            if ($previous instanceof Stmt\Expression && $previous->expr instanceof Expr\Assign
                && ($target = $this->variable($previous->expr->var)) !== null
                && $previous->expr->expr instanceof Expr\Array_ && $previous->expr->expr->items === []) {
                $previous->expr->expr->setAttribute('aotArrayCapacityHint', $this->loopHint($statement, $target));
            }
            $previous = $statement;
        }
    }

    private function loopHint(Node $loop, string $target): ?array
    {
        if (!$loop instanceof Stmt\For_ && !$loop instanceof Stmt\Foreach_) {
            return null;
        }
        // A filter, early exit, nested loop or extra write needs a different
        // estimate. Start with exactly one unconditional append per iteration.
        if (count($loop->stmts) !== 1 || !$loop->stmts[0] instanceof Stmt\Expression
            || !($append = $loop->stmts[0]->expr) instanceof Expr\Assign
            || !$append->var instanceof Expr\ArrayDimFetch || $append->var->dim !== null
            || $this->variable($append->var->var) !== $target) {
            return null;
        }
        if ($loop instanceof Stmt\Foreach_) {
            $source = $this->variable($loop->expr);
            $value = $this->variable($loop->valueVar);
            $key = $loop->keyVar === null ? '' : $this->variable($loop->keyVar);
            if ($loop->byRef || $source === null || $source === $target || $value === null || $key === null
                || in_array($value, [$source, $target], true) || in_array($key, [$source, $target], true)
                || !$this->readOnlyValue($append->expr, $target, true)) {
                return null;
            }
            return ['kind' => 'foreach', 'source' => $source, 'target' => $target];
        }
        if (count($loop->init) !== 1 || count($loop->cond) !== 1 || count($loop->loop) !== 1
            || !($init = $loop->init[0]) instanceof Expr\Assign
            || ($counter = $this->variable($init->var)) === null || $counter === $target
            || !$init->expr instanceof Node\Scalar\Int_ || $init->expr->value !== 0
            || !($condition = $loop->cond[0]) instanceof Expr\BinaryOp\Smaller
            || $this->variable($condition->left) !== $counter
            || !(($step = $loop->loop[0]) instanceof Expr\PreInc || $step instanceof Expr\PostInc)
            || $this->variable($step->var) !== $counter
            || !$this->readOnlyValue($append->expr, $target, false)) {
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
