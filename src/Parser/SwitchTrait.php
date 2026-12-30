<?php
/**
 * This file is part of TypePHP.
 *
 * Lowers switch cases, fallthrough, and defaults.
 */

namespace TypePhp\Parser;

use TypePhp\Generator\StringLiteralGenerator;
use TypePhp\Type;

use PhpParser\Node;

trait SwitchTrait
{
    protected function parseSwitch(Node\Stmt\Switch_ $v): string
    {
        $cond    = $v->cond;
        $class = $this->detectClassOfExpr($cond);
        $enum = $this->isNativeEnum($class);
        if (!$enum && $this->isNativeObjectClass($class)) {
            $this->fatalError($cond, 'Native objects cannot be used as switch values');
        }
        foreach ($v->cases as $case) {
            if ($enum && $case->cond !== null) {
                $label = $case->cond;
                if (!$label instanceof Node\Expr\ClassConstFetch || !$label->name instanceof Node\Identifier
                    || strcasecmp($this->nativeEnumTarget($label->class), $class) !== 0
                    || !array_key_exists($label->name->name, $this->getClass($class)->enumCases)) {
                    $this->fatalError($label, 'Native enum switch labels must be cases of the same enum');
                }
                continue;
            }
            if ($case->cond !== null
                && $this->isNativeObjectClass($this->detectClassOfExpr($case->cond))
            ) {
                $this->fatalError($case->cond, 'Native objects cannot be used as switch values');
            }
        }
        $tmp_var = $this->genTmpVarName();
        $type    = $enum ? $this->nativeEnumType($class) : $this->detectTypeOfExpr($cond);
        $this->assertExprCanBeUsedAsValue($cond, 'switch condition');
        if ($this->isVarExpr($cond)) {
            $this->requireVar($v, $this->parseIdentifier($cond));
        }
        // Lowering ?? materializes its result. Only borrow if this switch owns the evaluation.
        $fresh = $this->context->getMaterializedExpression($cond) === null;
        [$condExpr, $condBeforeStmts, $condAfterStmts] = $this->parseExprWithCapturedStmts($cond);
        if (($type === Type::INT || $type === Type::BOOL)
            && $this->getLoweredExpressionType($cond) !== $type) {
            // A declared scalar may still be returned through Zend as Var.
            // Do not coerce it merely to make a native switch compilable.
            $type = Type::VAR;
        }
        $var_def = '';
        $var_def .= $this->formatCapturedStmtLines($condBeforeStmts);
        $var_def .= $type . ' ' . $tmp_var . ' = ' . $condExpr . ';' . PHP_EOL;
        $var_def .= $this->formatCapturedStmtLines($condAfterStmts);

        $code = $this->parseBeforeStmtLines() . PHP_EOL;

        $dispatch = $condExpr;
        $captured = $condBeforeStmts || $condAfterStmts;
        if ($captured && $cond instanceof Node\Expr\BinaryOp\Coalesce && $type === Type::VAR) {
            $dispatch = '[&]() -> php::Var { ' . $var_def . 'return ' . $tmp_var . '; }()';
            $captured = false;
        }
        if ($type === Type::VAR && $fresh && !$captured && $this->canOptimizeRowBuiltins()
            && ($plan = $this->literalSwitchTarget($v, $dispatch, $tmp_var)) !== null) {
            [$definition, $labels] = $plan;
            return $code . '{' . PHP_EOL . $definition . $this->formatSwitchCases($v, $tmp_var, $labels)
                . $this->getIndent() . '}' . PHP_EOL;
        }

        if ($enum || $type === Type::INT || $type === Type::BOOL) {
            // Check all labels before lowering any bodies. C++ requires integer
            // labels; for bool subjects, only 0 and 1 preserve PHP comparison.
            $nativeCaseValues = [];
            $caseValues = [];
            foreach ($v->cases as $index => $case) {
                $caseCond = $case->cond;
                if ($caseCond === null) {
                    continue;
                }
                $value = $enum ? $this->nativeEnumCase($class, $caseCond->name->name) : $this->nativeSwitchCaseValue($caseCond);
                if ($value === null
                    || ($type === Type::BOOL && $value !== 0 && $value !== 1)
                ) {
                    goto _fail;
                }
                if ($enum && isset($nativeCaseValues[$value])) {
                    $this->fatalError($caseCond, 'Duplicate Native enum switch label');
                }
                if (isset($nativeCaseValues[$value])) {
                    // PHP permits duplicate case values and selects the first
                    // matching label, while C++ rejects duplicate case labels.
                    goto _fail;
                }
                $nativeCaseValues[$value] = true;
                $caseValues[$index] = $enum ? $value : $this->genIntegerLiteral($value);
            }
            return $var_def . $code . $this->formatSwitchCases($v, $tmp_var, $caseValues);
        }

        _fail:

        $code = 'do {' . PHP_EOL;
        $code .= $this->withIndentedBlock(fn() => $this->parseDynamicSwitchCases($v, $tmp_var, $type));
        $code .= $this->getIndent() . '} while (0);';

        return $var_def . $code;
    }

