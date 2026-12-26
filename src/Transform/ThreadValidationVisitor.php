<?php

namespace TypePhp\Transform;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeVisitorAbstract;

/** Validate the original operands, before optimizers can fold or elide a call. */
final class ThreadValidationVisitor extends NodeVisitorAbstract
{
    public ?Node $firstUse = null;
    private \Closure $error;

    public function __construct(\Closure $error)
    {
        $this->error = $error;
    }

    public static function isFactory(Expr\StaticCall $call): bool
    {
        return $call->class instanceof Node\Name && !$call->class instanceof Node\Name\Relative
            && strcasecmp($call->class->toString(), 'std') === 0
            && $call->name instanceof Node\Identifier && strcasecmp($call->name->name, 'thread') === 0;
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Node\Name && $this->firstUse === null) {
            $resolved = $node->getAttribute('resolvedName') ?? $node;
            $name = strtolower($resolved->toString());
            if ($name === 'std\\thread' || str_starts_with($name, 'std\\thread\\')) {
                $this->firstUse = $node;
            }
        }
        if (!$node instanceof Expr\StaticCall || !self::isFactory($node)) {
            return null;
        }
        if ($this->firstUse === null) {
            $this->firstUse = $node;
        }
        $first = $node->args[0] ?? null;
        if ($node->isPartialFunctionApplication() || !$first instanceof Node\Arg || $first->unpack
            || !($first->value instanceof Expr\Closure || $first->value instanceof Expr\ArrowFunction)) {
            ($this->error)($node, 'std::thread() requires a literal closure or arrow function as its first argument');
            return null;
        }
        $entry = $first->value;
        if ($entry->byRef) {
            ($this->error)($entry, 'Thread entries cannot return by reference');
        }
        foreach ($entry->params as $param) {
            if ($param->byRef) {
                ($this->error)($param, 'Thread parameters cannot be passed by reference');
            }
        }
        if ($entry instanceof Expr\Closure) {
            foreach ($entry->uses as $use) {
                if ($use->byRef) {
                    ($this->error)($use, 'Thread entries cannot capture $' . $use->var->name . ' by reference');
                }
                if ($use->var->name === 'this') {
                    ($this->error)($use, 'Thread entries capture $this implicitly');
                }
            }
        }
        foreach ($node->args as $arg) {
            if ($arg->name !== null) {
                ($this->error)($arg, 'std::thread() accepts positional arguments only');
            }
            $value = $arg->value;
            if ($arg->byRef || ($value instanceof Expr\StaticCall && $value->class instanceof Node\Name
                && strcasecmp($value->class->toString(), 'std') === 0 && $value->name instanceof Node\Identifier
                && strcasecmp($value->name->name, 'ref') === 0)) {
                ($this->error)($arg, 'Thread arguments cannot be passed by reference');
            }
        }
        self::instanceUse($entry, $this->error);
        return null;
    }

    /** Follow lexical dependencies through nested closures, never through another class. */
    public static function instanceUse(Node $node, \Closure $error, bool $blocked = false): ?Node
    {
        if ($node instanceof Node\Stmt\ClassLike || $node instanceof Node\Stmt\Function_) {
            return null;
        }
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            $blocked = $blocked || $node->static;
        }
        if ($node instanceof Expr\Variable && $node->name === 'this') {
            if ($blocked) {
                $error($node, 'A static closure cannot capture $this in a thread entry');
            }
            return $node;
        }
        $instance = null;
        foreach ($node->getSubNodeNames() as $field) {
            $value = $node->{$field};
            foreach (is_array($value) ? $value : [$value] as $child) {
                if ($child instanceof Node) {
                    $use = self::instanceUse($child, $error, $blocked);
                    if ($instance === null) {
                        $instance = $use;
                    }
                }
            }
        }
        return $instance;
    }
}
