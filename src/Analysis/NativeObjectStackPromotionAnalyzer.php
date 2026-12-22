<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Analysis;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;

/**
 * Finds Native Object allocations whose address cannot leave the current
 * function. This is deliberately an allocation-site analysis: proving that a
 * PHP variable is stable is insufficient when an alias of the same pointer can
 * escape.
 *
 * A repeated allocation needs a stronger proof: all uses must follow the
 * assignment in its own statement list (or a nested statement). The slot can
 * then die on every exit from that block, including continue and throw.
 */
final class NativeObjectStackPromotionAnalyzer
{
    /** @var Closure(Expr\New_): ?string */
    private Closure $resolveClass;

    /** @var Closure(string): bool */
    private Closure $classIsEligible;

    /** @var Closure(string, string): bool */
    private Closure $methodPreservesReceiver;

    /**
     * @var array<string, array{
     *     assignment: Expr\Assign,
     *     allocation: Expr\New_|Expr\Clone_,
     *     class: string,
     *     repeated: bool
     * }>
     */
    private array $candidates = [];

    /** @var array<string, true> */
    private array $invalid = [];

    /** @var array<string, bool> Absent until used. One unproven use invalidates the whole local. */
    private array $receiverProofs = [];

    /** @var array<int, string> Direct new-expression receiver => exact class. */
    private array $temporaries = [];

    /** @var array<string, array{owner: string, assignment: Expr\Assign}> */
    private array $aliases = [];

    private ?Closure $argumentIsSafe;
    private ?Closure $scalarProperty;
    private bool $hasNonStructuredControlFlow = false;

    public function __construct(
        callable $resolveClass,
        callable $classIsEligible,
        callable $methodPreservesReceiver,
        ?callable $argumentIsSafe = null,
        ?callable $scalarProperty = null,
        private bool $returnsByRef = true,
        private ?Closure $canCopyScalar = null,
        private ?Closure $repeatedUseIsSafe = null,
    ) {
        $this->argumentIsSafe = $argumentIsSafe ? Closure::fromCallable($argumentIsSafe) : null;
        $this->scalarProperty = $scalarProperty ? Closure::fromCallable($scalarProperty) : null;
        $this->resolveClass = Closure::fromCallable($resolveClass);
        $this->classIsEligible = Closure::fromCallable($classIsEligible);
        $this->methodPreservesReceiver = Closure::fromCallable($methodPreservesReceiver);
    }

    /**
     * @param list<Stmt> $statements
     * @return array<string, array{assignment: Expr\Assign, allocation: Expr\New_|Expr\Clone_, class: string, repeated: bool}>
     */
    public function analyze(array $statements): array
    {
        $this->temporaries = [];
        $this->aliases = [];
        $this->candidates = [];
        $this->invalid = [];
        $this->receiverProofs = [];
        $this->hasNonStructuredControlFlow = false;

        $this->collectCandidates($statements);
        if ($this->hasNonStructuredControlFlow) {
            $this->temporaries = [];
            return [];
        }
        if (!$this->candidates) {
            return [];
        }

        foreach ($this->aliases as $name => $alias) {
            if (isset($this->candidates[$name])) {
                $this->invalid[$alias['owner']] = true;
                unset($this->aliases[$name]);
            }
        }
        $this->scanUses($statements);
        foreach ($this->aliases as $name => $alias) {
            if (empty($this->receiverProofs[$name])) {
                $this->invalid[$alias['owner']] = true;
            }
        }
        foreach ($this->candidates as $name => $candidate) {
            // Keep side-effect-only allocations on their existing lifecycle
            // path. In particular, they can drive collection and finalization.
            if (isset($this->invalid[$name])
                || ($candidate['repeated'] && empty($this->receiverProofs[$name]))
            ) {
                unset($this->candidates[$name]);
            }
        }
        return $this->candidates;
    }

    /** @return array<int, string> */
    public function temporaryReceivers(): array
    {
        return $this->temporaries;
    }

