<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Generator;

use TypePhp\Analysis\CompactVariableNames;
use TypePhp\Analysis\IntegerReferenceUpdate;
use TypePhp\Analysis\LocalClosureAnalyzer;
use TypePhp\Syntax\AsyncLowering;
use TypePhp\Type;

use TypePhp\Entity\ArgInfo;
use TypePhp\Context\ClosureBodies;
use TypePhp\Context\FunctionContext;
use TypePhp\Transform\CompileTimeAttribute;
use TypePhp\Transform\NativePropertyTypeLowering;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\NullableType;
use PhpParser\Node\UnionType;
use PhpParser\NodeAbstract;
use PhpParser\NodeFinder;
use PhpParser\Node\Expr\Variable;

trait ClosureGenerator
{
    protected function genNewClosure(string $callback, string $uses, bool $hasThis, array $params = [], bool $compiled = false): string
    {
        $thisArg = $hasThis ? 'this_' : '{}';
        if ($this->classDef?->isNative()) {
            $thisArg = '{}';
            $scope = 'nullptr';
        } elseif ($this->classDef?->trait !== null) {
            // PHP flattens a trait method into the consuming class. A closure
            // declared in that method therefore uses the consuming class as
            // its lexical scope, never the trait's own class entry.
            $scope = $this->getCalledCeExpr();
        } else {
            $scope = $this->class
                ? $this->getClassEntryPtr($this->getFullClassName())
                : 'nullptr';
        }
        if ($compiled) {
            return 'php::newCompiledClosure(' . $callback . ', ' . $uses . ', ' . $thisArg . ', ' . $scope . ')';
        }
        return 'php::newClosureWithParameters(' . $callback . ', ' . $uses . ', ' . $thisArg . ', ' . $scope
            . ', { ' . $this->genClosureParameterDescriptors($params) . ' }, php::ClosureStrictTypes::Enabled)';
    }

    private function genClosureParameterDescriptors(array $params, ?array $signature = null): string
    {
        $descriptors = [];
        foreach ($params as $index => $param) {
            $name = is_string($param->var->name)
                ? $param->var->name
                : $this->unescapeVarName($this->parseIdentifier($param->var));
            $descriptors[] = 'php::ClosureParameter{'
                . $this->genCharPtr($name, true) . ', '
                . $this->escapeBool($param->byRef) . ', '
                . $this->escapeBool($param->variadic) . ', '
                . $this->escapeBool(!$param->variadic && $param->default === null)
                . ($signature ? ', ' . self::callbackTypeMask($signature['params'][$index]) : '')
                . $this->callbackClassLiteral($signature, $index + 1) . '}';
        }
        return implode(', ', $descriptors);
    }

    protected function parseArrowFunction(Expr\ArrowFunction $expr): string
    {
        return $this->genClosure($expr, $expr->params, $this->collectClosureUses($expr));
    }

    /** @return list<Node\ClosureUse> */
    private function collectClosureUses(Expr\ArrowFunction|Expr\Closure $expr): array
    {
        if ($expr instanceof Expr\Closure && !$expr->getAttribute(AsyncLowering::BLOCK)) {
            return $expr->uses;
        }
        $uses = [];
        $this->collectImplicitVariables($expr, [], $uses);
        return array_values($uses);
    }

