<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** Prove that the input of a particular Native container pipeline has no null slots. */
final class NativeContainerSlotAnalyzer
{
    /** Missing means unknown, zero means initialized, positive counts uncovered slots. */
    private array $remaining = [];
    private array $written = [];
    private array $reads = [];
    private bool $unsafe = false;
    private array $objectUses = [];
    private array $invalidBindings = [];

    public function __construct(private array $factories)
    {
    }

    public function analyze(array $stmts, array $defined = []): array
    {
        $proven = [];
        foreach ($stmts as $stmt) {
            // A read in the RHS of the last slot assignment still sees the
            // old contents. Only use facts valid on entry and on exit.
            $this->objectUses = [];
            $this->scanBindings($stmt, $defined);
            $before = $this->remaining;
            $this->reads = [];
            $root = $stmt instanceof Stmt\Expression ? $stmt->expr : null;
            $this->inspect($stmt, $root);
            if ($this->unsafe) {
                // A jump can bypass an initializer, even one visited earlier.
                return [];
            }
            // A loop can execute its reads again after any write in its body.
            // Validate the entire statement before marking any of its reads.
            foreach ($this->reads as $name => $calls) {
                if (($before[$name] ?? null) === 0 && ($this->remaining[$name] ?? null) === 0) {
                    foreach ($calls as $call) {
                        $proven[spl_object_id($call->var)] = true;
                    }
                }
            }
        }
        return $proven;
    }

    /**
     * Record facts at the exact use, not just by variable name. Each child
     * statement list inherits the incoming bindings but cannot publish its
     * definitions to a sibling branch, handler or the following statement.
     * An uncertain write invalidates the whole enclosing statement, including
     * earlier reads that a loop could execute again on its next iteration.
     *
     * @param array<string, true> $defined
     */
    private function scanBindings(
        Node $node,
        array &$defined,
        ?Node $parent = null,
        ?Node $owner = null,
    ): void
    {
        if ($node instanceof Stmt\Expression && $node->expr instanceof Expr\Assign
            && $node->expr->var instanceof Expr\Variable && is_string($node->expr->var->name)) {
            $value = $node->expr->expr;
            if ($value instanceof Expr\New_ || $value instanceof Expr\Clone_) {
                // Constructor arguments and clone operands see the previous binding.
                $this->scanBindings($value, $defined);
                $defined[$node->expr->var->name] = true;
                return;
            }
            // A top-level copy saves the current pointer. A later assignment
            // to its source doesn't rebind the copy, or an already stored slot.
            if ($parent === null && $value instanceof Expr\Variable && is_string($value->name)
                && isset($defined[$value->name]) && !isset($this->invalidBindings[$value->name])) {
                $defined[$node->expr->var->name] = true;
                return;
            }
        }
        if ($node instanceof Expr\Variable && is_string($node->name)) {
            $name = $node->name;
            // A field write preserves its owner. Storage arguments copy the
            // pointer and cannot rebind the local variable.
            if (($parent instanceof Expr\PropertyFetch && $parent->var === $node)
                || ($parent instanceof Expr\Assign && $parent->expr === $node)
                || ($parent instanceof Node\ArrayItem && $owner instanceof Expr\Array_ && !$parent->byRef && !$parent->unpack)
                || $parent instanceof Expr\Clone_
                || ($parent instanceof Node\Arg && !$parent->byRef && !$parent->unpack && $this->isStorageCall($owner))) {
                if (isset($defined[$name])) {
                    $this->objectUses[spl_object_id($node)] = true;
                }
            } else {
                // Includes assignments of unknown values, references, unset,
                // captures and calls whose arguments might be passed by reference.
                $this->invalidBindings[$name] = true;
            }
            return;
        }
        foreach ($node->getSubNodeNames() as $field) {
            $child = $node->$field;
            $local = $defined;
            foreach (is_array($child) ? $child : [$child] as $part) {
                if ($part instanceof Node) {
                    $this->scanBindings($part, $local, $node, $parent);
                }
            }
        }
    }

    private function isStorageCall(?Node $node): bool
    {
        return $node instanceof Expr\MethodCall && $node->var instanceof Expr\Variable
            && is_string($node->var->name) && isset($this->remaining[$node->var->name])
            && $node->name instanceof Node\Identifier
            && in_array($node->name->toLowerString(), ['push', 'insert', 'fill'], true);
    }

