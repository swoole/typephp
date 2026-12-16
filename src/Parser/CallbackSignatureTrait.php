<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Syntax\GenericLowering;
use TypePhp\Transform\CompileTimeAttribute;
use TypePhp\Type;

/** A fixed, statically verified signature over the existing Zend callable ABI. */
trait CallbackSignatureTrait
{
    protected function parseCallbackSignature(Node\Param $param): ?array
    {
        $attribute = CompileTimeAttribute::find($param, GenericLowering::SIGNATURE_ATTRIBUTE);
        if ($attribute === null) {
            return null;
        }
        if (!$attribute->args || !$param->type instanceof Node\Identifier || $param->type->name !== 'callable'
            || $param->byRef || $param->variadic || $param->default !== null || $param->isPromoted()) {
            $this->fatalError($param, 'std::func requires a simple callable parameter');
        }
        $types = [];
        foreach ($attribute->args as $index => $arg) {
            if (!$arg->value instanceof Node\Scalar\String_ || $arg->name !== null || $arg->unpack) {
                $this->fatalError($arg, 'Invalid std::func signature');
            }
            $types[] = $this->callbackType($arg->value, $arg->value->value, $index === 0);
        }
        $result = array_shift($types);
        return ['params' => $types, 'result' => $result];
    }

    private function callbackType(Node $node, string $name, bool $result): string
    {
        $name = strtolower($name);
        if ($name === 'void' && $result) {
            return Type::VOID;
        }
        if (!in_array($name, ['int', 'string', 'bool', 'float', 'array', 'object', 'mixed'], true)) {
            $this->fatalError($node, 'Unsupported std::func type ' . $name);
        }
        return $this->zendTypeMap[$name];
    }

    private function closureSignature(Expr\ArrowFunction|Expr\Closure $closure): array
    {
        if ($closure->byRef || !$closure->returnType instanceof Node\Identifier || $this->closureContainsYield($closure)) {
            $this->fatalError($closure, 'std::func requires an explicit fixed callback signature');
        }
        $params = [];
        foreach ($closure->params as $param) {
            if (!$param->type instanceof Node\Identifier || $param->byRef || $param->variadic || $param->default !== null) {
                $this->fatalError($param, 'std::func requires explicitly typed fixed value parameters');
            }
            $params[] = $this->callbackType($param, $param->type->name, false);
        }
        return ['params' => $params, 'result' => $this->callbackType($closure, $closure->returnType->name, true)];
    }

    protected function checkCallbackArgument(Node\Arg $arg, array $signature): void
    {
        $value = $arg->value;
        $actual = null;
        if ($value instanceof Expr\Closure || $value instanceof Expr\ArrowFunction) {
            $actual = $this->closureSignature($value);
        } elseif ($value instanceof Expr\Variable && is_string($value->name)) {
            $actual = $this->context->callbackSignatures[$this->parseVariable($value)] ?? null;
        } elseif ($value instanceof Expr\FuncCall && $value->isFirstClassCallable()
            && $value->name instanceof Node\Name && ($function = $this->resolveCalledFunctionDef($value))) {
            if ($function->returnTypeUndeclared || $function->returnNullable || $function->returnsByRef
                || $function->returnTypeCheck || $function->returnClass !== '' || $function->generator
                || $this->functionRequiresNativeAbi($function)) {
                $this->fatalError($value, 'std::func requires a fixed callback return type');
            }
            $params = [];
            foreach ($function->argInfoList as $param) {
                if ($param->undeclared || $param->byRef || $param->variadic || $param->nullable
                    || $param->typeCheck || $param->declaredClass !== '' || $param->stdContainer !== null
                    || $param->defaultExpr !== null) {
                    $this->fatalError($value, 'std::func requires explicitly typed fixed value parameters');
                }
                $params[] = $param->type;
            }
            $actual = ['params' => $params, 'result' => $function->returnType];
        }
        if ($actual !== $signature || $arg->unpack) {
            $this->fatalError($arg, 'std::func requires a statically known matching callback signature');
        }
    }

    protected function parseSignedCallbackCall(Expr\FuncCall $call, string $name, array $signature): string
    {
        if (count($call->args) !== count($signature['params'])) {
            $this->fatalError($call, 'std::func argument count does not match its signature');
        }
        foreach ($call->args as $index => $arg) {
            if (!$arg instanceof Node\Arg || $arg->name !== null || $arg->unpack || $arg->byRef) {
                $this->fatalError($call, 'std::func requires positional value arguments');
            }
            $expected = $signature['params'][$index];
            $actual = Type::getReferencedType($this->detectTypeOfExpr($arg->value));
            if (($expected !== Type::VAR && $actual !== $expected)
                || $this->isNativeObjectClass($this->detectClassOfExpr($arg->value))) {
                $this->fatalError($arg, 'std::func argument type does not match its signature');
            }
        }
        $args = $call->args ? ', ' . $this->parseCallArgs($call->args) : '';
        $code = 'typephp_call_cached(' . $name . ', ' . $this->getFunctionCallCache() . $args . ')';
        $call->setAttribute(self::ATTR_LOWERED_TYPE, $signature['result']);
        return $signature['result'] === Type::VOID ? '(void) ' . $code
            : $this->convertRuntimeCallResult($signature['result'], $code);
    }
}
