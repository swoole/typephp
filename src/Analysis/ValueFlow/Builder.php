<?php

namespace TypePhp\Analysis\ValueFlow;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** Builds an exact CFG for the admitted statements, then seals local-variable SSA. */
final class Builder
{
    private Graph $graph;
    private LocalBindings $bindings;
    private Closure $foldableCall;
    private array $stringBindings = [];
    private array $loops = [];
    private bool $supported = true;

    public function __construct(callable $argumentIsReadOnly, callable $foldableCall)
    {
        $this->bindings = new LocalBindings($argumentIsReadOnly);
        $this->foldableCall = Closure::fromCallable($foldableCall);
    }

    public function build(array $statements, array $referenceParameters = [], array $stringParameters = []): ?Graph
    {
        $this->graph = new Graph();
        $bindings = $this->bindings->analyze($statements, $referenceParameters, $stringParameters);
        if ($bindings === null) {
            return null;
        }
        $this->stringBindings = $bindings;
        $this->loops = [];
        $this->supported = true;
        $end = $this->statements($statements, 0);
        if (!$this->supported) {
            return null;
        }
        if ($end !== null) {
            $this->graph->addInstruction($end, Instruction::TERMINATE);
        }
        $this->graph->seal();
        return $this->graph;
    }

    /** @phpstan-impure Mutates CFG, SSA definitions and control-flow admission state. */
    private function statements(array $statements, ?int $block): ?int
    {
        foreach ($statements as $statement) {
            if ($block === null || !$this->supported) {
                break;
            }
            if ($statement instanceof Stmt\Expression) {
                if ($statement->expr instanceof Expr\Throw_ || $statement->expr instanceof Expr\Exit_) {
                    $argument = $statement->expr->expr;
                    $operands = $argument === null ? [] : [$this->expression($argument, $block)];
                    $this->graph->addInstruction($block, Instruction::TERMINATE, $operands);
                    $block = null;
                } else {
                    $this->expression($statement->expr, $block);
                }
            } elseif ($statement instanceof Stmt\If_) {
                $block = $this->conditional($statement, $block);
            } elseif ($statement instanceof Stmt\For_ || $statement instanceof Stmt\While_ || $statement instanceof Stmt\Do_) {
                $block = $this->loop($statement, $block);
            } elseif ($statement instanceof Stmt\Foreach_) {
                $block = $this->foreachLoop($statement, $block);
            } elseif ($statement instanceof Stmt\Block) {
                $block = $this->statements($statement->stmts, $block);
            } elseif ($statement instanceof Stmt\Break_ || $statement instanceof Stmt\Continue_) {
                $level = $statement->num === null ? 1
                    : ($statement->num instanceof Node\Scalar\Int_ ? $statement->num->value : 0);
                if ($level < 1 || $level > count($this->loops)) {
                    $this->supported = false;
                    return null;
                }
                $target = $this->loops[count($this->loops) - $level];
                $this->jump($block, $target[$statement instanceof Stmt\Break_ ? 'break' : 'continue']);
                $block = null;
            } elseif ($statement instanceof Stmt\Return_) {
                $operands = $statement->expr === null ? [] : [$this->expression($statement->expr, $block)];
                $this->graph->addInstruction($block, Instruction::TERMINATE, $operands);
                $block = null;
            } elseif ($statement instanceof Stmt\Echo_) {
                foreach ($statement->exprs as $expression) {
                    $this->expression($expression, $block);
                }
            } elseif ($statement instanceof Stmt\Unset_ || $statement instanceof Stmt\Global_ || $statement instanceof Stmt\Static_) {
                $this->opaque($statement, $block);
            } elseif (!$statement instanceof Stmt\Nop && !$statement instanceof Stmt\Function_
                && !$statement instanceof Stmt\ClassLike) {
                // In particular, no guessed switch or exception edges.
                $this->supported = false;
            }
        }
        return $block;
    }

