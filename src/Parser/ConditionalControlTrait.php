<?php
/**
 * This file is part of TypePHP.
 *
 * Lowers if, elseif, and else statement chains.
 */

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\NodeAbstract;
use TypePhp\Analysis\ObjectBindingAnalyzer;
use TypePhp\Analysis\ReturnFlow;
use TypePhp\Context\ScopeContext;
use TypePhp\Type;

trait ConditionalControlTrait
{
    protected function prepareObjectBindingFacts(NodeAbstract|array|null $body): void
    {
        $this->context->functionStatements = is_array($body) ? $body : [];
        $unsafe = [];
        foreach ((new ObjectBindingAnalyzer())->analyze($body) as $name => $_) {
            $unsafe[$name === '*' ? '*' : $this->escapeVarName($name)] = true;
        }
        $this->context->setUnsafeObjectBindings($unsafe);
        $writes = [];
        $analyzer = new ObjectBindingAnalyzer();
        foreach ($analyzer->analyze($body, true) as $name => $count) {
            $writes[$name === '*' ? '*' : $this->escapeVarName($name)] = $count;
        }
        $this->context->setObjectBindingWrites($writes, $analyzer->directAssignments(), $analyzer->unsetLocals());
        if (!$this->context->inClosure) {
            foreach ($this->functionDef?->argInfoList ?? [] as $argument) {
                if ($argument->type === Type::OBJECT && $argument->declaredClass === '' && $argument->class === ''
                    && $argument->typeCheck && isset($this->context->arguments[$argument->name])
                    && $this->context->getObjectBindingWriteCount($argument->name) > 0) {
                    $this->context->degradeArgumentStorageToVariant($argument->name);
                }
            }
        }
    }

    protected function parseIf(Node\Stmt\If_ $v): string
    {
        $update = $this->mapCounterUpdate($v);
        if ($update !== null) {
            return $this->parseStmts([$update]);
        }
        $arms = [[$v->cond, $v->stmts]];
        foreach ($v->elseifs as $elseif) {
            $arms[] = [$elseif->cond, $elseif->stmts];
        }

        return $this->parseBeforeStmtLines()
            . $this->parseIfChain($arms, $v->else, 0, $this->context->currentScope()) . PHP_EOL;
    }

    // An int map has no null values and += inserts zero on a miss. Reuse
    // normal compound lowering for both arms when the same delta is added.
    private function mapCounterUpdate(Node\Stmt\If_ $if): ?Node\Stmt\Expression
    {
        $test = $if->cond;
        $negated = $test instanceof Node\Expr\BooleanNot;
        if ($negated) {
            $test = $test->expr;
        }
        if (!$test instanceof Node\Expr\Isset_ || count($test->vars) !== 1
            || $if->elseifs || !$if->else || count($if->stmts) !== 1 || count($if->else->stmts) !== 1) {
            return null;
        }
        $hit = $negated ? $if->else->stmts[0] : $if->stmts[0];
        $miss = $negated ? $if->stmts[0] : $if->else->stmts[0];
        $slot = $test->vars[0];
        if (!$hit instanceof Node\Stmt\Expression || !$hit->expr instanceof Node\Expr\AssignOp\Plus
            || !$miss instanceof Node\Stmt\Expression || !$miss->expr instanceof Node\Expr\Assign
            || !$slot instanceof Node\Expr\ArrayDimFetch || !$slot->var instanceof Node\Expr\Variable
            || !is_string($slot->var->name) || !$slot->dim instanceof Node\Expr\Variable || !is_string($slot->dim->name)) {
            return null;
        }
        $info = $this->getStdContainerInfo($slot);
        $key = $this->escapeVarName($slot->dim->name);
        if (($info['kind'] ?? null) !== 'map' || $info['type'] !== Type::INT
            || !$this->hasLocalVar($key) || $this->getRawVarType($key) !== $info['keyType']) {
            return null;
        }
        foreach ([$hit->expr->var, $miss->expr->var] as $access) {
            if (!$access instanceof Node\Expr\ArrayDimFetch || !$access->var instanceof Node\Expr\Variable
                || !$access->dim instanceof Node\Expr\Variable || $slot->var->name !== $access->var->name
                || $slot->dim->name !== $access->dim->name) {
                return null;
            }
        }
        $delta = $hit->expr->expr;
        $initial = $miss->expr->expr;
        return $delta instanceof Node\Scalar\Int_ && $initial instanceof Node\Scalar\Int_
            && $delta->value === $initial->value ? $hit : null;
    }

