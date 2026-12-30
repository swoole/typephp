<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Generator;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeAbstract;
use TypePhp\Entity\ArgInfo;
use TypePhp\Entity\FunctionDef;
use TypePhp\Exception\PlaceHolder;
use TypePhp\Resolver\Reflection;
use TypePhp\Syntax\AsyncLowering;
use TypePhp\Type;

trait CallArgumentGenerator
{
    /** Guard against a broken lowering path producing an unbounded call. */
    private const CALL_ARGUMENT_LIMIT = 65_536;

    private function argInfoAcceptsCallable(?ArgInfo $argInfo): bool
    {
        return $argInfo?->acceptsCallable ?? false;
    }

    private function reflectionTypeAcceptsCallable(?\ReflectionType $type): bool
    {
        if ($type instanceof \ReflectionNamedType) {
            return strcasecmp($type->getName(), 'callable') === 0;
        }
        if ($type instanceof \ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($this->reflectionTypeAcceptsCallable($member)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function callArgumentAcceptsCallable(
        string $funcName,
        string $className,
        int $index,
        ?string $argName,
    ): bool {
        if ($funcName === '') {
            return false;
        }

        $argInfo = $argName === null
            ? $this->getAotCallArgInfo($funcName, $className, $index)
            : $this->getAotCallArgInfoByName($funcName, $className, $argName);
        if ($argInfo !== null) {
            return $this->argInfoAcceptsCallable($argInfo);
        }

        if ($className !== '') {
            if ($className === self::DYNAMIC_CALLED_CLASS) {
                return false;
            }
            $class = Reflection::getClass($className);
            if ($class === null || !$class->hasMethod($funcName)) {
                return false;
            }
            $parameters = $class->getMethod($funcName)->getParameters();
        } else {
            $function = Reflection::getFunction($funcName);
            if ($function === null) {
                return false;
            }
            $parameters = $function->getParameters();
        }

        $variadic = null;
        foreach ($parameters as $parameterIndex => $parameter) {
            if ($parameter->isVariadic()) {
                $variadic = $parameter;
            }
            if (($argName !== null && $parameter->getName() === $argName)
                || ($argName === null && $parameterIndex === $index)
            ) {
                return $this->reflectionTypeAcceptsCallable($parameter->getType());
            }
        }

        return $argName === null
            && $variadic !== null
            && $this->reflectionTypeAcceptsCallable($variadic->getType());
    }

    private function normalizeBareFunctionCallableArgument(
        Node\Arg $arg,
        bool $acceptsCallable,
    ): Node\Arg {
        if (!$acceptsCallable
            || $arg->unpack
            || !$arg->value instanceof Expr\ConstFetch
        ) {
            return $arg;
        }

        $function = $this->resolveBareCallableFunctionName($arg->value);
        if ($function === null) {
            return $arg;
        }

        $normalized = clone $arg;
        $normalized->value = new Node\Scalar\String_(
            $function,
            $arg->value->getAttributes(),
        );
        return $normalized;
    }

    protected function parseNativeCallArgs(
        array $callArgs,
        string $nativeFunc,
        int $parameterOffset = 0,
        bool $deferTrailingDefaults = false,
        bool $materializeTrailingDefaults = false,
    ): string {
        $this->assertCallArgumentLimit($callArgs);
        // Pending after-lines that predate this call (short-circuit captures,
        // assignment heads) mark the boundary of the region this call's
        // cleanup must stay inside: capture keeps cleanup suffixes by count,
        // so a line before this baseline can be flushed in another scope
        // than the guard declaration queued below.
        return $this->context->withTypedRefBridgeScope(function () use ($callArgs, $nativeFunc, $parameterOffset, $deferTrailingDefaults, $materializeTrailingDefaults): string {
            $afterStmtStart = $this->context->statements->afterCount();
            $functionDef = $this->getFunction($nativeFunc);
            $providedArgs = [];
            $defaultArgs = [];
            $sourceArgs = [];
            $variadicArgCount = 0;
            $hasNamedArg = false;
            $argNameIndex = $this->getFunctionArgNameIndex($functionDef);
            $variadicArgIndex = $this->getVariadicArgIndex($functionDef);
            // Reorder the named arguments into their declared positions
            foreach ($callArgs as $i => $arg) {
                if ($this->isPlaceholderExpr($arg)) {
                    throw new PlaceHolder();
                }
                if ($arg->name) {
                    $argName = $arg->name->name;
                    $k = $argNameIndex[$argName] ?? null;
                    if ($k !== null and ($variadicArgIndex === null or $k < $variadicArgIndex)) {
                        if ($k < $parameterOffset) {
                            $this->fatalError($arg, 'Named argument cannot target the extension receiver');
                        }
                        $providedArgs[$k] = true;
                        $sourceArgs[] = [$k, null, $arg];
                    } else {
                        if ($variadicArgIndex === null) {
                            $this->fatalError($arg, "Unknown named argument `{$argName}`");
                        }
                        $sourceArgs[] = [$variadicArgIndex, $argName, $arg];
                        $variadicArgCount++;
                    }
                    $hasNamedArg = true;
                } elseif ($variadicArgIndex !== null and $i + $parameterOffset >= $variadicArgIndex) {
                    $sourceArgs[] = [$variadicArgIndex, null, $arg];
                    $variadicArgCount++;
                } else {
                    $argIndex = $i + $parameterOffset;
                    $providedArgs[$argIndex] = true;
                    $sourceArgs[] = [$argIndex, null, $arg];
                }
            }
            // Fill ABI holes first, but do not sort yet. User expressions must be
            // lowered in source order; sorting raw AST arguments here would also
            // reorder their side effects.
            if ($hasNamedArg) {
                $lastProvidedIndex = $providedArgs === []
                    ? $parameterOffset - 1
                    : max(array_keys($providedArgs));
                if ($deferTrailingDefaults && $variadicArgCount > 0) {
                    $lastProvidedIndex = $variadicArgIndex;
                }
                // Holes left between named arguments must be filled with default arguments
                foreach ($functionDef->argInfoList as $k => $argInfo) {
                    if ($k < $parameterOffset) {
                        continue;
                    }
                    if ($variadicArgIndex !== null and $k === $variadicArgIndex) {
                        continue;
                    }
                    if (!isset($providedArgs[$k])) {
                        // A Native virtual overload must omit a trailing default
                        // so the dynamically selected implementation supplies it.
                        // A named-argument hole before a later argument cannot be
                        // represented by a positional C++ overload without a
                        // presence mask, so reject that uncommon shape explicitly.
                        if ($deferTrailingDefaults && $k > $lastProvidedIndex) {
                            continue;
                        }
                        if ($deferTrailingDefaults) {
                            $this->fatalError(
                                reset($callArgs),
                                'Named calls to Native virtual methods cannot skip an earlier optional parameter',
                            );
                        }
                        if (!$argInfo->hasDefaultValue()) {
                            $errorNode = null;
                            foreach ($callArgs as $a) {
                                if ($a instanceof Node\Arg && $a->name) {
                                    $errorNode = $a;
                                    break;
                                }
                            }
                            $argName = $argInfo->phpName ?: $this->unescapeVarName($argInfo->name);
                            $this->fatalError($errorNode ?? reset($callArgs), 'Named argument `' . $argName . '` is missing default value');
                        }
                        // Defaults are resolved in the declaration scope. Re-parsing
                        // the original AST here would evaluate self/parent/private
                        // class constants in the caller's scope instead.
                        $defaultArgs[$k] = $this->genDefaultArgumentExpr($nativeFunc, $k);
                    }
                }
            }

            // Generated Native C++ class members deliberately do not expose
            // C++ default arguments: PHP defaults belong to the selected PHP
            // declaration, and virtual calls use arity-specific adapters.
            // Direct member/constructor calls therefore materialize every
            // omitted trailing default at the call site.
            if ($materializeTrailingDefaults) {
                foreach ($functionDef->argInfoList as $k => $argInfo) {
                    if ($k < $parameterOffset || isset($providedArgs[$k]) || isset($defaultArgs[$k])) {
                        continue;
                    }
                    if ($argInfo->variadic) {
                        $defaultArgs[$k] = '{}';
                    } elseif ($argInfo->hasDefaultValue()) {
                        $defaultArgs[$k] = $this->genDefaultArgumentExpr($nativeFunc, $k);
                    }
                }
            }

            // If the function only accepts a single variadic parameter and the call
            // supplies no arguments, pass an empty array directly
            if (count($sourceArgs) === 0
                and count($functionDef->argInfoList) === $parameterOffset + 1
                and $functionDef->argInfoList[$parameterOffset]->variadic) {
                return $deferTrailingDefaults ? '' : '{}';
            }

            // A positional literal tail is an ordinary PHP array value. Reuse
            // the request-local template and let writes detach via array COW.
            if ($variadicArgCount && $variadicArgIndex !== null
                && $functionDef->argInfoList[$variadicArgIndex]->undeclared
                && !$functionDef->argInfoList[$variadicArgIndex]->byRef
                && !$this->bigintTypes && !$this->decimalTypes) {
                $items = [];
                foreach (array_slice($sourceArgs, -$variadicArgCount) as [$index, $key, $arg]) {
                    if ($index !== $variadicArgIndex || $key !== null || $arg->unpack || $arg->byRef
                        || !($arg->value instanceof Node\Scalar\Int_ || $arg->value instanceof Node\Scalar\String_
                            || $arg->value instanceof Node\Scalar\Float_)) {
                        $items = [];
                        break;
                    }
                    $items[] = new Node\ArrayItem($arg->value);
                }
                if ($items) {
                    array_splice($sourceArgs, -$variadicArgCount);
                    $defaultArgs[$variadicArgIndex] = $this->parseArray(new Expr\Array_($items));
                }
            }

            $resolvedArgs = [];
            $variadicVar = null;
            $callableName = $functionDef->displayName ?: $functionDef->getNamespacedName();

            // PHP evaluates arguments left to right. A later argument that hoists
            // captured statements while being lowered (an assignment, a call)
            // would execute those side effects before an earlier plain-variable
            // argument is read: `two($j, $j = 5)` must pass the old value of $j.
            // Record the last such argument so every earlier by-value variable
            // read can be snapshotted at its own argument position.
            $lastHoistingSourceIndex = -1;
            foreach ($sourceArgs as $sourceIndex => [, , $arg]) {
                if ($arg instanceof Node\Arg && $this->shouldMaterializeOrderedOperand($arg->value)) {
                    $lastHoistingSourceIndex = $sourceIndex;
                }
            }

            // Evaluate every supplied argument in PHP source order. The resulting
            // expressions/temporaries may then be rearranged safely for the native
            // C++ ABI without changing observable call order.
            foreach ($sourceArgs as $sourceIndex => [$sourceArgIndex, $variadicName, $arg]) {
                $typedParameter = $this->getArgInfoByIndex($functionDef, $sourceArgIndex);
                if ($typedParameter?->callbackSignature !== null) {
                    $this->checkCallbackArgument($arg, $typedParameter->callbackSignature);
                    if (($type = $this->nativeCallbackType($typedParameter->callbackSignature)) !== null) {
                        $tmp = $this->addTmpVar($type);
                        $value = $this->parseNativeCallbackValue($arg->value, $typedParameter->callbackSignature);
                        $this->addBeforeStmtLine($tmp . ' = ' . $value . ';');
                        $this->addAfterStmtLine($tmp . ' = nullptr;');
                        $resolvedArgs[$sourceArgIndex] = $tmp;
                        continue;
                    }
                }
                $this->assertTypedArrayArgument($arg, $typedParameter, $typedParameter?->byRef ?? false, !$functionDef->stub);
                if ($sourceIndex < $lastHoistingSourceIndex
                    && $arg instanceof Node\Arg
                    && !$arg->unpack
                    && $this->shouldSnapshotCallOperand($arg->value)
                ) {
                    $paramInfo = $sourceArgIndex === $variadicArgIndex
                        ? $functionDef->argInfoList[$variadicArgIndex]
                        : $this->getArgInfo($arg, $nativeFunc, $sourceArgIndex);
                    if ($paramInfo !== null && !$paramInfo->byRef) {
                        $snapshot = $this->parseOrderedOperand($arg->value, false, true);
                        $arg = clone $arg;
                        $arg->value = new Expr\Variable($snapshot, $arg->value->getAttributes());
                    }
                }
                if ($sourceArgIndex !== $variadicArgIndex) {
                    $argInfo = $this->getArgInfo($arg, $nativeFunc, $sourceArgIndex);
                    $value = $this->getTypeConvertedArg(
                        $arg, $argInfo, $callableName, $sourceArgIndex,
                        count($sourceArgs) === 1 && count($functionDef->argInfoList) === 1 && !$functionDef->stub,
                    );
                    $resolvedArgs[$sourceArgIndex] = $functionDef->stub
                        ? $this->checkNativeStubArgument($argInfo, $value, $arg->value)
                        : $value;
                    continue;
                }

                $argInfo = $functionDef->argInfoList[$variadicArgIndex];
                // A single unpacked by-value native array is already the ABI
                // value. A by-reference variadic must still separate the source
                // and turn every element into a reference before entering the
                // callee, matching Zend's argument-unpacking semantics.
                if (!$argInfo->byRef && $variadicArgCount === 1 && $arg->unpack && $this->isVarExpr($arg->value)) {
                    $var = $this->parseIdentifier($arg->value);
                    if ($this->getVarType($var) === Type::ARRAY) {
                        $resolvedArgs[$variadicArgIndex] = $var;
                        continue;
                    }
                }

                if ($variadicVar === null) {
                    // Keep the aggregation array in the function preamble
                    // (addTmpVar) so a forward goto can never jump across a
                    // call-site C++ local declaration, and reset it instead.
                    // The reset runs on every evaluation of the call site, so a
                    // call inside a loop aggregates into an empty array every
                    // iteration instead of accumulating arguments.
                    $variadicVar = $this->addTmpVar(Type::ARRAY);
                    $this->addBeforeStmtLine($variadicVar . '.unset();');
                    if ($argInfo->byRef) {
                        // The aggregation array owns the second reference to
                        // every caller slot. Release it before every
                        // RefWrap::commit() of this call — including bridges
                        // already queued for fixed by-ref parameters lowered
                        // before the variadic. Committing while the second
                        // reference is alive trips the typed-reference escape
                        // check. Splice at this call's entry baseline, not at
                        // index 0: capture helpers split cleanup statements by
                        // count, and the cleanup must stay in the same region
                        // as the guard declaration. Everything there still
                        // runs after the call, and the guard destructor still
                        // releases during C++ exception unwinding into a PHP
                        // catch block.
                        $cleanupGuard = $this->genTmpVarName();
                        $this->addBeforeStmtLine('php::ArrayCleanupGuard ' . $cleanupGuard
                            . '{' . $variadicVar . '};');
                        $this->context->statements->insertAfter(
                            $afterStmtStart,
                            [$cleanupGuard . '.cleanup();'],
                        );
                    }
                }
                if ($arg->unpack) {
                    $method = $argInfo->byRef ? 'mergeReferences' : 'merge';
                    $this->addBeforeStmtLine($variadicVar . '.' . $method
                        . '(' . $this->parseArrayArg($arg) . ');');
                } elseif ($variadicName !== null) {
                    $value = $this->getTypeConvertedArg($arg, $argInfo, $callableName, $variadicArgIndex);
                    $method = $argInfo->byRef ? 'set' : 'setValue';
                    $this->addBeforeStmtLine($variadicVar . '.' . $method . '('
                        . $this->getLiteralString($variadicName) . ', ' . $value . ');');
                } else {
                    $value = $this->getTypeConvertedArg($arg, $argInfo, $callableName, $variadicArgIndex);
                    $method = $argInfo->byRef ? 'append' : 'appendValue';
                    $this->addBeforeStmtLine($variadicVar . '.' . $method . '(' . $value . ');');
                }
            }

            // Defaults have no caller-side evaluation. Add them after user
            // arguments, then sort only the already-lowered values for the ABI.
            foreach ($defaultArgs as $i => $defaultArg) {
                $resolvedArgs[$i] = $defaultArg;
            }
            if ($variadicVar !== null) {
                $resolvedArgs[$variadicArgIndex] = $variadicVar;
            }
            ksort($resolvedArgs);
            return implode(', ', $resolvedArgs);
        });
    }

    // AsyncLowering captures values before launching a task. Passing a copy to
    // a known reference parameter would silently discard a caller-visible write.
    protected function prepareAsyncCall(Expr\StaticCall $start): Expr\StaticCall
    {
        $task = $start->args[0]->value;
        if ($task instanceof Expr\Closure && $task->getAttribute(AsyncLowering::BLOCK)) {
            // Blocks have no formal parameters. Their body is compiled in its own scope.
            return $start;
        }
        $operands = $start->args[1]->value;
        if (!$task instanceof Expr\ArrowFunction || !$operands instanceof Expr\Array_
            || !$task->expr instanceof Expr\CallLike) {
            throw new \LogicException('Invalid lowered async call');
        }
        $call = $task->expr;
        if ($call instanceof Expr\FuncCall && $call->name instanceof Expr\Variable) {
            // The first operand is the callable before AsyncLowering replaced it.
            $target = $operands->items[0]->value;
            if ($target instanceof Expr\Closure || $target instanceof Expr\ArrowFunction) {
                foreach ($target->params as $param) {
                    if ($param->byRef) {
                        $this->fatalError($param, 'async does not support reference arguments');
                    }
                }
                return $start;
            }
            if ($target instanceof Expr\Variable && is_string($target->name)) {
                $signature = $this->context->callbackSignatures[$this->parseVariable($target)] ?? null;
                foreach ($signature['params'] ?? [] as $type) {
                    if (Type::isAnyRefType($type)) {
                        $this->fatalError($target, 'async does not support reference arguments');
                    }
                }
                if ($signature !== null) {
                    return $start;
                }
            }
        }
        if ($call instanceof Expr\MethodCall) {
            // Resolve the receiver in the caller, before it becomes an untyped parameter.
            $call = clone $call;
            $call->var = $operands->items[0]->value;
        }
        $function = $this->resolveCalledFunctionDef($call);
        $builtin = $call instanceof Expr\FuncCall && $call->name instanceof Node\Name
            ? $this->resolveStaticFunctionCallTarget($call->name)['target'] : null;
        if ($function === null && $builtin === null && $call->getArgs() !== []) {
            return $this->prepareDynamicAsyncCall($start, $call);
        }
        foreach ($call->getArgs() as $index => $arg) {
            if ($function !== null) {
                if ($arg->unpack) {
                    // A spread can supply several parameters, including named
                    // ones. Checking only the first slot misses later writes.
                    foreach (array_slice($function->argInfoList, $index) as $parameter) {
                        if ($parameter->byRef) {
                            $this->fatalError($arg, 'async does not support reference arguments');
                        }
                    }
                }
                $parameter = $arg->name === null
                    ? $this->getArgInfoByIndex($function, $index)
                    : $this->findParameterByName($function, $arg->name->name);
                $byRef = $parameter?->byRef;
            } elseif ($builtin !== null) {
                if ($arg->unpack) {
                    foreach (array_slice(Reflection::getFunction($builtin)?->getParameters() ?? [], $index) as $parameter) {
                        if ($parameter->isPassedByReference()) {
                            $this->fatalError($arg, 'async does not support reference arguments');
                        }
                    }
                }
                $byRef = $arg->name === null
                    ? $this->isReferenceArgument($builtin, '', $index)
                    : $this->isReferenceNamedArgument($builtin, '', $arg->name->name);
            } else {
                continue;
            }
            if ($byRef) {
                $this->fatalError($arg, 'async does not support reference arguments');
            }
        }
        return $start;
    }

    // Only unresolved targets need runtime inspection. Refer to captured
    // operands by index so neither the receiver nor the name is evaluated twice.
    private function prepareDynamicAsyncCall(Expr\StaticCall $start, Expr\CallLike $call): Expr\StaticCall
    {
        $target = [];
        if ($call instanceof Expr\MethodCall || $call instanceof Expr\StaticCall) {
            $fixedClass = $call instanceof Expr\StaticCall && $call->class instanceof Node\Name;
            $target[] = new Node\ArrayItem($fixedClass
                ? new Expr\ClassConstFetch($call->class, 'class')
                : new Node\Scalar\Int_(0));
            $target[] = new Node\ArrayItem($call->name instanceof Node\Identifier
                ? new Node\Scalar\String_($call->name->name)
                : new Node\Scalar\Int_($fixedClass ? 0 : 1));
        }
        $keys = [];
        foreach ($call->getArgs() as $index => $arg) {
            $keys[] = new Node\ArrayItem($arg->name !== null
                ? new Node\Scalar\String_($arg->name->name)
                : new Node\Scalar\Int_($arg->unpack ? -1 : $index));
        }
        $checked = clone $start;
        $checked->name = new Node\Identifier('startDynamic');
        $checked->args[] = new Node\Arg(new Expr\Array_($target));
        $checked->args[] = new Node\Arg(new Expr\Array_($keys));
        return $checked;
    }

    protected function isReferenceArgument($funcName, $className, $argIndex): bool
    {
        $argInfo = $this->getAotCallArgInfo($funcName, $className, $argIndex);
        if ($argInfo !== null) {
            return $argInfo->byRef;
        }

        if ($className) {
            // For dynamically called class methods, whether the parameter is
            // passed by reference cannot be determined
            if ($className === self::DYNAMIC_CALLED_CLASS) {
                return false;
            }
            $param = Reflection::getClassMethodParameter($className, $funcName, $argIndex);
        } else {
            $param = Reflection::getFunctionParameter($funcName, $argIndex);
        }

        if ($param) {
            return $param->isPassedByReference();
        }

        // The argument index exceeds the declared range; check whether the last
        // parameter is a by-reference variadic parameter (e.g. &...$rest)
        $variadicParam = Reflection::getVariadicParameter($funcName, $className);
        return $variadicParam !== null && $variadicParam->isPassedByReference();
    }

    protected function getAotCallArgInfo(string $funcName, string $className, int $argIndex): ?ArgInfo
    {
        if ($className !== '') {
            $functionDef = $this->findAotMethodFunctionDef($className, $funcName);
            if ($functionDef === null) {
                return null;
            }
            return $this->getArgInfoByIndex($functionDef, $argIndex);
        }

        if (!$this->hasFunction($funcName)) {
            return null;
        }
        return $this->getArgInfoByIndex($this->getFunction($funcName), $argIndex);
    }

    protected function getAotCallArgInfoByName(string $funcName, string $className, string $argName): ?ArgInfo
    {
        $functionDef = null;
        if ($className !== '') {
            $functionDef = $this->findAotMethodFunctionDef($className, $funcName);
        } elseif ($this->hasFunction($funcName)) {
            $functionDef = $this->getFunction($funcName);
        }

        if ($functionDef === null) {
            return null;
        }

        return $this->findParameterByName($functionDef, $argName);
    }

    private function findParameterByName(FunctionDef $functionDef, string $argName): ?ArgInfo
    {
        $variadicArgInfo = null;
        foreach ($functionDef->argInfoList as $argInfo) {
            if ($argInfo->variadic) {
                $variadicArgInfo = $argInfo;
            }
            if (($argInfo->phpName ?: $this->unescapeVarName($argInfo->name)) === $argName) {
                return $argInfo;
            }
        }
        return $variadicArgInfo;
    }

    /** Resolve a project class or interface method declaration for AOT call arguments. */
    protected function findAotMethodFunctionDef(string $className, string $funcName): ?FunctionDef
    {
        if ($className === self::DYNAMIC_CALLED_CLASS) {
            return null;
        }

        if ($this->hasInterface($className)) {
            return $this->findAotInterfaceMethodFunctionDef($className, $funcName);
        }

        if (!$this->hasClass($className)) {
            return null;
        }

        $classDef = $this->getClass($className);
        while (true) {
            if ($classDef->hasMethod($funcName)) {
                return $classDef->getMethod($funcName)->functionDef;
            }
            if ($classDef->hasAbstractMethod($funcName)) {
                return $classDef->getAbstractMethod($funcName)->functionDef;
            }
            foreach ($classDef->implements as $interface) {
                $functionDef = $this->findAotInterfaceMethodFunctionDef($interface, $funcName);
                if ($functionDef !== null) {
                    return $functionDef;
                }
            }
            if (!$classDef->extends || !$this->hasClass($classDef->extends)) {
                return null;
            }
            $classDef = $this->getClass($classDef->extends);
        }
    }

    /** Resolve a method from an interface or one of its parent interfaces. */
    protected function findAotInterfaceMethodFunctionDef(string $interfaceName, string $funcName): ?FunctionDef
    {
        $pending = [$interfaceName];
        $visited = [];

        while ($pending) {
            $current = array_pop($pending);
            $key = strtolower($current);
            if (isset($visited[$key]) || !$this->hasInterface($current)) {
                continue;
            }
            $visited[$key] = true;

            $interfaceDef = $this->getInterface($current);
            if ($interfaceDef->hasMethod($funcName)) {
                return $interfaceDef->methods[strtolower($funcName)]->functionDef;
            }
            foreach ($interfaceDef->extendsList ?: ($interfaceDef->extends ? [$interfaceDef->extends] : []) as $parent) {
                $pending[] = $parent;
            }
        }

        return null;
    }

    protected function getArgInfoByIndex(FunctionDef $functionDef, int $argIndex): ?ArgInfo
    {
        if (array_key_exists($argIndex, $functionDef->argInfoList)) {
            return $functionDef->argInfoList[$argIndex];
        }
        if ($functionDef->hasVariadicArg()) {
            return $functionDef->argInfoList[array_key_last($functionDef->argInfoList)];
        }
        return null;
    }

    protected function isReferenceNamedArgument(string $funcName, string $className, string $argName): bool
    {
        $argInfo = $this->getAotCallArgInfoByName($funcName, $className, $argName);
        if ($argInfo !== null) {
            return $argInfo->byRef;
        }

        if ($className) {
            if ($className === self::DYNAMIC_CALLED_CLASS) {
                return false;
            }
            $classRef = Reflection::getClass($className);
            if (!$classRef) {
                return false;
            }
            try {
                $params = $classRef->getMethod($funcName)->getParameters();
            } catch (\ReflectionException) {
                return false;
            }
        } else {
            $functionRef = Reflection::getFunction($funcName);
            if (!$functionRef) {
                return false;
            }
            $params = $functionRef->getParameters();
        }

        $variadicParam = null;
        foreach ($params as $param) {
            if ($param->isVariadic()) {
                $variadicParam = $param;
            }
            if ($param->getName() === $argName) {
                return $param->isPassedByReference();
            }
        }
        return $variadicParam !== null && $variadicParam->isPassedByReference();
    }

    private function canBorrowCallTargets(Node ...$targets): bool
    {
        // Nano relies on the caller to keep the closure alive. A reference
        // or a shared binding can also be replaced by the callee itself.
        if ($this->isNanoPolicyMode()) {
            return false;
        }
        foreach ($targets as $target) {
            if ($target instanceof Node\Identifier) {
                continue;
            }
            if (!$target instanceof Expr\Variable || !is_string($target->name) || $this->isSuperGlobal($target->name)) {
                return false;
            }
            $name = $this->parseIdentifier($target);
            if (!$this->hasLocalVar($name) || $this->hasScopeGlobalVar($name) || $this->hasStaticVar($name)
                || Type::isAnyRefType($this->getRawVarType($name)) || !$this->context->canRefineObjectBinding($name)
            ) {
                return false;
            }
        }
        return true;
    }

    /** @param list<Node\Arg|Node\VariadicPlaceholder> $args */
    protected function callArgumentsMayRebindTarget(array $args, Node ...$targets): bool
    {
        foreach ($args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack) {
                return true;
            }
            $value = $arg->value;
            // Check every operand. A cast or overloaded operation can re-enter PHP.
            if ($value instanceof Expr\BinaryOp
                && $this->getNativeType(Type::INT) === Type::INT
                && $this->isPureNativeIntegerExpression($value)
                && $this->canBorrowCallTargets(...$targets)
            ) {
                continue;
            }
            if (!($value instanceof Expr\Variable && is_string($value->name))
                && !$value instanceof Node\Scalar\Int_
                && !$value instanceof Node\Scalar\Float_
                && !$value instanceof Node\Scalar\String_
                && !($value instanceof Expr\ConstFetch && $this->isHoistSafeConstFetch($value))) {
                return true;
            }
        }
        return false;
    }

    protected function snapshotCallOperand(string $value): string
    {
        $snapshot = $this->addTmpVar(Type::VAR);
        $this->materializeStatementTemporary($snapshot, 'php::copyValue(' . $value . ')');
        return $snapshot;
    }

    protected function parseCallArgs(
        array $args,
        string $funcName = '',
        string $className = '',
        bool $separateNamedArgs = true,
        bool $forceArrayArgs = false,
        bool $preserveExistingReferences = false,
        array $callbackParams = [],
    ): string {
        $this->assertCallArgumentLimit($args);
        // Nested calls need independent bridge identities and commit points.
        // Within one call, typed aliases that share a canonical native root
        // must reuse one RefWrap so Zend observes one reference identity.
        return $this->context->withTypedRefBridgeScope(function () use (
            $args, $funcName, $className, $separateNamedArgs, $forceArrayArgs, $preserveExistingReferences, $callbackParams
        ): string {
            $afterStmtStart = $this->context->statements->afterCount();
            $list_args = [];
            $arrayArgsVar = null;
            $argsVar = null;
            $namedArgsVar = null;
            $namedArgs = [];
            $hasNamedArg = false;
            $hasUnpack = false;
            $lastHoistingArgIndex = -1;

            foreach ($args as $argIndex => $sourceArg) {
                if ($sourceArg instanceof Node\Arg
                    && !$sourceArg->unpack
                    && $this->shouldMaterializeOrderedOperand($sourceArg->value)
                ) {
                    $lastHoistingArgIndex = $argIndex;
                }
            }

            if ($forceArrayArgs) {
                $this->ensureCallArrayArgs($arrayArgsVar, $list_args);
            }

            foreach ($args as $i => $arg) {
                if ($this->isPlaceholderExpr($arg)) {
                    throw new PlaceHolder();
                }
                if (isset($callbackParams[$i]) && Type::isAnyRefType($callbackParams[$i])) {
                    $this->addPositionalCallArg($this->parseReferenceCallArgValue($arg), $arrayArgsVar, $list_args, $forceArrayArgs);
                    continue;
                }
                if (!$arg->unpack && $arg->value instanceof Expr\ConstFetch) {
                    $arg = $this->normalizeBareFunctionCallableArgument(
                        $arg,
                        $this->callArgumentAcceptsCallable(
                            $funcName,
                            $className,
                            $i,
                            $arg->name?->name,
                        ),
                    );
                }
                $this->validateTypedArrayDynamicArgument($arg, $funcName, $className, $i);
                $this->assertExprCanBeUsedAsValue($arg->value, 'dynamic call argument');
                if ($arg->unpack) {
                    if ($hasNamedArg) {
                        $this->fatalError($arg, 'Cannot use argument unpacking after named arguments');
                    }
                    $hasUnpack = true;
                    if (!$forceArrayArgs && $separateNamedArgs) {
                        $callArgs = $this->ensureCallArgs($argsVar, $list_args);
                        $this->addBeforeStmtLine($callArgs . '.appendUnpacked(' . $this->parseArrayArg($arg) . ');');
                        if ($arg->getAttribute(self::ATTR_SCOPED_CALLBACK) === 'normalize-unpacked') {
                            $this->addBeforeStmtLine('php::normalizeCallableClass('
                                . $callArgs . ', 0, ' . $this->getCallableScopeExpr() . ');');
                        }
                    } else {
                        $arrayArgs = $this->ensureCallArrayArgs($arrayArgsVar, $list_args);
                        $this->addBeforeStmtLine($arrayArgs . '.merge(' . $this->parseArrayArg($arg) . ');');
                    }
                    continue;
                }
                if ($arg->name !== null) {
                    $hasNamedArg = true;
                    if (!$this->isIdExpr($arg->name)) {
                        $this->fatalError($arg, 'Named argument must be a string');
                    }
                    if (array_key_exists($arg->name->name, $namedArgs)) {
                        $this->fatalError($arg, "Duplicate named argument `{$arg->name->name}`");
                    }
                    $namedArgs[$arg->name->name] = true;
                    $byRef = ($funcName && $this->isReferenceNamedArgument($funcName, $className, $arg->name->name))
                        || ($preserveExistingReferences && $this->isExistingReferenceCallArg($arg));
                    if ($byRef) {
                        $this->assertReadonlyPropertyReferenceForbidden($arg->value, $arg, false);
                    }
                    $value = ($byRef || $this->isStdRefCall($arg->value) || $this->isToRefCall($arg->value))
                        ? $this->parseReferenceCallArgValue($arg)
                        : $this->parseOrderedDynamicCallArgValue($arg, $i, $lastHoistingArgIndex);
                    $value = $this->wrapScopedCallbackArg($arg, $value);
                    if ($separateNamedArgs) {
                        $namedArgsArray = $this->ensureCallNamedArgs($namedArgsVar);
                        $this->addBeforeStmtLine($namedArgsArray . '.set(' . $this->getLiteralString($arg->name->name) . ', ' . $value . ');');
                    } else {
                        $arrayArgs = $this->ensureCallArrayArgs($arrayArgsVar, $list_args);
                        $method = $forceArrayArgs ? 'setValue' : 'set';
                        $this->addBeforeStmtLine($arrayArgs . '.' . $method . '('
                            . $this->getLiteralString($arg->name->name) . ', ' . $value . ');');
                    }
                    continue;
                }
                if ($hasNamedArg) {
                    $this->fatalError($arg, 'Cannot use positional argument after named argument');
                }
                if ($hasUnpack) {
                    $this->fatalError($arg, 'Cannot use positional argument after argument unpacking');
                }
                $byRef = ($funcName && $this->isReferenceArgument($funcName, $className, $i))
                    || ($preserveExistingReferences && $this->isExistingReferenceCallArg($arg));
                if ($byRef) {
                    $this->assertReadonlyPropertyReferenceForbidden($arg->value, $arg, false);
                }
                $scopedCallback = $arg->getAttribute(self::ATTR_SCOPED_CALLBACK);
                if ($scopedCallback !== null) {
                    if ($this->isVarExpr($arg->value)) {
                        $name = $this->parseIdentifier($arg->value);
                        if (!$this->hasVar($name)) {
                            $this->fatalError($arg, 'Undefined variable `$' . $name . '`');
                        }
                    }
                    $value = $this->wrapScopedCallbackArg(
                        $arg,
                        $this->parseOrderedDynamicCallArgValue($arg, $i, $lastHoistingArgIndex),
                    );
                    $this->addPositionalCallArg($value, $arrayArgsVar, $list_args, $forceArrayArgs);
                    continue;
                }
                if ($this->isVarExpr($arg->value)) {
                    $name = $this->parseIdentifier($arg->value);
                    if ($byRef) {
                        if (!$forceArrayArgs && $className === '' && !$preserveExistingReferences
                            && $this->canPassBuiltinArrayRef($arg, $name, $funcName, $i, $args)) {
                            $list_args[] = 'php::BuiltinArrayRef(' . $name . ').arg()';
                        } else {
                            $this->addPositionalCallArg($this->parseArgRefVar($arg, $name), $arrayArgsVar, $list_args, $forceArrayArgs);
                        }
                        continue;
                    }
                    if (!$this->hasVar($name)) {
                        $this->fatalError($arg, 'Undefined variable `$' . $name . '`');
                    }
                } elseif ($this->isPropertyFetch($arg->value)) {
                    if ($byRef) {
                        $this->addPositionalCallArg($this->emitDynamicPropertyFetchRef($arg->value, $arg), $arrayArgsVar, $list_args, $forceArrayArgs);
                        continue;
                    }
                    if ($this->isVarExpr($arg->value->var)) {
                        $objectExpr = $this->parseIdentifier($arg->value->var);
                        if (!$this->hasVar($objectExpr)) {
                            $this->fatalError($arg, 'Undefined variable `$' . $objectExpr . '`');
                        }
                    }
                } elseif ($this->isArrayDimFetch($arg->value) and $this->isVarExpr($arg->value->var)) {
                    $array = $this->parseIdentifier($arg->value->var);
                    if ($array === 'GLOBALS') {
                        $globalVar = $this->parseGlobalsArrayDimFetch($arg->value);
                        // Global variable passed as a by-reference argument
                        if ($byRef) {
                            $ref = $this->addTmpVar(Type::REF);
                            $this->addBeforeStmtLine($ref . ' = ' . $globalVar . '.toReference();');
                            $this->addPositionalCallArg('&' . $ref, $arrayArgsVar, $list_args, $forceArrayArgs);
                        } else {
                            $this->addPositionalCallArg(
                                $this->materializeCallArgValue($arg->value, $globalVar),
                                $arrayArgsVar,
                                $list_args,
                                $forceArrayArgs,
                            );
                        }
                        continue;
                    }
                    if ($this->isVarExpr($arg->value->var) and !$this->hasVar($array)) {
                        $this->fatalError($arg, 'Undefined variable `$' . $array . '`');
                    }
                    if ($byRef) {
                        if ($arg->value->dim === null) {
                            $this->fatalError($arg, 'Array dimension must be a constant expression');
                        }
                        $this->assertStringOffsetWritable($arg->value);
                        $this->addPositionalCallArg($array . '.itemRef(' . $this->identifierToStr($arg->value->dim) . ')', $arrayArgsVar, $list_args, $forceArrayArgs);
                        continue;
                    }
                } elseif ($this->isReferenceWrapperCall($arg->value)) {
                    $inner = $this->unwrapReferenceWrapperCall($arg->value, $arg);
                    if ($this->isVarExpr($inner)) {
                        $name = $this->parseVariable($inner);
                        $arg->value = $inner;
                        $this->addPositionalCallArg($this->parseArgRefVar($arg, $name), $arrayArgsVar, $list_args, $forceArrayArgs);
                        continue;
                    }
                    $expr = $this->expandReferenceWrapperExpr($inner, $arg);
                    if ($expr !== null) {
                        $this->addPositionalCallArg($expr, $arrayArgsVar, $list_args, $forceArrayArgs);
                        continue;
                    }
                    $this->fatalError($arg, 'The std::ref function only accepts a variable, array element, or object property');
                } else {
                    if ($byRef) {
                        if ($this->isScalar($arg->value)) {
                            $this->fatalError($arg, 'The constants cannot be used as an argument for a reference-type parameter');
                        }
                        $tmpRef = $this->genTmpVarName();
                        $this->addLocalVar($tmpRef, Type::REF);
                        $this->addBeforeStmtLine($tmpRef . ' = ' . $this->parseChainedExpr($arg->value, self::OP_REFVAL) . ';');
                        $this->addPositionalCallArg('&' . $tmpRef, $arrayArgsVar, $list_args, $forceArrayArgs);
                        continue;
                    }
                }
                $value = $this->parseOrderedDynamicCallArgValue($arg, $i, $lastHoistingArgIndex);
                $this->addPositionalCallArg($value, $arrayArgsVar, $list_args, $forceArrayArgs);
            }

            if ($argsVar !== null) {
                $result = $namedArgsVar !== null ? $argsVar . ', ' . $namedArgsVar . '.array()' : $argsVar;
            } elseif ($arrayArgsVar !== null) {
                $result = $namedArgsVar !== null ? $arrayArgsVar . ', ' . $namedArgsVar . '.array()' : $arrayArgsVar;
            } else {
                // VarList deduces the fixed argument count and owns contiguous
                // Variant storage, which PHPX passes directly to Zend without a
                // dynamic php::Args allocation. materializeCallArgValue() above
                // ensures that ordinary values do not leave INDIRECT borrows in the
                // list; explicit reference arguments remain references.
                $callArgs = Symbol::varList() . '{' . implode(', ', $list_args) . '}';
                $result = $namedArgsVar !== null ? $callArgs . ', ' . $namedArgsVar . '.array()' : $callArgs;
            }
            $this->scheduleCallArgumentCleanup(
                $afterStmtStart,
                $argsVar,
                $arrayArgsVar,
                $namedArgsVar,
            );
            return $result;
        });
    }

    /** Only a fixed VarList keeps the temporary reference alive through the call. */
    private function canPassBuiltinArrayRef(Node\Arg $arg, string $name, string $function, int $index, array $args): bool
    {
        if ($this->getDirectArrayOperandType($arg->value, $name) !== Type::ARRAY
            || $this->isStdContainer($name) || $this->getTypedArrayDefinition($arg->value) !== null
            || $this->context->getMaterializedExpression($arg->value) !== null
            || !$this->isInternalFunction($function) || $this->hasFunction($function)
            || (Reflection::getFunction($function)?->getExtensionName() !== 'standard' && $function !== 'socket_select')) {
            return false;
        }
        foreach ($args as $argument) {
            if (!$argument instanceof Node\Arg || $argument->unpack || $argument->name !== null) {
                return false;
            }
        }
        // array_multisort interleaves array references and sort flags in
        // untyped parameters. Here the actual argument is a fixed array.
        if ($function === 'array_multisort') {
            return true;
        }
        $type = Reflection::getFunctionParameter($function, $index)?->getType();
        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
            if ($member instanceof \ReflectionNamedType && $member->getName() === 'array') {
                return true;
            }
        }
        return false;
    }

    private function isExistingReferenceCallArg(Node\Arg $arg): bool
    {
        if (!$this->isVarExpr($arg->value)) {
            return $this->isReferenceWrapperCall($arg->value);
        }
        $name = $this->parseIdentifier($arg->value);
        return $this->hasVar($name) && $this->getVarType($name) === Type::REF;
    }

    protected function wrapScopedCallbackArg(Node\Arg $arg, string $value): string
    {
        $mode = $arg->getAttribute(self::ATTR_SCOPED_CALLBACK);
        if ($mode === null || !$this->methodDef) {
            return $value;
        }

        $helper = match ($mode) {
            'normalize' => 'normalizeCallableClass',
            default => 'prepareScopedCallback',
        };
        return 'php::' . $helper . '(' . $value . ', ' . $this->getCallableScopeExpr() . ')';
    }

    protected function ensureCallArgs(?string &$argsVar, array &$listArgs): string
    {
        if ($argsVar === null) {
            $argsVar = $this->genTmpVarName();
            $this->addBeforeStmtLine(Type::ARGS . ' ' . $argsVar . '{' . Symbol::argList() . '{' . implode(', ', $listArgs) . '}};');
            $listArgs = [];
        }
        return $argsVar;
    }

    protected function ensureCallArrayArgs(?string &$arrayArgsVar, array &$listArgs): string
    {
        if ($arrayArgsVar === null) {
            $arrayArgsVar = $this->genTmpVarName();
            $this->addBeforeStmtLine(Type::ARRAY . ' ' . $arrayArgsVar . '{' . implode(', ', $listArgs) . '};');
            $listArgs = [];
        }
        return $arrayArgsVar;
    }

    protected function ensureCallNamedArgs(?string &$namedArgsVar): string
    {
        if ($namedArgsVar === null) {
            $namedArgsVar = $this->genTmpVarName();
            $this->addBeforeStmtLine(Type::ARRAY . ' ' . $namedArgsVar . ';');
        }
        return $namedArgsVar;
    }

    /** Release compiler-owned argument containers before typed-ref commit. */
    private function scheduleCallArgumentCleanup(
        int $afterStmtStart,
        ?string $argsVar,
        ?string $arrayArgsVar,
        ?string $namedArgsVar,
    ): void {
        $cleanup = [];
        if ($argsVar !== null) {
            $cleanup[] = $argsVar . '.clear();';
        }
        if ($arrayArgsVar !== null) {
            $cleanup[] = $arrayArgsVar . '.unset();';
        }
        if ($namedArgsVar !== null) {
            $cleanup[] = $namedArgsVar . '.unset();';
        }
        if ($cleanup !== []) {
            $this->context->statements->insertAfter($afterStmtStart, $cleanup);
        }
    }

    protected function addPositionalCallArg(
        string $value,
        ?string $arrayArgsVar,
        array &$listArgs,
        bool $appendByValue = false,
    ): void {
        if ($arrayArgsVar !== null) {
            $method = $appendByValue ? 'appendValue' : 'append';
            $this->addBeforeStmtLine($arrayArgsVar . '.' . $method . '(' . $value . ');');
        } else {
            $listArgs[] = $value;
        }
    }

    protected function parseCallArgValue(Node\Arg $arg): string
    {
        $this->assertExprCanBeUsedAsValue($arg->value, 'function argument');
        $class = $this->detectClassOfExpr($arg->value);
        if ($class !== '' && $this->isNativeObjectClass($class)) {
            $this->fatalError(
                $arg,
                'Native objects cannot cross a dynamic PHP/ZendVM call boundary'
            );
        }
        // Foo::class is a literal name. It never loads or resolves Foo at runtime.
        if ($arg->value instanceof Expr\ClassConstFetch && $arg->value->name instanceof Node\Identifier
            && strcasecmp($arg->value->name->name, 'class') === 0 && $this->isHoistSafeClassConstFetch($arg->value)
            && $this->context->getMaterializedExpression($arg->value) === null) {
            return $this->parseArg($arg);
        }
        // An immutable literal can initialize its argument slot directly.
        // Its cached template has no receiver or runtime reads to snapshot.
        if ($arg->value instanceof Expr\Array_ && !$this->bigintTypes && !$this->decimalTypes
            && $this->context->getMaterializedExpression($arg->value) === null) {
            $bindings = [];
            if ($this->isCacheableArrayLiteral($arg->value, $bindings)) {
                return $this->parseArg($arg);
            }
        }
        // C++17 evaluates fixed argument array elements from left to right, but a
        // later argument may emit captured prelude statements while being lowered.
        // Those statements are placed before the whole outer call and would
        // overtake an earlier Call left inside the initializer list. Complete
        // each direct Call in a temporary before lowering the next argument.
        $expr = $this->shouldMaterializeOrderedOperand($arg->value)
            ? $this->parseOrderedArg($arg)
            : $this->parseArg($arg);
        return $this->materializeCallArgValue($arg->value, $expr);
    }

    /** Preserve PHP's left-to-right value snapshots when a later argument is hoisted. */
    private function parseOrderedDynamicCallArgValue(
        Node\Arg $arg,
        int $argIndex,
        int $lastHoistingArgIndex,
    ): string {
        if ($argIndex < $lastHoistingArgIndex && $this->shouldSnapshotCallOperand($arg->value)) {
            $expr = $this->parseOrderedOperand($arg->value, false, true);
            return $this->materializeCallArgValue($arg->value, $expr);
        }
        return $this->parseCallArgValue($arg);
    }

    private function shouldSnapshotCallOperand(Expr $value): bool
    {
        // A later pop/remove can invalidate a previously read slot before the call.
        // Native pointers are materialized separately by the Native argument path.
        return $this->isSnapshotableVariableRead($value)
            || ($value instanceof Expr\ArrayDimFetch && $this->isStdContainerExpr($value)
                && $this->getStdArrayDimFetchContainerInfo($value) === null
                && !$this->isNativeObjectClass($this->detectClassOfExpr($value)));
    }

    protected function materializeCallArgValue(NodeAbstract $value, string $expr): string
    {
        // A Native property fetch is a typed C++ pointer, never an INDIRECT
        // zval. Passing it through php::deindirect() would box the pointer as a
        // bool/Variant and break the Native ABI. Dynamic Zend calls reject the
        // value before reaching here; direct Native calls keep it unchanged.
        if ($this->isNativeObjectClass($this->detectClassOfExpr($value))) {
            return $expr;
        }
        // A call that returns by reference yields a live php::Ref aliasing the
        // callee's storage. When such a call feeds a by-value argument, PHP takes
        // a value snapshot at evaluation time (left to right), so later mutations
        // to the aliased storage must not be observable. PHPX argument container
        // constructors preserve explicit references, so dereference into a
        // temporary value at the point of an ordinary by-value call.
        $expr = $this->materializeRefReturnAsValue($value, $expr);
        if (!$this->shouldMaterializeCallArg($value)) {
            return $expr;
        }
        return 'php::deindirect(' . $expr . ')';
    }

    protected function shouldMaterializeCallArg(NodeAbstract $value): bool
    {
        if ($value instanceof Expr\ArrayDimFetch) {
            return !$this->isStdContainerExpr($value);
        }

        return $value instanceof Expr\PropertyFetch
            || $value instanceof Expr\StaticPropertyFetch;
    }

    protected function assertCallArgumentLimit(array $args): void
    {
        if (count($args) <= self::CALL_ARGUMENT_LIMIT) {
            return;
        }
        $this->fatalError(
            $args[self::CALL_ARGUMENT_LIMIT],
            'A function call cannot contain more than 65536 arguments',
        );
    }

    protected function parseReferenceCallArgValue(Node\Arg $arg): string
    {
        if ($this->isReferenceWrapperCall($arg->value)) {
            $arg->value = $this->unwrapReferenceWrapperCall($arg->value, $arg);
        }

        $this->assertNativeObjectReferenceForbidden($arg->value, $arg);

        if ($this->isVarExpr($arg->value)) {
            return $this->parseArgRefVar($arg, $this->parseIdentifier($arg->value));
        }

        if ($this->isPropertyFetch($arg->value)) {
            return $this->emitDynamicPropertyFetchRef($arg->value, $arg);
        }

        if ($this->isArrayDimFetch($arg->value) and $this->isVarExpr($arg->value->var)) {
            $array = $this->parseIdentifier($arg->value->var);
            if ($array === 'GLOBALS') {
                $globalVar = $this->parseGlobalsArrayDimFetch($arg->value);
                $ref = $this->addTmpVar(Type::REF);
                $this->addBeforeStmtLine($ref . ' = ' . $globalVar . '.toReference();');
                return '&' . $ref;
            }
            if (!$this->hasVar($array)) {
                $this->fatalError($arg, 'Undefined variable `$' . $array . '`');
            }
            if ($arg->value->dim === null) {
                $this->fatalError($arg, 'Array dimension must be a constant expression');
            }
            $this->assertStringOffsetWritable($arg->value);
            return $array . '.itemRef(' . $this->identifierToStr($arg->value->dim) . ')';
        }

        if ($this->isScalar($arg->value)) {
            $this->fatalError($arg, 'The constants cannot be used as an argument for a reference-type parameter');
        }

        $tmpRef = $this->genTmpVarName();
        $this->addLocalVar($tmpRef, Type::REF);
        $this->addBeforeStmtLine($tmpRef . ' = ' . $this->parseChainedExpr($arg->value, self::OP_REFVAL) . ';');
        return '&' . $tmpRef;
    }

    /** @phpstan-assert-if-true Node\Expr\MethodCall $expr */
    protected function isToRefCall(NodeAbstract $expr): bool
    {
        return $this->isMethodCall($expr)
            && $this->isNamedMethod($expr->name)
            && $expr->name->toString() === 'toRef';
    }

    protected function isReferenceWrapperCall(NodeAbstract $expr): bool
    {
        return $this->isStdRefCall($expr) || $this->isToRefCall($expr);
    }

    protected function unwrapReferenceWrapperCall(NodeAbstract $expr, NodeAbstract $errorNode): NodeAbstract
    {
        if ($this->isStdRefCall($expr)) {
            if (count($expr->args) !== 1) {
                $this->fatalError($errorNode, 'The std::ref function only accepts one parameter');
            }
            $this->assertTypedArrayReferenceForbidden($expr->args[0]->value);
            return $expr->args[0]->value;
        }

        if ($this->isToRefCall($expr)) {
            if (!empty($expr->args)) {
                $this->fatalError($errorNode, 'The toRef method does not accept parameters');
            }
            $this->assertTypedArrayReferenceForbidden($expr->var);
            return $expr->var;
        }

        $this->fatalError($errorNode, 'Expected a reference wrapper call');
    }

    /**
     * Expand an array element or object property inside a std::ref() call into its
     * corresponding C++ reference expression. Returns null for a plain variable,
     * which the caller then handles itself.
     */
    protected function expandReferenceWrapperExpr(NodeAbstract $inner, Node\Arg $arg): ?string
    {
        if ($this->isPropertyFetch($inner)) {
            return $this->emitDynamicPropertyFetchRef($inner, $arg);
        }
        if ($this->isArrayDimFetch($inner) and $this->isVarExpr($inner->var)) {
            $array = $this->parseIdentifier($inner->var);
            if ($array === 'GLOBALS') {
                $globalVar = $this->parseGlobalsArrayDimFetch($inner);
                $ref = $this->addTmpVar(Type::REF);
                $this->addBeforeStmtLine($ref . ' = ' . $globalVar . '.toReference();');
                return '&' . $ref;
            }
            if (!$this->hasVar($array)) {
                $this->fatalError($arg, 'Undefined variable `$' . $array . '`');
            }
            if ($inner->dim === null) {
                $this->fatalError($arg, 'Array dimension must be a constant expression');
            }
            $this->assertStringOffsetWritable($inner);
            return $array . '.itemRef(' . $this->identifierToStr($inner->dim) . ')';
        }
        return null;
    }

    /**
     * Argument parsing used only for dynamic calls
     */
    protected function parseArgRefVar(Node\Arg $arg, string $name): string
    {
        if (!$this->hasVar($name)) {
            // For a by-reference parameter, an undefined variable may be passed;
            // it is created immediately as a reference
            $this->addLocalVar($name, Type::REF);
        } elseif ($this->getRawVarType($name) === Type::REF) {
            return '&' . $name;
        } else {
            $rawType = $this->getRawVarType($name);
            $valueType = Type::getReferencedType($rawType);
            if (Type::getReferenceType($valueType) !== null) {
                return '&' . $this->getDynamicTypedRefBridge($name, $valueType) . '.ref()';
            }
            $this->assertVariableReferenceStorage($arg->value, $arg, $name);
            // For a by-reference parameter, use a temporary variable as the reference
            // and replace the actual argument with it
            $tmpVar = $this->genTmpVarName();
            $this->addLocalVar($tmpVar, Type::REF);
            $this->addBeforeStmtLine($tmpVar . ' = ' . $this->parseExpr($arg->value) . '.toReference();');
            $name = $tmpVar;
        }
        // For dynamic calls, the argument list is Variant rather than Reference,
        // so the & operator must be used to take the address and pass a pointer
        // in order to preserve pass-by-reference semantics
        return '&' . $name;
    }

    /**
     * Bridge fixed native storage into one dynamic Zend call. Typed aliases
     * sharing a canonical root reuse one wrapper within the current argument
     * list, preserving PHP reference identity and preventing competing writes.
     */
    private function getDynamicTypedRefBridge(string $name, string $valueType): string
    {
        $existing = $this->context->findTypedRefBridge($name);
        if ($existing !== null) {
            return $existing;
        }

        $wrapper = $this->genTmpVarName();
        $this->context->registerTypedRefBridge($name, $wrapper);
        $this->addBeforeStmtLine('php::RefWrap<' . $valueType . '> '
            . $wrapper . '(' . $name . ');');
        $this->addAfterStmtLine($wrapper . '.commit();');
        return $wrapper;
    }

    protected function parseArg(Node\Arg $arg): string
    {
        if ($arg->value->hasAttribute('owningStdRow')) {
            return $this->parseExpr($arg->value);
        }
        if ($arg->value instanceof Expr\ArrayDimFetch && ($element = $this->stdElementInfo($arg->value)) !== null) {
            return $this->convertExprFromType($element['type'], $this->parseStdContainerDimFetch($arg->value));
        }
        $expr = $this->parseIdentifier($arg->value);
        if ($this->isVarExpr($arg->value) and $arg->value->name === 'GLOBALS') {
            return 'php::globalsArray()';
        }
        if ($this->isVarExpr($arg->value) && $this->isStdContainer($expr)) {
            return $this->convertArrayExpr($this->stdContainerRef($expr));
        }
        return $expr;
    }

    protected function parseOrderedArg(Node\Arg $arg): string
    {
        if ($this->isArrayDimFetch($arg->value) and $this->isStdContainerExpr($arg->value)) {
            return $this->parseArg($arg);
        }
        if ($this->isVarExpr($arg->value) and $arg->value->name === 'GLOBALS') {
            return 'php::globalsArray()';
        }
        if ($this->isVarExpr($arg->value) && $this->isStdContainer($name = $this->parseIdentifier($arg->value))) {
            return $this->convertArrayExpr($this->stdContainerRef($name));
        }
        return $this->parseOrderedOperand($arg->value, false);
    }

    protected function parseArrayArg(Node\Arg $expr): string
    {
        $value = $expr->value;
        if ($this->isVarExpr($value)) {
            $var = $this->parseIdentifier($value);
            if (!$this->hasVar($var)) {
                $this->errorUndefinedVariable($value);
            }
            if ($this->getVarType($var) === Type::ARRAY) {
                return $var;
            }
        }
        return $this->parseExpr($value);
    }
}
