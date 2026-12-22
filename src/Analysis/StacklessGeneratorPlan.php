<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use TypePhp\Entity\FunctionDef;
use TypePhp\Type;

/**
 * Accept only structured control flow whose suspension points are complete
 * statements. A resume label must never enter a live C++ scope guard, a call
 * or an expression with partially evaluated operands.
 */
final class StacklessGeneratorPlan
{
    /** @var array<string, true> PHP variable names, including captured arguments. */
    public array $locals = [];
    /** @var array<int, int> Yield node id => continuation number. */
    public array $positions = [];
    /** @var array<int, string> Foreach node id => owned cursor field. */
    public array $cursors = [];

    private array $arrays = [];
    private array $writes = [];
    private array $targets = [];

    public static function analyze(Stmt\Function_ $node, FunctionDef $function, array $superGlobals): ?self
    {
        $plan = new self();
        foreach ($function->argInfoList as $arg) {
            $name = $arg->phpName ?: $arg->name;
            if ($arg->byRef || $arg->variadic || $arg->stdContainer || $arg->callbackSignature
                || $arg->typedArray || !$plan->local($name)
                || !in_array($arg->type, [Type::VAR, Type::INT, Type::FLOAT, Type::BOOL, Type::STR, Type::ARRAY, Type::OBJECT], true)
            ) {
                return null;
            }
            if ($arg->type === Type::ARRAY && !$arg->nullable) {
                $plan->arrays[$name] = true;
            }
        }
        $arguments = $plan->locals;
        if (!$plan->accept($node->stmts) || !$plan->positions
            || array_intersect_key($plan->locals, $superGlobals)
            || array_intersect_key($plan->arrays, $plan->writes + $plan->targets)
            || array_intersect_key($plan->targets, $plan->writes + $arguments)
        ) {
            return null;
        }
        return $plan;
    }

    private function local(string $name): bool
    {
        if (in_array($name, ['this', 'resume', 'trace', 'yieldAt', 'position', 'keyed', 'yielded_key'], true)
            || str_starts_with($name, 'tmp_var_') || str_starts_with($name, 'typephp_')
        ) {
            return false;
        }
        $this->locals[$name] = true;
        return true;
    }

    private function accept(mixed $node): bool
    {
        if (is_array($node)) {
            foreach ($node as $child) {
                if (!$this->accept($child)) {
                    return false;
                }
            }
            return true;
        }
        if (!$node instanceof Node) {
            return true;
        }
        if ($node instanceof Expr\Variable) {
            return is_string($node->name) && $this->local($node->name);
        }
        if ($node instanceof Node\Scalar\Int_ || $node instanceof Node\Scalar\Float_
            || $node instanceof Node\Scalar\String_ || $node instanceof Stmt\Nop
        ) {
            return true;
        }
        if ($node instanceof Expr\ConstFetch) {
            return in_array(strtolower($node->name->toString()), ['true', 'false', 'null'], true);
        }
        if ($node instanceof Stmt\Expression && $node->expr instanceof Expr\Yield_) {
            $yield = $node->expr;
            $this->positions[spl_object_id($yield)] = count($this->positions) + 1;
            return $this->accept($yield->key) && $this->accept($yield->value);
        }
        if ($node instanceof Stmt\Break_ || $node instanceof Stmt\Continue_) {
            return $node->num === null;
        }
        if ($node instanceof Stmt\Foreach_) {
            // Other iterables may invoke arbitrary code on rewind or advance.
            if ($node->byRef || !$node->expr instanceof Expr\Variable || !is_string($node->expr->name)
                || !isset($this->arrays[$node->expr->name])
            ) {
                return false;
            }
            foreach ([$node->keyVar, $node->valueVar] as $target) {
                if ($target === null) {
                    continue;
                }
                if (!$target instanceof Expr\Variable || !is_string($target->name) || isset($this->targets[$target->name])) {
                    return false;
                }
                $this->targets[$target->name] = true;
            }
            $this->cursors[spl_object_id($node)] = 'typephp_cursor_' . count($this->cursors);
        } elseif ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp
            || $node instanceof Expr\PreInc || $node instanceof Expr\PostInc
            || $node instanceof Expr\PreDec || $node instanceof Expr\PostDec
        ) {
            if (!$node->var instanceof Expr\Variable || !is_string($node->var->name)) {
                return false;
            }
            $this->writes[$node->var->name] = true;
        } elseif (!($node instanceof Stmt\Expression || $node instanceof Stmt\Return_
            || $node instanceof Stmt\If_ || $node instanceof Stmt\ElseIf_ || $node instanceof Stmt\Else_
            || $node instanceof Stmt\For_ || $node instanceof Stmt\While_ || $node instanceof Stmt\Do_
            || $node instanceof Expr\BinaryOp || $node instanceof Expr\BooleanNot
            || $node instanceof Expr\UnaryMinus || $node instanceof Expr\UnaryPlus
            || $node instanceof Expr\Ternary || $node instanceof Expr\Cast\Int_
            || $node instanceof Expr\Cast\Bool_ || $node instanceof Expr\Cast\Double
        )) {
            return false;
        }
        foreach ($node->getSubNodeNames() as $field) {
            if (!$this->accept($node->{$field})) {
                return false;
            }
        }
        return true;
    }
}