    /** @param array<int, string> $caseValues */
    private function formatSwitchCases(Node\Stmt\Switch_ $v, string $target, array $caseValues): string
    {
        $code = 'do {' . PHP_EOL;
        $code .= $this->withIndentedBlock(function () use ($target, $v, $caseValues): string {
            $code = $this->getIndent() . 'switch (' . $target . ') {' . PHP_EOL;
            $code .= $this->withIndentedBlock(function () use ($v, $caseValues): string {
                $code = '';
                foreach ($v->cases as $index => $case) {
                    $label = $case->cond === null ? 'default' : 'case ' . $caseValues[$index];
                    $code .= $this->getIndent() . $label . ': {' . PHP_EOL;
                    $code .= $this->parseBlockStmts($case->stmts);
                    $code .= $this->getIndent() . '}' . PHP_EOL;
                }
                return $code;
            });
            return $code . $this->getIndent() . '}' . PHP_EOL;
        });
        return $code . $this->getIndent() . '} while(0);' . PHP_EOL;
    }

    /**
     * Dispatch on the first matching source index, not the PHP label value.
     * This keeps duplicate cases, default placement and fallthrough intact.
     * @return array{string, array<int, string>}|null
     */
    private function literalSwitchTarget(Node\Stmt\Switch_ $stmt, string $read, string $target): ?array
    {
        $source = $stmt->cond;
        $default = null;
        if ($source instanceof Node\Expr\BinaryOp\Coalesce && $source->left instanceof Node\Expr\ArrayDimFetch
            && (($source->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($source->right))
                || ($source->right instanceof Node\Scalar\String_ && !$this->noLiteralStrings))
            && $this->context->getMaterializedExpression($source->right) === null
            && ($probe = $this->propertyDimensionProbe($source->left)) !== null) {
            $default = $this->parseIdentifier($source->right);
        } elseif (($source instanceof Node\Expr\PropertyFetch
                || ($source instanceof Node\Expr\BinaryOp\Coalesce && $source->left instanceof Node\Expr\PropertyFetch
                    && $source->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($source->right)))
            && ($term = $this->integerDimensionTerm($source)) !== null) {
            $probe = $term[0];
            if ($source instanceof Node\Expr\BinaryOp\Coalesce) {
                $default = $this->parseIdentifier($source->right);
            }
        } elseif ($source instanceof Node\Expr\ArrayDimFetch) {
            $input = null;
            if (($path = $this->rowFieldPath($source, $input)) !== null) {
                $probe = 'php::detail::probeDim(' . $input . '.unwrap_ptr(), ' . $path . ')';
            } elseif (($args = $this->getDirectArrayDimOperands($source)) !== null
                && $this->context->getMaterializedExpression($source) === null) {
                $probe = 'php::detail::probeDim(' . $args[0] . '.unwrap_ptr(), ' . $args[1] . ')';
            } else {
                return null;
            }
        } elseif ($this->isPlainMixedLocal($source, $read)) {
            $probe = $read . '.unwrap_ptr()';
        } else {
            return null;
        }
        if (($plan = $this->literalSwitchComparisons($stmt)) === null) {
            return null;
        }
        [$labels, $direct, $tests] = $plan;
        // A missing key or ArrayAccess needs the original read. Keep a copy
        // through the case body if a comparison can invoke user code.
        if ($source instanceof Node\Expr\ArrayDimFetch && $source->var instanceof Node\Expr\Variable
            && ($args = $this->mixedDimensionReadArguments($source)) !== null) {
            $read = $this->selectionOffsetRead($source, $args, false) ?? $read;
        }
        $owned = $this->genTmpVarName();
        $slot = $this->genTmpVarName();
        $code = 'const auto *' . $slot . ' = ' . $probe . ';' . PHP_EOL;
        $code .= 'php::Var ' . $owned . ($default === null ? '' : '{' . $default . '}') . ';' . PHP_EOL;
        if ($default !== null) {
            $code .= 'if (' . $slot . ' && Z_TYPE_P(' . $slot . ') <= IS_NULL) { '
                . $slot . ' = ' . $owned . '.unwrap_ptr(); }' . PHP_EOL;
        }
        $code .= 'int ' . $target . ' = ';
        if ($direct !== '') {
            // -1 selects default. Only a type mismatch (-2) needs loose comparison.
            $code .= '[](const zval *subject) { if (subject) { ' . $direct . '} return -2; }(' . $slot . ');' . PHP_EOL
                . 'if (UNEXPECTED(' . $target . ' == -2)) ' . $target . ' = ';
        }
        $code .= '[](const zval *subject, auto fallback) { '
            . 'if (UNEXPECTED(!subject || subject == php::undef() || Z_TYPE_P(subject) >= IS_ARRAY)) subject = fallback(); '
            . $tests . 'return -1; }(' . $slot . ', [&]() { '
            . $owned . ' = php::copyValue(' . $read . '); return ' . $owned . '.unwrap_ptr(); });' . PHP_EOL;
        return [$code, $labels];
    }