    private function conditional(Stmt\If_ $statement, int $block): ?int
    {
        $join = $this->graph->addBlock();
        $branches = [[$statement->cond, $statement->stmts]];
        foreach ($statement->elseifs as $elseif) {
            $branches[] = [$elseif->cond, $elseif->stmts];
        }
        foreach ($branches as [$condition, $body]) {
            $truth = $this->graph->addBlock();
            $falsity = $this->graph->addBlock();
            $value = $this->expression($condition, $block);
            $this->branch($block, $value, $truth, $falsity);
            $end = $this->statements($body, $truth);
            if ($end !== null) {
                $this->jump($end, $join);
            }
            $block = $falsity;
        }
        $end = $statement->else === null ? $block : $this->statements($statement->else->stmts, $block);
        if ($end !== null) {
            $this->jump($end, $join);
        }
        return $this->graph->blocks[$join]->predecessors === [] ? null : $join;
    }

    private function loop(Stmt\For_|Stmt\While_|Stmt\Do_ $statement, int $block): int
    {
        if ($statement instanceof Stmt\For_) {
            foreach ($statement->init as $expression) {
                $this->expression($expression, $block);
            }
        }
        $header = $this->graph->addBlock();
        $body = $this->graph->addBlock();
        $latch = $statement instanceof Stmt\For_ ? $this->graph->addBlock() : $header;
        $after = $this->graph->addBlock();
        $this->jump($block, $statement instanceof Stmt\Do_ ? $body : $header);
        $conditions = $statement instanceof Stmt\For_ ? $statement->cond : [$statement->cond];
        $condition = null;
        foreach ($conditions as $expression) {
            $condition = $this->expression($expression, $header);
        }
        $condition ??= $this->graph->addInstruction($header, Instruction::CONSTANT, [], true);
        $this->branch($header, $condition, $body, $after);
        $this->loops[] = ['break' => $after, 'continue' => $latch];
        $end = $this->statements($statement->stmts, $body);
        array_pop($this->loops);
        if ($end !== null) {
            $this->jump($end, $latch);
        }
        if ($statement instanceof Stmt\For_) {
            foreach ($statement->loop as $expression) {
                $this->expression($expression, $latch);
            }
            $this->jump($latch, $header);
        }
        return $after;
    }

    private function foreachLoop(Stmt\Foreach_ $statement, int $block): int
    {
        if ($statement->byRef || !$statement->valueVar instanceof Expr\Variable
            || ($statement->keyVar !== null && !$statement->keyVar instanceof Expr\Variable)) {
            $this->supported = false;
            return $block;
        }
        // Evaluate the iterable once. Only a successful fetch overwrites the
        // targets; the empty path and the exhausted path retain their values.
        $iterable = $this->expression($statement->expr, $block);
        $header = $this->graph->addBlock();
        $body = $this->graph->addBlock();
        $after = $this->graph->addBlock();
        $this->jump($block, $header);
        $fetch = $this->graph->addInstruction($header, Instruction::UNKNOWN, [$iterable]);
        $this->branch($header, $fetch, $body, $after);
        foreach ([$statement->valueVar, $statement->keyVar] as $target) {
            if ($target instanceof Expr\Variable && is_string($target->name)) {
                $this->graph->blocks[$body]->definitions[$target->name] =
                    $this->graph->addInstruction($body, Instruction::UNKNOWN, [$fetch]);
            }
        }
        $this->loops[] = ['break' => $after, 'continue' => $header];
        $end = $this->statements($statement->stmts, $body);
        array_pop($this->loops);
        if ($end !== null) {
            $this->jump($end, $header);
        }
        return $after;
    }

    private function jump(int $from, int $to): void
    {
        $edge = $this->graph->addEdge($from, $to);
        $this->graph->addInstruction($from, Instruction::JUMP, [], [$edge]);
    }

    private function branch(int $from, int $condition, int $truth, int $falsity): void
    {
        $edges = [$this->graph->addEdge($from, $truth), $this->graph->addEdge($from, $falsity)];
        $this->graph->addInstruction($from, Instruction::BRANCH, [$condition], $edges);
    }

