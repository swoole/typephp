<?php
/**
 * This file is part of TypePHP.
 *
 * Lowers for, while, do/while, break, and continue control flow.
 */

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Analysis\ObjectBindingAnalyzer;
use TypePhp\Context\ScopeContext;
use TypePhp\Type;

trait LoopControlTrait
{
    private function retainLoopBindings(Node\Stmt $loop): void
    {
        $scope = $this->context->currentScope();
        if (!$scope->boundStdContainers) {
            return;
        }
        if ($this->context->hasUnstructuredBindings()) {
            $scope->boundStdContainers = [];
        } elseif ($this->context->hasUnsetLocals()) {
            // Rebinding preserves the binding on success. Only whole-local
            // unset can leave an existing slot unbound on a later iteration.
            $analyzer = new ObjectBindingAnalyzer();
            $analyzer->analyze($loop, true);
            foreach ($analyzer->unsetLocals() as $name => $_) {
                unset($scope->boundStdContainers[$this->escapeVarName($name)]);
            }
        }
    }

    private function loopBodyScope(?Expr $condition = null): ScopeContext
    {
        $scope = clone $this->context->currentScope();
        if ($condition !== null) {
            $scope->boundStdContainers += $this->stdGuardBindings($condition, true);
        }
        return $scope;
    }

