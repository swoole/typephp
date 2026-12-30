<?php
/**
 * This file is part of TypePHP.
 *
 * Resolves pipe targets and ordinary function calls.
 */

namespace TypePhp\Parser;

use TypePhp\Analysis\CompilationStatistics;
use TypePhp\Analysis\IntegerReferenceUpdate;
use TypePhp\Entity\FunctionDef;
use TypePhp\Type;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeAbstract;
use TypePhp\Metadata\Constants;
use TypePhp\Exception\PlaceHolder;
use TypePhp\Resolver\Reflection;

trait FunctionCallTrait
{
    /**
     * Resolve a bare identifier used specifically in a callable parameter.
     * Constants retain PHP precedence; only an otherwise unresolved constant
     * fetch may be treated as a TypePHP function symbol.
     */
    private function resolveBareCallableFunctionName(Expr\ConstFetch $expr): ?string
    {
        if (!$expr->name instanceof Node\Name) {
            return null;
        }

        $source = ltrim($this->parseIdentifier($expr->name), '\\');
        if ($source === ''
            || str_contains($source, '::')
            || in_array(strtolower($source), ['null', 'true', 'false'], true)
            || isset($this->useConstants[$source])
        ) {
            return null;
        }

        [$constantName, $runtimeNamespaceFallback] = $this->resolveConstantFetchName(
            $expr,
            $source,
        );
        if ($this->hasConstant($constantName)
            || $constantName === 'PHP_EOL'
            || $this->isInternalConstant($constantName)
        ) {
            return null;
        }
        if ($runtimeNamespaceFallback
            && ($this->hasConstant($source)
                || $source === 'PHP_EOL'
                || $this->isInternalConstant($source))
        ) {
            return null;
        }

        $target = $this->resolveStaticFunctionCallTarget($expr->name);
        $nativeFunction = $this->findNativeFunction($target['nativeLookup']);
        if ($nativeFunction !== false) {
            $function = $this->getFunction($nativeFunction);
            if ($this->functionRequiresNativeAbi($function)) {
                $this->fatalError($expr, 'Native ABI functions cannot be used as callable arguments');
            }
            return $function->getNamespacedName();
        }

        if (($target['definitelyGlobal'] || $target['namespacedFallback'])
            && $this->isInternalFunction($target['lower'])
        ) {
            return $target['lower'];
        }

        return null;
    }

    /**
     * Resolve the one static function name used by every call path. Function
     * imports and function names are case-insensitive, unlike constant names.
     *
     * @return array{source: string, target: string, nativeLookup: string, lower: string, definitelyGlobal: bool, namespacedFallback: bool}
     */
    protected function resolveStaticFunctionCallTarget(Node\Name $name): array
    {
        $source = $this->parseIdentifier($name);
        $bare = ltrim($source, '\\');
        $unqualified = !str_contains($bare, '\\');
        $fullyQualified = $name instanceof Node\Name\FullyQualified;
        $import = $unqualified && !$fullyQualified ? strtolower($bare) : '';
        $imported = $import !== '' && isset($this->useFunctions[$import]);
        $resolved = $name->getAttribute('resolvedName');
        $target = $resolved instanceof Node\Name
            ? ltrim($resolved->toString(), '\\')
            : ($imported ? $this->useFunctions[$import] : $bare);
        $lower = strtolower($target);
        $namespacedFallback = !$fullyQualified
            && !$imported
            && $unqualified
            && $this->namespace !== '';

        return [
            'source' => $source,
            'target' => $target,
            // The raw short name is the only form that retains PHP's
            // namespace-to-global lookup fallback. All resolved/imported/
            // qualified names must not be interpreted through imports again.
            'nativeLookup' => !$fullyQualified && !$imported && $unqualified
                ? $source
                : '\\' . $target,
            'lower' => $lower,
            // A namespaced short name can be shadowed at runtime, so only
            // these forms are known to name a global builtin directly.
            'definitelyGlobal' => $fullyQualified
                || ($imported && !str_contains($target, '\\'))
                || ($this->namespace === '' && $unqualified),
            'namespacedFallback' => $namespacedFallback,
        ];
    }

    /**
     * PHP resolves an unqualified namespaced function dynamically before
     * falling back to its global builtin. Resolve on the first execution and
     * cache that target choice for the rest of the request.
     */
    protected function parseNamespacedGetCalledClassFallback(string $function): string
    {
        $function = $this->getLiteralString($function);
        $resolution = $this->getFunctionResolutionCache();
        $this->compilationStatistics->record(CompilationStatistics::DIRECT_FUNCTIONS, 'function_exists');
        return '([&]() -> php::Var { auto &resolution = ' . $resolution
            . '; if (resolution == 0) { resolution = php::fn::function_exists(' . $function
            . ') ? 1 : 2; } return resolution == 1 ? typephp_call_cached('
            . $function . ', ' . $this->getFunctionCallCache() . ') : php::Var('
            . $this->getCalledClassExpr() . '); })()';
    }

    /**
     * Resolve before evaluating arguments and retain PHP's first-call choice
     * for this request. Neither the signature nor the return type of a runtime
     * namespace shadow is constrained by the global function's signature.
     */
    private function parseRuntimeNamespacedFunctionCall(Expr\FuncCall $expr, string $name): string
    {
        $namespaced = $this->getLiteralString($this->namespace . '\\' . $name);
        $global = $this->getLiteralString($name);
        $resolution = $this->getFunctionResolutionCache();
        $this->compilationStatistics->record(CompilationStatistics::DIRECT_FUNCTIONS, 'function_exists');
        $this->compilationStatistics->record(CompilationStatistics::RUNTIME_FUNCTIONS, strtolower($name));
        $this->addBeforeStmtLine('if (' . $resolution . ' == 0) { ' . $resolution
            . ' = php::fn::function_exists(' . $namespaced . ') ? 1 : 2; }');
        $target = '(' . $resolution . ' == 1 ? ' . $namespaced . ' : ' . $global . ')';
        if ($expr->isFirstClassCallable()) {
            return $this->genPlaceHolder($target);
        }

        $function = $this->genTmpVarName();
        $this->addLocalVar($function, 'zend_function *');
        $this->addBeforeStmtLine($function . ' = ' . $resolution . ' == 1 ? '
            . $this->getFuncPtr($this->namespace . '\\' . $name) . ' : ' . $this->getFuncPtr($name) . ';');
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        $signature = $this->escapeName($name);
        $needsGlobalArgumentHandling = false;
        foreach ($expr->args as $index => $arg) {
            if ($arg->unpack) {
                continue;
            }
            if ($arg->value instanceof Expr\ConstFetch
                && $this->callArgumentAcceptsCallable($signature, '', $index, $arg->name?->name)
                && $this->normalizeBareFunctionCallableArgument($arg, true) !== $arg) {
                $needsGlobalArgumentHandling = true;
            }
            $byRef = $arg->name !== null
                ? $this->isReferenceNamedArgument($signature, '', $arg->name->name)
                : $this->isReferenceArgument($signature, '', $index);
            if (!$byRef || $this->isReferenceWrapperCall($arg->value)) {
                continue;
            }
            if (!$this->isVarExpr($arg->value) && !$this->isPropertyFetch($arg->value)
                && !$this->isStaticPropertyFetch($arg->value) && !$this->isArrayDimFetch($arg->value)) {
                // A shadow can accept a value where the global function needs
                // a reference. Let the selected Zend function validate it.
                return $this->genRuntimeFunctionCall($function, $expr->args);
            }
            $needsGlobalArgumentHandling = true;
        }
        if ($needsGlobalArgumentHandling) {
            // Only the global branch has a known signature. Keep its reference
            // bridges and bare callable conversions off the shadow branch.
            $globalArgs = array_map(static fn(Node\Arg $arg): Node\Arg => clone $arg, $expr->args);
            [$globalCall, $globalBefore, $globalAfter] = $this->captureStmtLines(
                fn() => $this->genRuntimeFunctionCall($function, $globalArgs, $signature),
            );
            // A known by-reference fallback can introduce an output variable
            // (preg_match's $matches, for example). Publish its local storage
            // before lowering the shadow branch, without executing its bridge.
            [$shadowCall, $shadowBefore, $shadowAfter] = $this->captureStmtLines(
                fn() => $this->genRuntimeFunctionCall($function, $expr->args),
            );
            return '[&]() -> php::Var {' . PHP_EOL . 'if (' . $resolution . ' == 1) {' . PHP_EOL
                . $this->formatNamespacedCallReturn($shadowCall, $shadowBefore, $shadowAfter) . '}' . PHP_EOL
                . $this->formatNamespacedCallReturn($globalCall, $globalBefore, $globalAfter) . '}()';
        }
        return $this->genRuntimeFunctionCall($function, $expr->args);
    }

