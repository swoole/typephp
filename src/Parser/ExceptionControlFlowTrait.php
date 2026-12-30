<?php
/**
 * This file is part of TypePHP.
 *
 * Lowers throw and try/catch/finally control flow.
 */

namespace TypePhp\Parser;

use TypePhp\Entity\FunctionDef;
use TypePhp\Type;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Generator\Symbol;
use TypePhp\Transform\FinallyLowering;

trait ExceptionControlFlowTrait
{
    // Keep ordinary calls on the throwing ABI. A direct caller with an
    // immediately enclosing catch may request the constructed object instead.
    protected function canSplitThrowFactory(Node\Stmt\Function_ $node, FunctionDef $function): bool
    {
        if ($this->debug || $this->isWasiTarget() || $node->attrGroups || count($node->stmts) !== 1
            || !$node->stmts[0] instanceof Node\Stmt\Expression
            || !$node->stmts[0]->expr instanceof Expr\Throw_
            || $function->returnTypeCheck || $function->containerReturn || $function->callbackReturn
            || !in_array($function->returnType, [Type::VAR, Type::VOID], true)) {
            return false;
        }
        $new = $node->stmts[0]->expr->expr;
        if (!$new instanceof Expr\New_ || !$new->class instanceof Node\Name) {
            return false;
        }
        // The transfer must not move any observable cleanup across the throw.
        foreach ($function->argInfoList as $param) {
            if ($param->byRef || $param->variadic || $param->nullable || $param->typeCheck
                || !$this->isStrictScalarType($param->type)) {
                return false;
            }
        }
        $parameters = array_column($function->argInfoList, 'phpName');
        foreach ($new->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef || $arg->name
                || !($arg->value instanceof Node\Scalar\String_ || $arg->value instanceof Node\Scalar\Int_
                    || $arg->value instanceof Expr\Variable && in_array($arg->value->name, $parameters, true))) {
                return false;
            }
        }
        return true;
    }

    private function isTerminalThrowCall(Expr $expr): bool
    {
        if (!$expr instanceof Expr\FuncCall || !$expr->name instanceof Node\Name || $expr->isFirstClassCallable()) {
            return false;
        }
        foreach ($expr->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef || $arg->name
                || !($arg->value instanceof Node\Scalar\String_ || $arg->value instanceof Node\Scalar\Int_
                    || $arg->value instanceof Expr\Variable && is_string($arg->value->name))) {
                return false;
            }
        }
        $target = $this->resolveStaticFunctionCallTarget($expr->name);
        $native = $this->findNativeFunction($target['nativeLookup']);
        if (!$native) {
            return false;
        }
        $callee = $this->getFunction($native);
        return $callee->throwFactory && $callee->sourceFile === $this->file
            && count($callee->argInfoList) === count($expr->args)
            && !$this->shouldUseDynamicCallForNativeArgs($native, $expr->args);
    }

    protected function parseThrow(mixed $expr): string
    {
        if ($this->method === '__destruct') {
            $this->warning($expr, "Throwing exception in {$this->getFullClassName()}::__destruct() may cause memory leak");
        }
        $class = $this->detectDeclaredClassOfExpr($expr->expr);
        if ($this->isNativeObjectClass($class)) {
            $this->fatalError($expr, 'Native objects cannot be thrown as Zend exceptions');
        }
        $type = $this->detectTypeOfExpr($expr->expr);
        // A method call with a class return declaration is represented by a
        // php::Variant on the dynamic path, but it is still statically known
        // to be an object. Let throwValue() preserve that runtime value and
        // perform Zend's ordinary Throwable validation.
        if ($type !== Type::VAR && $type !== Type::OBJECT && $class === '') {
            $this->fatalError($expr, 'Can only throw objects');
        }

        [$ex, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr->expr);
        $this->appendCapturedStmtLinesToContext($beforeStmts);
        $factory = $this->functionDef?->throwFactory && !$this->context->inClosure;
        if ($afterStmts) {
            // Evaluate and retain the exception before releasing its receiver
            // or other operand temporaries. Cleanup after throw is unreachable.
            $tmpVar = $this->addTmpVar($factory ? Type::OBJECT : Type::VAR);
            $this->addBeforeStmtLine($tmpVar . ' = ' . $ex . ';');
            $this->appendCapturedStmtLinesToContext($afterStmts);
            return $factory ? 'return ' . $tmpVar : 'php::throwValue(php::takeValue(' . $tmpVar . '))';
        }
        if ($factory) {
            return 'return ' . $ex;
        }
        if ($this->isNewExpr($expr->expr)
            || ($this->isVarExpr($expr->expr) && $type === Type::OBJECT)) {
            if (($target = $expr->getAttribute('localThrowTarget')) !== null) {
                return $target . ' = typephp_throw_to_catch(' . $ex . ')';
            }
            return 'php::throwException(' . $ex . ')';
        }
        return 'php::throwValue(' . $ex . ')';
    }

    protected function parseStatementBlock(Node\Stmt\Block $block): string
    {
        $returns = $block->getAttribute(FinallyLowering::ATTR_NATIVE_RETURNS);
        if (!$returns) {
            return $this->parseStmts($block->stmts);
        }
        // A saved container must survive the finally body, including nested
        // catches, but leave the root list on every exit from this region.
        return '{' . PHP_EOL . $this->withIndentedBlock(function () use ($block, $returns): string {
            $code = '';
            foreach ($returns as $name) {
                $code .= $this->getIndent() . $this->genNativeStdContainerLocal($name, $this->functionDef->containerReturn) . PHP_EOL;
            }
            return $code . $this->parseStmts($block->stmts);
        }) . $this->getIndent() . '}';
    }

    protected function parseTryCatch(mixed $v): string
    {
        if ($v->finally !== null) {
            $lowering = new FinallyLowering(
                fn () => $this->genTmpVarName(),
                !$this->context->inClosure && ($this->functionDef?->returnsByRef ?? false),
                !$this->context->inClosure && isset($this->functionDef->containerReturn['nativeResult']),
            );
            return $this->parseStmts($lowering->lower($v, $this->context->breakableDepth));
        }
        $code = $this->parseBeforeStmtLines();
        $exVar = $this->genTmpVarName();
        $this->addLocalVar($exVar, Type::VAR);
        $stmts = $v->stmts;
        $last = array_key_last($stmts);
        $tail = $last === null ? null : $stmts[$last];
        // A terminal throw always transfers to this dispatch, including when
        // evaluating its operand throws. No cleanup or finally may be skipped.
        $direct = !$this->debug && !$this->isWasiTarget() && !$this->inGeneratorBody
            && $tail instanceof Node\Stmt\Expression
            && (($tail->expr instanceof Expr\Throw_ && $tail->expr->expr instanceof Expr\New_)
                || $this->isTerminalThrowCall($tail->expr));
        if ($direct) {
            $stmts[$last] = clone $tail;
            $stmts[$last]->expr = clone $tail->expr;
            $stmts[$last]->expr->setAttribute('localThrowTarget', $exVar);
        }

        [$body, $cleanup] = $this->context->captureNativeExceptionCleanups(fn() => $this->parseBlockStmts($stmts));
        $code .= 'try {' . PHP_EOL . $body;
        $code .= $this->getIndent() . '} catch (zend_object *) {' . PHP_EOL;
        $code .= $this->withIndentedBlock(function () use ($exVar, $v, $direct, $cleanup): string {
            $code = $this->getIndent() . $exVar . ' = php::catchException();' . PHP_EOL;
            // A throw bypasses the statement's normal postamble. Only reset
            // compiler temporaries, never the caller's destination or arguments.
            $code .= $this->formatCapturedStmtLines($cleanup);
            return $direct ? $code : $code . $this->parseCatchDispatch($v->catches, $exVar);
        });
        $code .= $this->getIndent() . '}';
        if ($direct) {
            $code .= PHP_EOL . $this->getIndent() . '{' . PHP_EOL;
            $code .= $this->withIndentedBlock(fn() => $this->parseCatchDispatch($v->catches, $exVar));
            $code .= $this->getIndent() . '}';
        }
        return $code;
    }

    private function parseCatchDispatch(array $catches, string $exVar): string
    {
        $code = '';
        if ($catches) {
            $catchMatched = $this->genTmpVarName();
            $code .= $this->getIndent() . 'bool ' . $catchMatched . ' = false;' . PHP_EOL;
            foreach ($catches as $catch) {
                $code .= $this->parseCatch($catch, $exVar, $catchMatched) . PHP_EOL;
            }
        }
        $rethrow = $this->inGeneratorBody
            ? 'typephp_fiber_rethrow(' . $exVar . ');'
            : 'php::throwException(php::Object(' . $exVar . '));';
        $code .= $this->getIndent() . 'if (' . $exVar . ') {' . PHP_EOL;
        $code .= $this->withIndentedBlock(fn() => $this->getIndent() . $rethrow . PHP_EOL);
        $code .= $this->getIndent() . '}' . PHP_EOL;
        return $code;
    }

    protected function parseCatch(Node\Stmt\Catch_ $catch, string $exVar, string $catchMatched): string
    {
        $types = $catch->types;
        $var = $catch->var ? $this->parseIdentifier($catch->var) : '';
        if ($var !== '' && !$this->hasVar($var)) {
            $this->addLocalVar($var, Type::OBJECT);
        }

        $code = $this->parseBeforeStmtLines();
        $code .= $this->getIndent() . 'if (!' . $catchMatched . ' && ' . $exVar . ' && ';
        $conditions = [];
        foreach ($types as $type) {
            if ($this->isNameExpr($type) or $this->isFullNameExpr($type)) {
                $class = $this->getNamespacedClassName($this->parseIdentifier($type));
                $ce = $this->getClassEntryPtr($class);
                $conditions[] = Symbol::instanceOf_() . '(' . $exVar . ', ' . $ce . ')';
            } else {
                $this->fatalError($type, 'Unsupported catch type');
            }
        }

        $code .= '(' . implode(' || ', $conditions) . ')) {' . PHP_EOL;
        $code .= $this->withIndentedBlock(function () use ($catchMatched, $exVar, $var, $catch): string {
            $code = $this->getIndent() . $catchMatched . ' = true;' . PHP_EOL;
            if ($var !== '') {
                $code .= $this->getIndent() . $var . ' = ' . $exVar . ';' . PHP_EOL;
            }
            $code .= $this->getIndent() . "{$exVar} = php::null;" . PHP_EOL;
            $code .= $this->parseStmts($catch->stmts);
            return $code;
        });
        $code .= $this->getIndent() . '}';

        return $code;
    }

}
