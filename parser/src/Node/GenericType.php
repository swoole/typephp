<?php declare(strict_types=1);

namespace TypePhp\Syntax\Node;

use PhpParser\Error;
use PhpParser\Node;

final class GenericType extends Node\ComplexType
{
    /** @param list<Node\Name|Node\Scalar\Int_|Node\Expr\Array_> $arguments */
    public function __construct(
        public Node\Identifier $name,
        public array $arguments,
        public ?Node\Name $result,
        array $attributes,
    ) {
        parent::__construct($attributes);
        $kind = strtolower($name->name);
        $valid = match ($kind) {
            'func' => $result !== null,
            'vector', 'list' => count($arguments) === 1 && $result === null,
            'array' => count($arguments) === 2 && $arguments[1] instanceof Node\Expr && $result === null,
            'map', 'orderedmap', 'dict' => count($arguments) === 2 && $arguments[1] instanceof Node\Name && $result === null,
            default => false,
        };
        if (!$valid) {
            throw new Error("Invalid type arguments for std::$kind", $attributes);
        }
    }

    public function getType(): string
    {
        return 'GenericType';
    }

    public function getSubNodeNames(): array
    {
        return ['name', 'arguments', 'result'];
    }
}
