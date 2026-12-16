<?php declare(strict_types=1);

namespace TypePhp\Syntax\Node;

use PhpParser\Error;
use PhpParser\Node\Expr;

final class Async_ extends Expr
{
    public Expr\FuncCall|Expr\MethodCall|Expr\StaticCall $call;

    public function __construct(Expr $call, array $attributes)
    {
        parent::__construct($attributes);
        if ((!$call instanceof Expr\FuncCall && !$call instanceof Expr\MethodCall && !$call instanceof Expr\StaticCall)
            || $call->isPartialFunctionApplication()) {
            throw new Error('async expects a function or method call', $attributes);
        }
        $this->call = $call;
    }

    public function getType(): string
    {
        return 'Expr_Async';
    }

    public function getSubNodeNames(): array
    {
        return ['call'];
    }
}
