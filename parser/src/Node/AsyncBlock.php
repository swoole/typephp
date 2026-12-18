<?php declare(strict_types=1);

namespace TypePhp\Syntax\Node;

use PhpParser\Node;

final class AsyncBlock extends Node\Expr
{
    /** @param list<Node\Stmt> $stmts */
    public function __construct(public array $stmts, array $attributes)
    {
        parent::__construct($attributes);
    }

    public function getType(): string
    {
        return 'Expr_AsyncBlock';
    }

    public function getSubNodeNames(): array
    {
        return ['stmts'];
    }
}
