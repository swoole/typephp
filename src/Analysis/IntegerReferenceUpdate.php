<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Entity\FunctionDef;
use TypePhp\Type;

/** A single, side-effect-free integer operand updating a reference parameter. */
final class IntegerReferenceUpdate
{
    /** @return array{bool, int, ?int, ?int}|null Subtract, fallback, literal delta and literal index. */
    public static function detectIndex(Node\Stmt\Function_ $node, FunctionDef $function): ?array
    {
        $args = $function->argInfoList;
        if ($node->attrGroups || $function->returnType !== Type::VOID || count($node->stmts) !== 1
            || !in_array(count($args), [2, 3], true) || $args[0]->type !== Type::ARRAY_REF
            || !in_array($args[1]->type, [Type::INT, Type::STR], true)
            || (isset($args[2]) && $args[2]->type !== Type::INT)) {
            return null;
        }
        foreach ($args as $i => $param) {
            if ($param->typeCheck || $param->variadic || $param->typedArray || $param->stdContainer
                || $param->byRef !== ($i === 0) || $node->params[$i]->attrGroups) {
                return null;
            }
        }
        $stmt = $node->stmts[0];
        $array = $args[0]->phpName;
        $key = $args[1]->phpName;
        if ($stmt instanceof Node\Stmt\If_ && count($args) === 2 && !$stmt->elseifs && $stmt->else
            && count($stmt->stmts) === 1 && count($stmt->else->stmts) === 1) {
            $negated = $stmt->cond instanceof Expr\BooleanNot;
            $test = $negated ? $stmt->cond->expr : $stmt->cond;
            $missing = $negated ? $stmt->stmts[0] : $stmt->else->stmts[0];
            $present = $negated ? $stmt->else->stmts[0] : $stmt->stmts[0];
            if (!$test instanceof Expr\Isset_ || count($test->vars) !== 1
                || !self::matchesIndex($test->vars[0], $array, $key)
                || !$missing instanceof Node\Stmt\Expression || !$missing->expr instanceof Expr\Assign
                || !self::matchesIndex($missing->expr->var, $array, $key)
                || !($initial = $missing->expr->expr) instanceof Node\Scalar\Int_
                || !$present instanceof Node\Stmt\Expression || !$present->expr instanceof Expr\AssignOp\Plus
                || !self::matchesIndex($present->expr->var, $array, $key)
                || !($delta = $present->expr->expr) instanceof Node\Scalar\Int_
                || $initial->value < 0 || $delta->value < 0) {
                return null;
            }
            // Both literals are non-negative, so their difference fits in an integer.
            return [false, $initial->value - $delta->value, $delta->value, null];
        }
        if (!$stmt instanceof Node\Stmt\Expression || !$stmt->expr instanceof Expr\Assign
            || !(($op = $stmt->expr->expr) instanceof Expr\BinaryOp\Plus || $op instanceof Expr\BinaryOp\Minus)
            || !$op->left instanceof Expr\BinaryOp\Coalesce || !$op->left->right instanceof Node\Scalar\Int_) {
            return null;
        }
        $write = $stmt->expr->var;
        $read = $op->left->left;
        if (count($args) === 2 && $args[1]->type === Type::INT && $write instanceof Expr\ArrayDimFetch
            && $write->dim instanceof Node\Scalar\Int_ && $op->right instanceof Expr\Variable && $op->right->name === $key
            && self::matchesIndex($write, $array, $write->dim->value)
            && self::matchesIndex($read, $array, $write->dim->value)) {
            return [$op instanceof Expr\BinaryOp\Minus, $op->left->right->value, null, $write->dim->value];
        }
        if (!self::matchesIndex($write, $array, $key) || !self::matchesIndex($read, $array, $key)) {
            return null;
        }
        if (count($args) === 2) {
            return $op->right instanceof Node\Scalar\Int_
                ? [$op instanceof Expr\BinaryOp\Minus, $op->left->right->value, $op->right->value, null] : null;
        }
        return $op->right instanceof Expr\Variable && $op->right->name === $args[2]->phpName
            ? [$op instanceof Expr\BinaryOp\Minus, $op->left->right->value, null, null] : null;
    }

    /** Only existing integer slots use the transfer. Default values are evaluated on the ordinary path. */
    public static function exchangesKeys(array $body, string $array, string $first, string $second): bool
    {
        if (count($body) !== 3) {
            return false;
        }
        foreach ($body as $stmt) {
            if (!$stmt instanceof Node\Stmt\Expression || !$stmt->expr instanceof Expr\Assign) {
                return false;
            }
        }
        $save = $body[0]->expr;
        $move = $body[1]->expr;
        $restore = $body[2]->expr;
        if (!$save->var instanceof Expr\Variable || !is_string($save->var->name)
            || in_array($save->var->name, [$array, $first, $second, 'this'], true)
            || !$restore->expr instanceof Expr\Variable || $restore->expr->name !== $save->var->name) {
            return false;
        }
        $left = $save->expr;
        $right = $move->expr;
        return self::matchesIndex($move->var, $array, $first) && self::matchesIndex($restore->var, $array, $second)
            && self::matchesIndex($left instanceof Expr\BinaryOp\Coalesce ? $left->left : $left, $array, $first)
            && self::matchesIndex($right instanceof Expr\BinaryOp\Coalesce ? $right->left : $right, $array, $second);
    }

    private static function matchesIndex(Expr $expr, string $array, string|int $key): bool
    {
        return $expr instanceof Expr\ArrayDimFetch && $expr->var instanceof Expr\Variable
            && $expr->var->name === $array && (is_int($key)
                ? $expr->dim instanceof Node\Scalar\Int_ && $expr->dim->value === $key
                : $expr->dim instanceof Expr\Variable && $expr->dim->name === $key);
    }

    /** @return array{string, int}|null */
    public static function detect(array $body, Node\Param $param): ?array
    {
        $operation = self::operation($body, $param);
        return $operation ? [$operation, $body[0]->expr->expr->value] : null;
    }

    public static function operation(array $body, Node\Param $param, ?Node\Param $operand = null): ?string
    {
        if (count($body) !== 1 || !$body[0] instanceof Node\Stmt\Expression) {
            return null;
        }
        $update = $body[0]->expr;
        if (!$update instanceof Expr\AssignOp || !$update->var instanceof Expr\Variable
            || $update->var->name !== $param->var->name) {
            return null;
        }
        if ($operand) {
            if (!$update->expr instanceof Expr\Variable || $update->expr->name !== $operand->var->name) {
                return null;
            }
        } elseif (!$update->expr instanceof Node\Scalar\Int_ || $update->expr->value < 0 || $update->expr->value > 0x7fffffff) {
            return null;
        }
        return match (true) {
            $update instanceof Expr\AssignOp\Plus => 'intAddOverflow',
            $update instanceof Expr\AssignOp\Minus => 'intSubOverflow',
            $update instanceof Expr\AssignOp\Mul => 'intMulOverflow',
            default => null,
        };
    }
}