    private function expression(Expr $expression, int $block): int
    {
        if ($expression instanceof Expr\Assign && $expression->var instanceof Expr\Variable
            && is_string($expression->var->name)) {
            $value = $this->expression($expression->expr, $block);
            $name = $expression->var->name;
            $previous = $this->graph->readVariable($block, $name);
            $result = $this->graph->addInstruction($block, Instruction::ASSIGN, [$value, $previous], $name);
            if (isset($this->stringBindings[$name])) {
                $this->graph->expressions[$expression] = $result;
            }
            return $this->writeVariable($block, $name, $result);
        }
        if ($expression instanceof Expr\AssignOp && $expression->var instanceof Expr\Variable
            && is_string($expression->var->name) && $this->bindings->writes($expression->expr) === []) {
            $right = $this->expression($expression->expr, $block);
            $name = $expression->var->name;
            $previous = $this->graph->readVariable($block, $name);
            $result = $this->graph->addInstruction($block, Instruction::UNKNOWN, [$previous, $right]);
            $this->writeVariable($block, $name, $result);
            return $result;
        }
        if ($this->bindings->writes($expression) !== []) {
            // Opaque expressions keep Zend's operand-read timing, including
            // $a . ($a = ...). Never infer reads by generic AST child order.
            return $this->opaque($expression, $block);
        }
        if ($expression instanceof Node\Scalar\String_ || $expression instanceof Node\Scalar\Int_) {
            $result = $this->graph->addInstruction($block, Instruction::CONSTANT, [], $expression->value);
        } elseif ($expression instanceof Expr\ConstFetch && !$expression->name->isRelative()
            && in_array(strtolower($expression->name->toString()), ['true', 'false', 'null'], true)) {
            $value = match (strtolower($expression->name->toString())) {
                'true' => true, 'false' => false, default => null,
            };
            $result = $this->graph->addInstruction($block, Instruction::CONSTANT, [], $value);
        } elseif ($expression instanceof Expr\Variable && is_string($expression->name)) {
            $result = $this->graph->readVariable($block, $expression->name);
        } elseif ($expression instanceof Expr\BinaryOp\Concat || $expression instanceof Expr\BinaryOp\Identical) {
            $left = $this->expression($expression->left, $block);
            $right = $this->expression($expression->right, $block);
            $operation = $expression instanceof Expr\BinaryOp\Concat ? Instruction::CONCAT : Instruction::IDENTICAL;
            $result = $this->graph->addInstruction($block, $operation, [$left, $right]);
        } elseif ($expression instanceof Node\Scalar\InterpolatedString) {
            $parts = [];
            foreach ($expression->parts as $part) {
                $parts[] = $part instanceof Node\InterpolatedStringPart
                    ? $this->graph->addInstruction($block, Instruction::CONSTANT, [], $part->value)
                    : $this->expression($part, $block);
            }
            $result = $this->graph->addInstruction($block, Instruction::CONCAT, $parts);
        } elseif ($expression instanceof Expr\BooleanNot) {
            $operand = $this->expression($expression->expr, $block);
            $result = $this->graph->addInstruction($block, Instruction::BOOLEAN_NOT, [$operand]);
        } elseif ($expression instanceof Expr\FuncCall && ($this->foldableCall)($expression) === 'strlen') {
            $operand = $this->expression($expression->args[0]->value, $block);
            $result = $this->graph->addInstruction($block, Instruction::STRLEN, [$operand]);
        } else {
            $result = $this->opaque($expression, $block);
        }
        $this->graph->expressions[$expression] = $result;
        return $result;
    }

    private function writeVariable(int $block, string $name, int $value): int
    {
        // A typed reference can coerce the RHS, including the value returned
        // by the assignment expression itself. It is not an ordinary copy.
        return $this->graph->blocks[$block]->definitions[$name] = !isset($this->stringBindings[$name])
            ? $this->graph->addInstruction($block, Instruction::UNKNOWN, [$value]) : $value;
    }

    private function opaque(Node $node, int $block): int
    {
        $writes = $this->bindings->writes($node);
        $operands = [];
        if ($writes === [] && !$node instanceof Node\FunctionLike && !$node instanceof Stmt\ClassLike) {
            foreach ($node->getSubNodeNames() as $field) {
                $operands = array_merge($operands, $this->opaqueOperands($node->{$field}, $block));
            }
        }
        $result = $this->graph->addInstruction($block, Instruction::UNKNOWN, $operands);
        foreach ($writes as $name => $_) {
            $this->writeVariable($block, $name, $result);
        }
        return $result;
    }

    private function opaqueOperands(mixed $value, int $block): array
    {
        $operands = [];
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node || $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }
            if ($node instanceof Expr) {
                $operands[] = $this->expression($node, $block);
            } else {
                foreach ($node->getSubNodeNames() as $field) {
                    $operands = array_merge($operands, $this->opaqueOperands($node->{$field}, $block));
                }
            }
        }
        return $operands;
    }

}
