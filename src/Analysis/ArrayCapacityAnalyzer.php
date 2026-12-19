<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use TypePhp\Syntax\GenericLowering;

/** Predicts bounded capacity only; PHP writes and their evaluation order stay intact. */
final class ArrayCapacityAnalyzer
{
    public function annotate(array $statements): void
    {
        $previous = null;
        foreach ($statements as $statement) {
            if ($previous instanceof Stmt\Expression && $previous->expr instanceof Expr\Assign
                && ($target = $this->variable($previous->expr->var)) !== null) {
                $init = $previous->expr->expr;
                if ($init instanceof Expr\Array_ && $init->items === []) {
                    $init->setAttribute('aotArrayCapacityHint', $this->loopHint($statement, $target, false));
                } elseif ($init instanceof Expr\StaticCall && !$init->args && $init->hasAttribute(GenericLowering::FACTORY)
                    && $init->name instanceof Node\Identifier && strtolower($init->name->name) === 'map') {
                    $init->setAttribute('aotMapCapacityHint', $this->loopHint($statement, $target, true));
                }
            }
            $previous = $statement;
        }
    }

    private function loopHint(Node $loop, string $target, bool $map): ?array
    {
        if (!$loop instanceof Stmt\For_ && !$loop instanceof Stmt\Foreach_) {
            return null;
        }
        if ($loop instanceof Stmt\Foreach_) {
            $source = $this->variable($loop->expr);
            $value = $this->variable($loop->valueVar);
            $key = $loop->keyVar === null ? '' : $this->variable($loop->keyVar);
            if ($loop->byRef || $source === null || $source === $target || $value === null || $key === null
                || in_array($value, [$source, $target], true) || in_array($key, [$source, $target], true)
                || !$this->writesOnce($loop->stmts, $target, $map, [$value, $key], $source)) {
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
            || !$this->writesOnce($loop->stmts, $target, $map, [$counter])) {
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

    /** Follow simple key aliases without executing any part of the loop early. */
    private function writesOnce(
        array $statements,
        string $target,
        bool $map,
        array $iterations,
        ?string $source = null,
    ): bool {
        $last = array_pop($statements);
        if (!$last instanceof Stmt\Expression || !$last->expr instanceof Expr\Assign
            || !$last->expr->var instanceof Expr\ArrayDimFetch
            || $this->variable($last->expr->var->var) !== $target) {
            return false;
        }
        $write = $last->expr;
        if (!$map) {
            return !$statements && $write->var->dim === null
                && $this->readOnlyValue($write->expr, $target, $source !== null);
        }
        // A for body must not change the bound or the counter. In foreach,
        // allow straight-line local computations before the final insertion.
        if ($write->var->dim === null || ($source === null && $statements)) {
            return false;
        }
        $locals = [];
        foreach ($statements as $statement) {
            if (!$statement instanceof Stmt\Expression || !$statement->expr instanceof Expr\Assign
                || ($name = $this->variable($statement->expr->var)) === null
                || in_array($name, [$target, $source, ...$iterations], true) || isset($locals[$name])
                || !$this->readOnlyValue($statement->expr->expr, $target, false)) {
                return false;
            }
            $locals[$name] = true;
            if ($this->iterationKey($statement->expr->expr, $iterations)) {
                $iterations[] = $name;
            }
        }
        if (!$this->iterationKey($write->var->dim, $iterations)) {
            return false;
        }
        $value = $write->expr;
        if ($source !== null && $value instanceof Expr\New_ && $value->class instanceof Node\Name) {
            // Only the source count is read. Construction and argument
            // evaluation remain inside the loop, including exceptions.
            foreach ($value->args as $arg) {
                if (!$arg instanceof Node\Arg || $arg->unpack || !$this->readOnlyValue($arg, $target, false)) {
                    return false;
                }
            }
            return true;
        }
        return $this->readOnlyValue($value, $target, false);
    }

    /** Ignore fixed keys and unrelated variables that overwrite the same entry. */
    private function iterationKey(Expr $key, array $variables): bool
    {
        if ($key instanceof Expr\BinaryOp\Concat) {
            if ($key->left instanceof Node\Scalar\String_) {
                $key = $key->right;
            } elseif ($key->right instanceof Node\Scalar\String_) {
                $key = $key->left;
            }
        }
        if ($key instanceof Expr\Cast\Int_ || $key instanceof Expr\Cast\String_) {
            $key = $key->expr;
        }
        if (($key instanceof Expr\PropertyFetch && $key->name instanceof Node\Identifier)
            || ($key instanceof Expr\ArrayDimFetch && $key->dim instanceof Node\Scalar\String_)) {
            $key = $key->var;
        }
        return in_array($this->variable($key), $variables, true);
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
