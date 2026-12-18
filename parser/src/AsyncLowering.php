<?php declare(strict_types=1);

namespace TypePhp\Syntax;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\NodeVisitorAbstract;
use TypePhp\Syntax\Node\Async_;
use TypePhp\Syntax\Node\AsyncBlock;
use TypePhp\Syntax\Node\Await_;

final class AsyncLowering extends NodeVisitorAbstract
{
    public const BLOCK = 'typephpAsyncBlock';

    private const PROMISE = 'TypePhp\\Async\\Promise';

    private const FACTORIES = [
        'chan' => 'TypePhp\\Async\\Channel',
        'latch' => 'TypePhp\\Async\\Latch',
        'socket' => 'TypePhp\\Async\\Socket',
        'router' => 'TypePhp\\Async\\Router',
    ];

    /** @var array<string, true> */
    private array $factories = [];

    /** @return list<string> */
    public function factories(): array
    {
        return array_keys($this->factories);
    }

    public function enterNode(Node $node): ?Node
    {
        // Only a statement or its direct assignment chain can launch a task.
        // Check before lowering erases the distinction from ordinary calls.
        if ($node instanceof Node\Stmt\Expression) {
            $source = $node->expr;
            while ($source instanceof Expr\Assign) {
                $source = $source->expr;
            }
            if ($source instanceof Async_ || $source instanceof AsyncBlock) {
                $source->setAttribute('typephpAsyncStatement', true);
            }
        } elseif (($node instanceof Async_ || $node instanceof AsyncBlock)
            && !$node->getAttribute('typephpAsyncStatement')) {
            throw new Error('async must stand alone or be assigned directly to a variable', $node->getAttributes());
        }
        return null;
    }

    public function leaveNode(Node $node): Expr\StaticCall|array|null
    {
        if ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name
            && !$node->class instanceof Node\Name\Relative && $node->name instanceof Node\Identifier
            && strcasecmp($node->class->toString(), 'std') === 0) {
            $factory = strtolower($node->name->toString());
            if (isset(self::FACTORIES[$factory])) {
                if ($node->isPartialFunctionApplication()) {
                    throw new Error('An async factory must be called directly', $node->getAttributes());
                }
                $this->factories[$factory] = true;
                return new Expr\StaticCall(new FullyQualified(self::FACTORIES[$factory]), 'create',
                    $node->args, $node->getAttributes());
            }
        }
        if ($node instanceof Async_) {
            return $this->lowerCall($node);
        }
        if ($node instanceof AsyncBlock) {
            $task = new Expr\Closure(['stmts' => $node->stmts], $node->getAttributes());
            $task->setAttribute(self::BLOCK, true);
            return $this->start($task, [], $node->getAttributes());
        }
        if ($node instanceof Await_) {
            $statements = [];
            foreach ($node->vars as $variable) {
                $attributes = $variable->getAttributes();
                $value = new Expr\StaticCall(new FullyQualified(self::PROMISE), 'result', [
                    new Arg(clone $variable),
                ], $attributes);
                $value->setAttribute('typephpAsync', 'await');
                $statements[] = new Node\Stmt\Expression(
                    new Expr\Assign($variable, $value, $attributes),
                    $node->getAttributes(),
                );
            }
            return $statements;
        }
        return null;
    }

    // Materialize operands at launch, in source order. Only the invocation
    // runs in the child. No caller variable is captured by reference.
    private function lowerCall(Async_ $node): Expr\StaticCall
    {
        $call = $node->call;
        $params = [];
        $operands = [];
        $capture = static function (Expr $expr) use (&$params, &$operands): Expr\Variable {
            $slot = new Expr\Variable('operand' . count($params), $expr->getAttributes());
            $params[] = new Node\Param(clone $slot);
            $operands[] = new Node\ArrayItem($expr);
            return $slot;
        };
        if ($call instanceof Expr\MethodCall) {
            $call->var = $capture($call->var);
        } elseif ($call instanceof Expr\StaticCall && $call->class instanceof Expr) {
            $call->class = $capture($call->class);
        }
        if ($call->name instanceof Expr) {
            $call->name = $capture($call->name);
        }
        foreach ($call->getArgs() as $arg) {
            if ($arg->byRef) {
                throw new Error('async does not support reference arguments', $arg->getAttributes());
            }
            $arg->value = $capture($arg->value);
        }

        $attributes = $node->getAttributes();
        $task = new Expr\ArrowFunction(['static' => true, 'params' => $params, 'expr' => $call], $attributes);
        return $this->start($task, $operands, $attributes);
    }

    /** @param list<Node\ArrayItem> $operands */
    private function start(Expr\ArrowFunction|Expr\Closure $task, array $operands, array $attributes): Expr\StaticCall
    {
        $start = new Expr\StaticCall(new FullyQualified(self::PROMISE), 'start', [
            new Arg($task), new Arg(new Expr\Array_($operands, $attributes)),
        ], $attributes);
        $start->setAttribute('typephpAsync', 'async');
        return $start;
    }
}