    private function countedLocalArray(Expr $expr): ?string
    {
        if (!$this->rowCall($expr, 'count', 1, 1)
            || !($base = $expr->args[0]->value) instanceof Expr\Variable
            || !$this->isPureCompositionValue($base, Type::ARRAY) || $this->getTypedArrayDefinition($base) !== null
            || $this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        return $this->parseIdentifier($base);
    }

    /** Probe side-effect-free unit-stride loops. The ordinary loop remains intact on a miss. */
    private function indexedLoopGuard(Expr $test, Expr $step, Expr $body): string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->context->inClosure || $this->functionDef?->generator
            || !($step instanceof Expr\PreInc || $step instanceof Expr\PostInc)
            || !$step->var instanceof Expr\Variable) {
            return '';
        }
        $predicate = null;
        if ($test instanceof Expr\BinaryOp\BooleanAnd && $test->left instanceof Expr\BinaryOp\Smaller
            && $test->right instanceof Expr\BinaryOp
            && in_array($test->right->getOperatorSigil(), ['>', '>=', '<', '<=', '==', '!='], true)
            && $this->isNativeIntegerValue($test->right->right)
            && $this->context->getMaterializedExpression($test->right) === null) {
            $predicate = $test->right;
        }
        $condition = $predicate === null ? $test : $test->left;
        $isset = $condition instanceof Expr\Isset_ && count($condition->vars) === 1
            && $condition->vars[0] instanceof Expr\ArrayDimFetch && $condition->vars[0]->var instanceof Expr\Variable;
        if (!$isset && !$condition instanceof Expr\BinaryOp\Smaller) {
            return '';
        }
        $cursor = $isset ? $condition->vars[0]->dim : $condition->left;
        $end = $isset ? $condition->vars[0]->var : $condition->right;
        if (!$cursor instanceof Expr\Variable || !$this->isNativeIntegerValue($cursor)
            || $cursor->name !== $step->var->name) {
            return '';
        }
        $index = $this->parseIdentifier($cursor);
        $term = $body instanceof Expr\AssignOp\Plus ? $body->expr : null;
        // Without an observable operation in the loop, an invariant integer
        // projection needs only one guarded read. Keep the original loop for
        // magic access, conversion and overflow, including the zero-trip case.
        if (!$isset && !$predicate && $term instanceof Expr\BinaryOp\Coalesce
            && $term->left instanceof Expr\ArrayDimFetch && $term->left->var instanceof Expr\PropertyFetch
            && $term->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($term->right)
            && $body->var instanceof Expr\Variable && $this->isNativeIntegerValue($body->var)
            && $body->var->name !== $cursor->name && $this->isNativeIntegerValue($end)
            && (!$end instanceof Expr\Variable || $end->name !== $body->var->name)
            && !$this->exprUsesVar($term, $cursor->name) && !$this->exprUsesVar($term, $body->var->name)
            && $this->context->getMaterializedExpression($term) === null
            && ($slot = $this->propertyDimensionProbe($term->left)) !== null) {
            $repeatLimit = $this->parseIdentifier($end);
            return 'if (' . $index . ' < ' . $repeatLimit . ' && !typephp_try_repeat_integer(' . $index . ', ' . $repeatLimit . ', '
                . $this->parseIdentifier($body->var) . ', typephp_integer_dim(' . $slot . ', {'
                . $this->parseIdentifier($term->right) . ', true}))) ';
        }
        $invariant = '';
        if (!$isset && $term instanceof Expr\BinaryOp\Plus && $body->var instanceof Expr\Variable
            && $term->left instanceof Expr\ArrayDimFetch && $term->left->var instanceof Expr\Variable
            && $this->isPureCompositionValue($term->left->var, Type::ARRAY)
            && $term->left->dim instanceof Expr\Variable && $this->isNativeIntegerValue($term->left->dim)
            && !in_array($term->left->dim->name, [$cursor->name, $body->var->name], true)
            && $this->getTypedArrayAccessDefinition($term->left) === null
            && $this->context->getMaterializedExpression($term) === null
            && $this->context->getMaterializedExpression($term->left) === null
            && ($probe = $this->integerDimensionTerm($term->left)) !== null) {
            $invariant = ', typephp_integer_dim(' . $probe[0] . ')';
            $term = $term->right;
        }
        $mask = '';
        if (!$isset && $invariant === '' && $term instanceof Expr\BinaryOp\BitwiseAnd && $term->right instanceof Node\Scalar\Int_
            && $this->isNativeIntegerValue($term->right) && $this->context->getMaterializedExpression($term) === null) {
            $mask = '<' . $this->parseIdentifier($term->right) . '>';
            $term = $term->left;
        }
        if ($body instanceof Expr\AssignOp\Plus && $body->var instanceof Expr\Variable
            && $this->isNativeIntegerValue($body->var)
            && $body->var->name !== $cursor->name && (!$end instanceof Expr\Variable || $end->name !== $body->var->name)
            && $term instanceof Expr\ArrayDimFetch && $this->context->getMaterializedExpression($term) === null
            && $term->dim instanceof Expr\Variable && $term->dim->name === $cursor->name
            && $this->getTypedArrayAccessDefinition($term) === null) {
            $base = $term->var;
            if ($predicate !== null) {
                $read = $predicate->left;
                $bound = $predicate->right;
                if (!$base instanceof Expr\Variable || $invariant !== '' || $mask !== ''
                    || !$read instanceof Expr\ArrayDimFetch || !$read->var instanceof Expr\Variable
                    || $read->var->name !== $base->name || !$read->dim instanceof Expr\Variable
                    || $read->dim->name !== $cursor->name || $this->getTypedArrayAccessDefinition($read) !== null
                    || $this->context->getMaterializedExpression($read) !== null
                    || ($bound instanceof Expr\Variable && in_array($bound->name, [$body->var->name, $cursor->name], true))
                    || ($table = $this->countedLocalArray($end)) === null || $table !== $this->parseIdentifier($base)) {
                    return '';
                }
                return 'if (!typephp_try_sum_prefix(' . $table . ', ' . $index . ', ' . $this->parseIdentifier($body->var)
                    . ', ' . $this->parseIdentifier($bound) . ', [](php::Int x, php::Int y) { return x '
                    . $predicate->getOperatorSigil() . ' y; })) ';
            }
            if ($isset && $base instanceof Expr\Variable && $base->name === $end->name
                && $this->isPureCompositionValue($base, Type::ARRAY)
                && $this->context->getMaterializedExpression($condition->vars[0]) === null) {
                $table = $this->parseIdentifier($base);
                return 'if (!typephp_try_sum_isset(' . $table . ', ' . $index . ', '
                    . $this->parseIdentifier($body->var) . ')) ';
            }
            if ($isset) {
                return '';
            }
            $row = '';
            if ($base instanceof Expr\ArrayDimFetch && $base->dim instanceof Expr\Variable
                && $this->isNativeIntegerValue($base->dim) && $base->dim->name !== $cursor->name
                && $base->dim->name !== $body->var->name && $this->getTypedArrayAccessDefinition($base) === null
                && $this->context->getMaterializedExpression($base) === null) {
                $row = ', ' . $this->parseIdentifier($base->dim);
                $base = $base->var;
            }
            if ($base instanceof Expr\Variable && $this->isPureCompositionValue($base, Type::ARRAY)) {
                $limit = $this->isNativeIntegerValue($end) ? $this->parseIdentifier($end) : $this->countedLocalArray($end);
                if ($limit === null) {
                    return '';
                }
                $helper = $invariant === '' ? 'typephp_try_sum_range' . $mask : 'typephp_try_sum_offset_range';
                return 'if (!' . $helper . '(' . $this->parseIdentifier($base) . ', ' . $index
                    . ', ' . $limit . ', ' . $this->parseIdentifier($body->var) . $invariant . $row . ')) ';
            }
        }
        if ($predicate !== null || !$body instanceof Expr\Assign || !$body->var instanceof Expr\ArrayDimFetch
            || !$body->var->var instanceof Expr\Variable || !$this->isPureCompositionValue($body->var->var, Type::ARRAY)
            || !$this->rowCall($end, 'count', 1, 1) || $this->noLiteralStrings
            || !($source = $end->args[0]->value) instanceof Expr\Variable
            || !$this->isPureCompositionValue($source, Type::ARRAY) || $source->name === $body->var->var->name
            || $this->getTypedArrayAccessDefinition($body->var) !== null) {
            return '';
        }
        $fields = [];
        foreach ([$body->var->dim, $body->expr] as $field) {
            if (!$field instanceof Expr\ArrayDimFetch || !$this->isRowFieldKey($field->dim)
                || !$field->var instanceof Expr\ArrayDimFetch || !$field->var->var instanceof Expr\Variable
                || $field->var->var->name !== $source->name || !$field->var->dim instanceof Expr\Variable
                || $field->var->dim->name !== $cursor->name || $this->getTypedArrayAccessDefinition($field->var) !== null
                || ($key = $this->arrayProbeKey($field->dim)) === null) {
                return '';
            }
            $fields[] = $key;
        }
        return 'if (!typephp_try_index_range(' . $this->parseIdentifier($source) . ', ' . $index
            . ', ' . $this->parseIdentifier($body->var->var) . ', ' . implode(', ', $fields) . ')) ';
    }

    protected function parseFor(Node\Stmt\For_ $v): string
    {
        $init  = $v->init;
        $cond  = $v->cond;
        $loop  = $v->loop;
        $stmts = $v->stmts;
        $code  = '';

        $list_expr = [];
        foreach ($init as $expr) {
            [$initExpr, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr);
            $initExpr = $this->stringifyParsedExpr($initExpr);
            $code .= $this->formatCapturedStmtLines($beforeStmts);
            $list_expr[] = $initExpr;
            if ($afterStmts) {
                $list_expr[] = implode(";\n" . $this->getIndent(), $afterStmts);
            }
        }
        $list_expr[] = '';
        $code .= implode(";\n" . $this->getIndent(), $list_expr);

        $guard = count($cond) === 1 && count($loop) === 1 && count($stmts) === 1 && $stmts[0] instanceof Node\Stmt\Expression
            ? $this->indexedLoopGuard($cond[0], $loop[0], $stmts[0]->expr) : '';
        $list_cond = [];
        $list_cond_expr = [];
        // Inspect the bound before lowering materializes the coalesce. The
        // guard still runs on every iteration, before the ordered fallback.
        $boundGuard = count($cond) === 1 && $cond[0] instanceof Expr\BinaryOp && $this->canOptimizeRowBuiltins()
            && $this->context->getMaterializedExpression($cond[0]) === null
            ? ($this->integerFieldCondition($cond[0]) ?? '') : '';
        $hasCondStmts = false;
        foreach ($cond as $expr) {
            $voidCast = $expr instanceof Node\Expr\Cast\Void_;
            if (!$voidCast) {
                $this->assertExprCanBeUsedAsCondition($expr, 'for condition');
            }
            [$condExpr, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr);
            $condExpr = $this->stringifyParsedExpr($condExpr);
            $hasCondStmts = $hasCondStmts || $beforeStmts || $afterStmts;
            $list_cond[] = [$expr, $condExpr, $beforeStmts, $afterStmts, $voidCast];
            $list_cond_expr[] = $voidCast
                ? $condExpr
                : $this->convertConditionExpr($expr, $condExpr);
        }

        $code .= $this->parseBeforeStmtLines() . PHP_EOL;
        $code .= $guard . 'for (;';
        if ($hasCondStmts) {
            $condCode = '[&]() -> bool {';
            $condCode .= $boundGuard;
            if (empty($list_cond)) {
                $condCode .= $this->getIndent() . 'return true;';
            } else {
                $condResult = $this->genTmpVarName();
                $condCode .= $this->getIndent() . 'bool ' . $condResult . ' = true;' . PHP_EOL;
                foreach ($list_cond as [$condNode, $condExpr, $beforeStmts, $afterStmts, $voidCast]) {
                    $condCode .= $this->formatCapturedStmtLines($beforeStmts);
                    if ($voidCast) {
                        $condCode .= $this->getIndent() . $condExpr . ';' . PHP_EOL;
                        $condCode .= $this->formatCapturedStmtLines($afterStmts);
                        continue;
                    }
                    if ($afterStmts) {
                        $tmpVar = $this->addTmpVar(Type::VAR);
                        $condCode .= $this->getIndent() . $tmpVar . ' = ' . $condExpr . ';' . PHP_EOL;
                        $condCode .= $this->formatCapturedStmtLines($afterStmts);
                        $condExpr = $tmpVar;
                    }
                    $condCode .= $this->getIndent() . $condResult . ' = ' . $this->convertConditionExpr($condNode, $condExpr) . ';' . PHP_EOL;
                }
                $condCode .= $this->getIndent() . 'return ' . $condResult . ';';
            }
            $condCode .= $this->getIndent() . '}()';
            $code .= $condCode;
        } else {
            $code .= implode(', ', $list_cond_expr);
        }
        $code .= '; ';

        $list_loop = [];
        foreach ($loop as $expr) {
            // for-loop post-expressions discard return value, so $i++ ≡ ++$i.
            // Only rewrite simple variables; TypePHP lowers prefix and postfix
            // differently for compound lvalues (e.g. static-property write-back).
            if ($expr instanceof Node\Expr\PostInc && $this->isVarExpr($expr->var)) {
                $expr = new Node\Expr\PreInc($expr->var, $expr->getAttributes());
            } elseif ($expr instanceof Node\Expr\PostDec && $this->isVarExpr($expr->var)) {
                $expr = new Node\Expr\PreDec($expr->var, $expr->getAttributes());
            }
            [$loopExpr, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr);
            $loopExpr = $this->stringifyParsedExpr($loopExpr);
            if ($beforeStmts || $afterStmts) {
                $loopCode = '[&]() {';
                $loopCode .= $this->formatCapturedStmtLines($beforeStmts);
                $loopCode .= $this->getIndent() . $loopExpr . ';' . PHP_EOL;
                $loopCode .= $this->formatCapturedStmtLines($afterStmts);
                $loopCode .= $this->getIndent() . '}()';
                $list_loop[] = $loopCode;
            } else {
                $list_loop[] = $loopExpr;
            }
        }
        $code .= implode(', ', $list_loop);
        $code .= ') {' . PHP_EOL;

        $code .= $this->parseBlockStmts($stmts, $this->loopBodyScope($cond[array_key_last($cond)] ?? null));
        $code .= $this->getIndent() . '}' . PHP_EOL;

        return $code;
    }

    /** Drain only when every removal, assignment and addition is known to be unobservable. */
    private function drainSumGuard(Expr $condition, Expr $body): string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->context->inClosure || $this->functionDef?->generator
            || !$condition instanceof Expr\BinaryOp\NotIdentical || !$this->isNullExpr($condition->right)
            || !($assign = $condition->left) instanceof Expr\Assign
            || (!($pop = $this->rowCall($assign->expr, 'array_pop', 1, 1)) && !$this->rowCall($assign->expr, 'array_shift', 1, 1))
            || !($array = $assign->expr->args[0]->value) instanceof Expr\Variable
            || !$this->isPureCompositionValue($array, Type::ARRAY) || $this->getTypedArrayDefinition($array)
            || $this->context->getMaterializedExpression($array) !== null
            || !$body instanceof Expr\AssignOp\Plus || !$body->var instanceof Expr\Variable
            || !$this->isNativeIntegerValue($body->var) || ($target = $this->rowLocal($assign->var)) === null
            || $target !== $this->rowLocal($body->expr)) {
            return '';
        }
        return 'if (!typephp_try_drain_sum<' . $this->escapeBool($pop) . '>(' . $this->parseIdentifier($array) . ', ' . $target . ', '
            . $this->parseIdentifier($body->var) . ')) ';
    }

    protected function parseWhile(Node\Stmt\While_ $v): string
    {
        $stmts = $v->stmts;
        $this->assertExprCanBeUsedAsCondition($v->cond, 'while condition');
        // Recognize count($a) before the ordinary condition materializes it.
        // The guard itself only accepts pure array bounds.
        $guard = count($stmts) === 2 && $stmts[0] instanceof Node\Stmt\Expression && $stmts[1] instanceof Node\Stmt\Expression
            ? $this->indexedLoopGuard($v->cond, $stmts[1]->expr, $stmts[0]->expr) : '';
        $test = $guard === '' && $v->cond instanceof Expr\BinaryOp
            ? $this->dimensionConditionGuard($v->cond) : null;
        [$cond, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($v->cond);
        // The assignment in the condition may declare the iteration variable.
        if (count($stmts) === 1 && $stmts[0] instanceof Node\Stmt\Expression) {
            $guard = $this->drainSumGuard($v->cond, $stmts[0]->expr);
        }

        $code = $this->parseBeforeStmtLines() . PHP_EOL . $guard;
        if ($test !== null) {
            // Repeat both the probe and the original fallback at every loop test.
            $result = $this->genTmpVarName();
            $code .= 'while ([&]() -> bool { ' . $test . PHP_EOL
                . $this->formatCapturedStmtLines($beforeStmts)
                . 'const bool ' . $result . ' = ' . $this->convertConditionExpr($v->cond, $cond) . ';' . PHP_EOL
                . $this->formatCapturedStmtLines($afterStmts) . 'return ' . $result . '; }()) {' . PHP_EOL;
        } elseif ($beforeStmts || $afterStmts) {
            $code .= 'while (true) {' . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($beforeStmts);
            if ($afterStmts) {
                $tmpVar = $this->addTmpVar(Type::VAR);
                $code .= $this->getIndent() . $tmpVar . ' = ' . $cond . ';' . PHP_EOL;
                $code .= $this->formatCapturedStmtLines($afterStmts);
                $cond = $tmpVar;
            }
            $cond = $this->convertConditionExpr($v->cond, $cond);
            $code .= $this->getIndent() . 'if (!(' . $cond . ')) { break; }' . PHP_EOL;
        } else {
            $cond = $this->convertConditionExpr($v->cond, $cond);
            $code .= 'while (' . $cond . ') {' . PHP_EOL;
        }
        $code .= $this->parseBlockStmts($stmts, $this->loopBodyScope($v->cond));
        $code .= $this->getIndent() . '}' . PHP_EOL;

        return $code;
    }


    protected function parseDo(Node\Stmt\Do_ $v): string
    {
        $stmts = $v->stmts;
        // A do-while body always runs before its condition. Parse it first so
        // variables introduced by the body are available while lowering the
        // condition, matching PHP's execution order.
        $bodyCode = $this->parseBlockStmts($stmts, $this->loopBodyScope());
        $this->assertExprCanBeUsedAsCondition($v->cond, 'do-while condition');
        $test = $v->cond instanceof Expr\BinaryOp ? $this->dimensionConditionGuard($v->cond) : null;
        [$cond, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($v->cond);
        if ($test !== null || $beforeStmts || $afterStmts) {
            $condCode = '[&]() -> bool {' . ($test ?? '');
            $condCode .= $this->formatCapturedStmtLines($beforeStmts);
            if ($afterStmts) {
                $tmpVar = $this->addTmpVar(Type::VAR);
                $condCode .= $this->getIndent() . $tmpVar . ' = ' . $cond . ';' . PHP_EOL;
                $condCode .= $this->formatCapturedStmtLines($afterStmts);
                $cond = $tmpVar;
            }
            $condCode .= $this->getIndent() . 'return ' . $this->convertConditionExpr($v->cond, $cond) . ';';
            $condCode .= $this->getIndent() . '}()';
            $cond = $condCode;
        } else {
            $cond = $this->convertConditionExpr($v->cond, $cond);
        }
        $code  = $this->parseBeforeStmtLines() . PHP_EOL;
        $code .= 'do {' . PHP_EOL;
        $code .= $bodyCode;
        $code .= $this->getIndent() . '} while (' . $cond . ');' . PHP_EOL;

        return $code;
    }

    /**
     * 值选择，如 ?: 或者 ??
     */

    protected function parseBreak(Node\Stmt\Break_ $v): string
    {
        if (!$this->context->inLoop) {
            $this->fatalError($v, 'Cannot break outside loop');
        }
        $num = $v->num;
        if ($num) {
            $this->checkLoopJumpLevel($v, $num, 'break');
            if ($num->value > 1) {
                $this->context->hasMultiLevelBreak = true;
                return '_brk_flag = ' . ($num->value - 1) . '; break;';
            }
        }

        return 'break;';
    }

    protected function parseContinue(Node\Stmt\Continue_ $v): string
    {
        if (!$this->context->inContinuableLoop) {
            $this->fatalError($v, 'Cannot continue outside loop');
        }
        $num = $v->num;
        if ($num) {
            $this->checkLoopJumpLevel($v, $num, 'continue');
            if ($num->value > 1) {
                $this->context->hasMultiLevelContinue = true;
                return '_cnt_flag = ' . ($num->value - 1) . '; break;';
            }
        }
        return 'continue;';
    }

    /**
     * PHP only accepts a positive integer literal that does not exceed the
     * number of enclosing loops/switches. The flag lowering relies on this:
     * it guarantees the countdown reaches zero at an enclosing construct.
     */
    protected function checkLoopJumpLevel(Node\Stmt $v, Node\Expr $num, string $operator): void
    {
        if (!$num instanceof Node\Scalar\Int_ || $num->value < 1) {
            $this->fatalError($v, "'{$operator}' operator accepts only positive integer literals");
        }
        if ($num->value > $this->context->breakableDepth) {
            $this->fatalError($v, "Cannot '{$operator}' {$num->value} levels");
        }
    }

    /**
     * Emit flag-propagation checks right after a nested breakable construct.
     *
     * A multi-level break / continue is lowered to a flag assignment plus a
     * plain break out of the innermost construct. Each enclosing loop or
     * switch places this check immediately after every nested loop / switch
     * statement, so the flag keeps breaking outward — before any trailing
     * statements of the enclosing body can run — until it reaches zero at
     * the targeted level. When the check sits inside a switch, a continue
     * that lands on the switch level behaves like break, matching PHP.
     */
    protected function genMultiLevelJumpCheck(bool $enclosingIsSwitch): string
    {
        $code = '';
        $indent = $this->getIndent();
        if ($this->context->hasMultiLevelBreak) {
            $code .= "{$indent}if (_brk_flag > 0) { _brk_flag--; break; }" . PHP_EOL;
        }
        if ($this->context->hasMultiLevelContinue) {
            if ($enclosingIsSwitch) {
                $code .= "{$indent}if (_cnt_flag > 0) { _cnt_flag--; break; }" . PHP_EOL;
            } else {
                $code .= "{$indent}if (_cnt_flag > 0) { _cnt_flag--; if (_cnt_flag == 0) continue; else break; }" . PHP_EOL;
            }
        }
        return $code;
    }

}
