<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use TypePhp\Syntax\GenericLowering;

/** Choose storage once per local, including assignments and escapes on other paths. */
final class LocalStdContainerAnalyzer
{
    public const DIRECT = 'direct';
    public const LAZY = 'lazy';

    private const OBSERVERS = ['compact', 'get_defined_vars', 'extract', 'get_resources', 'get_resource_id'];

    // Only methods which lower through the receiver reference and do not
    // publish the receiver. Arguments are inspected independently.
    private const METHODS = [
        'count', 'isempty', 'jsonencode', 'clear', 'capacity', 'reserve', 'resize', 'fill',
        'push', 'pop', 'insert', 'remove', 'swapremove', 'reverse',
        'sum', 'min', 'max', 'unique', 'column', 'merge', 'appendall', 'removeif', 'transform',
        'keyexists', 'contains', 'indexof', 'first', 'last', 'getordefault',
    ];

    /** @var array<string, list<Expr\StaticCall>> */
    private array $factories = [];
    /** @var array<string, true> */
    private array $excluded = [];
    /** @var array<string, list<array{Node, string|int}>> Parent and field name or positional argument index. */
    private array $conditionalUses = [];
    private bool $observable = false;

    public function __construct(array $statements, callable $isBuiltin, array $imports)
    {
        foreach ($imports as $function) {
            if (in_array(strtolower(ltrim($function, '\\')), self::OBSERVERS, true)) {
                return;
            }
        }
        foreach ($statements as $stmt) {
            $this->inspect($stmt, $isBuiltin);
            if ($this->observable) {
                return;
            }
        }
    }

    /** Null retains the ordinary eager Box. Resolve signatures only for actual candidates. */
    public function storageFor(string $name, Expr\StaticCall $factory, callable $isArray, callable $needsOwner): ?string
    {
        if ($this->observable || isset($this->excluded[$name]) || !isset($this->factories[$name])
            || !in_array($factory, $this->factories[$name], true)) {
            return null;
        }
        foreach ($this->factories[$name] as $call) {
            $source = $call->args[0]->value ?? null;
            if ($source === null || $source instanceof Expr\Array_
                || ($call->name->toLowerString() === 'vector' && $source instanceof Node\Scalar\Int_ && $source->value >= 0)) {
                continue;
            }
            // A Box, a dynamic value or a source with unknown storage needs
            // the ordinary validated constructor, even on a later branch.
            if (!$source instanceof Expr\Variable || !is_string($source->name) || !$isArray($source->name)) {
                return null;
            }
        }
        foreach ($this->conditionalUses[$name] ?? [] as [$use, $position]) {
            if (!$needsOwner($use, $position)) {
                return null;
            }
        }
        return isset($this->conditionalUses[$name]) ? self::LAZY : self::DIRECT;
    }

    private function inspect(Node $node, callable $isBuiltin, bool $conditional = false): void
    {
        if ($node instanceof Node\FunctionLike || $node instanceof Stmt\Goto_ || $node instanceof Stmt\Label
            || $node instanceof Expr\Eval_ || $node instanceof Expr\Include_
            || $node instanceof Expr\Yield_ || $node instanceof Expr\YieldFrom
            || ($node instanceof Expr\Variable && !is_string($node->name))) {
            $this->observable = true;
            return;
        }
        if ($node instanceof Stmt\Expression && $node->expr instanceof Expr\Assign
            && $node->expr->var instanceof Expr\Variable && is_string($name = $node->expr->var->name)
            && ($call = $node->expr->expr) instanceof Expr\StaticCall
            && $call->hasAttribute(GenericLowering::FACTORY) && $call->name instanceof Node\Identifier
            && in_array($call->name->toLowerString(), ['array', 'vector', 'map', 'orderedmap'], true)) {
            $this->inspect($call, $isBuiltin, $conditional);
            $this->factories[$name][] = $call;
            return;
        }
        if ($node instanceof Expr\Variable) {
            $this->excluded[$node->name] = true;
            return;
        }
        if ($node instanceof Expr\FuncCall) {
            if (!$node->name instanceof Node\Name || in_array(strtolower($node->name->getLast()), self::OBSERVERS, true)) {
                $this->observable = true;
                return;
            }
            $arg = $node->args[0] ?? null;
            if ($arg instanceof Node\Arg && !$arg->byRef && $arg->value instanceof Expr\Variable
                && is_string($arg->value->name) && isset($this->factories[$arg->value->name]) && $isBuiltin($node, 'count', 1, 1)) {
                return;
            }
        }
        foreach ($node->getSubNodeNames() as $field) {
            $value = $node->$field;
            // Statements under a branch or loop may never publish the local.
            $guarded = $conditional || ($field === 'stmts' && ($node instanceof Stmt\If_
                || $node instanceof Stmt\ElseIf_ || $node instanceof Stmt\Else_ || $node instanceof Stmt\Case_
                || $node instanceof Stmt\For_ || $node instanceof Stmt\Foreach_ || $node instanceof Stmt\While_
                || $node instanceof Stmt\Catch_));
            foreach (is_array($value) ? $value : [$value] as $index => $child) {
                if (!$child instanceof Node) {
                    continue;
                }
                if ($child instanceof Expr\Variable && is_string($child->name) && isset($this->factories[$child->name])) {
                    if ($this->usesStorage($node, $field)) {
                        continue;
                    }
                    if ($guarded) {
                        $this->conditionalUses[$child->name][] = [$node, $field];
                        continue;
                    }
                }
                if ($node instanceof Expr\CallLike && $child instanceof Node\Arg
                    && !$child->byRef && !$child->unpack && $child->name === null
                    && $child->value instanceof Expr\Variable && is_string($name = $child->value->name)
                    && isset($this->factories[$name])) {
                    // Only known Std receivers borrow the source. A user
                    // method with the same name can retain its argument.
                    if ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier
                        && in_array($node->name->toLowerString(), ['appendall', 'merge'], true)
                        && $node->var instanceof Expr\Variable && is_string($receiver = $node->var->name)
                        && isset($this->factories[$receiver]) && !isset($this->excluded[$receiver])) {
                        continue;
                    }
                    if ($guarded) {
                        $this->conditionalUses[$name][] = [$node, $index];
                        continue;
                    }
                }
                $this->inspect($child, $isBuiltin, $guarded);
                if ($this->observable) {
                    return;
                }
            }
        }
    }

    private function usesStorage(Node $parent, string $field): bool
    {
        return ($parent instanceof Expr\ArrayDimFetch && $field === 'var')
            || ($parent instanceof Stmt\Foreach_ && $field === 'expr' && !$parent->byRef)
            || $parent instanceof Stmt\Unset_ || $parent instanceof Expr\Isset_ || $parent instanceof Expr\Empty_
            || ($parent instanceof Expr\MethodCall && $field === 'var' && $parent->name instanceof Node\Identifier
                && !$parent->isFirstClassCallable() && in_array($parent->name->toLowerString(), self::METHODS, true));
    }
}
