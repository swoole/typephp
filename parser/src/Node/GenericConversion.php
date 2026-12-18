<?php declare(strict_types=1);

namespace TypePhp\Syntax\Node;

use PhpParser\Node;

final class GenericConversion extends Node\Expr
{
    public GenericType $generic;

    /** @param list<Node\Name|Node\Scalar\Int_|Node\Expr\Array_> $arguments */
    public function __construct(
        public Node\Expr $receiver,
        string $method,
        array $arguments,
        ?Node\Name $result,
        array $attributes,
    ) {
        parent::__construct($attributes);
        $kind = strtolower(substr($method, strlen('toStd')));
        $this->generic = new GenericType(new Node\Identifier($kind), $arguments, $result, $attributes);
    }

    public function getType(): string
    {
        return 'Expr_GenericConversion';
    }

    public function getSubNodeNames(): array
    {
        return ['receiver', 'generic'];
    }
}