    private function formatNamespacedCallReturn(string $call, array $before, array $after): string
    {
        $code = $this->formatCapturedStmtLines($before);
        if ($after === []) {
            return $code . 'return ' . $call . ';' . PHP_EOL;
        }
        $result = $this->genTmpVarName();
        return $code . 'php::Var ' . $result . ' = ' . $call . ';' . PHP_EOL
            . $this->formatCapturedStmtLines($after) . 'return ' . $result . ';' . PHP_EOL;
    }

    private function hasNativeBuiltinOperand(string $name, Expr\FuncCall $expr): bool
    {
        $config = $this->getFuncCallConfig()[$name] ?? null;
        if (!is_array($config) || $expr->isFirstClassCallable()) {
            return false;
        }
        foreach ($expr->args as $index => $arg) {
            if ($arg->unpack) {
                continue;
            }
            if ((isset($config['conversion']) || ($index === 0 && ($config['nativeReceiver'] ?? false)))
                && $this->isNativeObjectClass($this->detectClassOfExpr($arg->value))) {
                return true;
            }
        }
        $receiver = $expr->args[0]->value ?? null;
        if ($name !== 'count' || $receiver === null) {
            return false;
        }
        if ($receiver instanceof Expr\Variable) {
            return $this->isStdContainer($this->parseIdentifier($receiver));
        }
        return $this->nativeEnumCasesClass($receiver) !== ''
            || ($receiver instanceof Expr\ArrayDimFetch && $this->isStdContainerExpr($receiver));
    }

    protected function parsePipeOperator(Expr\BinaryOp\Pipe $expr): string
    {
        $this->assertExprCanBeUsedAsValue($expr->left, 'pipe left operand');
        $this->assertExprCanBeUsedAsValue($expr->right, 'pipe callable');

        [$leftExpr, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr->left);
        $this->appendCapturedStmtLinesToContext($beforeStmts);
        $value = $this->addTmpVar(Type::VAR);
        $this->addBeforeStmtLine($value . ' = ' . $leftExpr . ';');
        $this->appendCapturedStmtLinesToContext($afterStmts);

        $directCall = $this->parsePipeFirstClassCallable($expr->right, $value);
        if ($directCall !== null) {
            return $directCall;
        }

        $callable = $this->parseExprAsValue($expr->right);
        return 'typephp_call_cached(' . $callable . ', ' . $this->getFunctionCallCache()
            . ', php::VarList{' . $value . '})';
    }

    /**
     * Lower a first-class callable used as a pipe target to its direct call.
     *
     * `trim(...)`, `ClassName::method(...)`, and `$object->method(...)` do
     * not need a Closure when the pipe immediately invokes them. Reusing the
     * ordinary call parsers preserves native-call optimization, argument
     * validation, visibility checks, and the left-to-right evaluation order.
     */
    protected function parsePipeFirstClassCallable(NodeAbstract $callable, string $value): ?string
    {
        if (!$callable instanceof CallLike || !$callable->isFirstClassCallable()) {
            return null;
        }

        $directCall = clone $callable;
        $args = [new Node\Arg(new Variable($value))];

        if ($directCall instanceof Expr\FuncCall) {
            $directCall->args = $args;
            return $this->parseFuncCall($directCall);
        }
        if ($directCall instanceof Expr\StaticCall) {
            $directCall->args = $args;
            return $this->parseStaticCall($directCall);
        }
        if ($directCall instanceof Expr\MethodCall) {
            $directCall->args = $args;
            return $this->parseMethodCall($directCall);
        }

        return null;
    }

    /** The handler can reuse fixed positional slots, including tracked local array references. */
    private function canCallBuiltinDirectly(string $name, array $args): bool
    {
        // Zend's quick argument flags cover the first 12 slots (MAX_ARG_FLAG_NUM).
        if ($this->isNanoMode() || $this->isWasiTarget() || count($args) > 12) {
            return false;
        }
        foreach ($args as $index => $arg) {
            if (!$arg instanceof Node\Arg || $arg->byRef || $arg->unpack || $arg->name !== null
                || $this->isReferenceWrapperCall($arg->value)
            ) {
                return false;
            }
            if (!$this->isReferenceArgument($name, '', $index)) {
                continue;
            }
            $arrayReference = $name === 'array_multisort' || ($index === 0 && in_array($name, [
                'array_walk', 'array_walk_recursive', 'sort', 'rsort', 'asort', 'arsort',
                'ksort', 'krsort', 'natsort', 'natcasesort',
            ], true));
            if (!$arrayReference || !$arg->value instanceof Expr\Variable || !is_string($arg->value->name)
                || !$this->canPassBuiltinArrayRef($arg, $this->parseIdentifier($arg->value), $name, $index, $args)) {
                return false;
            }
        }
        return true;
    }

