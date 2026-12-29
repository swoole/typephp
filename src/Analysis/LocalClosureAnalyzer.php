<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;

/**
 * Proves the deliberately small set of local Closures which can stay entirely
 * in the generated C++ function. An unknown use is an escape: this analysis
 * must reject it and leave the ordinary Zend Closure lowering untouched.
 */
final class LocalClosureAnalyzer
{
    /** @var array<string, array{assignment: Expr\Assign, closure: Expr\Closure|Expr\ArrowFunction|Expr\FuncCall|Expr\StaticCall, calls: int}> */
    private array $candidates = [];

    /** @var array<string, true> */
    private array $invalid = [];

    /** @var array<string, true> */
    private array $defined = [];

    /** @var array<string, Stmt> Block containing a loop-local lambda declaration. */
    private array $loopOwners = [];
    /** A reference capture can borrow a local only while that binding is stable. */
    private array $rebound = [];
    private array $activeBodies = [];

    /** @var list<string> */
    private array $nameReaders = [];

    /** The sole capture is the assignment target. scanNode verifies all uses. */
    public static function capturesSelf(Expr $value, string $name): bool
    {
        return $value instanceof Expr\Closure && count($value->uses) === 1
            && $value->uses[0]->byRef && $value->uses[0]->var->name === $name;
    }

    /** @param array<string, string> $functionAliases Lowercase import alias => function name. */
    public function __construct(private array $functionAliases = [])
    {
    }

    /**
     * @param list<Stmt> $statements
     * @param list<string> $excludedNames
     * @param list<string> $nameReaders
     * @return array<string, array{assignment: Expr\Assign, closure: Expr\Closure|Expr\ArrowFunction|Expr\FuncCall|Expr\StaticCall, calls: int}>
     */
    public function analyze(
        array $statements,
        array $excludedNames = [],
        array $nameReaders = ['compact', 'get_defined_vars'],
    ): array {
        $this->candidates = [];
        $this->invalid = [];
        $this->defined = [];
        $this->loopOwners = [];
        $this->rebound = [];
        $this->activeBodies = [];
        $this->nameReaders = array_map('strtolower', $nameReaders);
        $excluded = array_fill_keys($excludedNames, true);

        $duplicateNames = [];
        $this->collectCandidates($statements, $excluded, $duplicateNames);
        foreach ($duplicateNames as $name => $_) {
            unset($this->candidates[$name]);
        }
        if ($this->candidates === []) {
            return [];
        }

        foreach ($statements as $statement) {
            $this->scanNode($statement);
        }

        foreach ($this->candidates as $name => $candidate) {
            if (isset($this->invalid[$name]) || $candidate['calls'] === 0) {
                unset($this->candidates[$name]);
                continue;
            }
            $closure = $candidate['closure'];
            if (isset($this->loopOwners[$name]) && $closure instanceof Expr\Closure
                && !self::capturesSelf($closure, $name)) {
                foreach ($closure->uses as $use) {
                    // A single value capture can live in a function-scoped
                    // slot. The generator checks its storage before lowering.
                    if ((!$use->byRef && count($closure->uses) !== 1) || !is_string($use->var->name) || isset($this->rebound[$use->var->name])
                        || isset($excluded[$use->var->name])) {
                        unset($this->candidates[$name]);
                        break;
                    }
                }
            }
        }
        return $this->candidates;
    }