    /** @return array<string, true> Bindings guaranteed by the given outcome. */
    private function stdGuardBindings(NodeAbstract $test, bool $truth): array
    {
        if (!$this->context->hasStdStorage()) {
            return [];
        }
        if ($test instanceof Node\Expr\BooleanNot) {
            return $this->stdGuardBindings($test->expr, !$truth);
        }
        $and = $test instanceof Node\Expr\BinaryOp\BooleanAnd || $test instanceof Node\Expr\BinaryOp\LogicalAnd;
        if ($and || $test instanceof Node\Expr\BinaryOp\BooleanOr || $test instanceof Node\Expr\BinaryOp\LogicalOr) {
            $left = $this->stdGuardBindings($test->left, $truth);
            $right = $this->stdGuardBindings($test->right, $truth);
            // Both operands must hold for true AND or false OR. Otherwise
            // either operand can decide the result on its own.
            return $and === $truth ? $left + $right : array_intersect_key($left, $right);
        }
        $values = match (true) {
            $truth && $test instanceof Node\Expr\Isset_ => $test->vars,
            !$truth && $test instanceof Node\Expr\Empty_ => [$test->expr],
            default => [],
        };
        $bindings = [];
        foreach ($values as $value) {
            // A present element also proves its owner is bound. It does not
            // prove the element stays present after subsequent mutations.
            while ($value instanceof Node\Expr\ArrayDimFetch || $value instanceof Node\Expr\PropertyFetch) {
                $value = $value->var;
            }
            if ($value instanceof Node\Expr\Variable && is_string($value->name)
                && isset($this->context->getStdStorageInfo($name = $this->escapeVarName($value->name))['checkedBinding'])) {
                $bindings[$name] = true;
            }
        }
        return $bindings;
    }

    protected function parseIfChain(array $arms, ?Node\Stmt\Else_ $else, int $index, ScopeContext $scope): string
    {
        if (!isset($arms[$index])) {
            if (!$else || $this->isEmptyStmtList($else->stmts)) {
                return '';
            }
            return $this->parseStmts($else->stmts, $scope);
        }

        [$cond, $stmts] = $arms[$index];
        $code = $this->context->withStdBindings(
            $scope->boundStdContainers,
            fn() => $this->genConditionWithCapturedStmts($cond, 'if '),
        );
        $bindings = $this->getInstanceofBranchBindings($cond);
        $changed = (new ObjectBindingAnalyzer())->analyze([$cond, ...$stmts], true);
        foreach ($bindings as $name => $_) {
            if (isset($changed['*']) || isset($changed[$this->unescapeVarName($name)])) {
                unset($bindings[$name]);
            }
        }
        $incoming = $this->context->callbackSignatures;
        $unbound = $this->context->unboundBranchLocals;
        $localCount = count($this->context->localVars);
        $yes = clone $scope;
        $no = clone $scope;
        $yes->boundStdContainers += $this->stdGuardBindings($cond, true);
        $no->boundStdContainers += $this->stdGuardBindings($cond, false);
        $code .= $this->context->withRefinedObjectClasses($bindings, fn() => $this->parseBlockStmts($stmts, $yes));
        $hasTail = isset($arms[$index + 1]) || ($else && !$this->isEmptyStmtList($else->stmts));
        $taken = $this->context->callbackSignatures;
        $this->context->callbackSignatures = $incoming;
        $this->context->unboundBranchLocals = $unbound + array_slice($this->context->localVars, $localCount, null, true);
        if ($hasTail) {
            $code .= $this->getIndent() . '} else {' . PHP_EOL;
            $tail = $this->withIndentedBlock(fn() => $this->parseIfChain($arms, $else, $index + 1, $no));
            $code .= $tail;
            if (!str_ends_with($tail, PHP_EOL)) {
                $code .= PHP_EOL;
            }
        }
        $code .= $this->getIndent() . '}';
        // Only paths that reach the join can invalidate a proven binding.
        // An absent else always continues along the false edge.
        if ($yes->boundStdContainers === $no->boundStdContainers) {
            $scope->boundStdContainers = $yes->boundStdContainers;
        } else {
            $unknown = $this->context->hasUnstructuredBindings();
            $yesContinues = $unknown || ReturnFlow::reachesNextStatement($stmts);
            $noContinues = $unknown || !$else || ReturnFlow::reachesNextStatement($else->stmts);
            for ($i = $index + 1; !$noContinues && isset($arms[$i]); ++$i) {
                $noContinues = ReturnFlow::reachesNextStatement($arms[$i][1]);
            }
            $scope->boundStdContainers = match (true) {
                !$yesContinues => $no->boundStdContainers,
                !$noContinues => $yes->boundStdContainers,
                default => array_intersect_key($yes->boundStdContainers, $no->boundStdContainers),
            };
        }
        $other = $this->context->callbackSignatures;
        $this->context->unboundBranchLocals = $unbound;
        if ($taken !== $other && ReturnFlow::canFallThrough($stmts)) {
            $tailReturns = $else && !ReturnFlow::canFallThrough($else->stmts);
            for ($i = $index + 1; $tailReturns && isset($arms[$i]); ++$i) {
                $tailReturns = !ReturnFlow::canFallThrough($arms[$i][1]);
            }
            $this->context->callbackSignatures = $tailReturns ? $taken
                : $this->mergeCallbackBindings($cond, $taken, $other);
        }
        return $code;
    }