    protected function detectArrayReferenceOperation(Node\Stmt\Function_ $node, FunctionDef $function): ?string
    {
        $args = $function->argInfoList;
        if ($node->attrGroups || !$args || count($args) > 3 || $args[0]->type !== Type::ARRAY_REF
            || !$node->stmts || $function->returnTypeCheck || $function->hasMultiReturn()) {
            return null;
        }
        foreach ($args as $i => $arg) {
            if ($arg->byRef !== ($i === 0) || $arg->variadic || $arg->typedArray || $arg->stdContainer
                || $arg->typeCheck || $node->params[$i]->attrGroups || $node->params[$i]->default) {
                return null;
            }
        }
        $array = $args[0]->phpName;
        $stmt = $node->stmts[0];
        if (count($args) === 3 && $function->returnType === Type::VOID
            && in_array($args[1]->type, [Type::STR, Type::INT], true) && $args[2]->type === $args[1]->type
            && $stmt instanceof Node\Stmt\Expression && $stmt->expr instanceof Expr\Assign
            && $stmt->expr->var instanceof Variable && is_string($stmt->expr->var->name)
            && !$this->isSuperGlobal($stmt->expr->var->name)
            && IntegerReferenceUpdate::exchangesKeys($node->stmts, $array, $args[1]->phpName, $args[2]->phpName)) {
            return 'exchange';
        }
        if (count($node->stmts) !== 1) {
            return null;
        }
        if ($function->returnType === Type::INT && count($args) === 1 && $stmt instanceof Node\Stmt\Return_
            && $stmt->expr instanceof Expr\Cast\Int_ && ($call = $stmt->expr->expr) instanceof Expr\FuncCall
            && !$call->getAttribute('typephpAsync')
            && ($this->isContextBuiltinCall($call, 'array_pop', 1, 1)
                || $this->isContextBuiltinCall($call, 'array_shift', 1, 1))
            && $call->args[0]->value instanceof Variable && $call->args[0]->value->name === $array) {
            return $this->isContextBuiltinCall($call, 'array_pop', 1, 1) ? 'pop' : 'shift';
        }
        if ($function->returnType === Type::VOID && count($args) === 1 && $stmt instanceof Node\Stmt\Expression
            && ($call = $stmt->expr) instanceof Expr\FuncCall && !$call->getAttribute('typephpAsync')
            && $this->isContextBuiltinCall($call, 'sort', 1, 1)
            && $call->args[0]->value instanceof Variable && $call->args[0]->value->name === $array) {
            return 'sort';
        }
        if ($function->returnType !== Type::VOID || count($args) !== 2) {
            return null;
        }
        $input = $args[1]->phpName;
        if ($stmt instanceof Node\Stmt\Unset_ && count($stmt->vars) === 1
            && ($slot = $stmt->vars[0]) instanceof Expr\ArrayDimFetch
            && $slot->var instanceof Variable && $slot->var->name === $array
            && $slot->dim instanceof Variable && $slot->dim->name === $input
            && in_array($args[1]->type, [Type::STR, Type::INT], true)) {
            return 'erase';
        }
        if (!$stmt instanceof Node\Stmt\Expression || !$stmt->expr instanceof Expr\Assign) {
            return null;
        }
        $dest = $stmt->expr->var;
        $source = $stmt->expr->expr;
        if ($args[1]->type === Type::INT && $dest instanceof Expr\ArrayDimFetch && !$dest->dim
            && $dest->var instanceof Variable && $dest->var->name === $array
            && $source instanceof Variable && $source->name === $input) {
            return 'append';
        }
        if ($args[1]->type === Type::ARRAY && $dest instanceof Variable && $dest->name === $array
            && $source instanceof Expr\FuncCall && !$source->getAttribute('typephpAsync')
            && $this->isContextBuiltinCall($source, 'array_merge', 2, 2)
            && $source->args[0]->value instanceof Variable && $source->args[0]->value->name === $array
            && $source->args[1]->value instanceof Variable && $source->args[1]->value->name === $input) {
            return 'merge';
        }
        return null;
    }

    private function referenceArraySite(Expr $property): ?string
    {
        if ($property instanceof Expr\StaticPropertyFetch && ($slot = $this->staticArrayPropertySite($property)) !== null) {
            return $slot . '.direct_ptr()';
        }
        if ($property instanceof Expr\ArrayDimFetch && $property->var instanceof Expr\PropertyFetch
            && $this->isStableLocalIndex($property->dim) && ($site = $this->arrayPropertySite($property->var)) !== null) {
            return 'typephp_writable_array_row(typephp_array_field(' . $site . '), '
                . $this->parseIdentifier($property->dim) . ')';
        }
        if (!$property instanceof Expr\PropertyFetch) {
            return null;
        }
        if ($property->var instanceof Expr\ArrayDimFetch && ($site = $this->integerPropertyArraySite($property)) !== null) {
            return $site[0] . '.writableArrayAt(' . $site[1] . ')';
        }
        if (($site = $this->arrayPropertySite($property)) !== null) {
            return 'typephp_array_field(' . $site . ')';
        }
        if ($property->var instanceof Expr\PropertyFetch && ($chain = $this->chainedPropertySite($property, Type::ARRAY)) !== null) {
            return 'php::detail::probeChildProperty<true>(' . $chain . ')';
        }
        return null;
    }

    private function referenceKey(Expr $key, string $type): ?string
    {
        if (($this->isStableLocalIndex($key) || $key instanceof Node\Scalar\Int_
            || (!$this->noLiteralStrings && $key instanceof Node\Scalar\String_)) && $this->detectTypeOfExpr($key) === $type) {
            return $this->parseIdentifier($key);
        }
        return null;
    }

