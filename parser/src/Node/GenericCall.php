<?php declare(strict_types=1);

namespace TypePhp\Syntax\Node;

use PhpParser\Error;
use PhpParser\Node;

final class GenericCall extends Node\Expr\CallLike
{
    public function __construct(public GenericType $generic, public array $args, array $attributes)
    {
        parent::__construct($attributes);
        if ($generic->result !== null) {
            throw new Error('std::func describes a callback parameter and cannot be constructed', $attributes);
        }
        if (count($args) > 1 || ($args && (!$args[0] instanceof Node\Arg || $args[0]->name !== null
            || $args[0]->unpack || $args[0]->byRef))) {
            throw new Error('A generic factory accepts at most one positional initializer', $attributes);
        }
    }

    public function getRawArgs(): array
    {
        return $this->args;
    }

    public function getType(): string
    {
        return 'Expr_GenericCall';
    }

    public function getSubNodeNames(): array
    {
        return ['generic', 'args'];
    }
}
