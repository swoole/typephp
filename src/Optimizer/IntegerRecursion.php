<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use TypePhp\Entity\FunctionDef;
use TypePhp\Type;

/**
 * Version pure recursive expressions without changing the public mixed ABI.
 * A failed guard can replay the ordinary body because no speculative path
 * can call user code, mutate a binding, issue a warning or coerce a value.
 */
final class IntegerRecursion
{
    private int $next = 0;
    private bool $recursive = false;
    private array $parameters = [];

    public function __construct(private string $symbol, private string $suffix, private string $indent)
    {
    }

    public function generate(FunctionDef $function, array $statements, string $worker, string $result): string
    {
        if (!$function->returnTypeUndeclared || $function->returnsByRef || !$function->argInfoList
            || $function->returnType !== Type::VAR || $function->method || $function->generator) {
            return '';
        }
        $checks = $inputs = $args = [];
        foreach ($function->argInfoList as $index => $arg) {
            if (!$arg->undeclared || $arg->type !== Type::VAR || $arg->byRef || $arg->variadic) {
                return '';
            }
            $checks[] = $arg->name . '.isInt()';
            $inputs[] = $arg->name . '.toInt()';
            $parameter = 'arg' . $index;
            $this->parameters[$arg->phpName ?: $arg->name] = $parameter;
            $args[] = 'php::Int ' . $parameter;
        }
        $indent = $this->indent;
        $inner = $indent . $indent;
        $body = $this->block($statements, $inner . $indent);
        if ($body === null || !$this->recursive) {
            return '';
        }
        return $indent . 'if (' . implode(' && ', $checks) . ') {' . PHP_EOL
            . $inner . 'auto ' . $worker . ' = [](auto &recur, ' . implode(', ', $args) . ', php::Int &out) -> bool {' . PHP_EOL
            . $body . $inner . '};' . PHP_EOL
            . $inner . 'php::Int ' . $result . ';' . PHP_EOL
            . $inner . 'if (' . $worker . '(' . $worker . ', ' . implode(', ', $inputs) . ', ' . $result . ')) {'
            . ' return ' . $result . '; }' . PHP_EOL . $indent . '}' . PHP_EOL;
    }

    private function block(array $statements, string $indent): ?string
    {
        $code = '';
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Return_ && $statement->expr) {
                $value = $this->operand($statement->expr, $code, $indent);
                return $value === null ? null : $code . $indent . 'out = ' . $value . ';' . PHP_EOL
                    . $indent . 'return true;' . PHP_EOL;
            }
            if (!$statement instanceof Stmt\If_ || $statement->elseifs || !$statement->cond instanceof Expr\BinaryOp) {
                return null;
            }
            $condition = $statement->cond;
            $op = $condition->getOperatorSigil();
            if (!in_array($op, ['<', '<=', '>', '>=', '==', '!='], true)) {
                return null;
            }
            $left = $this->operand($condition->left, $code, $indent);
            $right = $this->operand($condition->right, $code, $indent);
            $then = $this->block($statement->stmts, $indent . $this->indent);
            if ($left === null || $right === null || $then === null) {
                return null;
            }
            $code .= "{$indent}if ({$left} {$op} {$right}) {" . PHP_EOL . $then . $indent . '}' . PHP_EOL;
            if ($statement->else) {
                $else = $this->block($statement->else->stmts, $indent);
                return $else === null ? null : $code . $else;
            }
        }
        return null;
    }

    private function operand(Expr $expr, string &$code, string $indent): ?string
    {
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->parameters[$expr->name] ?? null;
        }
        if ($expr instanceof Node\Scalar\Int_ && $expr->value >= 0 && $expr->value <= 0x7fffffff) {
            return $expr->value . $this->suffix;
        }
        $slot = 'value' . $this->next++;
        if ($expr instanceof Expr\FuncCall && $expr->getAttribute('nativeCall') === $this->symbol
            && count($expr->args) === count($this->parameters)) {
            $values = [];
            foreach ($expr->args as $arg) {
                if (!$arg instanceof Node\Arg || $arg->name || $arg->unpack || $arg->byRef
                    || ($value = $this->operand($arg->value, $code, $indent)) === null) {
                    return null;
                }
                $values[] = $value;
            }
            $this->recursive = true;
            $check = '!recur(recur, ' . implode(', ', $values) . ', ' . $slot . ')';
        } elseif ($expr instanceof Expr\BinaryOp) {
            $operation = match ($expr->getOperatorSigil()) {
                '+' => 'intAddOverflow', '-' => 'intSubOverflow', '*' => 'intMulOverflow',
                default => null,
            };
            $a = $this->operand($expr->left, $code, $indent);
            $b = $this->operand($expr->right, $code, $indent);
            if (!$operation || $a === null || $b === null) {
                return null;
            }
            $check = "php::detail::{$operation}({$a}, {$b}, &{$slot})";
        } else {
            return null;
        }
        $code .= $indent . 'php::Int ' . $slot . ';' . PHP_EOL
            . $indent . 'if (' . $check . ') { return false; }' . PHP_EOL;
        return $slot;
    }
}
