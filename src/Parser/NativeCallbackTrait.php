<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Analysis\NativeCallbackInitialization;
use TypePhp\Type;

/**
 * A callback whose signature mentions a Native class must never acquire a zval.
 * Reuse the local lambda ABI for Zend values and pass Native pointers directly.
 */
trait NativeCallbackTrait
{
    protected function assertCallbackCanEnterZend(Expr\Variable $expr): void
    {
        if ($this->context->callbackSignatures && is_string($expr->name)
            && $this->isNativeCallback($this->context->callbackSignatures[$this->escapeVarName($expr->name)] ?? null)) {
            $this->fatalError($expr, 'Native callbacks cannot cross a Zend boundary');
        }
    }

    protected function nativeCallbackType(?array $signature): ?string
    {
        if (!$this->isNativeCallback($signature)) {
            return null;
        }
        $params = [];
        foreach ($signature['params'] as $index => $parameter) {
            $params[] = Type::isAnyRefType($parameter)
                ? Type::REF . ' &' : $this->callbackSlotType($signature, $index + 1);
        }
        return 'std::function<' . $this->callbackSlotType($signature, 0) . '(' . implode(', ', $params) . ')>';
    }

    private function callbackSlotType(array $signature, int $slot): string
    {
        $class = $signature['classes'][$slot] ?? '';
        return $this->isNativeObjectClass($class) ? $this->getNativeObjectPointerType($class) : Type::VAR;
    }

    protected function parseNativeCallbackAssignment(Expr $left, Expr $right): ?string
    {
        $local = $left instanceof Expr\Variable && is_string($left->name);
        $signature = $local ? $this->context->callbackSignatures[$this->parseVariable($left)] ?? null
            : $this->callbackPropertySignature($left);
        $type = $this->nativeCallbackType($signature);
        if ($type === null) {
            return null;
        }
        if ($local) {
            $name = $this->parseWritableIdentifier($left);
            if (!$this->hasVar($name)) {
                $this->addLocalVar($name, $type);
            }
            if ($this->getRawVarType($name) !== $type && !$this->hasArgument($name)) {
                $this->fatalError($left, 'Native callbacks require dedicated typed storage');
            }
        } else {
            $this->preparePropertyWriteTarget($left);
            $name = $left instanceof Expr\StaticPropertyFetch
                ? $this->parseStaticPropertyFetch($left) : $this->parsePropertyFetchUpdate($left);
        }
        return $name . ' = ' . $this->parseNativeCallbackValue($right, $signature);
    }

    private function nativeCallbackArm(Expr $body, array $signature): string
    {
        $type = $this->nativeCallbackType($signature);
        if ($body instanceof Expr\Throw_ || $body instanceof Expr\Exit_) {
            return $this->formatMatchReturn($body, '', $type);
        }
        [$value, $before, $after] = $this->captureStmtLines(fn() => $this->parseNativeCallbackValue($body, $signature));
        $code = $this->formatCapturedStmtLines($before);
        if ($after) {
            $tmp = $this->genTmpVarName();
            $code .= "$type $tmp = $value;" . PHP_EOL . $this->formatCapturedStmtLines($after);
            $value = $tmp;
        }
        return $code . "return $value;" . PHP_EOL;
    }

    private function nativeCallbackSlot(Expr $value): string
    {
        return $value instanceof Expr\StaticPropertyFetch
            ? $this->parseStaticPropertyFetch($value) : $this->parsePropertyFetch($value);
    }