    private function nonNull(?Expr $value): bool
    {
        return $value instanceof Expr\New_ || $value instanceof Expr\Clone_
            || ($value instanceof Expr\Variable && is_string($value->name)
                && isset($this->objectUses[spl_object_id($value)]) && !isset($this->invalidBindings[$value->name]));
    }

    private function start(string $name, Expr\StaticCall $factory): void
    {
        $source = $factory->args[0]->value ?? null;
        $size = $this->factories[$name]['size'];
        if ($source instanceof Expr\Array_) {
            // Shape and element types are checked by the ordinary factory lowering.
            foreach ($source->items as $item) {
                if (!$item || !$this->nonNull($item->value)) {
                    return;
                }
            }
            $size = 0;
        } elseif ($source instanceof Node\Scalar\Int_) {
            $size = $source->value;
            $this->factories[$name]['size'] = $size;
        } elseif ($source !== null) {
            return;
        }
        $this->remaining[$name] = $size;
    }

    private function inspect(Node $node, ?Expr $root, bool $nested = false): void
    {
        if ($node instanceof Stmt\Goto_ || $node instanceof Stmt\Label
            || $node instanceof Expr\Eval_ || $node instanceof Expr\Include_
            || ($node instanceof Expr\Variable && !is_string($node->name))
            || ($node instanceof Expr\FuncCall && (!$node->name instanceof Node\Name
                || in_array(strtolower($node->name->getLast()), ['compact', 'get_defined_vars', 'extract'], true)))) {
            $this->unsafe = true;
            return;
        }
        $skip = null;
        if ($node instanceof Expr\Variable) {
            // Any other occurrence can expose storage, including a use before
            // the declaration, a closure capture or a by-reference argument.
            unset($this->factories[$node->name], $this->remaining[$node->name]);
            return;
        }
        if (!$nested && $node === $root && $node instanceof Expr\Assign && $node->var instanceof Expr\Variable
            && is_string($node->var->name) && ($this->factories[$node->var->name]['assignment'] ?? null) === $node) {
            $this->start($node->var->name, $node->expr);
            $skip = $node->var;
        } elseif (!$nested && $node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier
            && $node->var instanceof Expr\Variable && is_string($node->var->name)
            && isset($this->remaining[$node->var->name])) {
            $name = $node->var->name;
            $method = $node->name->toLowerString();
            if (in_array($method, ['filter', 'map', 'slice', 'keys', 'values'], true)) {
                $this->reads[$name][] = $node;
                $skip = $node->var;
            } elseif (in_array($method, ['count', 'isempty', 'capacity', 'reserve', 'first', 'last', 'contains',
                'indexof', 'keyexists', 'getordefault'], true)) {
                $skip = $node->var;
            } elseif (in_array($method, ['push', 'insert', 'fill'], true)
                && $this->nonNull($node->args[$method === 'insert' ? 1 : 0]->value ?? null)) {
                if ($node === $root && $method === 'fill') {
                    $this->remaining[$name] = 0;
                }
                $skip = $node->var;
            }
        } elseif (!$nested && $node instanceof Expr\Assign && $node->var instanceof Expr\ArrayDimFetch
            && $node->var->var instanceof Expr\Variable && is_string($node->var->var->name)
            && isset($this->remaining[$node->var->var->name]) && $this->nonNull($node->expr)) {
            $name = $node->var->var->name;
            $index = $node->var->dim;
            if ($node === $root && $this->remaining[$name] > 0 && $index instanceof Node\Scalar\Int_
                && $index->value >= 0 && $index->value < $this->factories[$name]['size']
                && !isset($this->written[$name][$index->value])) {
                $this->written[$name][$index->value] = true;
                --$this->remaining[$name];
            }
            if ($index !== null) {
                $this->inspect($index, $root);
            }
            $skip = $node->var;
        }

        $nested = $nested || $node instanceof Node\FunctionLike;
        foreach ($node->getSubNodeNames() as $field) {
            $child = $node->$field;
            foreach (is_array($child) ? $child : [$child] as $part) {
                if ($part instanceof Node && $part !== $skip) {
                    $this->inspect($part, $root, $nested);
                }
            }
        }
    }
}
