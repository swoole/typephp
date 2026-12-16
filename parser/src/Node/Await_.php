<?php declare(strict_types=1);

namespace TypePhp\Syntax\Node;

use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;

final class Await_ extends Stmt
{
    /** @param non-empty-list<Variable> $vars */
    public function __construct(public array $vars, array $attributes)
    {
        parent::__construct($attributes);
    }

    public function getType(): string
    {
        return 'Stmt_Await';
    }

    public function getSubNodeNames(): array
    {
        return ['vars'];
    }
}
