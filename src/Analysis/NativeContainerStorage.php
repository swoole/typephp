<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use TypePhp\Syntax\GenericLowering;

/** Storage can be shared only when every use of the local is accounted for. */
final class NativeContainerStorage
{
    /** @var array<string, Expr\StaticCall> */
    private array $factories = [];
    /** @var array<string, true> */
    private array $excluded = [];
    private ?Stmt\Return_ $lastReturn = null;
    private bool $canForward = true;
    private bool $structured = true;

    /** @param list<Stmt> $statements */
    public function __construct(array $statements, callable $isBuiltin)
    {
        $last = $statements[array_key_last($statements)] ?? null;
        if ($last instanceof Stmt\Return_ && $last->expr instanceof Expr\Variable) {
            $this->lastReturn = $last;
        }
        foreach ($statements as $statement) {
            $this->scan($statement, $isBuiltin);
        }
    }

    public function canReuseVector(string $name, Expr\StaticCall $factory): bool
    {
        return $this->isPrivateLocal($name, $factory) && $this->lastReturn?->expr->name !== $name;
    }

    public function canForwardArray(string $name, Expr\StaticCall $factory): bool
    {
        return $this->canForward && $this->lastReturn?->expr->name === $name && $this->isPrivateLocal($name, $factory);
    }

    private function isPrivateLocal(string $name, Expr\StaticCall $factory): bool
    {
        return $this->structured && !isset($this->excluded[$name]) && ($this->factories[$name] ?? null) === $factory;
    }

    private function scan(Node $node, callable $isBuiltin, ?Node $parent = null): void
    {
        if (!$this->structured) {
            return;
        }
        if ($node instanceof Stmt\Goto_ || $node instanceof Stmt\Label || $node instanceof Expr\Yield_
            || $node instanceof Expr\YieldFrom || $node instanceof Expr\ArrowFunction || $node instanceof Expr\Closure) {
            $this->structured = false;
            return;
        }
        if ($node instanceof Stmt\Return_) {
            if ($node === $this->lastReturn) {
                return;
            }
            $this->canForward = false;
        }
        if ($node instanceof Stmt\TryCatch) {
            // A handler may replace the result or still need the original local.
            $this->canForward = false;
        }
        if ($node instanceof Stmt\Expression && $node->expr instanceof Expr\Assign
            && $node->expr->var instanceof Expr\Variable && is_string($name = $node->expr->var->name)
            && $node->expr->expr instanceof Expr\StaticCall && $node->expr->expr->hasAttribute(GenericLowering::FACTORY)) {
            if (isset($this->factories[$name])) {
                $this->excluded[$name] = true;
            }
            $this->factories[$name] = $node->expr->expr;
            $this->scan($node->expr->expr, $isBuiltin, $node->expr);
            return;
        }
        // A resolved builtin count reads only size. A user-defined count
        // can take the container by reference and observe its capacity.
        if ($node instanceof Expr\FuncCall && ($node->args[0] ?? null) instanceof Node\Arg
            && $node->args[0]->value instanceof Expr\Variable && !$node->args[0]->byRef
            && $isBuiltin($node, 'count', 1, 1)) {
            return;
        }
        if ($node instanceof Expr\Variable && is_string($name = $node->name)) {
            // Whole-container arguments, aliases, capacity(), iteration and
            // unset must retain ordinary allocation and lifetime semantics.
            if (isset($this->factories[$name]) && (
                ($parent instanceof Expr\ArrayDimFetch && $parent->var === $node)
                || $parent instanceof Expr\Isset_ || $parent instanceof Expr\Empty_
                || ($parent instanceof Expr\MethodCall && $parent->var === $node
                    && $parent->name instanceof Node\Identifier && !$parent->isFirstClassCallable()
                    && in_array($parent->name->toLowerString(), ['push', 'clear', 'count', 'isempty'], true))
            )) {
                return;
            }
            $this->excluded[$name] = true;
            return;
        }
        foreach ($node->getSubNodeNames() as $field) {
            $child = $node->$field;
            foreach (is_array($child) ? $child : [$child] as $part) {
                if ($part instanceof Node) {
                    $this->scan($part, $isBuiltin, $node);
                }
            }
        }
    }
}
