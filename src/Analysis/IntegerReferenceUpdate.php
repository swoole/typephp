<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;

/** A single, side-effect-free integer operand updating a reference parameter. */
final class IntegerReferenceUpdate
{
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