    /**
     * @param array<string, true> $shadowed
     * @param array<string, Node\ClosureUse> $uses
     */
    private function collectImplicitVariables(mixed $value, array $shadowed, array &$uses): void
    {
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof Expr\Closure) {
                if ($node->getAttribute(AsyncLowering::BLOCK)) {
                    $this->collectBlockVariables($node->stmts, $shadowed, $uses);
                } else {
                    $this->collectImplicitVariables($node->uses, $shadowed, $uses);
                }
                continue;
            }
            if ($node instanceof Expr\ArrowFunction) {
                $innerShadowed = $shadowed;
                foreach ($node->params as $param) {
                    if ($param->var instanceof Variable && is_string($param->var->name)) {
                        $innerShadowed[$param->var->name] = true;
                    }
                }
                $this->collectImplicitVariables($node->expr, $innerShadowed, $uses);
                continue;
            }
            if ($node instanceof Node\Stmt\ClassLike || $node instanceof Node\Stmt\Function_) {
                continue;
            }
            if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name
                && strcasecmp($node->name->toString(), 'compact') === 0 && !$node->isFirstClassCallable()
                && $this->resolveStaticFunctionCallTarget($node->name)['lower'] === 'compact') {
                foreach ($node->getArgs() as $arg) {
                    foreach (CompactVariableNames::resolve($arg->value) ?? [] as $name) {
                        $this->collectImplicitVariables(new Variable($name->value, $name->getAttributes()), $shadowed, $uses);
                    }
                }
            }
            if ($node instanceof Node\Stmt\Foreach_ || $node instanceof Node\Stmt\Catch_) {
                $local = $shadowed;
                if ($node instanceof Node\Stmt\Foreach_) {
                    $this->collectImplicitVariables($node->expr, $shadowed, $uses);
                    $targets = [$node->keyVar, $node->valueVar];
                } else {
                    $targets = [$node->var];
                }
                foreach ($targets as $target) {
                    if ($target instanceof Variable && is_string($target->name)) {
                        $local[$target->name] = true;
                    } else {
                        $this->collectImplicitVariables($target, $shadowed, $uses);
                    }
                }
                $this->collectBlockVariables($node->stmts, $local, $uses);
                continue;
            }
            if ($node instanceof Variable) {
                if (!is_string($node->name)) {
                    $this->collectImplicitVariables($node->name, $shadowed, $uses);
                    continue;
                }
                if ($node->name === 'this'
                    || isset($shadowed[$node->name])
                    || $this->isSuperGlobal($node->name)
                ) {
                    continue;
                }
                $varName = $this->escapeVarName($node->name);
                if ($varName === 'this_'
                    || isset($uses[$varName])
                    || !$this->hasVar($varName)
                ) {
                    continue;
                }
                $uses[$varName] = new Node\ClosureUse($node);
                continue;
            }
            foreach ($node->getSubNodeNames() as $field) {
                $child = $node->{$field};
                if ($field === 'stmts' && is_array($child)) {
                    $this->collectBlockVariables($child, $shadowed, $uses);
                } else {
                    $this->collectImplicitVariables($child, $shadowed, $uses);
                }
            }
        }
    }

    /**
     * A direct local definition hides the outer name only after its RHS has been read.
     * @param array<string, true> $shadowed
     * @param array<string, Node\ClosureUse> $uses
     */
    private function collectBlockVariables(array $stmts, array $shadowed, array &$uses): void
    {
        foreach ($stmts as $stmt) {
            // for initializers run unconditionally, and their bindings stay
            // visible after the loop in the same function scope.
            if ($stmt instanceof Node\Stmt\For_) {
                $this->collectBlockExpressions($stmt->init, $shadowed, $uses);
                $this->collectImplicitVariables($stmt->cond, $shadowed, $uses);
                $this->collectBlockVariables($stmt->stmts, $shadowed, $uses);
                $this->collectImplicitVariables($stmt->loop, $shadowed, $uses);
                continue;
            }
            if ($stmt instanceof Node\Stmt\Expression) {
                $this->collectBlockExpressions([$stmt->expr], $shadowed, $uses);
                continue;
            }
            if ($stmt instanceof Node\Stmt\Global_ || $stmt instanceof Node\Stmt\Static_) {
                foreach ($stmt->vars as $item) {
                    $var = $item instanceof Node\StaticVar ? $item->var : $item;
                    if ($var instanceof Variable && is_string($var->name)) {
                        $shadowed[$var->name] = true;
                    }
                }
                continue;
            }
            $this->collectImplicitVariables($stmt, $shadowed, $uses);
        }
    }

    /**
     * @param array<string, true> $shadowed
     * @param array<string, Node\ClosureUse> $uses
     */
    private function collectBlockExpressions(array $expressions, array &$shadowed, array &$uses): void
    {
        foreach ($expressions as $expr) {
            if ($expr instanceof Expr\Assign && $expr->var instanceof Variable && is_string($expr->var->name)) {
                $this->collectImplicitVariables($expr->expr, $shadowed, $uses);
                $shadowed[$expr->var->name] = true;
            } else {
                $this->collectImplicitVariables($expr, $shadowed, $uses);
            }
        }
    }

    protected function parseClosure(Expr\Closure $expr): string
    {
        return $this->genClosure($expr, $expr->params, $this->collectClosureUses($expr));
    }

    /**
     * Lower a proven non-escaping local Closure at its PHP creation site.
     * Returning null deliberately selects the ordinary Zend Closure path.
     */
    protected function parseNativeLocalClosureAssignment(Expr\Assign $assign): ?string
    {
        $candidate = $this->context->getLocalClosureCandidate($assign);
        if ($candidate === null) {
            return null;
        }
        $name = $this->parseIdentifier($assign->var);
        $expr = $candidate['closure'];
        $recursive = LocalClosureAnalyzer::capturesSelf($expr, $assign->var->name);
        if (($recursive && $this->isWasiTarget()) || (!$recursive && $this->hasVar($name))) {
            return null;
        }

        $this->bindCallbackAssignment($assign->var, $expr);
        if ($this->isNativeCallback($this->context->callbackSignatures[$name] ?? null)) {
            return null;
        }
        $uses = $this->collectClosureUses($expr);
        if ($expr instanceof Expr\ArrowFunction && $uses && $expr->expr instanceof Expr\ArrowFunction) {
            return null;
        }
        $capturePlan = $recursive ? ['cpp' => [], 'bindings' => [], 'self' => $name]
            : $this->buildNativeLocalClosureCapturePlan($uses, $expr);
        if ($capturePlan === null) {
            return null;
        }
        $writes = (new \TypePhp\Analysis\ObjectBindingAnalyzer())->analyze(
            $expr instanceof Expr\ArrowFunction ? $expr->expr : $expr->stmts, true,
        );
        foreach ($capturePlan['bindings'] as $binding) {
            if ($binding['type'] === Type::OBJECT && $binding['class'] === ''
                && (isset($writes['*']) || isset($writes[$this->unescapeVarName($binding['name'])]))) {
                return null;
            }
        }

        $initialize = '';
        if ($this->context->inContinuableLoop && !$recursive) {
            foreach ($capturePlan['bindings'] as $binding) {
                if ($binding['snapshot'] === null) {
                    continue;
                }
                if (count($uses) !== 1 || $binding['type'] !== Type::OBJECT || $this->functionDef?->generator
                    || $this->getRawVarType($binding['name']) !== Type::OBJECT) {
                    return null;
                }
                // The PHP closure survives the iteration until reassignment
                // or function exit. Keep its private snapshot alive for that
                // duration, even when the source variable is reassigned.
                $slot = $this->addTmpVar(Type::OBJECT);
                $initialize = $slot . ' = ' . $binding['name'] . ';' . PHP_EOL . $this->getIndent();
                $capturePlan['cpp'] = ['&' . $binding['snapshot'] . ' = ' . $slot];
            }
        }
        $lambda = $this->genLocalLambda($expr, $capturePlan);
        $this->context->registerNativeLocalClosure($name, $assign, $this->getClosureDeclaredStorage($expr->returnType));
        return $initialize . 'auto ' . $name . ' = ' . ($recursive ? 'TypePhpRecursiveClosure{' . $lambda . '}' : $lambda);
    }

    private function assertNoNativeThisCapture(Expr\Closure|Expr\ArrowFunction $expr): void
    {
        foreach ((new NodeFinder())->findInstanceOf($expr, Variable::class) as $var) {
            if ($var->name === 'this') {
                $this->fatalError($var, 'Native objects cannot be bound as $this to closures');
            }
        }
    }

    /** Read creation-site snapshots before making per-invocation copies. No captured value may escape. */
    private function capturedIntegerReturn(Expr\Closure|Expr\ArrowFunction $expr, array $bindings): string
    {
        if (!$expr->returnType instanceof Node\Identifier || $expr->returnType->toLowerString() !== 'int'
            || $expr->byRef || $this->debug || $this->isWasiTarget() || $this->isNanoMode()
            || $this->noLiteralStrings || !$this->usesNativeScalarStorage(Type::INT)) {
            return '';
        }
        $body = $expr instanceof Expr\ArrowFunction ? $expr->expr
            : (count($expr->stmts) === 1 && $expr->stmts[0] instanceof Node\Stmt\Return_ ? $expr->stmts[0]->expr : null);
        $read = $body instanceof Expr\BinaryOp\Plus ? $body->left : $body;
        if (!$read instanceof Expr\BinaryOp\Coalesce || !$read->left instanceof Expr\ArrayDimFetch
            || !$read->right instanceof Node\Scalar\Int_ || !$this->isNativeIntegerValue($read->right)
            || ($body !== $read && !$this->isNativeIntegerValue($body->right))) {
            return '';
        }
        $captures = [];
        foreach ($bindings as $binding) {
            if (isset($binding['nativeClass']) || $binding['snapshot'] === null || isset($binding['typedArray'])
                || !in_array($binding['type'], [Type::OBJECT, Type::STR, Type::ARRAY], true)) {
                return '';
            }
            $captures[$binding['name']] = $binding['snapshot'];
        }
        $base = $read->left->var;
        $var = $base instanceof Expr\PropertyFetch ? $base->var : $base;
        if (!$var instanceof Expr\Variable || !is_string($var->name)
            || !isset($captures[$name = $this->parseIdentifier($var)])) {
            return '';
        }
        $dim = $read->left->dim;
        if ($dim instanceof Expr\Variable && $this->isStableLocalIndex($dim)) {
            $key = $this->parseIdentifier($dim);
            $key = (string) ($captures[$key] ?? $key);
        } elseif ($dim instanceof Expr\BinaryOp\BitwiseAnd && $this->isNativeIntegerValue($dim->left)
            && $this->isNativeIntegerValue($dim->right)) {
            $key = $this->parseExpr($dim);
        } elseif ($dim instanceof Node\Scalar\Int_ || $dim instanceof Node\Scalar\String_) {
            $key = $this->parseIdentifier($dim);
        } else {
            return '';
        }
        if ($base === $var && $this->getRawVarType($name) === Type::ARRAY) {
            $probe = 'php::detail::probeDim(' . $captures[$name] . '.const_ptr(), ' . $key . ')';
        } elseif ($base instanceof Expr\PropertyFetch && $base->name instanceof Node\Identifier
            && $this->getRawVarType($name) === Type::OBJECT && $this->hasClass($class = $this->detectDeclaredClassOfExpr($var))
            && !$this->isNativeObjectClass($class) && $this->getClass($class)->hasProperty($base->name->name)) {
            $field = $this->getClass($class)->getProperty($base->name->name);
            if (!$field->isPublic() || $field->isStatic() || $field->virtual || $field->getter || $field->setter
                || $field->type !== Type::ARRAY || $field->typedArray) {
                return '';
            }
            $probe = 'php::detail::probePropertyIndex(' . $captures[$name] . ', ' . $this->getClassEntryPtr($class)
                . ', ' . $this->getPropertyOffset($class, $base->name->name) . ', ' . $key . ')';
        } else {
            return '';
        }
        $value = 'typephp_integer_dim(' . $probe . ', {' . $this->parseIdentifier($read->right) . ', true})';
        if ($body !== $read) {
            $value = 'typephp_integer_binary<php::detail::intAddOverflow>(' . $value . ', {'
                . $this->parseIdentifier($body->right) . ', true})';
        }
        $term = $this->genTmpVarName();
        return $this->getIndent() . 'if (auto ' . $term . ' = ' . $value . '; ' . $term
            . '.valid) return php::Var(' . $term . '.value);' . PHP_EOL;
    }

    private function genLocalLambda(
        Expr\Closure|Expr\ArrowFunction $expr,
        array $capturePlan,
        ?array $signature = null,
        ?array $inline = null,
    ): string
    {
        // The local lambda no longer crosses a Zend boundary, but its declared
        // PHP signature remains observable at each direct call.
        foreach ($expr->params as $param) {
            if (!$param->type instanceof Node\Name) {
                $this->resolveTypeDecl($param->type, self::DECL_TYPE_OF_PARAM);
            }
        }
        if (!$expr->returnType instanceof Node\Name) {
            $this->resolveTypeDecl($expr->returnType, self::DECL_TYPE_OF_RETURN);
        }

        $closureMagicName = $this->getClosureMagicName($expr);
        $parameters = [];
        $body = $this->withFunctionContext(new FunctionContext(), function () use ($expr, $closureMagicName, $capturePlan, $signature, $inline, &$parameters): string {
            $this->context->inClosure = true;
            $this->context->closureNativeReturnType = $inline['result'] ?? null;
            $this->context->closureMagicName = $closureMagicName;
            $this->inGeneratorBody = false;
            $this->indentLevel++;

            $body = $expr instanceof Expr\ArrowFunction ? $expr->expr : $expr->stmts;
            $this->prepareReferenceCaptureDegradations($body);
            $this->prepareLiteralArrayShapes($body);
            $this->prepareObjectBindingFacts($body);

            $returnType = $expr->returnType;
            $returnTypeName = $returnType instanceof Node\Identifier
                ? strtolower($returnType->name)
                : '';
            if ($this->isNativeObjectClass($signature['classes'][0] ?? '')) {
                $this->context->nativeCallbackReturnClass = $signature['classes'][0];
            } elseif ($returnType !== null && $returnTypeName !== 'void') {
                $returnTypeInfo = $this->buildTypeCheckFromNode($returnType, true);
                if (!empty($returnTypeInfo['check'])) {
                    $this->context->closureReturnTypeCheck = $returnTypeInfo['check'];
                    $this->context->closureReturnTypeStr = $returnTypeInfo['typeStr'];
                }
            }

            $parameterChecks = '';
            if (isset($capturePlan['self'])) {
                $self = $capturePlan['self'];
                $parameters[] = '[[maybe_unused]] auto &' . $self;
                $this->context->registerRecursiveClosureParameter($self, $this->getClosureDeclaredStorage($returnType));
            }
            foreach ($expr->params as $index => $param) {
                $paramName = $this->parseIdentifier($param->var);
                $class = $signature['classes'][$index + 1] ?? '';
                if ($this->isNativeObjectClass($class)) {
                    $parameters[] = $this->getNativeStorageType($class) . ($this->isNativeEnum($class) ? ' ' : '') . $paramName;
                    $this->addArgument($paramName, $this->getNativeStorageType($class));
                    $this->addNativeObject($paramName, $class);
                    $this->markNativeObjectNonNull($paramName);
                    if ($inline !== null && !($signature['checkedNative'] ?? false)) {
                        $parameterChecks .= $this->getIndent() . $this->requireNativeValue($class, $paramName) . ';' . PHP_EOL;
                    }
                    continue;
                }
                if (isset($inline['params'][$index])) {
                    $parameters[] = $this->inlineScalarParameter(
                        $param, $signature['params'][$index], $inline['params'][$index], $parameterChecks,
                    );
                    continue;
                }
                if ($signature !== null && $param->byRef) {
                    $parameters[] = Type::REF . ' &' . $paramName;
                    $this->addArgument($paramName, Type::REF);
                    $parameterChecks .= $this->genNativeLocalClosureParamTypeCheck($param, $paramName, $index);
                    continue;
                }
                [$input, $initialization] = $this->prepareClosureParameterStorage($param, $index);
                $parameters[] = Type::VAR . ' ' . $input;
                if (CompileTimeAttribute::consume($param, 'Immutable')) {
                    $this->context->markImmutableBinding($paramName, $this->immutableTypeNodeMayBeObject($param->type));
                }
                $parameterChecks .= $initialization;
            }

            $captureCopies = '';
            foreach ($capturePlan['bindings'] as $binding) {
                if (isset($binding['typedArray'], $this->context->varTypeDegradations[$binding['name']])) {
                    $this->fatalError($expr, 'Typed arrays cannot be captured by reference');
                }
                if (isset($binding['nativeClass'])) {
                    $name = $binding['name'];
                    $type = $binding['type'];
                    // The creation-site snapshot is already rooted. Only a
                    // rebound local needs a separate root on each invocation.
                    if ($this->context->getObjectBindingWriteCount($name) > 0) {
                        $this->addLocalVar($name, $type);
                        $target = $name;
                    } else {
                        $this->addArgument($name, $type);
                        $target = "$type $name";
                    }
                    $this->addNativeObject($name, $binding['nativeClass']);
                    $captureCopies .= $this->getIndent() . $target . ' = ' . $binding['snapshot'] . ';' . PHP_EOL;
                    if ($binding['immutable']) {
                        $this->context->markImmutableBinding($binding['name'], $binding['immutableObject']);
                    }
                    continue;
                }
                $this->addArgument($binding['name'], $binding['type']);
                if ($binding['snapshot'] !== null) {
                    // PHP copies a by-value lexical variable into each invocation.
                    // Mutating one call must not change the creation-site snapshot.
                    $captureCopies .= $this->getIndent() . $this->getRawVarType($binding['name']) . ' ' . $binding['name']
                        . ' = ' . $binding['snapshot'] . ';' . PHP_EOL;
                }
                if ($binding['signature'] !== null) {
                    $this->context->callbackSignatures[$binding['name']] = $binding['signature'];
                }
                if ($binding['typedArray'] !== null) {
                    $this->context->registerTypedArrayContract($binding['name'], $binding['typedArray']);
                }
                if ($binding['class'] !== '') {
                    $this->context->declareObjectClass($binding['name'], $binding['class']);
                    if ($this->isFinalClass($binding['class'])) {
                        $this->addObject($binding['name'], $binding['class']);
                    }
                }
                if ($binding['immutable']) {
                    $this->context->markImmutableBinding($binding['name'], $binding['immutableObject']);
                }
            }

            $fast = $inline === null && $signature === null ? $this->capturedIntegerReturn($expr, $capturePlan['bindings']) : '';
            if ($expr instanceof Expr\ArrowFunction && $this->context->nativeCallbackReturnClass === ''
                && $this->isNativeObjectClass($this->detectClassOfExpr($expr->expr))) {
                $this->fatalError($expr, 'Native object return values require a matching callback signature');
            }
            if ($this->context->nativeCallbackReturnClass !== '') {
                $body = $this->parseStmts($expr instanceof Expr\ArrowFunction
                    ? [new Node\Stmt\Return_($expr->expr)] : $expr->stmts);
            } else {
                $body = $this->genClosureBody($expr);
            }
            if ($this->context->needsUserCodeCallableScope()) {
                $body = $this->genUserCodeCallableScopeGuard() . $body;
            }
            $code = $this->genScopeVarDecl() . $parameterChecks . $fast . $captureCopies . $body;
            if (!str_ends_with($code, PHP_EOL)) {
                $code .= PHP_EOL;
            }
            return $code;
        });

        $result = $inline['storage'] ?? $inline['result']
            ?? ($signature === null ? Type::VAR : $this->callbackSlotType($signature, 0));
        return '[' . implode(', ', $capturePlan['cpp']) . ']('
            . implode(', ', $parameters) . ') mutable -> ' . $result . ' {' . PHP_EOL
            . $body . $this->getIndent() . '}';
    }

    /**
     * Only the incoming slot has the element width. PHP expressions and writes
     * use the same promoted storage as an ordinary typed closure parameter.
     */
    private function inlineScalarParameter(Node\Param $param, string $type, string $storage, string &$init): string
    {
        $name = $this->parseIdentifier($param->var);
        $this->addArgument($name, $type);
        if (CompileTimeAttribute::consume($param, 'Immutable')) {
            $this->context->markImmutableBinding($name, false);
        }
        $local = $this->getRawVarType($name);
        if ($local === $storage) {
            return "$storage $name";
        }
        $input = $this->genTmpVarName();
        $init .= $this->getIndent() . "$local $name = static_cast<$type>($input);" . PHP_EOL;
        return "$storage $input";
    }

    /** @return array{type: string, class: string} */
    private function getClosureDeclaredStorage(?NodeAbstract $type): array
    {
        if (($type instanceof UnionType || $type instanceof IntersectionType || $type instanceof NullableType)
            && $this->isObjectOnlyTypeNode($type) && $this->getNullableObjectTypeNode($type) === null) {
            return ['type' => Type::OBJECT, 'class' => ''];
        }
        if ($type === null || ($type instanceof Node\Identifier
            && in_array(strtolower($type->name), ['void', 'never', 'mixed', 'any'], true))) {
            return ['type' => Type::VAR, 'class' => ''];
        }
        $entries = $this->buildTypeCheckFromNode($type, true)['check'];
        $class = '';
        $storage = Type::VAR;
        $nullable = false;
        foreach ($entries as $entry) {
            if ($entry['kind'] === 'isNull') {
                $nullable = true;
                continue;
            }
            if ($storage !== Type::VAR) {
                return ['type' => Type::VAR, 'class' => ''];
            }
            $storage = match ($entry['kind']) {
                'isInt' => Type::INT, 'isFloat' => Type::FLOAT, 'isBool' => Type::BOOL,
                'isString' => Type::STR, 'isArray' => Type::ARRAY,
                'isObject', 'instanceof' => Type::OBJECT,
                default => Type::VAR,
            };
            if ($storage === Type::VAR) {
                return ['type' => Type::VAR, 'class' => ''];
            }
            $class = $entry['class'] ?? '';
        }
        if ($nullable && $storage !== Type::OBJECT) {
            return ['type' => Type::VAR, 'class' => ''];
        }
        return ['type' => $storage, 'class' => $class === 'static' ? '' : $class];
    }

    /** @return array{string, string, bool} Raw ABI name, checked initialization, borrowed input. */
    private function prepareClosureParameterStorage(Node\Param $param, int $index, bool $fromZendFrame = false): array
    {
        $name = $this->parseIdentifier($param->var);
        $storage = $this->getClosureDeclaredStorage($param->type);
        $type = isset($this->context->varTypeDegradations[$name]) ? Type::VAR : $storage['type'];
        if ($type === Type::OBJECT && $storage['class'] === ''
            && $this->context->getObjectBindingWriteCount($name) > 0) {
            $type = Type::VAR;
        }
        // The temporary view is read only until a checked owning/native
        // local exists. Float normalization and reference/default parameters
        // retain an owning input because their checks can write the value.
        $borrowed = $fromZendFrame && $param->default === null
            && $param->type instanceof Node\Identifier
            && in_array(strtolower($param->type->name), ['int', 'bool', 'string'], true)
            && in_array($type, [Type::INT, Type::BOOL, Type::STR], true);
        $input = $type === Type::VAR ? $name : $this->genTmpVarName();
        $this->addArgument($name, $type);
        $code = $this->genNativeLocalClosureParamTypeCheck($param, $input, $index);
        if ($input !== $name) {
            $value = $type === Type::OBJECT ? 'php::Object(' . $input . ')' : $this->convertExprFromType($type, $input);
            $code .= $this->getIndent() . $type . ' ' . $name . ' = ' . $value . ';' . PHP_EOL;
            // The typed value owns the original argument before user code runs.
            if (!$borrowed) {
                $code .= $this->getIndent() . $input . '.unset();' . PHP_EOL;
            }
        }
        if ($type === Type::OBJECT && $storage['class'] !== '') {
            $this->context->declareObjectClass($name, $storage['class']);
            if ($this->isFinalClass($storage['class'])) {
                $this->addObject($name, $storage['class']);
            }
        }
        return [$input, $code, $borrowed];
    }

    private function importCapturedClosureValue(FunctionContext $outer, string $name, string $value, bool $byRef, ?int $captureIndex = null): string
    {
        if (isset($outer->callbackSignatures[$name])) {
            $this->context->callbackSignatures[$name] = $outer->callbackSignatures[$name];
        }
        $type = Type::getReferencedType($outer->localVars[$name] ?? Type::VAR);
        $class = $outer->declaredObjects[$name] ?? $outer->objects[$name] ?? $outer->stableObjects[$name] ?? '';
        if ($byRef || isset($this->context->varTypeDegradations[$name])
            || ($type === Type::OBJECT && $class === '' && $this->context->getObjectBindingWriteCount($name) > 0)
            || !in_array($type, [Type::INT, Type::FLOAT, Type::BOOL, Type::STR, Type::ARRAY, Type::OBJECT], true)) {
            $type = Type::VAR;
        }
        $this->addArgument($name, $type);
        if ($type === Type::OBJECT) {
            if ($class !== '') {
                $this->context->declareObjectClass($name, $class);
                if ($this->isFinalClass($class)) {
                    $this->addObject($name, $class);
                }
            }
        }
        $converted = $captureIndex !== null && $type !== Type::VAR
            ? 'vars_.getValue<' . $type . '>(' . $captureIndex . ')'
            : ($type === Type::OBJECT ? 'php::Object(' . $value . ')' : $this->convertExprFromType($type, $value));
        return $this->getIndent() . $type . ' ' . $name . ' = ' . $converted . ';' . PHP_EOL;
    }

    /**
     * @param list<Node\ClosureUse> $uses
     * @return array{
     *     cpp: list<string>,
     *     bindings: list<array{name: string, type: string, snapshot: ?string, class: string, immutable: bool, immutableObject: bool, typedArray: ?array}>
     * }|null
     */
    private function buildNativeLocalClosureCapturePlan(array $uses, Expr\Closure|Expr\ArrowFunction $expr): ?array
    {
        $cpp = [];
        $bindings = [];
        $reserved = [];
        foreach ((new NodeFinder())->findInstanceOf($expr, Variable::class) as $variable) {
            if (is_string($variable->name)) {
                $reserved[$this->escapeVarName($variable->name)] = true;
            }
        }
        foreach ($uses as $useItem) {
            if (!$this->isVarExpr($useItem->var) || !is_string($useItem->var->name)) {
                return null;
            }
            $name = $this->parseIdentifier($useItem->var);
            if (!$this->hasLocalVar($name)
                || $this->isNativeObjectVar($name)
                || $this->isStdContainer($name)
            ) {
                return null;
            }

            if ($useItem->byRef && isset($this->context->callbackSignatures[$name])) {
                $this->fatalError($useItem, 'std::func cannot be captured by reference');
            }
            $rawType = $this->getRawVarType($name);
            $valueType = Type::getReferencedType($rawType);
            $snapshot = null;
            if ($useItem->byRef) {
                // Reference-captured locals are pre-degraded to php::Var. A
                // native, non-escaping lambda can bind that slot directly;
                // it does not need to manufacture a Zend reference wrapper.
                $captureType = $valueType === Type::VAR
                    ? Type::VAR
                    : Type::getReferenceType($valueType);
                if ($captureType === null) {
                    return null;
                }
                $cpp[] = '&' . $name;
            } else {
                if ($rawType === Type::REF || !in_array($valueType, [
                    Type::VAR,
                    Type::BOOL,
                    Type::INT,
                    Type::FLOAT,
                    Type::OBJECT,
                    Type::ARRAY,
                    Type::STR,
                ], true)) {
                    return null;
                }
                $captureType = $valueType;
                do {
                    $snapshot = $this->genTmpVarName() . '_capture';
                } while (isset($reserved[$snapshot]));
                $cpp[] = $snapshot . ' = ' . ($valueType === Type::VAR ? 'php::copyValue(' . $name . ')' : $name);
            }

            $bindings[] = [
                'name' => $name,
                'snapshot' => $snapshot,
                'type' => $captureType,
                'class' => $valueType === Type::OBJECT ? $this->getDeclaredObjectType($name) : '',
                'immutable' => isset($this->context->immutableVars[$name]),
                'immutableObject' => isset($this->context->immutableObjectVars[$name]),
                'typedArray' => $this->context->getTypedArrayContract($name),
                'signature' => $this->context->callbackSignatures[$name] ?? null,
            ];
        }
        return ['cpp' => $cpp, 'bindings' => $bindings];
    }

    private function genNativeLocalClosureParamTypeCheck(Node\Param $param, string $var, int $index): string
    {
        if ($param->type === null) {
            return '';
        }
        $typeInfo = $this->buildTypeCheckFromNode($param->type, true);
        if (empty($typeInfo['check'])) {
            return '';
        }

        $argInfo = new ArgInfo();
        $argInfo->name = $var;
        $argInfo->phpName = is_string($param->var->name)
            ? $param->var->name
            : $this->unescapeVarName($var);
        $argInfo->type = Type::VAR;
        $argInfo->typeCheck = $typeInfo['check'];
        $argInfo->typeStr = $typeInfo['typeStr'];
        $argInfo->typeNode = $param->type;
        return $this->genClosureParamCheck($argInfo, $index);
    }

    protected function parseNativeLocalClosureCall(Expr\FuncCall $expr, string $name): ?string
    {
        if (!$this->context->isNativeLocalClosure($name)) {
            return null;
        }

        $arguments = [];
        $forceMaterialize = count($expr->args) > 1;
        foreach ($expr->args as $argument) {
            $this->assertExprCanBeUsedAsValue($argument->value, 'function argument');
            if ($this->isVarExpr($argument->value)) {
                $this->assertStdContainerDoesNotEscapeNativeObjects(
                    $argument,
                    $this->parseIdentifier($argument->value),
                );
            }
            $class = $this->detectClassOfExpr($argument->value);
            if ($class !== '' && $this->isNativeObjectClass($class)) {
                $this->fatalError(
                    $argument,
                    'Native objects cannot cross a local Closure php::Var parameter boundary',
                );
            }

            if ($this->isVarExpr($argument->value)
                && $this->isStdContainer($this->parseIdentifier($argument->value))
            ) {
                $value = $this->parseOrderedArg($argument);
            } else {
                $value = $this->parseOrderedOperand($argument->value, false, $forceMaterialize);
            }
            $arguments[] = $this->materializeCallArgValue($argument->value, $value);
        }
        $call = $name . '(' . implode(', ', $arguments) . ')';
        $storage = $this->context->getNativeLocalClosureResult($name);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $storage['type']);
        return $storage['type'] === Type::OBJECT
            ? 'php::Object(' . $call . ')' : $this->convertExprFromType($storage['type'], $call);
    }

    protected function isReturnStmtInLastLine(array $stmts, bool $inFinally = false): bool
    {
        $last = $stmts ? $stmts[array_key_last($stmts)] : null;
        if ($last instanceof Node\Stmt\TryCatch && $last->finally !== null) {
            return $this->isReturnStmtInLastLine($last->finally->stmts, true);
        }
        // A PHP throw or exit may compile to an ordinary call. Omit the C++
        // fallback only when every branch ends in an explicit return.
        if (!$inFinally || !$last instanceof Node\Stmt\If_ || $last->else === null) {
            return $last instanceof Node\Stmt\Return_;
        }
        foreach ([$last, ...$last->elseifs, $last->else] as $branch) {
            if (!$this->isReturnStmtInLastLine($branch->stmts, true)) {
                return false;
            }
        }
        return true;
    }

    protected function genUserCodeCallableScopeGuard(): string
    {
        $tmpScope = $this->genTmpVarName();
        return 'php::UserCodeScopeGuard ' . $tmpScope . '{' . $this->getCallableScopeExpr() . '};' . PHP_EOL;
    }

    private function getClosureMagicName(Expr\ArrowFunction|Expr\Closure $expr): string
    {
        $parent = $this->context->closureMagicName;
        if ($parent === null) {
            if ($this->methodDef !== null) {
                $class = $this->methodDef->traitOrigin !== ''
                    ? $this->methodDef->traitOrigin
                    : $this->classDef->getNamespacedName(false);
                $method = $this->methodDef->node?->getAttribute('typephp_trait_method', $this->method)
                    ?? $this->method;
                $parent = $class . '::' . $method . '()';
            } elseif ($this->function !== '') {
                $parent = ($this->namespace !== '' ? $this->namespace . '\\' : '') . $this->function . '()';
            } else {
                $parent = $this->file;
            }
        }
        return '{closure:' . $parent . ':' . $expr->getStartLine() . '}';
    }

    protected function genClosure(Expr\ArrowFunction|Expr\Closure $expr, array $params, array $uses = []): string
    {
        return $this->withFunctionContext(
            $this->context,
            fn() => $this->doGenClosure($expr, $params, $uses),
        );
    }

    private function genClosureReferenceUpdate(Expr\Closure $expr): string
    {
        if ($this->debug || $this->isWasiTarget() || !$this->usesNativeScalarStorage(Type::INT)
            || $this->bigintTypes || $this->decimalTypes || $expr->returnType || $expr->uses) {
            return '';
        }
        $update = null;
        foreach ($expr->params as $index => $param) {
            if ($param->type || $param->default || $param->variadic || $param->attrGroups) {
                return '';
            }
            if ($param->byRef) {
                if ($update || !($update = IntegerReferenceUpdate::detect($expr->stmts, $param))) {
                    return '';
                }
                $position = $index;
            }
        }
        if (!$update) {
            return '';
        }
        [$operation, $literal] = $update;
        return $this->getIndent() . 'if (typephp_try_update_reference<php::detail::' . $operation . '>('
            . $position . ', ' . $this->genIntegerLiteral($literal) . ')) { return php::Var(nullptr); }' . PHP_EOL;
    }

    private function doGenClosure(
        Expr\ArrowFunction|Expr\Closure $expr,
        array $params,
        array $uses = [],
        string $thread = '',
        bool $threadInstance = false,
    ): string {
        if ($expr->hasAttribute(NativePropertyTypeLowering::INLINE_WIDTHS)) {
            $this->fatalError($expr, 'Fixed-width callbacks cannot cross a Zend boundary');
        }
        // A block is an internal, parameterless task with a dynamic result.
        // It never needs a user-visible std::func signature.
        $signature = $thread !== '' || $expr->getAttribute(AsyncLowering::BLOCK) ? null : $this->closureSignature($expr);
        // Closure signatures flow through the same declaration validation in
        // parseTypeDecl() as named functions (e.g. callable inside an
        // intersection or DNF member). Bare class names are skipped here: the
        // native-object walk below already resolves each of them through
        // parseTypeDecl() and owns the trait-context name rewrite, so
        // resolving them twice would re-qualify an already qualified name.
        foreach ($params as $param) {
            if (!$param->type instanceof Node\Name) {
                $this->resolveTypeDecl($param->type, self::DECL_TYPE_OF_PARAM);
            }
        }
        if (!$expr->returnType instanceof Node\Name) {
            $this->resolveTypeDecl($expr->returnType, self::DECL_TYPE_OF_RETURN);
        }
        if ($this->classDef?->isNative() && !$expr->static) {
            $this->assertNoNativeThisCapture($expr);
        }
        foreach ($params as $param) {
            if ($this->getNativeObjectClassesFromTypeNode($param->type, self::DECL_TYPE_OF_PARAM) !== []) {
                $this->fatalError($param, 'Zend closures cannot declare native object parameters or return types');
            }
        }
        if ($this->getNativeObjectClassesFromTypeNode($expr->returnType, self::DECL_TYPE_OF_RETURN) !== []) {
            $this->fatalError($expr, 'Zend closures cannot declare native object parameters or return types');
        }
        foreach ($uses as $useItem) {
            if (!$this->isVarExpr($useItem->var)) {
                continue;
            }
            $name = $this->parseIdentifier($useItem->var);
            if ($this->isNativeCallback($this->context->callbackSignatures[$name] ?? null)) {
                $this->fatalError($useItem, 'Native callbacks cannot be captured by Zend closures');
            }
            if ($this->isNativeObjectVar($name)) {
                $this->fatalError($useItem, 'Native objects cannot be captured by Zend closures');
            }
            if ($this->getStdContainerNativeObjectClass($name) !== '') {
                $this->fatalError(
                    $useItem,
                    'Std containers holding Native objects cannot be captured by Zend closures',
                );
            }
        }
        if ($expr instanceof Expr\ArrowFunction
            && $this->isNativeObjectClass($this->detectClassOfExpr($expr->expr))
        ) {
            $this->fatalError($expr->expr, 'Zend closures cannot return native objects');
        }

        $isGenerator = $this->closureContainsYield($expr);
        if ($isGenerator) {
            if ($expr->getAttribute(AsyncLowering::BLOCK)) {
                $this->fatalError($expr, 'An async block cannot use yield or yield from');
            }
            $this->validateGeneratorClosure($expr, $params);
        } elseif ($expr->byRef) {
            $this->fatalError($expr, 'Closure and arrow functions cannot return by reference');
        }
        foreach ($params as $param) {
            if ($param->byRef && $param->variadic) {
                $this->fatalError(
                    $param,
                    'By-reference variadic parameters are not supported on dynamic Closures',
                );
            }
            if ($param->byRef && $param->type !== null) {
                [$paramType, $paramClass] = $this->resolveTypeDecl(
                    $param->type,
                    self::DECL_TYPE_OF_PARAM,
                );
                if ($paramClass !== '' || (!($param->type instanceof UnionType || $param->type instanceof IntersectionType
                        || $param->type instanceof NullableType)
                    && in_array($paramType, [
                    Type::OBJECT,
                    Type::STREAM,
                    Type::BOX,
                    Type::STD_ARRAY,
                    Type::STD_VECTOR,
                    Type::STD_MAP,
                    Type::STD_ORDERED_MAP,
                ], true))) {
                    $this->fatalError(
                        $param,
                        'References are only supported for int, string, float, bool, array, mixed, or union types',
                    );
                }
            }
        }
        $tmpVar = $this->genTmpVarName();

        // Generator factories keep their existing resumable adapter. Ordinary
        // closures expose a direct Zend handler with a statically shared signature.
        $compiled = !$isGenerator;
        $nativeReturn = $compiled ? $this->getClosureDeclaredStorage($expr->returnType)['type'] : Type::VAR;
        if ($thread !== '' || !in_array($nativeReturn, [Type::INT, Type::FLOAT, Type::BOOL], true)
            || $this->getNativeType($nativeReturn) !== $nativeReturn) {
            $nativeReturn = null;
        }
        $contextRequired = $uses !== [] || (bool) $this->class || $this->methodDef !== null;
        $closureMagicName = $this->getClosureMagicName($expr);
        $oriContext = $this->context;
        $closureContext = new FunctionContext();
        if ($thread !== '') {
            $closureContext->inThreadEntry = true;
            $closureContext->closureBodies = new ClosureBodies($tmpVar . '_thread_bodies');
        } elseif ($compiled) {
            // Do not recursively embed a handler and a return-value lambda in
            // every enclosing handler. MSVC exhausts its compiler stack (#209).
            $closureContext->closureBodies = $oriContext->closureBodies ?? new ClosureBodies($tmpVar . '_bodies');
        }
        $requiredArgCount = 0;
        foreach ($params as $position => $param) {
            if ($param->variadic || ($thread === '' && $param->default !== null)) {
                break;
            }
            if ($param->default === null) {
                $requiredArgCount = $position + 1;
            }
        }
        $body = $this->withFunctionContext($closureContext, function () use ($expr, $params, $uses, $isGenerator, $closureMagicName, $oriContext, $compiled, $nativeReturn, $requiredArgCount): string {
            $code = '';
            $this->context->inClosure = true;
            $this->context->closureNativeReturnType = $nativeReturn;
            $this->context->closureMagicName = $closureMagicName;
            $body = $expr instanceof Expr\ArrowFunction ? $expr->expr : $expr->stmts;
            $this->prepareReferenceCaptureDegradations($body);
            $this->prepareLiteralArrayShapes($body);
            $this->prepareObjectBindingFacts($body);
            if (!$isGenerator && $expr->returnType !== null
                && !($expr->returnType instanceof Node\Identifier
                    && in_array(strtolower($expr->returnType->name), ['void', 'never'], true))) {
                $returnTypeInfo = $this->buildTypeCheckFromNode($expr->returnType, true);
                if (!empty($returnTypeInfo['check'])) {
                    $this->context->closureReturnTypeCheck = $returnTypeInfo['check'];
                    $this->context->closureReturnTypeStr = $returnTypeInfo['typeStr'];
                }
            }
            $this->indentLevel++;

            $threadEntry = $this->context->inThreadEntry;
            $hasVariadic = $params !== [] && $params[array_key_last($params)]->variadic;
            if (!$threadEntry) {
                $code .= $this->genParameterCountCheck($requiredArgCount, count($params), $hasVariadic);
            }
            if ($compiled && $expr instanceof Expr\Closure) {
                $code .= $this->genClosureReferenceUpdate($expr);
            }

            foreach ($params as $i => $param) {
                $var = $this->parseIdentifier($param->var);
                $phpName = is_string($param->var->name) ? $param->var->name : $this->unescapeVarName($var);
                if ($param->variadic) {
                    $code .= $this->getIndent() . Type::ARRAY . ' ' . $var . ';' . PHP_EOL;
                    $count = $threadEntry ? '_typephp_argc' : 'php::getCallArgNum()';
                    $code .= $this->getIndent() . 'for (uint32_t i = ' . $i . '; i < ' . $count . '; i++) {' . PHP_EOL;
                    $this->indentLevel++;
                    $code .= $this->getIndent() . $var . '.appendValue(php::getCallArg(i));' . PHP_EOL;
                    $this->indentLevel--;
                    $code .= $this->getIndent() . '}' . PHP_EOL;
                    $code .= $this->genExtraNamedVariadicArgs($var);
                    $this->addArgument($var, Type::ARRAY);
                    if (CompileTimeAttribute::consume($param, 'Immutable')) {
                        $this->context->markImmutableBinding($var);
                    }
                    $code .= $this->genClosureParamTypeCheck($param, $var, $phpName, $i, true);
                    continue;
                }
                if ($param->byRef) {
                    $argExpr = $param->default === null
                        ? 'php::getCallArgByRef(' . $i . ')'
                        : 'php::getCallArgByRef(' . $i . ', php::newReference('
                            . $this->parseParamDefaultValue($param->default) . '))';
                    $code .= $this->getIndent() . Type::REF . ' ' . $var . ' = ' . $argExpr . ';' . PHP_EOL;
                    $this->addArgument($var, Type::REF);
                } elseif ($expr->getAttribute('arrayCallbackFallback') && $param->type instanceof Node\Identifier
                    && in_array($param->type->toLowerString(), ['int', 'string'], true)) {
                    // Internal callers coerce scalar arguments even in strict files.
                    // Keep arithmetic boxed so an overflowing operation can promote to float.
                    $mask = $param->type->toLowerString() === 'int' ? 'MAY_BE_LONG' : 'MAY_BE_STRING';
                    $this->addArgument($var, Type::VAR);
                    $code .= $this->getIndent() . "php::Var {$var} = php::detail::arrayCallbackArgument<{$mask}>({$i});" . PHP_EOL;
                    $code .= $this->genNativeLocalClosureParamTypeCheck($param, $var, $i);
                } else {
                    $argExpr = 'php::getCallArg(' . $i . ')';
                    if ($param->default !== null) {
                        $default = $this->parseParamDefaultValue($param->default);
                        $argExpr = $threadEntry
                            ? '(_typephp_argc > ' . $i . ' ? ' . $argExpr . ' : php::Var(' . $default . '))'
                            : 'php::getCallArg(' . $i . ', ' . $default . ')';
                    }
                    [$input, $initialization, $borrowed] = $this->prepareClosureParameterStorage($param, $i, $compiled);
                    if ($borrowed) {
                        $argExpr = 'php::getCallArgView(' . $i . ')';
                    }
                    $code .= $this->getIndent() . 'auto ' . $input . ' = ' . $argExpr . ';' . PHP_EOL;
                    $code .= $initialization;
                }
                if (CompileTimeAttribute::consume($param, 'Immutable')) {
                    $this->context->markImmutableBinding($var, $this->immutableTypeNodeMayBeObject($param->type));
                }
                if ($param->byRef) {
                    $code .= $this->genClosureParamTypeCheck($param, $var, $phpName, $i, false);
                }
            }

            foreach ($uses as $i => $useItem) {
                $var = $this->parseIdentifier($useItem->var);
                if ($expr->getAttribute(AsyncLowering::BLOCK) && ($info = $oriContext->getStdStorageInfo($var)) !== null) {
                    if (isset($this->context->varTypeDegradations[$var])) {
                        $this->fatalError($useItem, 'Std containers cannot be captured by reference');
                    }
                    $this->addArgument($var, Type::VAR);
                    unset($info['checkedBinding']);
                    $this->context->registerStdStorage($var, $info);
                    $code .= $this->getIndent() . "php::Var $var = vars_.get($i);" . PHP_EOL;
                    $code .= $this->getIndent() . "auto &{$var}_ref = php::toStdContainer<{$info['decl']}>($var, {$info['typeId']});" . PHP_EOL;
                } elseif ($oriContext->getTypedArrayContract($var) !== null) {
                    if ($useItem->byRef || isset($this->context->varTypeDegradations[$var])) {
                        $this->fatalError($useItem, 'Typed arrays cannot be captured by reference');
                    }
                    $code .= 'php::Array ' . $var . ' = vars_.getValue<php::Array>(' . $i . ');' . PHP_EOL;
                    $this->addArgument($var, Type::ARRAY);
                    $this->context->importTypedArrayContract($oriContext, $var);
                } else {
                    $code .= $this->importCapturedClosureValue($oriContext, $var, 'vars_.get(' . $i . ')', $useItem->byRef, $i);
                }
                $this->context->importImmutableBinding($oriContext, $var);
            }

            if ($this->methodDef && !$this->classDef?->isNative() && !$expr->static && !($this->methodDef->flags & Modifiers::STATIC)
                && (!$oriContext->inClosure || isset($oriContext->arguments['this_']))) {
                $this->addArgument('this_', Type::OBJECT);
                $this->context->importImmutableBinding($oriContext, 'this_', true);
            }

            $body = $isGenerator
                ? $this->genGeneratorClosureFactoryBody($expr, $params, $uses)
                : $this->genClosureBody($expr);
            if ($this->context->needsUserCodeCallableScope()) {
                $body = $this->genUserCodeCallableScopeGuard() . $body;
            }
            $code .= $this->genScopeVarDecl() . $body;

            $this->indentLevel--;
            $this->context->inClosure = false;
            return $code;
        });
        if ($thread !== '') {
            return $this->renderThreadHandler(
                $thread, $requiredArgCount, count($uses), $threadInstance,
                $closureContext->closureBodies->render(), $body,
            );
        }
        if ($compiled) {
            $bodies = $closureContext->closureBodies;
            $method = $bodies->add($nativeReturn ?? Type::VAR, $contextRequired, $body);
            $code = $oriContext->closureBodies === null ? $bodies->render() : '';
            // Let the target zif_handler select the calling convention.
            // Unary + forces __cdecl on MSVC, but Zend uses __vectorcall.
            $code .= $this->getIndent() . 'static const php::CompiledClosureSignature ' . $tmpVar
                . '{ [](INTERNAL_FUNCTION_PARAMETERS) {' . PHP_EOL
                . 'try {' . PHP_EOL;
            $arguments = 'execute_data';
            if ($contextRequired) {
                $code .= 'auto &context_ = php::getCompiledClosureContext(execute_data, ' . $tmpVar . ');' . PHP_EOL;
                $arguments .= ', context_.this_, context_.vars_';
            } else {
                $code .= 'php::checkUnboundCompiledClosure(execute_data);' . PHP_EOL;
            }
            $writeReturn = match ($nativeReturn) {
                Type::INT => 'ZVAL_LONG(return_value, result_);',
                Type::FLOAT => 'ZVAL_DOUBLE(return_value, result_);',
                Type::BOOL => 'ZVAL_BOOL(return_value, result_);',
                default => 'result_.returnValueTo(return_value);',
            };
            $code .= 'auto result_ = ' . $method . '(' . $arguments . ');' . PHP_EOL
                . $writeReturn . PHP_EOL
                . '} catch (zend_object *) {' . PHP_EOL
                . '    // Zend releases the callback frame before the outer PHPX boundary rethrows.' . PHP_EOL
                . '}' . PHP_EOL
                . '}, { ' . $this->genClosureParameterDescriptors($params, $signature)
                . ' }, php::ClosureStrictTypes::Enabled, ' . $this->escapeBool($contextRequired)
                . ($signature ? ', ' . self::callbackTypeMask($signature['result']) : '')
                . $this->callbackClassLiteral($signature, 0) . ' };' . PHP_EOL;
        } else {
            $code = $this->getIndent() . 'php::ClosureFn ' . $tmpVar . ' = []('
                . 'INTERNAL_FUNCTION_PARAMETERS, ' . Type::OBJECT . ' &this_, '
                . Type::ARGS . ' &vars_) -> ' . Type::VAR . ' {' . PHP_EOL
                . $body . '};' . PHP_EOL;
        }

        // Capture expressions belong to the restored enclosing context. Its
        // type table must validate references before importing captured values
        // into the closure's independent type table.
        $useVars = [];
        if ($uses) {
            foreach ($uses as $useItem) {
                $var = $this->parseIdentifier($useItem->var);
                if (!$this->isVarExpr($useItem->var)) {
                    $this->fatalError($useItem->var, 'Incorrect Closure use syntax, only variable names are allowed');
                }
                if ($useItem->byRef) {
                    if (isset($oriContext->callbackSignatures[$var])) {
                        $this->fatalError($useItem, 'std::func cannot be captured by reference');
                    }
                    // For a closure use clause, a by-reference capture may create
                    // the variable in place if it does not exist yet
                    $oriContext->registerReferenceCaptureLocal($var);
                    $useVars[] = $this->convertToRef($useItem->var);
                } else {
                    $this->checkVarMustExist($useItem->var, $var);
                    // A task owns its snapshot even when the source is a PHP
                    // reference or a borrowed C++ container parameter.
                    if (!$expr->getAttribute(AsyncLowering::BLOCK)) {
                        $useVars[] = $this->stdContainerOwner($var);
                    } elseif ($this->isStdContainer($var)) {
                        $useVars[] = $this->stdContainerConstructionExpr($this->getStdContainerVarInfo($var), $useItem->var);
                    } else {
                        $useVars[] = 'php::copyValue(' . $var . ')';
                    }
                }
            }
        }

        $this->addBeforeStmtLine($code);

        // Even a static closure inherits the outer called scope for late
        // static binding. It still cannot access $this because it was not
        // registered in the closure compilation context above.
        return $this->genNewClosure(
            $tmpVar,
            '{ ' . implode(', ', $useVars) . ' }',
            $this->methodDef !== null,
            $params,
            $compiled,
        );
    }

    protected function closureContainsYield(Expr\ArrowFunction|Expr\Closure $expr): bool
    {
        if ($expr instanceof Expr\ArrowFunction) {
            return $this->containsYieldInNode($expr->expr);
        }
        return $this->containsYieldInNodes($expr->stmts);
    }

    protected function validateGeneratorClosure(Expr\ArrowFunction|Expr\Closure $expr, array $params): void
    {
        if ($this->isWasiTarget()) {
            $this->fatalError($expr, 'Fiber and Generator are not supported by the WASI target');
        }
        if ($expr->byRef) {
            $this->fatalError($expr, 'Generator closures returning by reference are not supported yet');
        }
        foreach ($params as $param) {
            if ($param->byRef || $param->variadic) {
                $this->fatalError($param, 'Generator closures with by-reference or variadic parameters are not supported yet');
            }
        }
        if (!$this->generatorReturnTypeAcceptsFiber($expr->returnType)) {
            $this->fatalError(
                $expr,
                'Generator closure return type must accept \\Std\\FiberGenerator; use Iterator, Traversable, iterable, object, mixed, or omit the return type'
            );
        }
    }

    protected function genGeneratorClosureFactoryBody(
        Expr\ArrowFunction|Expr\Closure $expr,
        array $params,
        array $uses
    ): string {
        $capturedNames = [];
        $capturedArgs = [];
        foreach ($params as $param) {
            $name = $this->parseIdentifier($param->var);
            $capturedNames[] = $name;
            $capturedArgs[] = $name;
        }
        foreach ($uses as $useItem) {
            $name = $this->parseIdentifier($useItem->var);
            $capturedNames[] = $name;
            // Building an initializer_list copies Variants by value. Re-wrap
            // reference captures so the delayed Fiber callback keeps identity.
            $capturedArgs[] = $useItem->byRef ? $name . '.toReference()' : $name;
        }

        $outerContext = $this->context;
        $callbackVar = $this->genTmpVarName();

        $code = $this->getIndent() . 'php::ClosureFn ' . $callbackVar . ' = []('
            . 'INTERNAL_FUNCTION_PARAMETERS, '
            . Type::OBJECT . ' &this_, '
            . Type::ARGS . ' &vars_) -> ' . Type::VAR . ' {' . PHP_EOL;

        $code .= $this->withFunctionContext(new FunctionContext(), function () use ($expr, $capturedNames, $outerContext): string {
            $code = '';
            $this->context->inClosure = true;
            $this->context->closureMagicName = $outerContext->closureMagicName;
            $this->inGeneratorBody = true;
            $this->indentLevel++;

            $body = $expr instanceof Expr\ArrowFunction ? $expr->expr : $expr->stmts;
            $this->prepareReferenceCaptureDegradations($body);
            $this->prepareLiteralArrayShapes($body);
            $this->prepareObjectBindingFacts($body);

            foreach ($capturedNames as $i => $capturedName) {
                if ($outerContext->getTypedArrayContract($capturedName) !== null) {
                    if (isset($this->context->varTypeDegradations[$capturedName])) {
                        $this->fatalError($expr, 'Typed arrays cannot be captured by reference');
                    }
                    $code .= $this->getIndent() . Type::ARRAY . ' ' . $capturedName . ' = php::toArray(vars_.get(' . $i . '));' . PHP_EOL;
                    $this->addArgument($capturedName, Type::ARRAY);
                    $this->context->importTypedArrayContract($outerContext, $capturedName);
                } else {
                    $rawType = $outerContext->localVars[$capturedName] ?? Type::VAR;
                    $code .= $this->importCapturedClosureValue(
                        $outerContext, $capturedName, 'vars_.get(' . $i . ')', Type::isAnyRefType($rawType),
                    );
                }
                $this->context->importImmutableBinding($outerContext, $capturedName);
            }
            if ($this->methodDef) {
                $this->addArgument('this_', Type::OBJECT);
                $this->context->importImmutableBinding($outerContext, 'this_', true);
            }

            $this->indentLevel++;
            $body = '';
            if ($expr instanceof Expr\ArrowFunction) {
                [$value, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr->expr);
                $body .= $this->formatCapturedStmtLines($beforeStmts);
                if ($afterStmts) {
                    $resultVar = $this->addTmpVar(Type::VAR);
                    $body .= $this->getIndent() . $resultVar . ' = ' . $value . ';' . PHP_EOL;
                    $body .= $this->formatCapturedStmtLines($afterStmts);
                    $value = $resultVar;
                }
                $body .= $this->getIndent() . 'return ' . $value . ';' . PHP_EOL;
            } else {
                $body .= $this->parseStmts($expr->stmts);
                if (!$this->isReturnStmtInLastLine($expr->stmts)) {
                    $body .= $this->getIndent() . 'return php::null;' . PHP_EOL;
                }
            }
            if ($this->context->needsUserCodeCallableScope()) {
                $body = $this->genUserCodeCallableScopeGuard() . $body;
            }
            $this->indentLevel--;

            $code .= $this->genScopeVarDecl();
            $code .= $this->getIndent() . 'try {' . PHP_EOL;
            $code .= $body;
            $code .= $this->getIndent() . '} catch (zend_object *) {' . PHP_EOL;
            $code .= $this->getIndent() . '    return php::null;' . PHP_EOL;
            $code .= $this->getIndent() . '}' . PHP_EOL;
            return $code;
        });

        $code .= $this->getIndent() . '};' . PHP_EOL;
        $args = $capturedArgs ? '{ ' . implode(', ', $capturedArgs) . ' }' : '{}';
        $callback = $this->genNewClosure($callbackVar, $args, $this->methodDef !== null, $params);
        $code .= $this->getIndent() . 'return typephp_new_fiber_generator(' . $callback . ');' . PHP_EOL;
        return $code;
    }

    protected function genClosureBody(NodeAbstract $expr): string
    {
        if ($expr instanceof Node\Expr\ArrowFunction) {
            return $this->genArrowFunctionBody($expr);
        }
        if ($expr instanceof Node\Expr\Closure) {
            return $this->genAnonymousClosureBody($expr);
        }
        $this->fatalError($expr, 'Unsupported closure expression');
    }

    protected function genArrowFunctionBody(Node\Expr\ArrowFunction $expr): string
    {
        if (!empty($this->context->closureReturnTypeCheck)) {
            $this->checkCompositeTypeAssignment(
                $expr,
                $this->context->closureReturnTypeCheck,
                $this->context->closureReturnTypeStr,
                $expr->expr,
                'closure return value'
            );
        }
        [$code, $beforeStmts, $afterStmts] = $this->captureStmtLines(function () use ($expr) {
            // A direct arrow return is a value read, including when a guarded
            // filter replays the callback to report a missing field.
            $value = $expr->expr;
            if (!$expr->byRef && $value instanceof Expr\ArrayDimFetch
                && ($read = $this->callbackOffsetRead($value)) !== null) {
                return $read;
            }
            return $this->parseExpr($value);
        });
        $beforeCode = $this->formatCapturedStmtLines($beforeStmts);
        $afterCode = $this->formatCapturedStmtLines($afterStmts);
        if ($this->isCallExpr($expr->expr)) {
            $nativeCall = $expr->expr->getAttribute('nativeCall');
            if ($nativeCall and $this->getFunction($nativeCall)->returnType === Type::VOID) {
                return $this->genArrowFunctionVoidReturn($beforeCode, $code, $afterCode);
            }
        }
        if ($this->detectTypeOfExpr($expr->expr) === Type::VOID) {
            return $this->genArrowFunctionVoidReturn($beforeCode, $code, $afterCode);
        }
        if ($expr->returnType instanceof Node\Identifier && strtolower($expr->returnType->name) === 'void'
            && !$expr->expr instanceof Expr\Throw_ && !$expr->expr instanceof Expr\Exit_) {
            $this->fatalError($expr, 'A void arrow function cannot return a value');
        }
        // A specialized builtin such as min(int, int) can have a mixed PHP
        // signature but already produce the exact native return value.
        if ($afterCode === '' && !$expr->byRef && $expr->expr instanceof Expr\FuncCall
            && $this->context->closureNativeReturnType === Type::INT
            && $this->getLoweredExpressionType($expr->expr) === Type::INT
            && !$this->hasUnpackCallArg($expr->expr->getRawArgs())) {
            return $beforeCode . $this->getIndent() . 'return ' . $code . ';';
        }
        if ($this->isClosureScalarReturnProven($expr->expr)) {
            $code = $this->unboxClosureScalarResult($expr->expr, $code);
            if ($afterCode !== '') {
                $tmpVar = $this->addTmpVar($this->detectTypeOfExpr($expr->expr));
                return $beforeCode
                    . $this->getIndent() . $tmpVar . ' = (' . $code . ');' . PHP_EOL
                    . $afterCode
                    . $this->getIndent() . 'return ' . $tmpVar . ';';
            }
            return $beforeCode . $this->getIndent() . 'return ' . $code . ';';
        }
        if ($afterCode !== '') {
            $tmpVar = $this->addTmpVar(Type::VAR);
            return $beforeCode
                . $this->getIndent() . $tmpVar . ' = (' . $code . ');' . PHP_EOL
                . $afterCode
                . $this->getIndent() . $this->genClosureReturnValue($tmpVar);
        }
        return $beforeCode . $this->getIndent() . $this->genClosureReturnValue($code);
    }

    protected function genArrowFunctionVoidReturn(string $beforeCode, string $exprCode, string $afterCode = ''): string
    {
        $code = $beforeCode . $this->getIndent() . $exprCode . ';' . PHP_EOL . $afterCode;
        return $code . $this->getIndent() . $this->genClosureReturnNull();
    }

    protected function genAnonymousClosureBody(Node\Expr\Closure $expr): string
    {
        $fnCode = $this->parseStmts($expr->stmts);
        if (!$this->isReturnStmtInLastLine($expr->stmts)) {
            $fnCode .= $this->genClosureReturnNull() . PHP_EOL;
        }
        return $fnCode;
    }

    private function genClosureParamTypeCheck(Node\Param $param, string $var, string $phpName, int $index, bool $variadic): string
    {
        // Unlike ordinary compiled closures, thread entries have no Zend
        // closure signature performing the scalar variadic checks for us.
        if (!$this->context->inThreadEntry && !$param->byRef
            && !$param->type instanceof NullableType
            && !$param->type instanceof UnionType
            && !$param->type instanceof IntersectionType
        ) {
            return '';
        }

        if ($param->type === null) {
            return '';
        }

        $typeInfo = $this->buildTypeCheckFromNode($param->type, $param->byRef);
        if (empty($typeInfo['check'])) {
            return '';
        }

        $argInfo = new ArgInfo();
        $argInfo->name = $var;
        $argInfo->phpName = $phpName;
        $argInfo->type = Type::VAR;
        $argInfo->variadic = $variadic;
        $argInfo->typeCheck = $typeInfo['check'];
        $argInfo->typeStr = $typeInfo['typeStr'];
        $argInfo->typeNode = $param->type;

        return $this->genClosureParamCheck($argInfo, $index);
    }
}