    protected function parseNativeCallbackValue(Expr $value, array $signature): string
    {
        if ($this->callbackValueSignature($value, $signature) !== $signature) {
            $this->fatalError($value, 'Native std::func requires a statically known matching callback signature');
        }
        if ($value instanceof Expr\Match_) {
            return $this->parseMatch($value, $signature);
        }
        if ($value instanceof Expr\Ternary && $value->if !== null) {
            $condition = $this->genConditionWithCapturedStmts($value->cond, 'if ');
            $yes = $this->nativeCallbackArm($value->if, $signature);
            $no = $this->nativeCallbackArm($value->else, $signature);
            return '[&]() -> ' . $this->nativeCallbackType($signature) . " { $condition $yes } else { $no } }()";
        }
        if ($value instanceof Expr\BinaryOp\Coalesce) {
            $left = $value->left;
            if ($this->isNull($left)) {
                return $this->parseNativeCallbackValue($value->right, $signature);
            }
            $slot = $left instanceof Expr\PropertyFetch || $left instanceof Expr\StaticPropertyFetch
                ? $this->nativeCallbackSlot($left) : $this->parseNativeCallbackValue($left, $signature);
            $tmp = $this->genTmpVarName();
            $fallback = $this->nativeCallbackArm($value->right, $signature);
            return '[&]() -> ' . $this->nativeCallbackType($signature)
                . " { auto $tmp = $slot; if ($tmp) return $tmp; $fallback }()";
        }
        if ($value instanceof Expr\Variable) {
            $name = $this->parseVariable($value);
            if (!$this->hasArgument($name)) {
                $flow = $this->context->callbackInitialization[$name]
                    ??= new NativeCallbackInitialization($value->name, $this->context->callbackStatements);
                if (!$flow->canRead($value)) {
                    $this->fatalError($value, 'Native callback may be uninitialized');
                }
            }
            return $name;
        }
        if ($value instanceof Expr\PropertyFetch || $value instanceof Expr\StaticPropertyFetch) {
            $slot = $this->nativeCallbackSlot($value);
            // Check initialization once, before evaluating any call arguments.
            $tmp = $this->addTmpVar($this->nativeCallbackType($signature));
            $this->addBeforeStmtLine($tmp . ' = ' . $slot . ';');
            $this->addBeforeStmtLine('if (!' . $tmp . ') php::throwError("Uninitialized Native callback property");');
            return $tmp;
        }
        if ($value instanceof Expr\ArrowFunction || $value instanceof Expr\Closure) {
            $this->assertNoNativeThisCapture($value);
            $uses = $this->collectClosureUses($value);
            foreach ($uses as $use) {
                if ($use->byRef) {
                    $this->fatalError($use, 'Native callbacks cannot capture variables by reference');
                }
            }
            $plan = $this->buildNativeLocalClosureCapturePlan($uses, $value);
            if ($plan === null) {
                $this->fatalError($value, 'Native callbacks only support by-value captures of Zend values');
            }
            return $this->genLocalLambda($value, $plan, $signature);
        }
        if ($value instanceof Expr\CallLike && $this->resolveCalledFunctionDef($value)?->callbackReturn === $signature) {
            return match (true) {
                $value instanceof Expr\FuncCall => $this->parseFuncCall($value),
                $value instanceof Expr\StaticCall => $this->parseStaticCall($value),
                $value instanceof Expr\MethodCall => $this->parseMethodCall($value),
            };
        }
        $this->fatalError($value, 'Native callbacks cannot be recovered from Zend values');
    }

    protected function parseNativeCallbackReturn(Node\Stmt\Return_ $return, string $class): string
    {
        $value = $return->expr;
        if ($value === null || !$this->isObjectClassStaticallyAssignableTo($this->detectDeclaredClassOfExpr($value), $class)) {
            $this->fatalError($return, 'Native callback return type does not match its signature');
        }
        $code = $this->parseOrderedOperand($value, false);
        return 'return ' . $this->requireCallbackObject($value, $class, $code) . ';';
    }

    private function requireCallbackObject(Expr $value, string $class, string $code): string
    {
        return $this->isNativeObjectExpressionKnownNonNull($value)
            ? $code : 'php::nativeRequireObject(' . $code . ', ' . $this->genCharPtr($class, true) . ')';
    }

    private function emitNativeCallbackCall(Expr\FuncCall $call, string $target, array $signature): string
    {
        $arguments = [];
        foreach ($call->args as $i => $arg) {
            if (Type::isAnyRefType($signature['params'][$i])) {
                $arguments[] = '*(' . $this->parseReferenceCallArgValue($arg) . ')';
                continue;
            }
            $class = $signature['classes'][$i + 1] ?? '';
            $value = $this->parseOrderedOperand($arg->value, false, true);
            $arguments[] = $this->isNativeObjectClass($class)
                ? $this->requireCallbackObject($arg->value, $class, $value)
                : $this->materializeCallArgValue($arg->value, $value);
        }
        $code = $target . '(' . implode(', ', $arguments) . ')';
        if ($this->isNativeObjectClass($signature['classes'][0] ?? '')) {
            return $code;
        }
        $result = $signature['result'];
        return $result === Type::VOID ? '(void) ' . $code : $this->convertRuntimeCallResult($result, $code);
    }
}
