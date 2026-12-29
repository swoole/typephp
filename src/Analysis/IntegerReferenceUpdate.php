<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Entity\FunctionDef;
use TypePhp\Type;

/** A single, side-effect-free integer operand updating a reference parameter. */
final class IntegerReferenceUpdate
{
    /** @return array{bool, int}|null Only a non-escaping array reference and two scalar inputs. */
    public static function detectIndex(Node\Stmt\Function_ $node, FunctionDef $function): ?array
    {
        if ($node->attrGroups || $function->returnType !== Type::VOID || count($function->argInfoList) !== 3
            || count($node->stmts) !== 1 || !$node->stmts[0] instanceof Node\Stmt\Expression
            || !($assign = $node->stmts[0]->expr) instanceof Expr\Assign || !$assign->var instanceof Expr\ArrayDimFetch
            || !(($op = $assign->expr) instanceof Expr\BinaryOp\Plus || $op instanceof Expr\BinaryOp\Minus)
            || !$op->left instanceof Expr\BinaryOp\Coalesce || !($read = $op->left->left) instanceof Expr\ArrayDimFetch
            || !($default = $op->left->right) instanceof Node\Scalar\Int_) {
            return null;
        }
        $inputs = [$assign->var->var, $assign->var->dim, $op->right];
        foreach ($function->argInfoList as $i => $param) {
            if (!$inputs[$i] instanceof Expr\Variable || $inputs[$i]->name !== $param->phpName
                || $param->typeCheck || $param->variadic || $param->typedArray || $param->stdContainer
                || $param->byRef !== ($i === 0) || ($i === 0 && $param->type !== Type::ARRAY_REF)
                || ($i === 1 && !in_array($param->type, [Type::INT, Type::STR], true))
                || ($i === 2 && $param->type !== Type::INT)) {
                return null;
            }
        }
        if (!$read->var instanceof Expr\Variable || $read->var->name !== $inputs[0]->name
            || !$read->dim instanceof Expr\Variable || $read->dim->name !== $inputs[1]->name) {
            return null;
        }
        return [$op instanceof Expr\BinaryOp\Minus, $default->value];
    }

    /** @return array{string, int}|null */
    public static function detect(array $body, Node\Param $param): ?array
    {
        if (count($body) !== 1 || !$body[0] instanceof Node\Stmt\Expression) {
            return null;
        }
        $update = $body[0]->expr;
        if (!$update instanceof Expr\AssignOp || !$update->var instanceof Expr\Variable
            || $update->var->name !== $param->var->name || !$update->expr instanceof Node\Scalar\Int_
            || $update->expr->value < 0 || $update->expr->value > 0x7fffffff) {
            return null;
        }
        $operation = match (true) {
            $update instanceof Expr\AssignOp\Plus => 'intAddOverflow',
            $update instanceof Expr\AssignOp\Minus => 'intSubOverflow',
            $update instanceof Expr\AssignOp\Mul => 'intMulOverflow',
            default => null,
        };
        return $operation ? [$operation, $update->expr->value] : null;
    }
}