    /** @return list<string> */
    public function aliasesOf(string $owner): array
    {
        return array_keys(array_filter($this->aliases, static fn (array $alias): bool => $alias['owner'] === $owner));
    }

    /**
     * Only direct field reads in value expressions can borrow an argument.
     * Resolve the actual field types at the call site, after all declarations
     * are available. Any other use of the pointer invalidates this summary.
     *
     * @return list<string>|null
     */
    public static function borrowedFields(array $body, string $name): ?array
    {
        $fields = [];
        if (!self::scanBorrowedFields($body, $name, $fields)) {
            return null;
        }
        return array_keys($fields);
    }

    private static function scanBorrowedFields(mixed $value, string $name, array &$fields): bool
    {
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof Expr\PropertyFetch && $node->var instanceof Expr\Variable
                && $node->var->name === $name && $node->name instanceof Node\Identifier
            ) {
                $fields[$node->name->toString()] = true;
                continue;
            }
            if ($node instanceof Expr\Variable) {
                if (!is_string($node->name) || $node->name === $name) {
                    return false;
                }
                continue;
            }
            if (!($node instanceof Stmt\Return_ || $node instanceof Stmt\If_ || $node instanceof Stmt\ElseIf_
                || $node instanceof Stmt\Else_ || $node instanceof Expr\BinaryOp || $node instanceof Expr\Ternary
                || $node instanceof Expr\BooleanNot || $node instanceof Expr\UnaryMinus || $node instanceof Node\Scalar
                || $node instanceof Expr\ConstFetch || $node instanceof Node\Name)
            ) {
                return false;
            }
            foreach ($node->getSubNodeNames() as $field) {
                if (!self::scanBorrowedFields($node->{$field}, $name, $fields)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** A receiver may be non-null even when its class or method prevents stack storage. */
    public function nonNullReceivers(): array
    {
        // An alias is only non-null when its owner was also proven and
        // selected. A conditional owner may leave a null alias on the heap.
        return array_diff_key(array_filter($this->receiverProofs), $this->aliases);
    }

    private function collectCandidates(mixed $value, int $loopDepth = 0, ?Node $parent = null): void
    {
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node) {
                continue;
            }

            if ($node instanceof Stmt\Goto_ || $node instanceof Stmt\Label) {
                // A backward goto can execute one source allocation more than
                // once even though it is not lexically contained in a loop.
                $this->hasNonStructuredControlFlow = true;
            }

            if ($node instanceof Stmt\Expression
                && $node->expr instanceof Expr\Assign
                && $node->expr->var instanceof Expr\Variable
                && is_string($node->expr->var->name)
                && ($node->expr->expr instanceof Expr\New_ || $node->expr->expr instanceof Expr\Clone_)
            ) {
                $allocation = $node->expr->expr;
                $class = null;
                if ($allocation instanceof Expr\New_) {
                    $class = ($this->resolveClass)($allocation);
                } elseif ($this->canCopyScalar && $allocation->expr instanceof Expr\Variable
                    && is_string($allocation->expr->name)) {
                    $source = $this->candidates[$allocation->expr->name] ?? null;
                    if ($source && $source['allocation'] instanceof Expr\New_
                        && ($this->canCopyScalar)($source['class'])) {
                        $class = $source['class'];
                    }
                }
                if ($class !== null) {
                    $name = $node->expr->var->name;
                    if (isset($this->candidates[$name])) {
                        $this->invalid[$name] = true;
                    } else {
                        $this->candidates[$name] = [
                            'assignment' => $node->expr,
                            'allocation' => $node->expr->expr,
                            'class' => $class,
                            'repeated' => $loopDepth > 0,
                        ];
                        if (!($this->classIsEligible)($class)) {
                            $this->invalid[$name] = true;
                        }
                    }
                }
            }

            // Only a standalone copy of a candidate can introduce an alias.
            // Its definition and every later use must be dominated by this
            // iteration's construction. Never register a stack address as a
            // GC heap root, even temporarily.
            if ($node instanceof Stmt\Expression && $node->expr instanceof Expr\Assign
                && $node->expr->var instanceof Expr\Variable && is_string($node->expr->var->name)
                && $node->expr->expr instanceof Expr\Variable && is_string($node->expr->expr->name)
            ) {
                $owner = $node->expr->expr->name;
                $name = $node->expr->var->name;
                if (!empty($this->candidates[$owner]['repeated']) && $name !== $owner && !isset($this->aliases[$name])) {
                    $this->aliases[$name] = ['owner' => $owner, 'assignment' => $node->expr];
                }
            }
            if (($node instanceof Expr\MethodCall || $node instanceof Expr\PropertyFetch)
                && $node->var instanceof Expr\New_ && $node->name instanceof Node\Identifier
                && ($parent instanceof Stmt\Expression || $parent instanceof Stmt\Echo_
                    || ($parent instanceof Stmt\Return_ && !$this->returnsByRef)
                    || $parent instanceof Expr\BinaryOp
                    || (($parent instanceof Expr\Assign || $parent instanceof Expr\AssignOp) && $parent->expr === $node))
                && ($class = ($this->resolveClass)($node->var)) !== null && ($this->classIsEligible)($class)
            ) {
                $member = $node->name->toString();
                $safe = $node instanceof Expr\MethodCall
                    ? !$node->isFirstClassCallable() && ($this->methodPreservesReceiver)($class, $member)
                    : $this->scalarProperty && ($this->scalarProperty)($class, $member);
                if ($safe) {
                    $this->temporaries[spl_object_id($node->var)] = $class;
                }
            }

            if ($node instanceof FunctionLike) {
                // Candidate allocations belong to the current function only.
                // Uses inside nested closures are still inspected by scanUses()
                // and conservatively treated as escapes.
                continue;
            }

            $childLoopDepth = $loopDepth + ($this->isRepeatedRegion($node) ? 1 : 0);
            foreach ($node->getSubNodeNames() as $field) {
                $this->collectCandidates($node->{$field}, $childLoopDepth, $node);
            }
        }
    }