    private function collectCandidates(array $statements, array $excluded, array &$duplicateNames, ?Stmt $owner = null): void
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\For_ || $statement instanceof Stmt\While_
                || $statement instanceof Stmt\Do_ || $statement instanceof Stmt\Foreach_) {
                $this->collectCandidates($statement->stmts, $excluded, $duplicateNames, $statement);
                continue;
            }
            if (!$statement instanceof Stmt\Expression
                || !$statement->expr instanceof Expr\Assign
                || !$statement->expr->var instanceof Expr\Variable
                || !is_string($statement->expr->var->name)
            ) {
                continue;
            }

            $name = $statement->expr->var->name;
            $value = $statement->expr->expr;
            if (isset($excluded[$name])) {
                continue;
            }
            if (isset($this->candidates[$name])) {
                $duplicateNames[$name] = true;
                continue;
            }
            if ($value instanceof Expr\StaticCall) {
                // Resolve the class and literal target at code generation.
                if (!$value->class instanceof Node\Name || !$value->name instanceof Node\Identifier
                    || strtolower($value->name->toString()) !== 'fromcallable') {
                    continue;
                }
            } elseif ($value instanceof Expr\FuncCall) {
                if (!$value->name instanceof Node\Name || !$value->isFirstClassCallable()) {
                    continue;
                }
            } elseif ((!$value instanceof Expr\Closure && !$value instanceof Expr\ArrowFunction)
                || !$this->isSupportedClosure($value)) {
                continue;
            }
            if ($owner !== null) {
                $this->loopOwners[$name] = $owner;
            }
            $this->candidates[$name] = [
                'assignment' => $statement->expr,
                'closure' => $statement->expr->expr,
                'calls' => 0,
            ];
        }
    }

    private function isSupportedClosure(Expr\Closure|Expr\ArrowFunction $closure): bool
    {
        if ($closure->byRef) {
            return false;
        }
        if ($closure->returnType instanceof Node\Identifier
            && strtolower($closure->returnType->name) === 'never'
        ) {
            return false;
        }
        foreach ($closure->params as $parameter) {
            if ($parameter->byRef || $parameter->variadic || $parameter->default !== null) {
                return false;
            }
        }
        $body = $closure instanceof Expr\ArrowFunction ? $closure->expr : $closure->stmts;
        // A returned arrow is still a real Zend closure. Only its enclosing
        // factory is local, with no captured state or reference parameters.
        if ($closure instanceof Expr\ArrowFunction && $body instanceof Expr\ArrowFunction) {
            return !$this->containsUnsupportedClosureNode($body->expr, false);
        }
        return !$this->containsUnsupportedClosureNode($body, false);
    }

    private function containsUnsupportedClosureNode(mixed $value, bool $root = true): bool
    {
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            if (!$root && $node instanceof FunctionLike) {
                return true;
            }
            if ($node instanceof Expr\Yield_
                || $node instanceof Expr\YieldFrom
                || $node instanceof Stmt\Static_
                || $node instanceof Stmt\Global_
            ) {
                return true;
            }
            if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
                $name = strtolower(ltrim($node->name->toString(), '\\'));
                if (in_array($name, [
                    'func_get_arg',
                    'func_get_args',
                    'func_num_args',
                    'debug_backtrace',
                    'debug_print_backtrace',
                ], true)) {
                    return true;
                }
            }
            foreach ($node->getSubNodeNames() as $field) {
                if ($this->containsUnsupportedClosureNode($node->{$field}, false)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function scanNode(
        mixed $value,
        ?Node $parent = null,
        string $parentField = '',
        int $functionDepth = 0,
    ): void {
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node) {
                continue;
            }

            // Textual order is not a dominance proof in the presence of goto:
            // a jump may bypass the lambda initialization or re-enter its
            // scope. Keep all such functions on the Zend Closure path.
            if ($node instanceof Stmt\Goto_ || $node instanceof Stmt\Label) {
                $this->invalidateAll();
                return;
            }

            if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
                $name = strtolower($node->name->toString());
                if ($node->name->isUnqualified() && isset($this->functionAliases[$name])) {
                    $name = strtolower(ltrim($this->functionAliases[$name], '\\'));
                }
                if (in_array($name, $this->nameReaders, true)) {
                    if ($functionDepth !== 0) {
                        foreach ($this->candidates as $variable => $candidate) {
                            if (isset($this->activeBodies[spl_object_id($candidate['closure'])])
                                && self::capturesSelf($candidate['closure'], $variable)) {
                                $this->invalid[$variable] = true;
                            }
                        }
                    } elseif ($name === 'compact') {
                        $this->scanCompact($node);
                    } else {
                        $this->invalidateAll();
                    }
                    if ($functionDepth === 0) {
                        return;
                    }
                }
            }

            if ($node instanceof Expr\Variable) {
                if (!is_string($node->name)) {
                    $this->invalidateAll();
                    return;
                }
                if ($parent instanceof Stmt\Unset_ || $parent instanceof Expr\AssignRef
                    || $parent instanceof Stmt\Global_ || $parent instanceof Node\StaticVar
                    || ($parent instanceof Stmt\Foreach_ && $parent->byRef && $parentField === 'valueVar')
                    || ($parent instanceof Node\ArrayItem && $parent->byRef)) {
                    $this->rebound[$node->name] = true;
                }
                $this->classifyVariableUse($node->name, $parent, $parentField, $functionDepth);
            }

            $childFunctionDepth = $functionDepth + ($node instanceof FunctionLike ? 1 : 0);
            foreach ($node->getSubNodeNames() as $field) {
                if ($field === 'stmts') {
                    $this->activeBodies[spl_object_id($node)] = true;
                }
                $this->scanNode($node->{$field}, $node, $field, $childFunctionDepth);
                if ($field === 'stmts') {
                    unset($this->activeBodies[spl_object_id($node)]);
                }
            }
        }
    }

    private function scanCompact(Expr\FuncCall $call): void
    {
        foreach ($call->args as $arg) {
            $names = $arg instanceof Node\Arg && !$arg->unpack
                ? CompactVariableNames::resolve($arg->value) : null;
            if ($names === null) {
                $this->invalidateAll();
                return;
            }
            foreach ($names as $variable) {
                $this->invalid[$variable->value] = true;
            }
        }
    }

    private function invalidateAll(): void
    {
        foreach ($this->candidates as $candidate => $_) {
            $this->invalid[$candidate] = true;
        }
    }

    private function classifyVariableUse(
        string $name,
        ?Node $parent,
        string $parentField,
        int $functionDepth,
    ): void {
        if (!isset($this->candidates[$name]) || isset($this->invalid[$name])) {
            return;
        }

        $candidate = $this->candidates[$name];
        if ($parent instanceof Expr\Assign && $parentField === 'var') {
            if ($parent === $candidate['assignment'] && !isset($this->defined[$name])) {
                $this->defined[$name] = true;
                return;
            }
            $this->invalid[$name] = true;
            return;
        }

        $target = $candidate['closure'];
        $self = $functionDepth === 1 && self::capturesSelf($target, $name);
        if ($self && $parent === $target->uses[0]) {
            return;
        }
        $selfCall = $self && isset($this->activeBodies[spl_object_id($target)]);
        if ((isset($this->loopOwners[$name]) && !isset($this->activeBodies[spl_object_id($this->loopOwners[$name])]))
            || ($functionDepth !== 0 && !$selfCall)
            || !$parent instanceof Expr\FuncCall
            || $parentField !== 'name'
            || $parent->isFirstClassCallable()
            || !isset($this->defined[$name])
            || !$this->isSupportedDirectCall($parent, $candidate['closure'])
        ) {
            $this->invalid[$name] = true;
            return;
        }

        if ($functionDepth === 0) {
            $this->candidates[$name]['calls']++;
        }
    }

    private function isSupportedDirectCall(Expr\FuncCall $call, Expr $target): bool
    {
        // A named target's signature is available only after name resolution.
        if (!$target instanceof Expr\CallLike && count($call->args) !== count($target->params)) {
            return false;
        }
        foreach ($call->args as $argument) {
            if (!$argument instanceof Node\Arg || $argument->byRef || $argument->unpack || $argument->name !== null) {
                return false;
            }
        }
        return true;
    }
}
