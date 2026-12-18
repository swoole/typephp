<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** Definite assignment for unboxed locals. A signature alone cannot prove a callable exists. */
final class NativeCallbackInitialization
{
    private array $initialized = [];

    public function __construct(private string $name, array $statements)
    {
        $this->sequence($statements, false);
    }

    public function canRead(Expr\Variable $variable): bool
    {
        return isset($this->initialized[spl_object_id($variable)]);
    }

    private function sequence(array $statements, bool $assigned): bool
    {
        foreach ($statements as $stmt) {
            if ($stmt instanceof Stmt\Label) {
                $assigned = false;
            } elseif ($stmt instanceof Stmt\If_) {
                $this->visit($stmt->cond, $assigned);
                $merged = true;
                foreach ([$stmt, ...$stmt->elseifs, $stmt->else] as $branch) {
                    if ($branch instanceof Stmt\ElseIf_) {
                        $this->visit($branch->cond, $assigned);
                    }
                    $body = $branch->stmts ?? [];
                    $out = $this->sequence($body, $assigned);
                    if (!$out && ReturnFlow::canFallThrough($body)) {
                        $merged = false;
                    }
                }
                $assigned = $merged;
            } else {
                $this->visit($stmt, $assigned);
                if ($stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign
                    && $stmt->expr->var instanceof Expr\Variable && $stmt->expr->var->name === $this->name) {
                    $assigned = true;
                }
            }
        }
        return $assigned;
    }

    private function visit(Node $node, bool $assigned): void
    {
        if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
            return;
        }
        if ($node instanceof Expr\Variable && $node->name === $this->name && $assigned) {
            $this->initialized[spl_object_id($node)] = true;
        }
        foreach ($node->getSubNodeNames() as $key) {
            $child = $node->$key;
            // Loops can run zero times. Each case, catch and finally can be
            // entered without completing an earlier block.
            if ($key === 'stmts' && is_array($child)) {
                $this->sequence($child, $assigned);
            } elseif ($child instanceof Node) {
                $this->visit($child, $assigned);
            } elseif (is_array($child)) {
                foreach ($child as $item) {
                    if ($item instanceof Node) {
                        $this->visit($item, $assigned);
                    }
                }
            }
        }
    }
}