    /** @return array{array<int, string>, string, string}|null Case indices, direct tests and loose comparisons. */
    private function literalSwitchComparisons(Node\Stmt\Switch_ $stmt): ?array
    {
        $labels = [];
        $fast = [];
        $tests = '';
        $needsLabel = false;
        foreach ($stmt->cases as $index => $case) {
            $label = $case->cond;
            if ($label === null) {
                continue;
            }
            if ($this->context->getMaterializedExpression($label) !== null) {
                return null;
            }
            $other = '&label';
            if ($label instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($label)) {
                $number = $this->parseIdentifier($label);
                $tests .= 'ZVAL_LONG(&label, ' . $number . '); ';
                $fast['int'][] = 'if (number == ' . $number . ') return ' . $index . '; ';
            } elseif ($label instanceof Node\Scalar\String_ && !$this->noLiteralStrings) {
                $other = '(' . $this->parseIdentifier($label) . ').unwrap_ptr()';
                $text = $label->value;
                if (!is_numeric($text) && StringLiteralGenerator::fitsLiteral($text)) {
                    $fast['string'][] = 'if (zend_string_equals_literal(Z_STR_P(subject), '
                        . $this->genCharPtr($text, true) . ')) return ' . $index . '; ';
                } elseif ((string)(int)$text === $text && strlen($text) <= 9) {
                    // Short canonical decimal labels fit even on 32-bit targets.
                    $fast['int'][] = 'if (number == ' . $this->genIntegerLiteral((int)$text) . ') return ' . $index . '; ';
                }
            } elseif ($this->isNull($label)) {
                $tests .= 'ZVAL_NULL(&label); ';
            } elseif (($bool = $this->nativeBoolLiteral($label)) !== null) {
                $tests .= 'ZVAL_BOOL(&label, ' . $bool . '); ';
                $fast['bool'][] = 'if (Z_TYPE_P(subject) == ' . ($bool === 'true' ? 'IS_TRUE' : 'IS_FALSE')
                    . ') return ' . $index . '; ';
            } else {
                return null;
            }
            $labels[$index] = (string)$index;
            $needsLabel = $needsLabel || !$label instanceof Node\Scalar\String_;
            $tests .= 'if (typephp_detail::compareValues<false>(subject, ' . $other . ')) return ' . $index . '; ';
        }
        if (!$labels) {
            return null;
        }
        // Only specialize when every label has the same comparison rules.
        // Zend still handles floats, non-integral numeric strings and mixed labels.
        $direct = '';
        foreach ($fast as $kind => $checks) {
            if (count($checks) !== count($labels)) {
                continue;
            }
            $guard = match ($kind) {
                'string' => 'if (Z_TYPE_P(subject) == IS_STRING) { ',
                'bool' => 'if (Z_TYPE_P(subject) == IS_TRUE || Z_TYPE_P(subject) == IS_FALSE) { ',
                'int' => 'if (Z_TYPE_P(subject) == IS_LONG) { const auto number = Z_LVAL_P(subject); ',
            };
            $direct = $guard . implode('', $checks) . 'return -1; } ';
            if ($kind === 'int') {
                $tests = 'zend_long number; if (Z_TYPE_P(subject) == IS_STRING && is_numeric_string('
                    . 'Z_STRVAL_P(subject), Z_STRLEN_P(subject), &number, nullptr, false) == IS_LONG) { '
                    . implode('', $checks) . 'return -1; } ' . $tests;
            }
        }
        return [$labels, $direct, ($needsLabel ? 'zval label; ' : '') . $tests];
    }

    private function nativeSwitchCaseValue(Node\Expr $condition): ?int
    {
        if ($condition instanceof Node\Scalar\Int_) {
            return $this->bigintTypes ? null : $condition->value;
        }
        if (!$condition instanceof Node\Expr\ClassConstFetch || !$this->isHoistSafeClassConstFetch($condition)) {
            return null;
        }
        [, $before, $after] = $this->captureStmtLines(fn() => $this->parseClassConstFetch($condition));
        if ($before !== [] || $after !== [] || $this->getLoweredExpressionType($condition) !== Type::INT) {
            return null;
        }
        $constant = $condition->getAttribute('nativeConst');
        // Reuse the side-effect-free numeric evaluator. Constants requiring
        // class/namespace lookup or other runtime work remain on the fallback.
        return $constant?->valueExpr !== null ? $this->constantIntValue($constant->valueExpr) : null;
    }