    /**
     * @param list<Node> $ancestors
     * @param array<string, true> $defined Passed by value so branch, loop and
     *     try-body definitions never flow into siblings, handlers or back edges.
     */
    private function scanUses(
        mixed $value,
        ?Node $parent = null,
        string $parentField = '',
        int $functionDepth = 0,
        array $ancestors = [],
        array $defined = [],
    ): void {
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node) {
                continue;
            }

            if ($node instanceof Expr\Variable
                && is_string($node->name)
                && (isset($this->candidates[$node->name]) || isset($this->aliases[$node->name]))
            ) {
                $this->classifyUse($node->name, $parent, $parentField, $functionDepth, $ancestors, isset($defined[$node->name]));
            }

            $childFunctionDepth = $functionDepth + ($node instanceof FunctionLike ? 1 : 0);
            $childAncestors = [...$ancestors, $node];
            foreach ($node->getSubNodeNames() as $field) {
                $this->scanUses($node->{$field}, $node, $field, $childFunctionDepth, $childAncestors, $defined);
            }
            // Publish only after the entire RHS, including constructor arguments.
            if ($node instanceof Stmt\Expression && $node->expr instanceof Expr\Assign
                && $node->expr->var instanceof Expr\Variable && is_string($node->expr->var->name)
                && ($this->candidates[$node->expr->var->name]['assignment']
                    ?? $this->aliases[$node->expr->var->name]['assignment'] ?? null) === $node->expr
            ) {
                $defined[$node->expr->var->name] = true;
            }
        }
    }

    /** @param list<Node> $ancestors */
    private function classifyUse(
        string $name,
        ?Node $parent,
        string $parentField,
        int $functionDepth,
        array $ancestors,
        bool $defined,
    ): void {
        $alias = $this->aliases[$name] ?? null;
        $owner = $alias['owner'] ?? $name;
        $candidate = $this->candidates[$owner];
        if ($functionDepth === 0
            && $parent instanceof Expr\Assign
            && $parentField === 'var'
            && $parent === ($alias['assignment'] ?? $candidate['assignment'])
        ) {
            return;
        }

        $this->receiverProofs[$name] = $defined && $functionDepth === 0 && ($this->receiverProofs[$name] ?? true);
        if ($functionDepth !== 0 || ($alias && !$defined)
            || ($candidate['repeated'] && $this->repeatedUseIsSafe
                && !($this->repeatedUseIsSafe)($candidate['class'], $parent, $ancestors))) {
            $this->invalid[$owner] = true;
            return;
        }

        if ($parent instanceof Expr\Assign && $parentField === 'expr' && $defined
            && $parent->var instanceof Expr\Variable && is_string($parent->var->name)
            && ($this->aliases[$parent->var->name]['assignment'] ?? null) === $parent
        ) {
            return;
        }
        if ($parent instanceof Expr\Clone_ && $defined && $this->canCopyScalar
            && ($this->canCopyScalar)($candidate['class'])) {
            return;
        }
        if ($parent instanceof Node\Arg && $defined && $this->argumentIsSafe
            && ($this->argumentIsSafe)($candidate['class'], $ancestors[count($ancestors) - 2] ?? null, $parent, true)
        ) {
            return;
        }

        if (($parent instanceof Expr\PropertyFetch || $parent instanceof Expr\NullsafePropertyFetch)
            && $parentField === 'var'
        ) {
            if ($this->propertyAddressMayEscape($candidate['class'], $parent, $ancestors)) {
                $this->invalid[$owner] = true;
            }
            return;
        }

        if (($parent instanceof Expr\MethodCall || $parent instanceof Expr\NullsafeMethodCall)
            && $parentField === 'var'
        ) {
            if (!isset($this->invalid[$owner]) && ($parent->isFirstClassCallable()
                || !$parent->name instanceof Node\Identifier
                || !($this->methodPreservesReceiver)($candidate['class'], $parent->name->toString()))
            ) {
                $this->invalid[$owner] = true;
            }
            return;
        }

        // Further aliases, returns, arguments, array/container storage, comparisons,
        // references, unset and every dynamic operation are escapes unless a
        // future analysis explicitly proves otherwise.
        $this->invalid[$owner] = true;
        $this->receiverProofs[$name] = false;
    }

    /** @param list<Node> $ancestors */
    private function propertyAddressMayEscape(string $class, Node $property, array $ancestors): bool
    {
        $consumer = $ancestors[count($ancestors) - 2] ?? null;
        if (($consumer instanceof Node\Arg || $consumer instanceof Stmt\Return_)
            && $property instanceof Expr\PropertyFetch && $property->name instanceof Node\Identifier
            && $this->scalarProperty && ($this->scalarProperty)($class, $property->name->toString())
        ) {
            if ($consumer instanceof Stmt\Return_) {
                return $this->returnsByRef;
            }
            $call = $ancestors[count($ancestors) - 3] ?? null;
            return !$this->argumentIsSafe || !($this->argumentIsSafe)($class, $call, $consumer, false);
        }
        foreach ($ancestors as $ancestor) {
            if ($ancestor instanceof Expr\AssignRef
                || $ancestor instanceof Node\Arg
                || $ancestor instanceof Stmt\Return_
                || $ancestor instanceof Expr\Yield_
                || $ancestor instanceof Expr\YieldFrom
            ) {
                return true;
            }
        }
        return false;
    }

    private function isRepeatedRegion(Node $node): bool
    {
        return $node instanceof Stmt\For_
            || $node instanceof Stmt\Foreach_
            || $node instanceof Stmt\While_
            || $node instanceof Stmt\Do_;
    }
}
