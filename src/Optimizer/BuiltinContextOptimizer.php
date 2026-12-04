<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Reduce builtin compositions through ordinary, already-supported AST calls. */
trait BuiltinContextOptimizer
{
    private function isContextBuiltinCall(Expr $expr, string $name, int $min, int $max): bool
    {
        if (!$expr instanceof Expr\FuncCall || !$expr->name instanceof Node\Name
            || count($expr->args) < $min || count($expr->args) > $max) {
            return false;
        }
        foreach ($expr->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->name !== null || $arg->unpack) {
                return false;
            }
        }
        $target = $this->resolveStaticFunctionCallTarget($expr->name);
        return $target['definitelyGlobal'] && $target['lower'] === $name
            && $this->isInternalFunction($name)
            && $this->findNativeFunction($target['nativeLookup']) === false;
    }

    protected function genDirnameContext(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $input = $expr;
        $levels = 0;
        $calls = 0;
        while ($this->isContextBuiltinCall($input, 'dirname', 1, 2)) {
            $depth = $input->args[1]->value ?? null;
            if ($depth !== null && (!$depth instanceof Node\Scalar\Int_ || $depth->value < 1)) {
                return $this->dispatchFuncCall($name, $expr, $config);
            }
            // PHPX's existing dirname ABI accepts an int level count. Do not
            // introduce narrowing or overflow when combining constant levels.
            $amount = $depth === null ? 1 : $depth->value;
            if ($amount > 2147483647 - $levels) {
                return $this->dispatchFuncCall($name, $expr, $config);
            }
            $levels += $amount;
            $calls++;
            $input = $input->args[0]->value;
        }
        if ($calls < 2 || !$this->argumentAlreadyHasExactType($input, Type::STR)) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        $rewritten = new Expr\FuncCall(new Node\Name\FullyQualified('dirname'), [
            new Node\Arg($input), new Node\Arg(new Node\Scalar\Int_($levels)),
        ], $expr->getAttributes());
        $code = $this->parseExpr($rewritten);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        return $code;
    }

    protected function genCountContext(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $keys = $expr->args[0]->value ?? null;
        if (count($expr->args) !== 1 || !$keys instanceof Expr
            || !$this->isContextBuiltinCall($keys, 'array_keys', 1, 1)) {
            return $this->genCount($name, $expr, $config);
        }
        $input = $keys->args[0]->value;
        if (!$this->argumentAlreadyHasExactType($input, Type::ARRAY)
            || ($input instanceof Expr\Variable && (
                $this->getRawVarType($input->name) !== Type::ARRAY
                || $this->hasScopeGlobalVar($input->name) || $this->hasStaticVar($input->name)
            ))) {
            return $this->genCount($name, $expr, $config);
        }
        $rewritten = new Expr\FuncCall(new Node\Name\FullyQualified('count'), [new Node\Arg($input)], $expr->getAttributes());
        return $this->parseExpr($rewritten);
    }
}