    private function parseDynamicSwitchCases(Node\Stmt\Switch_ $v, string $tmp_var, string $type): string
    {
        $switchTarget = $this->genTmpVarName();
        $switchMatched = $this->genTmpVarName();
        $code = $this->getIndent() . 'int ' . $switchTarget . ' = -1;' . PHP_EOL;
        $code .= $this->getIndent() . 'bool ' . $switchMatched . ' = false;' . PHP_EOL;
        $caseConds = [];
        $caseGroups = [];
        $hasDefault = false;
        $defaultTarget = null;
        foreach ($v->cases as $case) {
            if (empty($case->cond)) {
                $hasDefault = true;
            } else {
                $caseConds[] = $case->cond;
            }
            $stmts = $case->stmts;
            if (empty($stmts)) {
                continue;
            }
            if (count($stmts) === 1 and $stmts[0] instanceof Node\Stmt\Block) {
                $stmts = $stmts[0]->stmts;
            }
            $lastExpr = end($stmts);
            if (!$this->isReturnExpr($lastExpr)
                and !$this->isExitExpr($lastExpr)
                and !$this->isBreakExpr($lastExpr)
                and !$this->isContinueExpr($lastExpr)
                and !$this->isThrowExpr($lastExpr)
            ) {
                $this->fatalError($case, 'switch case must end with return/break/continue/exit/throw, ' . $lastExpr->getType() . ' given');
            }
            $target = count($caseGroups);
            if ($hasDefault) {
                $defaultTarget = $target;
            }
            $caseGroups[] = [$caseConds, $hasDefault, $stmts];
            $caseConds = [];
            $hasDefault = false;
        }
        if (!empty($caseConds) || $hasDefault) {
            $target = count($caseGroups);
            if ($hasDefault) {
                $defaultTarget = $target;
            }
            $caseGroups[] = [$caseConds, $hasDefault, []];
        }

        foreach ($caseGroups as $groupIndex => [$conds]) {
            if (!empty($conds)) {
                $groupMatched = $this->genTmpVarName();
                $code .= $this->getIndent() . 'bool ' . $groupMatched . ' = false;' . PHP_EOL;
                foreach ($conds as $caseCond) {
                    $this->assertExprCanBeUsedAsValue($caseCond, 'switch case condition');
                    [$caseCondExpr, $caseBeforeStmts, $caseAfterStmts] = $this->captureStmtLines(
                        fn() => $this->parseIdentifier($caseCond),
                    );

                    $code .= $this->getIndent() . 'if (!' . $switchMatched . ' && !' . $groupMatched . ') {' . PHP_EOL;
                    $code .= $this->formatCapturedStmtLines($caseBeforeStmts);
                    if ($caseAfterStmts) {
                        $caseTmpVar = $this->addTmpVar(Type::VAR);
                        $code .= $this->getIndent() . $caseTmpVar . ' = ' . $caseCondExpr . ';' . PHP_EOL;
                        $code .= $this->formatCapturedStmtLines($caseAfterStmts);
                        $caseCondExpr = $caseTmpVar;
                    }
                    if ($type === Type::BOOL) {
                        $caseCondExpr = 'php::toBool(' . $caseCondExpr . ')';
                    }
                    $code .= $this->getIndent() . $groupMatched . ' = php::equals(' . $tmp_var . ', ' . $caseCondExpr . ');' . PHP_EOL;
                    $code .= $this->getIndent() . '}' . PHP_EOL;
                }
                $code .= $this->getIndent() . 'if (' . $groupMatched . ') {' . PHP_EOL;
                $code .= $this->getIndent() . $switchMatched . ' = true;' . PHP_EOL;
                $code .= $this->getIndent() . $switchTarget . ' = ' . $groupIndex . ';' . PHP_EOL;
                $code .= $this->getIndent() . '}' . PHP_EOL;
            }
        }
        if ($defaultTarget !== null) {
            $code .= $this->getIndent() . 'if (!' . $switchMatched . ') {' . PHP_EOL;
            $code .= $this->getIndent() . $switchTarget . ' = ' . $defaultTarget . ';' . PHP_EOL;
            $code .= $this->getIndent() . '}' . PHP_EOL;
        }

        foreach ($caseGroups as $groupIndex => [, , $stmts]) {
            $code .= $this->getIndent() . 'if (' . $switchTarget . ' == ' . $groupIndex . ') {' . PHP_EOL;
            $code .= $this->parseBlockStmts($stmts);
            $code .= $this->getIndent() . '}' . PHP_EOL;
        }
        return $code;
    }

}