    private function mergeCallbackBindings(Node\Expr $condition, array $left, array $right): array
    {
        $common = array_intersect_key($left, $right);
        foreach ($common as $name => $signature) {
            if ($signature !== $right[$name]) {
                $this->fatalError($condition, 'Conditional assignment requires a matching callback signature');
            }
        }
        // Native callbacks have no dynamic representation. Retain the storage
        // type across partial assignments and check definite assignment on read.
        foreach (array_diff_key($left + $right, $common) as $name => $signature) {
            if ($this->isNativeCallback($signature)) {
                $common[$name] = $signature;
            }
        }
        return $common;
    }

    private function getInstanceofBranchBindings(Node\Expr $condition): array
    {
        if ($condition instanceof Node\Expr\BinaryOp\BooleanAnd || $condition instanceof Node\Expr\BinaryOp\LogicalAnd) {
            return $this->getInstanceofBranchBindings($condition->left)
                + $this->getInstanceofBranchBindings($condition->right);
        }
        if ($this->isInstanceofKeywordCall($condition)) {
            $condition = $this->createInstanceofKeywordExpression($condition);
        }
        if (!$condition instanceof Node\Expr\Instanceof_ || !$condition->expr instanceof Node\Expr\Variable
            || !is_string($condition->expr->name) || !$condition->class instanceof Node\Name
            || strtolower($condition->class->toString()) === 'static') {
            return [];
        }
        $name = $this->parseIdentifier($condition->expr);
        if (!$this->hasLocalVar($name) || $this->hasScopeGlobalVar($name) || $this->hasStaticVar($name)
            || !$this->context->canRefineObjectBinding($name)
            || !in_array($this->getRawVarType($name), [Type::VAR, Type::OBJECT], true)) {
            return [];
        }
        [, $class] = $this->resolveTypeDecl($condition->class, self::DECL_TYPE_OF_PARAM);
        if ($class === '' || $this->isNativeObjectClass($class)
            || (!$this->hasClass($class) && !$this->hasInterface($class))) {
            return [];
        }
        $known = $this->detectClassOfExpr($condition->expr);
        if ($known !== '' && $this->isObjectClassStaticallyAssignableTo($known, $class)) {
            return [];
        }
        return [$name => ['class' => $class, 'exact' => $this->isFinalClass($class)]];
    }

    protected function isEmptyStmtList(array $stmts): bool
    {
        foreach ($stmts as $stmt) {
            if (!$stmt instanceof Node\Stmt\Nop) {
                return false;
            }
        }
        return true;
    }

    /**
     * 逻辑比较的运算，必须返回 bool 类型.
     */
}
