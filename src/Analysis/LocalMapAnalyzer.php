<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use TypePhp\Syntax\GenericLowering;

/** A local Map needs no owning Box if every use operates on its storage directly. */
final class LocalMapAnalyzer
{
    public function annotate(array $statements, callable $isBuiltinCount, array $imports): void
    {
        $candidates = [];
        foreach ($statements as $stmt) {
            if ($stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign
                && $stmt->expr->var instanceof Expr\Variable && is_string($stmt->expr->var->name)
                && ($call = $stmt->expr->expr) instanceof Expr\StaticCall
                && $call->hasAttribute(GenericLowering::FACTORY)
                && $call->name instanceof Node\Identifier && strtolower($call->name->name) === 'map'
                && count($call->args) === 1 && ($call->args[0]->value ?? null) instanceof Expr\Variable) {
                $call->setAttribute('aotLocalMap', false);
                $candidates[$stmt->expr->var->name] = $stmt->expr;
            }
        }
        if (!$candidates) {
            return;
        }
        foreach ($imports as $function) {
            if (strcasecmp(ltrim($function, '\\'), 'compact') === 0) {
                return;
            }
        }
        foreach ($statements as $stmt) {
            $this->inspect($stmt, $candidates, $isBuiltinCount);
            if (!$candidates) {
                return;
            }
        }
        foreach ($candidates as $assignment) {
            $assignment->expr->setAttribute('aotLocalMap', true);
        }
    }

    private function inspect(Node $node, array &$candidates, callable $isBuiltinCount): void
    {
        // Reject implicit captures, dynamic variable access and jumps across initialization.
        if ($node instanceof Node\FunctionLike || $node instanceof Stmt\Goto_ || $node instanceof Stmt\Label
            || $node instanceof Expr\Eval_ || $node instanceof Expr\Include_
            || ($node instanceof Expr\Variable && !is_string($node->name))) {
            $candidates = [];
            return;
        }
        if ($node instanceof Expr\Variable) {
            unset($candidates[$node->name]);
            return;
        }
        if ($node instanceof Expr\FuncCall) {
            if (!$node->name instanceof Node\Name || strtolower($node->name->getLast()) === 'compact') {
                $candidates = [];
                return;
            }
            if (($node->args[0]->value ?? null) instanceof Expr\Variable && $isBuiltinCount($node)) {
                return;
            }
        }
        foreach ($node->getSubNodeNames() as $field) {
            $value = $node->$field;
            if ($value instanceof Expr\Variable && is_string($value->name)
                && $this->usesStorage($node, $field, $candidates[$value->name] ?? null)) {
                continue;
            }
            foreach (is_array($value) ? $value : [$value] as $child) {
                if ($child instanceof Node) {
                    $this->inspect($child, $candidates, $isBuiltinCount);
                    if (!$candidates) {
                        return;
                    }
                }
            }
        }
    }

    private function usesStorage(Node $parent, string $field, ?Expr\Assign $definition): bool
    {
        return ($parent === $definition && $field === 'var')
            || ($parent instanceof Expr\ArrayDimFetch && $field === 'var')
            || ($parent instanceof Stmt\Foreach_ && $field === 'expr' && !$parent->byRef);
    }
}