    private function inlinePropertyReferenceUpdate(Expr\FuncCall $call, FunctionDef $function, string $native): ?string
    {
        $operation = $function->arrayReferenceOperation;
        if (!$this->canOptimizeRowBuiltins() || $function->sourceFile !== $this->file
            || (!in_array($operation, ['pop', 'shift'], true) && !$call->getAttribute(self::ATTR_STATEMENT_EXPRESSION)) || $call->getAttribute('typephpAsync')
            || count($call->args) !== count($function->argInfoList)) {
            return null;
        }
        foreach ($call->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->name || $arg->byRef || $arg->unpack
                || $this->context->getMaterializedExpression($arg->value) !== null) {
                return null;
            }
        }
        $property = $call->args[0]->value;
        if ($function->integerParameterUpdate !== null) {
            $operand = $call->args[1]->value;
            if (!$property instanceof Expr\PropertyFetch || !$this->isPureNativeIntegerExpression($operand)
                || ($site = $this->plainLoopPropertySite($property, Type::INT)) === null) {
                return null;
            }
            $guard = 'typephp_try_update_integer_property<php::detail::' . $function->integerParameterUpdate
                . '>(' . $site . ', ' . $this->parseExpr($operand) . ')';
        } elseif (($site = $this->referenceArraySite($property)) === null) {
            return null;
        } elseif ($operation !== null) {
            $inputs = [$site];
            foreach ($call->args as $i => $arg) {
                if (!$i) {
                    continue;
                }
                $input = $arg->value;
                $value = match ($operation) {
                    'append' => $this->isPureNativeIntegerExpression($input) ? $this->parseExpr($input) : null,
                    'merge' => $input instanceof Variable && $this->isPureCompositionValue($input, Type::ARRAY)
                        && !$this->getTypedArrayDefinition($input) ? $this->parseIdentifier($input) : null,
                    default => $this->referenceKey($input, $function->argInfoList[$i]->type),
                };
                if ($value === null) {
                    return null;
                }
                $inputs[] = $value;
            }
            $guard = 'typephp_try_array_' . $operation . '(' . implode(', ', $inputs) . ')';
        } else {
            [$subtract, $default, $literal, $index] = $function->indexReferenceUpdate;
            $key = $index === null ? $this->referenceKey($call->args[1]->value, $function->argInfoList[1]->type)
                : $this->genIntegerLiteral($index);
            if ($key === null) {
                return null;
            }
            if ($literal === null) {
                $delta = $call->args[$index === null ? 2 : 1]->value;
                if (!$this->isPureNativeIntegerExpression($delta)) {
                    return null;
                }
                $amount = $this->parseExpr($delta);
            } else {
                $amount = $this->genIntegerLiteral($literal);
            }
            $guard = 'typephp_try_update_property_index<' . $this->escapeBool($subtract) . '>(' . $site . ', '
                . $key . ', ' . $this->genIntegerLiteral($default) . ', ' . $amount . ')';
        }
        [$args, $before, $after] = $this->captureStmtLines(fn() => $this->parseNativeCallArgs($call->args, $native));
        if (in_array($operation, ['pop', 'shift'], true)) {
            $tmp = $this->genTmpVarName();
            return '[&]() -> php::Int { auto ' . $tmp . ' = ' . $guard . '; if (' . $tmp . '.valid) return '
                . $tmp . '.value; ' . $this->formatCapturedStmtLines($before) . $tmp . '.value = '
                . self::PREFIX . $native . '(' . $args . '); ' . $this->formatCapturedStmtLines($after)
                . 'return ' . $tmp . '.value; }()';
        }
        return 'if (!' . $guard . ') { ' . $this->formatCapturedStmtLines($before) . self::PREFIX . $native . '(' . $args . '); '
            . $this->formatCapturedStmtLines($after) . '}';
    }

    /** On overflow the ordinary bridge must still diagnose a float write-back. */
    private function inlineReferenceUpdate(Expr\FuncCall $call, string $native, array $update): ?string
    {
        if ($this->debug || $this->isWasiTarget() || !$call->getAttribute(self::ATTR_STATEMENT_EXPRESSION)
            || count($call->args) !== 1 || !$call->args[0] instanceof Node\Arg
            || $call->args[0]->name || $call->args[0]->unpack || $call->args[0]->byRef) {
            return null;
        }
        $value = $call->args[0]->value;
        if (!$value instanceof Variable || !is_string($value->name)
            || !$this->hasLocalVar($local = $this->parseIdentifier($value))
            || $this->getNativeScalarOperandType($value, $local) !== Type::INT) {
            return null;
        }
        [$operation, $literal] = $update;
        [$args, $before, $after] = $this->captureStmtLines(fn() => $this->parseNativeCallArgs($call->args, $native));
        $result = $this->addTmpVar(Type::INT);
        return 'if (UNEXPECTED(php::detail::' . $operation . '(' . $local . ', '
            . $literal . $this->getPlatform()->getIntegerLiteralSuffix() . ', &' . $result . '))) {' . PHP_EOL
            . $this->withIndentedBlock(fn() => $this->formatCapturedStmtLines($before)
                . $this->getIndent() . self::PREFIX . $native . '(' . $args . ');' . PHP_EOL
                . $this->formatCapturedStmtLines($after))
            . $this->getIndent() . '} else { ' . $local . ' = ' . $result . '; }';
    }

    protected function isStringLengthLeaf(Node\Stmt\Function_ $node, FunctionDef $function): bool
    {
        if ($node->attrGroups || count($node->stmts) !== 1 || !$node->stmts[0] instanceof Node\Stmt\Return_
            || !(($call = $node->stmts[0]->expr) instanceof Expr\FuncCall) || !$call->name instanceof Node\Name
            || $call->getAttribute('typephpAsync') || count($call->args) !== 1 || count($node->params) !== 1
            || $function->returnType !== Type::INT || $function->returnTypeCheck || $function->hasMultiReturn()) {
            return false;
        }
        $arg = $call->args[0];
        $param = $node->params[0];
        $name = $this->resolveStaticFunctionCallTarget($call->name);
        return $name['definitelyGlobal'] && $name['lower'] === 'strlen' && $this->isInternalFunction('strlen')
            && $param->type instanceof Node\Identifier && $param->type->toLowerString() === 'string'
            && !$param->attrGroups && !$param->byRef && !$param->variadic && !$function->argInfoList[0]->typeCheck
            && $arg instanceof Node\Arg && !$arg->unpack && !$arg->byRef && !$arg->name
            && $arg->value instanceof Variable && $arg->value->name === $param->var->name;
    }

    protected function isIntegerLookupLeaf(Node\Stmt\Function_ $node, FunctionDef $function): bool
    {
        if ($node->attrGroups || count($node->stmts) !== 1 || !$node->stmts[0] instanceof Node\Stmt\Return_
            || !(($body = $node->stmts[0]->expr) instanceof Expr\BinaryOp\Coalesce)
            || !$body->left instanceof Expr\ArrayDimFetch || count($function->argInfoList) !== 3
            || $function->returnType !== Type::INT || $function->returnTypeCheck || $function->hasMultiReturn()) {
            return false;
        }
        $operands = [$body->left->var, $body->left->dim, $body->right];
        foreach ($function->argInfoList as $i => $param) {
            if (!$operands[$i] instanceof Variable || $operands[$i]->name !== $param->phpName
                || $param->typeCheck || $param->byRef || $param->variadic || $param->typedArray || $param->stdContainer
                || ($i === 0 && $param->type !== Type::ARRAY) || ($i === 2 && $param->type !== Type::INT)
                || ($i === 1 && !in_array($param->type, [Type::INT, Type::STR], true))) {
                return false;
            }
        }
        return true;
    }

    /** Only the declaration and a single return are allowed, with no writes or escaping aliases. */
    protected function staticIntegerLookup(Node\Stmt\Function_ $node, FunctionDef $function): ?array
    {
        if ($this->class || $node->attrGroups || count($node->stmts) !== 2 || count($function->argInfoList) !== 1
            || $function->returnType !== Type::INT || $function->returnTypeCheck || $function->hasMultiReturn()
            || !$node->stmts[0] instanceof Node\Stmt\Static_ || count($node->stmts[0]->vars) !== 1
            || !$node->stmts[1] instanceof Node\Stmt\Return_) {
            return null;
        }
        $body = $node->stmts[1]->expr;
        if ($body instanceof Expr\BinaryOp\Coalesce) {
            $read = $body->left;
            $default = $body->right;
        } elseif ($body instanceof Expr\Ternary && $body->cond instanceof Expr\Isset_
            && count($body->cond->vars) === 1 && ($test = $body->cond->vars[0]) instanceof Expr\ArrayDimFetch
            && $test->var instanceof Variable && $test->dim instanceof Variable
            && ($read = $body->if) instanceof Expr\ArrayDimFetch && $read->var instanceof Variable
            && $read->dim instanceof Variable && $read->var->name === $test->var->name
            && $read->dim->name === $test->dim->name) {
            $default = $body->else;
        } else {
            return null;
        }
        if (!$read instanceof Expr\ArrayDimFetch || !$default instanceof Node\Scalar\Int_
            || !$read->var instanceof Variable || !$read->dim instanceof Variable) {
            return null;
        }
        $table = $node->stmts[0]->vars[0];
        $param = $function->argInfoList[0];
        if (!$table->default instanceof Expr\Array_ || !is_string($table->var->name)
            || $table->var->name !== $read->var->name || $read->dim->name !== $param->phpName
            || $table->var->name === $param->phpName
            || $param->typeCheck || $param->byRef || $param->variadic || $param->stdContainer
            || !in_array($param->type, [Type::INT, Type::STR], true)) {
            return null;
        }
        return [$this->escapeStaticVar($this->escapeVarName($table->var->name)), $default->value];
    }

    /** Keep argument binding and return-type errors in the ordinary call on a miss. */
    private function inlineIntegerLookup(Expr\FuncCall $call, FunctionDef $function, string $native): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $function->sourceFile !== $this->file
            || count($call->args) !== count($function->argInfoList)
            || $call->getAttribute('typephpAsync') || $call->getAttribute(self::ATTR_MULTI_RETURN_IMPL)) {
            return null;
        }
        foreach ($call->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->name || $arg->byRef || $arg->unpack
                || $this->context->getMaterializedExpression($arg->value) !== null) {
                return null;
            }
        }
        $position = $function->staticIntegerLookup !== null ? 0 : 1;
        $key = $call->args[$position]->value;
        $type = $function->argInfoList[$position]->type;
        if ($type === Type::STR && $this->isSelectedStringKey($key)) {
            $index = $this->selectedKeyPointer($key);
        } elseif ($type === Type::INT ? $this->isNativeIntegerValue($key)
            : $this->isPureCompositionValue($key, Type::STR)) {
            $index = $this->parseIdentifier($key);
        } else {
            return null;
        }
        if ($function->staticIntegerLookup !== null) {
            $table = $function->staticIntegerLookup[0];
            // The first call must run the initializer. The request slot holds
            // a reference, so read its current referent on every invocation.
            $lookup = '(' . $this->escapeGlobalVar($table . '__initialized') . ' ? php::detail::probeDim('
                . $this->escapeGlobalVar($table) . '.unwrap_ptr(), ' . $index . ') : nullptr)';
        } else {
            $base = $call->args[0]->value;
            if ($base instanceof Variable && $this->isPureCompositionValue($base, Type::ARRAY)
                && !$this->getTypedArrayDefinition($base)) {
                $lookup = 'typephp_probe_integer_dim(' . $this->parseIdentifier($base) . ', ' . $index . ')';
            } elseif ($base instanceof Expr\PropertyFetch && ($site = $this->arrayPropertySite($base)) !== null) {
                $lookup = 'php::detail::probePropertyIndex(' . $site . ', ' . $index . ')';
            } else {
                return null;
            }
        }
        $default = $function->staticIntegerLookup !== null
            ? new Node\Scalar\Int_($function->staticIntegerLookup[1]) : $call->args[2]->value;
        if (!$this->isNativeIntegerValue($default)) {
            return null;
        }
        [$args, $before, $after] = $this->captureStmtLines(fn() => $this->parseNativeCallArgs($call->args, $native));
        $hit = $this->genTmpVarName();
        $result = $this->genTmpVarName();
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
        return '[&]() -> php::Int { auto ' . $hit . ' = typephp_integer_dim(' . $lookup . ', {'
            . $this->parseIdentifier($default) . ", true}); if ($hit.valid) return $hit.value; "
            . $this->formatCapturedStmtLines($before) . 'auto ' . $result . ' = ' . self::PREFIX . $native . '(' . $args
            . '); ' . $this->formatCapturedStmtLines($after) . 'return ' . $result . '; }()';
    }

    // Use the normal argument binder, including named argument reordering. A
    // Variant on the left preserves PHP's promotion to double on overflow.
    private function inlineIntegerBinaryLeaf(Expr\FuncCall $call, FunctionDef $function): ?string
    {
        if ($this->debug || $this->isWasiTarget() || $this->isNanoMode() || !$this->usesNativeScalarStorage(Type::INT)
            || $function->sourceFile !== $this->file || count($call->args) !== count($function->argInfoList)) {
            return null;
        }
        $params = [];
        foreach ($call->args as $index => $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef || !$this->isNativeIntegerValue($arg->value)) {
                return null;
            }
            $params[] = 'php::Int p' . $index;
        }
        [$op, $left, $right] = $function->integerBinaryLeaf;
        return '[](' . implode(', ', $params) . ') { return php::Var(p' . $left . ') ' . $op . ' p' . $right . '; }';
    }

    /** A callback that can throw, inspect its caller or enter PHP needs the Zend frame. */
    protected function canCallPackedLeaf(Node\Stmt\Function_ $node, FunctionDef $function): bool
    {
        if ($this->bigintTypes || $this->decimalTypes || $node->attrGroups || count($node->stmts) !== 1
            || !$node->stmts[0] instanceof Node\Stmt\Return_ || !$node->stmts[0]->expr
            || !in_array($function->returnType, [Type::VAR, Type::INT], true)
            || ($function->returnType === Type::INT && !$this->usesNativeScalarStorage(Type::INT))
            || $function->returnTypeCheck || $function->hasMultiReturn()
            || $function->callbackReturn || $function->containerReturn || !$function->argInfoList
            || count($function->argInfoList) > 16) {
            return false;
        }
        $parameters = [];
        foreach ($function->argInfoList as $param) {
            if ($param->type !== $function->returnType || $param->typeCheck || $param->byRef || $param->variadic
                || $param->callbackSignature || $param->acceptsCallable || $param->stdContainer
                || $param->typedArray || $param->declaredClass !== '') {
                return false;
            }
            $parameters[$param->phpName] = true;
        }
        return $this->isIntegerLeafExpression($node->stmts[0]->expr, $parameters);
    }

    private function isIntegerLeafExpression(Expr $expr, array $parameters): bool
    {
        if ($expr instanceof Expr\BinaryOp\Plus || $expr instanceof Expr\BinaryOp\Minus
            || $expr instanceof Expr\BinaryOp\Mul) {
            return $this->isIntegerLeafExpression($expr->left, $parameters)
                && $this->isIntegerLeafExpression($expr->right, $parameters);
        }
        return $expr instanceof Node\Scalar\Int_
            || ($expr instanceof Variable && is_string($expr->name) && isset($parameters[$expr->name]));
    }

    /** Existing argument arrays must also pass the runtime packed-list checks. */
    private function packedCallbackTarget(Expr\FuncCall $expr): ?string
    {
        if ($this->isWasiTarget() || $this->debug
            || !$this->isContextBuiltinCall($expr, 'call_user_func_array', 2, 2)
            || !$expr->args[0]->value instanceof Node\Scalar\String_
            || !$expr->args[1]->value instanceof Expr\Variable
            || !$this->isPureCompositionValue($expr->args[1]->value, Type::ARRAY)
            || $this->context->getMaterializedExpression($expr->args[1]->value) !== null
            || $this->context->getConstantLiteral($expr->args[1]->value->name) !== null
            || $this->getTypedArrayDefinition($expr->args[1]->value) !== null) {
            return null;
        }
        return $this->literalIntegerLeaf($expr->args[0]->value->value);
    }

    /**
     * Prefer exact, local arithmetic leaves. A conditional assignment is
     * only a hint: another branch or alias may since have changed the name.
     */
    private function guardedPackedCall(Expr\FuncCall $expr): ?string
    {
        if ($this->debug || $this->isWasiTarget() || $this->isNanoMode() || !$this->usesNativeScalarStorage(Type::INT)
            || !$this->isContextBuiltinCall($expr, 'call_user_func_array', 2, 2)
            || !($target = $expr->args[0]->value) instanceof Variable || !$this->isPureCompositionValue($target, Type::STR)
            || !($list = $expr->args[1]->value) instanceof Expr\Array_ || !$list->items
            || $this->context->getMaterializedExpression($list) !== null
            || $this->context->getMaterializedExpression($target) !== null) {
            return null;
        }
        $local = $this->parseIdentifier($target);
        $targets = [];
        foreach ($this->context->stringAlternatives[$local] ?? [] as $name) {
            $native = $this->literalIntegerLeaf($name);
            if ($native !== null && count($this->getFunction($native)->argInfoList) === count($list->items)) {
                $targets[$name] = $native;
            }
        }
        if (!$targets) {
            return null;
        }
        foreach ($list->items as $item) {
            if (!$item || $item->key || $item->byRef || $item->unpack || !$this->isPureNativeIntegerExpression($item->value)) {
                return null;
            }
        }
        $args = [];
        foreach ($list->items as $item) {
            $args[] = $this->parseExprAsValue($item->value);
        }
        $values = implode(', ', $args);
        $code = '';
        foreach ($targets as $name => $native) {
            $code .= 'zend_string_equals(' . $local . '.str(), ' . $this->getLiteralString($name) . '.str())'
                . ' ? php::Var(' . self::PREFIX . $native . '(' . $values . ')) : ';
        }
        return '(' . $code . 'php::call(' . $this->getFuncPtr('call_user_func_array')
            . ', php::VarList{' . $local . ', php::detail::arrayFromIntegers({' . $values . '})}))';
    }

    private function literalIntegerLeaf(string $name): ?string
    {
        $native = $this->literalLocalCallback($name);
        return $native && $this->getFunction($native)->integerLeafCallback ? $native : null;
    }

    private function literalLocalCallback(string $name): ?string
    {
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '::')) {
            return null;
        }
        $native = $this->findNativeFunction('\\' . ltrim($name, '\\'));
        if (!$native) {
            return null;
        }
        $function = $this->getFunction($native);
        if ($function->nativeOnly || !$function->exported || $function->sourceFile !== $this->file
            || strcasecmp($name, $function->getNamespacedName()) !== 0) {
            return null;
        }
        return $native;
    }

    private function directLocalFunctionCall(Expr\FuncCall $expr, string $name): ?string
    {
        // Keep the original Closure creation. The local-use analysis proves
        // this binding cannot escape or change between creation and invocation.
        $reference = $this->context->localFunctionReference($name);
        if ($reference instanceof Expr\FuncCall && $reference->name instanceof Node\Name
            && !$this->debug && !$this->isWasiTarget() && !$this->isNanoMode()) {
            $builtin = strtolower($reference->name->toString());
            $call = new Expr\FuncCall($reference->name, $expr->args, $expr->getAttributes());
            if (in_array($builtin, ['strlen', 'strtolower', 'strtoupper', 'ucfirst', 'lcfirst'], true)
                && $this->isContextBuiltinCall($call, $builtin, 1, 1)
                && !$call->args[0]->byRef && $this->detectTypeOfExpr($call->args[0]->value) === Type::STR) {
                $code = $this->parseFuncCallWithOptimizer($builtin, $call);
                if ($code !== false) {
                    return 'php::Var(' . $code . ')';
                }
            }
        }
        $native = $reference instanceof Expr\StaticCall
            ? $reference->getAttribute('literalClosureTarget')
            : $reference?->getAttribute('nativeCall');
        if (!$reference && $expr->name instanceof Expr\Variable && !$expr->getAttribute('typephpAsync')
            && !$expr->isFirstClassCallable() && $this->canOptimizeRowBuiltins()
            && ($literal = $this->knownCallName($expr->name)) !== null) {
            $native = $this->literalIntegerLeaf($literal);
        }
        if (!$native || $this->debug || $this->isWasiTarget() || !$this->hasFunction($native)) {
            return null;
        }
        $function = $this->getFunction($native);
        if (!$function->integerLeafCallback || !$function->exported || $function->sourceFile !== $this->file
            || count($expr->args) !== count($function->argInfoList)) {
            return null;
        }
        foreach ($expr->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->name || $arg->unpack || $arg->byRef
                || !($this->isNativeIntegerValue($arg->value) || $this->isComputedNativeInteger($arg->value))) {
                return null;
            }
        }
        return self::PREFIX . $native . '(' . $this->parseNativeCallArgs($expr->args, $native) . ')';
    }

    protected function parseFuncCall(Expr\FuncCall $expr): string
    {
        $runtimeCallScope = null;
        $runtimeResultType = null;
        $directBuiltin = false;
        $this->validateImmutableCall($expr);
        if (($builtin = $this->constantBuiltinCall($expr)) !== null) {
            $expr = $builtin;
        }
        $normalized = $this->parseNormalizedBuiltinSyntax($expr);
        if ($normalized !== false) {
            return $normalized;
        }
        $pythonCall = $this->parsePythonFunctionCall($expr);
        if ($pythonCall !== null) {
            return $pythonCall;
        }
        $pythonObjectCall = $this->parsePythonObjectCall($expr);
        if ($pythonObjectCall !== null) {
            return $pythonObjectCall;
        }

        if ($this->isVarExpr($expr->name) && is_string($expr->name->name)) {
            $localName = $this->parseIdentifier($expr->name);
            if (isset($this->context->callbackSignatures[$localName])) {
                return $this->parseSignedCallbackCall($expr, $localName, $this->context->callbackSignatures[$localName]);
            }
            if (($layout = $this->dynamicCallbackReferences($expr, $localName)) !== null) {
                return $this->parseSignedCallbackCall($expr, $localName, $layout);
            }
            $nativeClosureCall = $this->parseNativeLocalClosureCall($expr, $localName)
                ?? $this->directLocalFunctionCall($expr, $expr->name->name);
            if ($nativeClosureCall !== null) {
                return $nativeClosureCall;
            }
        }

        if ($expr->name instanceof Expr && !$expr->name instanceof Expr\Variable && !$expr->isFirstClassCallable()
            && ($signature = $this->callbackValueSignature($expr->name)) !== null) {
            if ($this->isNativeCallback($signature)) {
                return $this->parseSignedCallbackCall($expr, '', $signature);
            }
            $target = $this->addTmpVar(Type::VAR);
            $this->materializeStatementTemporary($target, $this->parseExprAsValue($expr->name));
            return $this->parseSignedCallbackCall($expr, $target, $signature);
        }
        $callableClass = $this->detectClassOfExpr($expr->name);
        if ($this->isNativeObjectClass($callableClass)) {
            if ($expr->isFirstClassCallable()) {
                $this->fatalError($expr, 'Native object callables cannot be converted to Zend closures');
            }
            return $this->parseMethodCall(new Expr\MethodCall(
                $expr->name,
                new Node\Identifier('__invoke'),
                $expr->args,
            ));
        }

        if ($this->isVarExpr($expr->name)) {
            $this->compilationStatistics->record(
                CompilationStatistics::DYNAMIC_CAPABILITIES,
                'function-call',
            );
            $fn   = $this->parseIdentifier($expr->name);
            $placeHolder = $fn;
            $name = '';
        } elseif ($expr->name instanceof Node\Name) {
            $functionTarget = $this->resolveStaticFunctionCallTarget($expr->name);
            $name = $functionTarget['target'];
            $globalName = $functionTarget['lower'];
            $this->compilationStatistics->record(
                CompilationStatistics::FUNCTIONS,
                $globalName,
            );
            $namedExit = $functionTarget['definitelyGlobal']
                ? $this->parseNamedExitMessageCall($globalName, $expr)
                : null;
            if ($namedExit !== null) {
                return $namedExit;
            }
            if ($functionTarget['definitelyGlobal'] && $globalName === 'clone' && !$expr->isFirstClassCallable()) {
                foreach ($expr->args as $index => $arg) {
                    if (!$arg->unpack && ($arg->name?->name === 'object' || ($index === 0 && !$arg->name))) {
                        $this->assertCloneableOperand($arg->value);
                        break;
                    }
                }
            }
            if ($functionTarget['definitelyGlobal']
                && $globalName === 'clone'
                && !$expr->isFirstClassCallable()
                && $this->class
            ) {
                // PHP 8.5 clone-with applies property updates in the lexical
                // scope of the call site. Direct AOT method calls do not leave
                // a Zend execute frame on top, so preserve that scope while
                // invoking the builtin clone() implementation.
                $runtimeCallScope = $this->classDef?->trait
                    ? 'php::FakeScopeGuard::current()'
                    : $this->getClassEntryPtr($this->getFullClassName());
            }
            $nativeFn = $this->findNativeFunction($functionTarget['nativeLookup']);
            if ($nativeFn) {
                $functionDef = $this->getFunction($nativeFn);
                $resolvedTarget = $functionDef->getNamespacedName();
                $expr->setAttribute('nativeCall', $nativeFn);
                if ($expr->isFirstClassCallable()
                    && $this->functionRequiresNativeAbi($functionDef)
                ) {
                    $this->fatalError($expr, 'Native ABI functions cannot be converted to Zend closures');
                }
                // Function call placeholder, not a real function call
                if (count($expr->args) === 1 and $this->isPlaceholderExpr($expr->args[0])) {
                    return $this->genPlaceHolder($this->getLiteralString($resolvedTarget));
                }
                $this->checkNativeCallArgs($expr, $functionDef, $expr->args, $resolvedTarget);
                if ($this->shouldUseDynamicCallForNativeArgs($nativeFn, $expr->args)) {
                    if ($this->functionRequiresNativeAbi($functionDef)) {
                        $this->fatalError($expr, 'Native ABI functions cannot use argument unpacking that requires dynamic dispatch');
                    }
                    return $this->genRuntimeFunctionCall($this->getFuncPtr($resolvedTarget), $expr->args, $resolvedTarget);
                }
                try {
                    if ($functionDef->throwFactory && ($throwTarget = $expr->getAttribute('localThrowTarget')) !== null) {
                        return $throwTarget . ' = typephp_throw_to_catch(typephp_exception_' . $nativeFn . '('
                            . $this->parseNativeCallArgs($expr->args, $nativeFn) . '))';
                    }
                    $callee = $expr->getAttribute(self::ATTR_MULTI_RETURN_IMPL, false)
                        ? $this->getMultiReturnImplName($nativeFn)
                        : self::PREFIX . $nativeFn;
                    if ($functionDef->integerReferenceUpdate !== null
                        && ($update = $this->inlineReferenceUpdate($expr, $nativeFn, $functionDef->integerReferenceUpdate)) !== null) {
                        return $update;
                    }
                    if (($functionDef->indexReferenceUpdate !== null || $functionDef->integerParameterUpdate !== null
                        || $functionDef->arrayReferenceOperation !== null)
                        && ($update = $this->inlinePropertyReferenceUpdate($expr, $functionDef, $nativeFn)) !== null) {
                        return $update;
                    }
                    if (($functionDef->integerLookupLeaf || $functionDef->staticIntegerLookup !== null)
                        && ($lookup = $this->inlineIntegerLookup($expr, $functionDef, $nativeFn)) !== null) {
                        return $lookup;
                    }
                    if ($functionDef->integerBinaryLeaf !== null) {
                        $callee = $this->inlineIntegerBinaryLeaf($expr, $functionDef) ?? $callee;
                    }
                    $args = $this->parseNativeCallArgs($expr->args, $nativeFn);
                    $call = $callee . '(' . $this->nativeResultArguments($expr, $functionDef, $args) . ')';
                    if (!$expr->getAttribute(self::ATTR_MULTI_RETURN_IMPL, false)) {
                        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $this->getNativeCallResultStorageType($functionDef));
                    }
                    return $this->checkNativeStubResult($functionDef, $call);
                } catch (PlaceHolder) {
                    return $this->genPlaceHolder($this->getLiteralString($resolvedTarget));
                }
            }
            $mayCallGlobalBuiltin = $functionTarget['definitelyGlobal'] || $functionTarget['namespacedFallback'];
            $isNamespacedGetCalledClassFallback = $functionTarget['namespacedFallback']
                && $globalName === 'get_called_class'
                && $expr->args === []
                && $this->methodDef !== null
                && !$this->classDef?->nativeObject;
            // Policy applies only after compiled namespace shadows/imported
            // user functions have had a chance to resolve. A missing
            // namespaced short name can still fall back to a global builtin.
            if ($mayCallGlobalBuiltin) {
                $this->assertWasiFunctionSupported($expr, $globalName);
                $this->assertNanoFunctionSupported($expr, $globalName);
                if (!$isNamespacedGetCalledClassFallback && $this->isInternalFunction($globalName)) {
                    $this->markInternalFunctionCallbackCall($globalName, $expr->args);
                }
                if (in_array($globalName, Constants::UNSUPPORTED_FUNCTIONS, true)) {
                    $this->fatalError($expr, 'Unsupported function: `' . $globalName . '`');
                }
            }
            if ($mayCallGlobalBuiltin
                && ($globalName === 'get_class' || $globalName === 'get_parent_class')
                && (($expr->args === [] && $this->classDef?->nativeObject)
                    || ($expr->args !== []
                        && $this->isNativeObjectClass($this->detectClassOfExpr($expr->args[0]->value))))
            ) {
                $replacement = $globalName === 'get_class'
                    ? '`self::class` or a concrete class name'
                    : '`parent::class` or a concrete class name';
                $this->fatalError(
                    $expr,
                    "Native classes do not support runtime class introspection; use {$replacement}",
                );
            }
            if ($mayCallGlobalBuiltin
                && $globalName === 'get_called_class'
                && $this->classDef?->nativeObject
            ) {
                $this->fatalError(
                    $expr,
                    'Native classes do not support late static binding; use `self::class` or a concrete class name',
                );
            }
            // For dynamically dispatched functions, convert the function name to its fully qualified name including the namespace
            $name = $functionTarget['target'];
            if ($functionTarget['definitelyGlobal']) {
                $name = strtolower($name);
            }
            if ($functionTarget['definitelyGlobal']) {
                $this->checkInternalFunctionArgCount($name, $expr);
            }
            if ($functionTarget['definitelyGlobal']
                && $globalName === 'get_called_class'
                && $expr->args === []
                && $this->methodDef !== null
                && !$this->classDef?->nativeObject
            ) {
                // Direct AOT calls have no Zend method frame for the builtin
                // to inspect. Reuse the runtime scope used by static::class.
                return $this->getCalledClassExpr();
            }
            if ($functionTarget['namespacedFallback']
                && $globalName === 'get_called_class'
                && $expr->args === []
                && $this->methodDef !== null
                && !$this->classDef?->nativeObject
            ) {
                return $this->parseNamespacedGetCalledClassFallback(
                    $this->namespace . '\\' . ltrim($functionTarget['source'], '\\'),
                );
            }
            $nativeBuiltin = false;
            if ($functionTarget['namespacedFallback']) {
                // Native pointers and std containers cannot enter Zend. Their
                // keyword operations retain the same static ABI as Native stubs.
                $nativeBuiltin = $this->hasNativeBuiltinOperand($globalName, $expr);
                if (!$nativeBuiltin) {
                    return $this->parseRuntimeNamespacedFunctionCall($expr, $functionTarget['source']);
                }
            }
            $canOptimizeBuiltinFallback = $functionTarget['definitelyGlobal'] || $nativeBuiltin;
            if ($canOptimizeBuiltinFallback && $globalName === 'call_user_func_array'
                && ($direct = $this->guardedPackedCall($expr)) !== null) {
                return $direct;
            }
            if ($canOptimizeBuiltinFallback && in_array($globalName, ['array_key_exists', 'key_exists'], true)) {
                $typedKeyExists = $this->parseTypedArrayKeyExistsCall($expr);
                if ($typedKeyExists !== null) {
                    return $typedKeyExists;
                }
            }
            $code = $canOptimizeBuiltinFallback
                ? $this->parseFuncCallWithOptimizer($globalName, $expr)
                : false;
            if ($code !== false) {
                // Constant folding and native container operations do not
                // retain the PHP function. Record only emitted stdlib calls.
                if (str_contains($code, 'php::fn::')) {
                    $this->compilationStatistics->record(
                        CompilationStatistics::DIRECT_FUNCTIONS,
                        strtolower($globalName),
                    );
                }
                return $code;
            }
            $this->compilationStatistics->record(
                CompilationStatistics::RUNTIME_FUNCTIONS,
                strtolower($globalName),
            );
            if ($functionTarget['definitelyGlobal'] && $this->isInternalFunction($globalName)) {
                $directBuiltin = $runtimeCallScope === null && $this->canCallBuiltinDirectly($globalName, $expr->args);
                $returnType = Reflection::getFunction($globalName)?->getReturnType();
                if ($returnType instanceof \ReflectionNamedType && !$returnType->allowsNull()) {
                    $runtimeResultType = $this->detectFuncCallReturnType($globalName);
                }
            }
            $placeHolder = $this->getLiteralString($functionTarget['target']);
            $fn = $this->getFuncPtr($name);
            if ($this->debug) {
                $this->addBeforeStmtLine($this->formatCppLineComment('Func Call: ', $name . '()'));
            }
        } else {
            $this->compilationStatistics->record(
                CompilationStatistics::DYNAMIC_CAPABILITIES,
                'function-call',
            );
            $tmpVar = $this->addTmpVar(Type::VAR);
            $this->addBeforeStmtLine($tmpVar . ' = ' . $this->parseExpr($expr->name) . ';');
            $placeHolder = $fn = $tmpVar;
            $name = '';
        }
        try {
            if ($name === '' && $runtimeCallScope === null) {
                if ($this->isVarExpr($expr->name) && $this->callArgumentsMayRebindTarget($expr->args, $expr->name)) {
                    $fn = $this->snapshotCallOperand($fn);
                }
                $fallback = 'typephp_call_cached(' . $fn . ', ' . $this->getFunctionCallCache();
                $arguments = $expr->args ? $this->parseCallArgs($expr->args) : '';
                if (!$this->isWasiTarget() && !$this->debug && $this->isVarExpr($expr->name)
                    && $callableClass !== '' && $this->hasClass($callableClass)
                    && !$expr->isFirstClassCallable()
                    && ($targets = $this->guardedMethodTargets($callableClass, '__invoke', $expr->args))) {
                    return $this->emitGuardedCall($fn, $targets, $fallback, $arguments);
                }
                return $fallback . ($arguments === '' ? '' : ', ' . $arguments) . ')';
            }
            $args = '';
            if ($directBuiltin) {
                $args = ', php::BuiltinArgs{{}, ' . $this->parseCallArgs($expr->args, $name) . '}';
                if ($expr->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false)
                    && in_array($runtimeResultType, [Type::BOOL, Type::INT, Type::FLOAT], true)) {
                    // The handler still writes a real zval. Only discard the scalar conversion.
                    return '(void) php::detail::ValueCapture{{php::call(' . $fn . $args . ')}}';
                }
                if ($runtimeResultType === Type::STR) {
                    $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
                    return 'php::callString(' . $fn . $args . ')';
                }
            } elseif ($expr->args !== []) {
                $args = ', ' . $this->parseCallArgs($expr->args, $name);
            }
            if ($runtimeResultType === Type::ARRAY && $runtimeCallScope === null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
                return 'php::callArray(' . $fn . $args . ')';
            }
            $scopeArg = $runtimeCallScope === null ? '' : $runtimeCallScope . ', ';
            if ($name === 'call_user_func_array' && ($native = $this->packedCallbackTarget($expr)) !== null) {
                $arity = count($this->getFunction($native)->argInfoList);
                $array = $this->parseIdentifier($expr->args[1]->value);
                return 'typephp_call_packed<' . self::PREFIX . $native . '>(' . $array
                    . ', [&]() { return php::call(' . $fn . $args . '); }, std::make_index_sequence<' . $arity . '>{})';
            }
            return $this->convertRuntimeCallResult($runtimeResultType, 'php::call(' . $scopeArg . $fn . $args . ')');
        } catch (PlaceHolder) {
            return $this->genPlaceHolder($placeHolder);
        }
    }

    /**
     * Erase the static type of a value through std::any(). An omitted value
     * explicitly creates dynamic storage initialized to null.
     */
    protected function parseAnyCompileTimeCall(CallLike $expr): string
    {
        $args = $expr->getRawArgs();
        if (count($args) === 0) {
            return self::VALUE_NULL;
        }
        if (count($args) !== 1
            || !$args[0] instanceof Node\Arg
            || $args[0]->unpack
        ) {
            $this->fatalError($expr, 'The std::any function expects zero or one non-unpacked argument');
        }
        $value = $args[0]->value;
        if ($this->isNativeObjectClass($this->detectClassOfExpr($value))) {
            $this->fatalError(
                $value,
                'Native objects cannot be converted to mixed with std::any(); use an explicitly typed Native variable',
            );
        }
        if ($this->isVarExpr($value)) {
            $this->assertStdContainerDoesNotEscapeNativeObjects(
                $value,
                $this->parseIdentifier($value),
            );
        }
        return $this->parseExprAsValue($value);
    }

    /**
     * Restore a concrete Zend object type through std::object().
     */
    protected function parseObjectCompileTimeCall(Expr\StaticCall $expr): string
    {
        if (count($expr->args) !== 2
            || !$expr->args[0] instanceof Node\Arg
            || !$expr->args[1] instanceof Node\Arg
            || $expr->args[0]->unpack
            || $expr->args[1]->unpack
        ) {
            $this->fatalError($expr, 'The std::object function expects exactly two non-unpacked arguments');
        }

        $value = $this->parseExprAsValue($expr->args[0]->value);
        $className = $this->resolveClassNameArg($expr->args[1]->value);
        return 'php::toObject(' . $value . ', ' . $this->getClassEntryPtr($className) . ')';
    }

    private function parseNamedExitMessageCall(string $name, Expr\FuncCall $expr): ?string
    {
        if (!in_array(strtolower($name), ['exit', 'die'], true)
            || $expr->isFirstClassCallable()
            || count($expr->args) !== 1
        ) {
            return null;
        }

        $arg = $expr->args[0];
        if (!$arg instanceof Node\Arg
            || $arg->unpack
            || $arg->name?->toString() !== 'message'
        ) {
            return null;
        }

        // PHP 8.4 exposes this builtin argument as $status. TypePHP also
        // accepts the clearer $message alias and lowers it to the same AOT
        // exit path without changing php-parser's call representation.
        return $this->parseExit(new Expr\Exit_($arg->value, $expr->getAttributes()));
    }
}
