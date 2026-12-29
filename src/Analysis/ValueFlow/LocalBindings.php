<?php

namespace TypePhp\Analysis\ValueFlow;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** Local alias hazards and the storage proof needed before propagating strings. */
final class LocalBindings
{
    private Closure $argumentIsReadOnly;
    private array $unsafe = [];
    private bool $supported = true;

    public function __construct(callable $argumentIsReadOnly)
    {
        $this->argumentIsReadOnly = Closure::fromCallable($argumentIsReadOnly);
    }

    /** A key cursor must not keep deleted values alive through an alias. */
    public function canIterateKeys(array $statements, Stmt\Foreach_ $loop, string $name): bool
    {
        if (isset($this->writes($loop->stmts)[$name])) {
            return false;
        }
        $this->collectHazards($statements, [], true);
        return $this->supported && !isset($this->unsafe[$name]);
    }

    private function collectHazards(array $statements, array $excluded, bool $checkArrayReferences): void
    {
        // HTTP streams can populate this local without an explicit AST store.
        $this->unsafe = array_fill_keys([...$excluded, 'GLOBALS', 'this', 'http_response_header'], true);
        $this->supported = true;
        $this->scanHazards($statements, $checkArrayReferences);
    }

    /** @return array<string, true>|null Names whose stores preserve exact strings. */
    public function analyze(array $statements, array $excluded, array $stringParameters): ?array
    {
        $this->collectHazards($statements, $excluded, false);
        if (!$this->supported) {
            return null;
        }
        $definitions = [];
        $this->collectDefinitions($statements, $definitions);
        $candidates = array_diff_key($definitions, $this->unsafe);
        $parameters = array_fill_keys($stringParameters, true);
        do {
            $changed = false;
            foreach ($candidates as $name => $sources) {
                foreach ($sources as $source) {
                    if ($source === null || isset($this->unsafe[$source])
                        || (!isset($candidates[$source]) && !isset($parameters[$source]))) {
                        unset($candidates[$name]);
                        $changed = true;
                        break;
                    }
                }
            }
        } while ($changed);
        return array_fill_keys(array_keys($candidates), true);
    }

    private function collectDefinitions(mixed $value, array &$definitions): void
    {
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node || $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }
            if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $name = $node->var->name;
                $definitions[$name] ??= [];
                $right = $node->expr;
                if ($right instanceof Expr\Variable && is_string($right->name)) {
                    $definitions[$name][] = $right->name;
                } elseif (!$right instanceof Node\Scalar\String_ && !$right instanceof Expr\BinaryOp\Concat
                    && !$right instanceof Expr\Cast\String_ && !$right instanceof Node\Scalar\InterpolatedString) {
                    $definitions[$name][] = null;
                }
            }
            foreach ($node->getSubNodeNames() as $field) {
                $this->collectDefinitions($node->{$field}, $definitions);
            }
        }
    }

    private function scanHazards(mixed $value, bool $checkArrayReferences): void
    {
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node || $node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_) {
                continue;
            }
            if ($node instanceof Expr\Eval_ || $node instanceof Expr\Include_
                || $node instanceof Stmt\Goto_ || $node instanceof Stmt\Label
                || ($node instanceof Expr\Variable && !is_string($node->name))) {
                $this->supported = false;
                return;
            }
            if ($node instanceof Expr\Closure) {
                foreach ($node->uses as $use) {
                    if ($use->byRef) {
                        $this->unsafe += $this->variables($use->var);
                    }
                }
                continue;
            }
            if ($node instanceof Expr\ArrowFunction) {
                continue;
            }
            if ($node instanceof Stmt\Foreach_) {
                // Fetches may establish non-string storage before the first
                // explicit assignment. Keep their definitions opaque.
                $this->unsafe += $this->variables([$node->keyVar, $node->valueVar]);
                if ($checkArrayReferences && $node->byRef) {
                    $this->unsafe += $this->variables($node->expr);
                }
            }
            if ($node instanceof Expr\AssignRef || $node instanceof Stmt\Global_ || $node instanceof Stmt\Static_
                || ($node instanceof Node\ArrayItem && $node->byRef)) {
                $this->unsafe += $this->variables($node);
            }
            if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
                $this->unsafe += $this->variables($node->var);
            }
            if ($node instanceof Expr\CallLike && !$node->isFirstClassCallable()) {
                foreach ($node->getArgs() as $index => $argument) {
                    if ($argument->byRef || $argument->unpack
                        || !($this->argumentIsReadOnly)($node, $argument, $index)) {
                        $this->unsafe += $this->variables($argument->value);
                    }
                }
            }
            foreach ($node->getSubNodeNames() as $field) {
                $this->scanHazards($node->{$field}, $checkArrayReferences);
            }
        }
    }

    public function writes(mixed $value): array
    {
        $names = [];
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node || $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }
            if ($node instanceof Expr\Assign || $node instanceof Expr\AssignRef || $node instanceof Expr\AssignOp
                || $node instanceof Expr\PreInc || $node instanceof Expr\PostInc
                || $node instanceof Expr\PreDec || $node instanceof Expr\PostDec || $node instanceof Stmt\Catch_) {
                $names += $this->variables($node->var);
            } elseif ($node instanceof Stmt\Unset_) {
                $names += $this->variables($node->vars);
            } elseif ($node instanceof Stmt\Foreach_) {
                $names += $this->variables([$node->keyVar, $node->valueVar]);
            }
            foreach ($node->getSubNodeNames() as $field) {
                $names += $this->writes($node->{$field});
            }
        }
        return $names;
    }

    private function variables(mixed $value): array
    {
        $names = [];
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node || $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }
            if ($node instanceof Expr\Variable && is_string($node->name)) {
                $names[$node->name] = true;
            }
            foreach ($node->getSubNodeNames() as $field) {
                $names += $this->variables($node->{$field});
            }
        }
        return $names;
    }
}
