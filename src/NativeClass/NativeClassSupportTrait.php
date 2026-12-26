<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\NativeClass;

use TypePhp\Analysis\NativeObjectStackPromotionAnalyzer;
use TypePhp\Analysis\NativeScalarConstructor;
use TypePhp\Entity\ArgInfo;
use TypePhp\Entity\ClassDef;
use TypePhp\Entity\FunctionDef;
use TypePhp\Entity\MethodDef;
use TypePhp\Entity\PropertyDef;
use TypePhp\Resolver\Reflection;
use TypePhp\Transform\PropertyHookLowering;
use PhpParser\Modifiers;
use TypePhp\Type;
use PhpParser\NodeAbstract;
use PhpParser\Node;

trait NativeClassSupportTrait
{
    use NativeStubGenerator;

    private const int NATIVE_LOOP_STACK_BUDGET = 1024;
    private const string NATIVE_VIRTUAL_CLONE_METHOD = '__typephp_native_clone';

    /** @var array<string, bool> */
    private array $nativeStackMethodSafety = [];

    /** @var array<string, true> */
    private array $nativeStackMethodSafetyVisiting = [];

    /**
     * @param list<Node\Stmt> $statements
     * @param array<string, string> $loopCounters Range-proven integer locals by storage name.
     */
    protected function prepareNativeObjectLocals(array $statements, array $loopCounters): void
    {
        $nativeLocals = new NativeObjectStackPromotionAnalyzer(
            function (Node\Expr\New_ $allocation): ?string {
                $class = $this->resolveNewExprClass($allocation);
                return $class !== null && $this->isNativeObjectClass($class) ? $class : null;
            },
            fn (string $class): bool => $this->nativeObjectClassCanUseStackStorage($class),
            fn (string $class, string $method): bool => $this->nativeObjectMethodPreservesReceiver(
                $class,
                $method,
            ),
            $this->nativeArgumentIsBorrowed(...),
            $this->nativePropertyIsScalar(...),
            $this->functionDef->returnsByRef,
            fn (string $class): bool => $this->hasNativeScalarConstructor($this->getClass($class))
                && !$this->nativeObjectUsesVirtualClone($class)
                && !$this->findNativeObjectMethod($class, '__clone'),
            fn (string $class, ?Node $parent, array $ancestors): bool =>
                $this->nativeRepeatedUseIsSafe($class, $parent, $ancestors, $loopCounters),
        );
        $promotions = $nativeLocals->analyze($statements);
        foreach ($nativeLocals->nonNullReceivers() as $varName => $_) {
            $escapedName = $this->escapeVarName($varName);
            if (!$this->hasVar($escapedName)) {
                $this->markNativeObjectNonNull($escapedName);
            }
        }
        $remainingLoopStackBytes = self::NATIVE_LOOP_STACK_BUDGET;
        foreach ($promotions as $varName => $promotion) {
            $escapedName = $this->escapeVarName($varName);
            // Both the exact source and its copy must pass escape analysis.
            // No clone hook, dynamic subclass or alternative source definition.
            $allocation = $promotion['allocation'];
            if ($allocation instanceof Node\Expr\Clone_) {
                $source = $this->escapeVarName($allocation->expr->name);
                if (!isset($this->context->nativeStackPromotions[$source])) {
                    continue;
                }
            }
            $aliases = array_map($this->escapeVarName(...), $nativeLocals->aliasesOf($varName));
            if ($this->hasVar($escapedName) || array_filter($aliases, $this->hasVar(...))
                || ($promotion['repeated'] && !$this->reserveNativeLoopSlot($promotion['class'], $remainingLoopStackBytes, checkedUses: true))
            ) {
                continue;
            }
            foreach ($aliases as $alias) {
                $this->context->nativeStackAliases[$alias] = true;
                $this->markNativeObjectNonNull($alias);
            }
            $this->context->nativeStackPromotions[$escapedName] = [
                'class' => $promotion['class'],
                'slot' => $escapedName . '__native_stack_slot',
                'allocationId' => spl_object_id($promotion['allocation']),
                'repeated' => $promotion['repeated'],
            ];
        }
        foreach ($nativeLocals->temporaryReceivers() as $site => $class) {
            if ($this->reserveNativeLoopSlot($class, $remainingLoopStackBytes)) {
                $this->context->nativeTemporaryReceivers[$site] = $class;
            }
        }
    }

    /**
     * Destroying a loop slot early must never release an object or resource.
     * For array layouts require an empty initial state and prove every use is
     * an element read by value or a standalone store of a scalar.
     *
     * @param list<Node> $ancestors
     */
    private function nativeRepeatedUseIsSafe(string $class, ?Node $parent, array $ancestors, array $loopCounters): bool
    {
        foreach ($this->getClass($class)->properties as $property) {
            if ($property->isStatic() || $property->type !== Type::ARRAY) {
                continue;
            }
            $dim = $ancestors[count($ancestors) - 2] ?? null;
            $use = $ancestors[count($ancestors) - 3] ?? null;
            if (!$parent instanceof Node\Expr\PropertyFetch || !$parent->name instanceof Node\Identifier
                || !$dim instanceof Node\Expr\ArrayDimFetch || $dim->var !== $parent) {
                return false;
            }
            if ($use instanceof Node\Expr\Assign && $use->var === $dim) {
                $statement = $ancestors[count($ancestors) - 4] ?? null;
                $value = $use->expr;
                return $statement instanceof Node\Stmt\Expression
                    && ($value instanceof Node\Scalar\String_ || $value instanceof Node\Scalar\Float_
                        || $value instanceof Node\Scalar\Int_ || $this->isScalarBool($value)
                        || ($value instanceof Node\Expr\Variable && is_string($value->name)
                            && isset($loopCounters[$this->escapeVarName($value->name)])));
            }
            return $use instanceof Node\Expr\BinaryOp
                || (($use instanceof Node\Expr\AssignOp || $use instanceof Node\Expr\Assign) && $use->expr === $dim);
        }
        return true;
    }

    private function isEmptyNativeArrayField(PropertyDef $field): bool
    {
        return $field->type === Type::ARRAY && !$field->nullable && !$field->typedArray
            && $field->stdContainer === null && $field->defaultExpr instanceof Node\Expr\Array_
            && !$field->defaultExpr->items;
    }

    private function nativePropertyIsScalar(string $class, string $name): bool
    {
        $property = $this->getClass($class)->properties[$name] ?? null;
        return $property && !$property->isStatic() && !$property->nullable
            && $property->getter === null && $property->setter === null
            && in_array($property->type, [Type::INT, Type::FLOAT, Type::BOOL, Type::STR], true);
    }

    private function nativeArgumentIsBorrowed(string $class, ?Node $call, Node\Arg $argument, bool $object): bool
    {
        if (!$call instanceof Node\Expr\FuncCall || !$call->name instanceof Node\Name || $call->isFirstClassCallable()) {
            return false;
        }
        if (!$object && !$argument->byRef && $this->isContextBuiltinCall($call, 'strlen', 1, 1)) {
            return true;
        }
        $target = $this->resolveStaticFunctionCallTarget($call->name);
        $native = $this->findNativeFunction($target['nativeLookup']);
        if (!$native || $this->shouldUseDynamicCallForNativeArgs($native, $call->args)) {
            return false;
        }
        $function = $this->getFunction($native);
        if ($function->stub || $function->generator || $function->returnsByRef || $function->hasVariadicArg()) {
            return false;
        }
        foreach ($call->args as $index => $arg) {
            if (!$arg instanceof Node\Arg || $arg->name || $arg->byRef || $arg->unpack) {
                return false;
            }
            if ($arg !== $argument) {
                continue;
            }
            $param = $function->argInfoList[$index] ?? null;
            if (!$param || $param->byRef) {
                return false;
            }
            if (!$object) {
                return in_array($param->type, [Type::INT, Type::FLOAT, Type::BOOL], true);
            }
            // A body-only change in a different file must never invalidate a
            // caller that was cached independently of the callee signature.
            // A later argument can force the call emitter to save this pointer
            // in a GC root temporary. A stack address must never enter it.
            if ($function->sourceFile !== $this->file || $index !== array_key_last($call->args)
                || !$param->borrowedNativeFields
                || strcasecmp(ltrim($param->declaredClass, '\\'), ltrim($class, '\\')) !== 0
            ) {
                return false;
            }
            foreach ($param->borrowedNativeFields as $field) {
                if (!$this->nativePropertyIsScalar($class, $field)) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    protected function nativeStackSlotDeclaration(array $promotion): string
    {
        return 'php::NativeStackSlot<' . $this->getNativeObjectCppName($promotion['class']) . '> '
            . $promotion['slot'] . '(' . $this->getNativeObjectDescriptorName($promotion['class']) . ');';
    }

    protected function getNativeStackSlotForAllocation(Node\Expr\New_|Node\Expr\Clone_ $allocation): ?string
    {
        $allocationId = spl_object_id($allocation);
        foreach ($this->context->nativeStackPromotions as $promotion) {
            if ($promotion['allocationId'] === $allocationId) {
                return $promotion['slot'];
            }
        }
        return null;
    }

    /**
     * Bound additional stack space across all repeated allocations, even
     * when nested. Charge for slot metadata, alignment and a possible vptr
     * plus a word per scalar or 32 bytes per PHPX value. Owning fields retain GC
     * lifetime until earlier destruction can be proven unobservable.
     */
    protected function reserveNativeLoopSlot(string $class, int &$remaining, bool $checkedUses = false): bool
    {
        $bytes = 64;
        foreach ($this->getClass($class)->properties as $property) {
            if ($property->isStatic()) {
                continue;
            }
            if ($property->stdContainer !== null || $property->callbackSignature !== null) {
                return false;
            }
            if ($checkedUses && $this->isEmptyNativeArrayField($property)
                && !$this->findNativeObjectMethod($class, '__construct')) {
                $bytes += 32;
            } elseif ($property->type === Type::STR && !$property->nullable) {
                $bytes += 32;
            } elseif (in_array($property->type, [Type::INT, Type::FLOAT, Type::BOOL], true)) {
                $bytes += 8;
            } else {
                return false;
            }
        }
        if ($bytes > $remaining) {
            return false;
        }
        $remaining -= $bytes;
        return true;
    }

    protected function nativeObjectClassCanUseStackStorage(string $class): bool
    {
        if (!$this->isNativePointerClass($class)) {
            return false;
        }

        $exactClass = $this->getClass($class);
        if ($exactClass->nativeStub !== null) {
            return false;
        }
        if ($exactClass->extends !== '' && $this->isNativeObjectClass($exactClass->extends)) {
            // `$this->privateMethod()` is lexically bound to the declaring
            // class rather than selected only from the exact runtime class.
            // Model that distinction before promoting inherited layouts.
            return false;
        }

        $current = $class;
        while ($current !== '' && $this->isNativeObjectClass($current)) {
            $classDef = $this->getClass($current);
            if ($classDef->hasMethod('__destruct')) {
                // PHP-level finalizer exceptions and resurrection currently
                // belong to the Wren finalization pipeline. Keep these objects
                // on that path until stack finalization has identical semantics.
                return false;
            }
            foreach ($classDef->properties as $property) {
                if (!$property->isStatic() && ($property->stdContainer['kind'] ?? '') === 'array') {
                    // An inline fixed array can be arbitrarily large.
                    return false;
                }
                if ($property->getter !== null || $property->setter !== null) {
                    // A property access invokes its hook implicitly. Private
                    // and overridden hooks have lexical dispatch subtleties;
                    // keep hooked layouts on the GC path until the escape pass
                    // models those call edges explicitly.
                    return false;
                }
            }
            $current = $classDef->extends;
        }

        $constructor = $this->findNativeObjectMethod($class, '__construct');
        return $constructor === null
            || $this->nativeObjectMethodPreservesReceiver($class, '__construct');
    }

    protected function nativeObjectMethodPreservesReceiver(string $dispatchClass, string $method): bool
    {
        $resolved = $this->findNativeObjectMethod($dispatchClass, $method);
        if ($resolved === null
            || $resolved->functionDef === null
            || $resolved->functionDef->stub
            || $resolved->functionDef->returnsByRef
            || $resolved->node?->stmts === null
        ) {
            return false;
        }

        $key = strtolower(ltrim($dispatchClass, '\\') . '::' . $method);
        if (array_key_exists($key, $this->nativeStackMethodSafety)) {
            return $this->nativeStackMethodSafety[$key];
        }
        if (isset($this->nativeStackMethodSafetyVisiting[$key])) {
            // Proving a mutually recursive call graph requires a fixed-point
            // pass. Keep recursive receivers on the GC heap for now.
            return false;
        }

        $this->nativeStackMethodSafetyVisiting[$key] = true;
        $safe = !$this->nativeMethodBodyEscapesReceiver(
            $resolved->node->stmts,
            $dispatchClass,
        );
        unset($this->nativeStackMethodSafetyVisiting[$key]);
        return $this->nativeStackMethodSafety[$key] = $safe;
    }

    /** @param list<Node> $ancestors */
    private function nativeMethodBodyEscapesReceiver(
        mixed $value,
        string $dispatchClass,
        ?Node $parent = null,
        string $parentField = '',
        int $functionDepth = 0,
        array $ancestors = [],
    ): bool {
        foreach (is_array($value) ? $value : [$value] as $node) {
            if (!$node instanceof Node) {
                continue;
            }

            // parent::method() and similar calls can forward the implicit
            // receiver without containing an explicit `$this` AST node.
            if ($functionDepth === 0 && $node instanceof Node\Expr\StaticCall) {
                return true;
            }

            if ($node instanceof Node\Expr\Variable && $node->name === 'this') {
                if ($functionDepth !== 0) {
                    return true;
                }
                if (($parent instanceof Node\Expr\PropertyFetch
                        || $parent instanceof Node\Expr\NullsafePropertyFetch)
                    && $parentField === 'var'
                ) {
                    foreach ($ancestors as $ancestor) {
                        if ($ancestor instanceof Node\Expr\AssignRef || $ancestor instanceof Node\Arg) {
                            return true;
                        }
                    }
                    continue;
                }
                if (($parent instanceof Node\Expr\MethodCall
                        || $parent instanceof Node\Expr\NullsafeMethodCall)
                    && $parentField === 'var'
                    && !$parent->isFirstClassCallable()
                    && $parent->name instanceof Node\Identifier
                    && $this->nativeObjectMethodPreservesReceiver(
                        $dispatchClass,
                        $parent->name->toString(),
                    )
                ) {
                    continue;
                }
                return true;
            }

            $childFunctionDepth = $functionDepth + ($node instanceof Node\FunctionLike ? 1 : 0);
            $childAncestors = [...$ancestors, $node];
            foreach ($node->getSubNodeNames() as $field) {
                if ($this->nativeMethodBodyEscapesReceiver(
                    $node->{$field},
                    $dispatchClass,
                    $node,
                    $field,
                    $childFunctionDepth,
                    $childAncestors,
                )) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Magic methods whose semantics require Zend object handlers, runtime
     * method resolution, dynamic properties, or Zend serialization state.
     * Native classes deliberately have none of those runtime facilities.
     */
    private const UNSUPPORTED_NATIVE_MAGIC_METHODS = [
        '__call' => true,
        '__callstatic' => true,
        '__get' => true,
        '__set' => true,
        '__isset' => true,
        '__unset' => true,
        '__sleep' => true,
        '__wakeup' => true,
        '__serialize' => true,
        '__unserialize' => true,
        '__set_state' => true,
        '__debuginfo' => true,
    ];

    /** Internal interfaces which PHP does not allow an ordinary class to implement directly. */
    private const NON_IMPLEMENTABLE_INTERNAL_INTERFACES = [
        'throwable' => true,
        'traversable' => true,
        'datetimeinterface' => true,
        'unitenum' => true,
        'backedenum' => true,
    ];

    protected function assertNativeMethodSupported(Node\Stmt\ClassMethod $node, string $method): void
    {
        if (!$this->classDef?->nativeObject) {
            return;
        }
        $name = strtolower($method);
        if (isset(self::UNSUPPORTED_NATIVE_MAGIC_METHODS[$name])) {
            $this->fatalError($node, "Native classes do not support dynamic magic method `{$method}()`");
        }
        if ($node->isStatic()) {
            if (in_array($name, ['__construct', '__destruct', '__clone', '__tostring', '__invoke'], true)) {
                $this->fatalError($node, "Native method `{$method}()` cannot be static");
            }
            $receiver = (new \PhpParser\NodeFinder())->findFirst(
                $node->stmts ?? [],
                static fn (Node $expr): bool => $expr instanceof Node\Expr\Variable && $expr->name === 'this',
            );
            if ($receiver !== null) {
                $this->fatalError($receiver, 'Cannot use $this in a static Native method');
            }
        }
    }

    /**
     * Native classes have no zend_class_entry, so Zend cannot perform the
     * normal MINIT-time interface verification for them. Convert an internal
     * reflection signature into the compiler's existing MethodDef model and
     * run the same compatibility checker used for project interfaces.
     */
    protected function checkInternalInterfaceImplementation(
        NodeAbstract $node,
        ClassDef $classDef,
        string $interfaceName,
    ): void {
        if (isset(self::NON_IMPLEMENTABLE_INTERNAL_INTERFACES[strtolower(ltrim($interfaceName, '\\'))])) {
            $this->fatalError(
                $node,
                "Native class `{$classDef->getNamespacedName(false)}` cannot implement internal interface `{$interfaceName}`",
            );
        }
        $interface = Reflection::getClass($interfaceName);
        if ($interface === null) {
            $this->fatalError($node, "Internal interface `{$interfaceName}` is not available");
        }

        foreach ($interface->getMethods() as $method) {
            $childMethodDef = $this->findClassMethodDef($classDef, $method->getName(), $classDef->isAbstract());
            if ($childMethodDef === null) {
                if ($classDef->isAbstract()) {
                    continue;
                }
                $this->fatalError(
                    $node,
                    "Class `{$classDef->getNamespacedName(false)}` must implement method " .
                    "`{$interfaceName}::{$method->getName()}()`",
                );
            }
            $this->validateMethodOverrideSignature(
                $childMethodDef->node ?? $node,
                $method->getName(),
                $childMethodDef,
                $this->createInternalInterfaceMethodDef($method),
                $interfaceName,
            );
        }
    }

    private function createInternalInterfaceMethodDef(\ReflectionMethod $method): MethodDef
    {
        $flags = Modifiers::PUBLIC | Modifiers::ABSTRACT;
        if ($method->isStatic()) {
            $flags |= Modifiers::STATIC;
        }

        $methodDef = new MethodDef($flags, $method->getName());
        $functionDef = new FunctionDef($method->getName(), Type::VAR, '');
        $functionDef->method = true;
        $functionDef->declaringClass = $method->getDeclaringClass()->getName();
        $functionDef->returnsByRef = $method->returnsReference();
        $functionDef->returnTypeUndeclared = $method->getReturnType() === null;
        $this->applyReflectedReturnType($functionDef, $method->getReturnType(), $method->getDeclaringClass());

        foreach ($method->getParameters() as $parameter) {
            $argument = new ArgInfo();
            $argument->name = $parameter->getName();
            $argument->phpName = $parameter->getName();
            $argument->byRef = $parameter->isPassedByReference();
            $argument->variadic = $parameter->isVariadic();
            $argument->undeclared = $parameter->getType() === null;
            $argument->nullable = $parameter->allowsNull();
            $this->applyReflectedParameterType($argument, $parameter->getType(), $method->getDeclaringClass());
            if ($parameter->isOptional() || $parameter->isVariadic()) {
                // Compatibility only needs to distinguish required from
                // optional parameters; the concrete default is irrelevant.
                $argument->defaultValue = new Node\Expr\ConstFetch(new Node\Name('null'));
            }
            $functionDef->argInfoList[] = $argument;
        }
        $functionDef->argCountRequired = $method->getNumberOfRequiredParameters();
        $methodDef->functionDef = $functionDef;
        return $methodDef;
    }

    private function applyReflectedReturnType(
        FunctionDef $function,
        ?\ReflectionType $type,
        \ReflectionClass $declaringClass,
    ): void {
        if ($type === null) {
            $function->returnTypeStr = '';
            return;
        }
        $node = $this->reflectionTypeToNode($type, $declaringClass);
        $function->returnTypeStr = $this->typeCheckNodeToString($node);
        if ($node instanceof Node\NullableType
            || $node instanceof Node\UnionType
            || $node instanceof Node\IntersectionType
        ) {
            $typeInfo = $this->buildTypeCheckFromNode($node);
            $function->returnType = Type::VAR;
            $function->returnTypeCheck = $typeInfo['check'];
            $function->returnTypeNode = $node;
            return;
        }
        [$function->returnType, $function->returnClass] = $this->resolveReflectedNamedType($node);
    }

    private function applyReflectedParameterType(
        ArgInfo $argument,
        ?\ReflectionType $type,
        \ReflectionClass $declaringClass,
    ): void {
        if ($type === null) {
            $argument->type = Type::VAR;
            return;
        }
        $node = $this->reflectionTypeToNode($type, $declaringClass);
        $argument->typeStr = $this->typeCheckNodeToString($node);
        $argument->acceptsCallable = $this->typeNodeContainsCallable($node);
        if ($node instanceof Node\NullableType
            || $node instanceof Node\UnionType
            || $node instanceof Node\IntersectionType
        ) {
            $typeInfo = $this->buildTypeCheckFromNode($node);
            $argument->type = Type::VAR;
            $argument->typeCheck = $typeInfo['check'];
            $argument->typeNode = $node;
            return;
        }
        [$argument->type, $argument->declaredClass] = $this->resolveReflectedNamedType($node);
        if ($argument->declaredClass !== '' && !$this->isInterface($argument->declaredClass)) {
            $argument->class = $argument->declaredClass;
        }
        $argument->explicitMixed = strtolower($argument->typeStr) === 'mixed';
    }

    /** @return array{string, string} */
    private function resolveReflectedNamedType(NodeAbstract $node): array
    {
        $name = $this->parseIdentifier($node);
        $lower = strtolower(ltrim($name, '\\'));
        if (isset($this->zendTypeMap[$lower])) {
            return [$this->getTypeFromZendType($lower), ''];
        }
        return [Type::OBJECT, ltrim($name, '\\')];
    }

    private function reflectionTypeToNode(
        \ReflectionType $type,
        \ReflectionClass $declaringClass,
        bool $allowNullableWrapper = true,
    ): NodeAbstract {
        if ($type instanceof \ReflectionUnionType) {
            return new Node\UnionType(array_map(
                fn (\ReflectionType $member): NodeAbstract =>
                    $this->reflectionTypeToNode($member, $declaringClass, false),
                $type->getTypes(),
            ));
        }
        if ($type instanceof \ReflectionIntersectionType) {
            return new Node\IntersectionType(array_map(
                fn (\ReflectionType $member): NodeAbstract =>
                    $this->reflectionTypeToNode($member, $declaringClass, false),
                $type->getTypes(),
            ));
        }

        if (!$type instanceof \ReflectionNamedType) {
            throw new \LogicException('Unsupported reflection type: ' . $type::class);
        }
        return $this->reflectionNamedTypeToNode($type, $declaringClass, $allowNullableWrapper);
    }

    private function reflectionNamedTypeToNode(
        \ReflectionNamedType $type,
        \ReflectionClass $declaringClass,
        bool $allowNullableWrapper,
    ): NodeAbstract {
        $name = $type->getName();
        $lower = strtolower($name);
        if ($lower === 'self') {
            $node = new Node\Name\FullyQualified($declaringClass->getName());
        } elseif ($lower === 'parent') {
            $parent = $declaringClass->getParentClass();
            $node = $parent === false
                ? new Node\Name('parent')
                : new Node\Name\FullyQualified($parent->getName());
        } elseif ($lower === 'static') {
            $node = new Node\Name('static');
        } elseif ($type->isBuiltin()) {
            $node = new Node\Identifier($name);
        } else {
            $node = new Node\Name\FullyQualified($name);
        }

        if ($allowNullableWrapper
            && $type->allowsNull()
            && !in_array($lower, ['mixed', 'null'], true)
        ) {
            return new Node\NullableType($node);
        }
        return $node;
    }

    /** Native class-like types share boundary checks. Only Native Object pointers require GC. */
    protected function isNativeObjectClass(string $class): bool
    {
        $class = ltrim($class, '\\');
        if ($class === '') {
            return false;
        }
        if (isset($this->nativeClassDeclarations[strtolower($class)])) {
            return true;
        }
        return $this->hasClass($class) && $this->getClass($class)->isNative();
    }

    /**
     * Native objects have identity but no Zend object handler capable of PHP's
     * recursive loose/value comparison. Reject unsupported operators before a
     * raw pointer can reach php::equals() or a C++ arithmetic expression.
     */
    protected function assertNativeObjectBinaryOperatorSupported(Node\Expr\BinaryOp $expr): void
    {
        $leftNative = $this->isNativeObjectClass($this->detectClassOfExpr($expr->left));
        $rightNative = $this->isNativeObjectClass($this->detectClassOfExpr($expr->right));
        if (!$leftNative && !$rightNative) {
            return;
        }

        if ($expr instanceof Node\Expr\BinaryOp\Identical
            || $expr instanceof Node\Expr\BinaryOp\NotIdentical
            || $expr instanceof Node\Expr\BinaryOp\Coalesce
            || $expr instanceof Node\Expr\BinaryOp\Concat
            || $expr instanceof Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof Node\Expr\BinaryOp\LogicalAnd
            || $expr instanceof Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof Node\Expr\BinaryOp\LogicalOr
            || $expr instanceof Node\Expr\BinaryOp\LogicalXor
            || $expr instanceof Node\Expr\BinaryOp\Pipe
        ) {
            return;
        }

        $operator = match (true) {
            $expr instanceof Node\Expr\BinaryOp\Equal => '==',
            $expr instanceof Node\Expr\BinaryOp\NotEqual => '!=',
            $expr instanceof Node\Expr\BinaryOp\Plus => '+',
            $expr instanceof Node\Expr\BinaryOp\Minus => '-',
            $expr instanceof Node\Expr\BinaryOp\Mul => '*',
            $expr instanceof Node\Expr\BinaryOp\Div => '/',
            $expr instanceof Node\Expr\BinaryOp\Mod => '%',
            $expr instanceof Node\Expr\BinaryOp\Pow => '**',
            $expr instanceof Node\Expr\BinaryOp\Smaller => '<',
            $expr instanceof Node\Expr\BinaryOp\SmallerOrEqual => '<=',
            $expr instanceof Node\Expr\BinaryOp\Greater => '>',
            $expr instanceof Node\Expr\BinaryOp\GreaterOrEqual => '>=',
            $expr instanceof Node\Expr\BinaryOp\Spaceship => '<=>',
            $expr instanceof Node\Expr\BinaryOp\ShiftLeft => '<<',
            $expr instanceof Node\Expr\BinaryOp\ShiftRight => '>>',
            $expr instanceof Node\Expr\BinaryOp\BitwiseAnd => '&',
            $expr instanceof Node\Expr\BinaryOp\BitwiseOr => '|',
            $expr instanceof Node\Expr\BinaryOp\BitwiseXor => '^',
            default => $expr->getType(),
        };
        $suffix = in_array($operator, ['==', '!='], true)
            ? '; use `===` or `!==` for identity comparison'
            : '';
        $this->fatalError($expr, "Native objects do not support the `{$operator}` operator{$suffix}");
    }

    /**
     * A Native object expression is a raw C++ pointer.  Applying arithmetic
     * unary or update operators to it could otherwise become pointer
     * arithmetic, which is valid C++ but has no PHP object semantics.
     */
    protected function assertNativeObjectOperatorOperandSupported(
        NodeAbstract $operand,
        NodeAbstract $errorNode,
        string $operator,
        bool $unary = false,
    ): void {
        if (!$this->isNativeObjectClass($this->detectClassOfExpr($operand))) {
            return;
        }

        $prefix = $unary ? 'unary ' : '';
        $this->fatalError($errorNode, "Native objects do not support the {$prefix}`{$operator}` operator");
    }

    protected function assertNotNativeObjectArrayKey(NodeAbstract $key): void
    {
        if ($this->isNativeObjectClass($this->detectClassOfExpr($key))) {
            $this->fatalError($key, 'Native objects cannot be used as PHP array keys');
        }
    }

    /**
     * Return the statically known Native receiver class for array syntax.
     * PHP only dispatches [] through ArrayAccess; having similarly named
     * methods without the interface is not sufficient.
     */
    protected function getNativeArrayAccessClass(
        NodeAbstract $receiver,
        NodeAbstract $errorNode,
    ): ?string {
        $class = $this->detectClassOfExpr($receiver);
        if (!$this->isNativeObjectClass($class)) {
            return null;
        }

        if (!$this->nativeClassImplementsInterface($class, 'ArrayAccess')) {
            $this->fatalError(
                $errorNode,
                "Native class `{$class}` must implement `ArrayAccess` to use array access syntax",
            );
        }
        return $class;
    }

    /** Native interfaces are compile-time contracts and have no Zend class entry. */
    protected function nativeClassImplementsInterface(string $class, string $interface): bool
    {
        if (!$this->isNativeObjectClass($class)) {
            return false;
        }
        foreach ($this->getClassImplementedInterfaces($this->getClass($class)) as $implemented) {
            if (strcasecmp(ltrim($implemented, '\\'), ltrim($interface, '\\')) === 0) {
                return true;
            }
        }
        return false;
    }

    protected function nativeIteratorCall(Node\Expr $receiver, string $method): Node\Expr\MethodCall
    {
        return new Node\Expr\MethodCall(
            $receiver,
            new Node\Identifier($method),
            [],
            $receiver->getAttributes(),
        );
    }

    /**
     * Native Iterator is a compile-time protocol. Calls never enter ZendVM and
     * retain PHP's rewind/valid/current/key/body/next ordering. A C++ for-loop
     * is intentional: continue must execute next(), while break must not.
     */
    protected function parseForeachNativeIterator(
        Node\Stmt\Foreach_ $node,
        Node\Expr $iteratorExpr,
        string $iteratorClass,
    ): string {
        if ($node->byRef) {
            $this->fatalError($node, 'Native Iterator foreach does not support references');
        }

        if (!$this->nativeClassImplementsInterface($iteratorClass, 'Iterator')) {
            $this->fatalError(
                $node->expr,
                "Native class `{$iteratorClass}` returned by `getIterator()` must implement `Iterator`",
            );
        }

        // foreach captures its iterable once. Always use a dedicated rooted
        // pointer, even for a variable receiver: assigning null or another
        // object to the source variable inside the loop must not change the
        // active iterator. Validate that captured pointer once before rewind,
        // rather than repeating a null check for every protocol method.
        $iterator = $this->materializeNativeObjectReceiver($iteratorExpr, $iteratorClass);
        $this->addBeforeStmtLine('php::nativeGcRequireObject('
            . $iterator . ', "' . addslashes($iteratorClass) . '");');
        $this->markNativeObjectNonNull($iterator);
        $iteratorExpr = new Node\Expr\Variable($iterator, $iteratorExpr->getAttributes());

        $rewind = $this->parseMethodCall($this->nativeIteratorCall($iteratorExpr, 'rewind'));
        $valid = $this->parseMethodCall($this->nativeIteratorCall($iteratorExpr, 'valid'));
        $currentNode = $this->nativeIteratorCall($iteratorExpr, 'current');
        $next = $this->parseMethodCall($this->nativeIteratorCall($iteratorExpr, 'next'));

        // Materialized Native receivers schedule precise-root cleanup at the
        // end of the foreach statement. Capture it before parsing the body,
        // whose own statement buffers are independent.
        $setup = $this->parseBeforeStmtLines();
        $cleanup = $this->parseAfterStmtLines();

        $code = $setup . '{' . PHP_EOL;
        $this->indentLevel++;
        $code .= $this->getIndent() . 'for (' . $rewind . '; ' . $valid . '; ' . $next . ') {' . PHP_EOL;
        $this->indentLevel++;

        // PHP invokes current() before key(); key() is skipped entirely when
        // the foreach statement does not bind a key variable.
        $code .= $this->getIndent()
            . $this->parseAssignFinally($node->valueVar, $currentNode) . ';' . PHP_EOL;
        if ($node->keyVar !== null) {
            $keyNode = $this->nativeIteratorCall($iteratorExpr, 'key');
            $code .= $this->getIndent()
                . $this->parseAssignFinally($node->keyVar, $keyNode) . ';' . PHP_EOL;
        }

        $body = $this->parseForeachBody($node);
        $this->indentLevel--;
        $code .= $body;
        $code .= $this->getIndent() . '}' . PHP_EOL;
        $this->indentLevel--;
        $code .= $this->getIndent() . '}' . PHP_EOL;
        $code .= $cleanup;
        return $code;
    }

    protected function parseForeachNativeAggregate(
        Node\Stmt\Foreach_ $node,
        Node\Expr $aggregateExpr,
        string $aggregateClass,
    ): string {
        if ($node->byRef) {
            $this->fatalError($node, 'Native Iterator foreach does not support references');
        }

        $method = $this->findNativeObjectMethod($aggregateClass, 'getIterator');
        if ($method === null) {
            $this->fatalError($node->expr, "Native class `{$aggregateClass}` has no method `getIterator()`");
        }
        $function = $method->functionDef;
        $call = $this->nativeIteratorCall($aggregateExpr, 'getIterator');
        $returnClass = $function->returnClass;

        if ($this->isNativeObjectClass($returnClass)) {
            if ($function->returnNullable) {
                $this->fatalError($call, 'Native IteratorAggregate::getIterator() cannot return null');
            }
            return $this->parseForeachNativeIterator($node, $call, $returnClass);
        }

        if ($function->returnType !== Type::OBJECT
            || $returnClass === ''
            || !$this->isInheritedFrom($returnClass, 'Traversable')
        ) {
            $this->fatalError(
                $call,
                'Native IteratorAggregate::getIterator() must return a Traversable object or Native Iterator',
            );
        }

        $iterator = $this->genTmpVarName();
        $this->addLocalVar($iterator, Type::OBJECT);
        $value = $this->parseMethodCall($call);
        $setup = $this->parseBeforeStmtLines();
        $cleanup = $this->parseAfterStmtLines();
        return $setup
            . $iterator . ' = ' . $value . ';' . PHP_EOL
            . $this->parseForeachIterable($node, $iterator) . PHP_EOL
            . $cleanup;
    }

    /** Locate the first Native ArrayAccess dimension inside a writable chain. */
    protected function findNativeArrayAccessDimension(NodeAbstract $expression): ?Node\Expr\ArrayDimFetch
    {
        if ($expression instanceof Node\Expr\ArrayDimFetch) {
            if ($this->isNativeObjectClass($this->detectClassOfExpr($expression->var))) {
                return $expression;
            }
            return $this->findNativeArrayAccessDimension($expression->var);
        }
        if ($expression instanceof Node\Expr\PropertyFetch
            || $expression instanceof Node\Expr\NullsafePropertyFetch
        ) {
            return $this->findNativeArrayAccessDimension($expression->var);
        }
        return null;
    }

    protected function assertNativeArrayAccessDirectWrite(
        NodeAbstract $target,
        bool $allowDirectDimension,
    ): void {
        $dimension = $this->findNativeArrayAccessDimension($target);
        if ($dimension === null) {
            return;
        }
        $this->getNativeArrayAccessClass($dimension->var, $dimension);
        if ($allowDirectDimension && $dimension === $target) {
            return;
        }
        $this->fatalError(
            $target,
            'Indirect modification of Native ArrayAccess elements is not supported',
        );
    }

    protected function assertNativeArrayAccessReferenceForbidden(NodeAbstract $expression): void
    {
        $dimension = $this->findNativeArrayAccessDimension($expression);
        if ($dimension === null) {
            return;
        }
        $this->getNativeArrayAccessClass($dimension->var, $dimension);
        $this->fatalError(
            $expression,
            'References to Native ArrayAccess elements are not supported',
        );
    }

    /**
     * Build a normal MethodCall so Native dispatch, visibility, signature
     * checks, virtual thunks and PHP evaluation ordering remain centralized.
     *
     * @param list<Node\Arg> $arguments
     */
    protected function parseNativeArrayAccessCall(
        Node\Expr\ArrayDimFetch $access,
        string $method,
        array $arguments,
    ): ?string {
        if ($this->getNativeArrayAccessClass($access->var, $access) === null) {
            return null;
        }
        if ($access->dim !== null) {
            $this->assertNotNativeObjectArrayKey($access->dim);
        }
        return $this->parseMethodCall(new Node\Expr\MethodCall(
            $access->var,
            new Node\Identifier($method),
            $arguments,
            $access->getAttributes(),
        ));
    }

    protected function assertNotNativeObjectDynamicClassTarget(
        NodeAbstract $target,
        NodeAbstract $errorNode,
    ): void {
        if ($this->isNativeObjectClass($this->detectClassOfExpr($target))) {
            $this->fatalError($errorNode, 'Native objects cannot be used as dynamic class targets');
        }
    }

    /**
     * Resolve only the `$GLOBALS['literal']` form. A fixed key can share the
     * compiler-owned Native global slot without touching Zend's symbol table;
     * dynamically addressed `$GLOBALS[$name]` remains a Zend value boundary.
     */
    protected function getLiteralGlobalsSlot(NodeAbstract $expression): ?string
    {
        if (!$expression instanceof Node\Expr\ArrayDimFetch
            || !$expression->var instanceof Node\Expr\Variable
            || $expression->var->name !== 'GLOBALS'
            || !$expression->dim instanceof Node\Scalar\String_
        ) {
            return null;
        }
        return $expression->dim->value;
    }

    /**
     * Resolve a statically known `$GLOBALS[...]` key to the compiler-owned
     * Native global slot. Dynamic keys deliberately return null and remain on
     * the ordinary Zend HashTable path.
     */
    protected function getStaticGlobalsSlot(NodeAbstract $expression): ?string
    {
        $literal = $this->getLiteralGlobalsSlot($expression);
        if ($literal !== null) {
            return $literal;
        }
        if (!$expression instanceof Node\Expr\ArrayDimFetch
            || !$expression->var instanceof Node\Expr\Variable
            || $expression->var->name !== 'GLOBALS'
            || $expression->dim === null
        ) {
            return null;
        }

        // Preserve PHP visibility diagnostics even though the key itself is
        // folded and never emitted as a runtime class-constant fetch.
        $finder = new \PhpParser\NodeFinder();
        foreach ($finder->findInstanceOf($expression->dim, Node\Expr\ClassConstFetch::class) as $fetch) {
            if (!$fetch->class instanceof Node\Name
                || !$fetch->name instanceof Node\Identifier
                || strcasecmp($fetch->name->toString(), 'class') === 0
            ) {
                continue;
            }
            $class = $fetch->class->toString();
            if (strcasecmp($class, 'self') === 0 || strcasecmp($class, 'static') === 0) {
                $class = $this->getFullClassName();
            } elseif (strcasecmp($class, 'parent') === 0) {
                $class = $this->classDef?->extends ?? '';
            } else {
                $resolved = $fetch->class->getAttribute('resolvedName');
                $class = $resolved instanceof Node\Name
                    ? $resolved->toString()
                    : $this->getNamespacedClassName($class);
            }
            if ($class !== '') {
                $this->getClassConstValue(
                    $fetch,
                    $class,
                    $fetch->name->toString(),
                    $this->getFullClassName(),
                );
            }
        }

        $this->nativeGlobalTypeResolver ??= new NativeGlobalTypeResolver(
            $this->symbols->classes(),
            $this->constants,
        );
        return $this->nativeGlobalTypeResolver->staticString(
            $expression->dim,
            $this->getFullClassName(),
        );
    }

    protected function getNativeObjectCppName(string|ClassDef $class): string
    {
        if ($class instanceof ClassDef) {
            return self::PREFIX . $this->getNativeName('', $class->namespace, $class->name);
        }
        $class = ltrim($class, '\\');
        if ($this->hasClass($class)) {
            $classDef = $this->getClass($class);
            return self::PREFIX . $this->getNativeName('', $classDef->namespace, $classDef->name);
        }

        // The Native declaration catalog is built before semantic
        // preprocessing, so signatures may name a Native class declared in a
        // later file. Its C++ symbol is derivable from the fully-qualified PHP
        // name without requiring the complete ClassDef yet.
        $separator = strrpos($class, '\\');
        $namespace = $separator === false ? '' : substr($class, 0, $separator);
        $name = $separator === false ? $class : substr($class, $separator + 1);
        return self::PREFIX . $this->getNativeName('', $namespace, $name);
    }

    protected function getNativeObjectDescriptorName(string|ClassDef $class): string
    {
        return $this->getNativeObjectCppName($class) . '__type';
    }

    protected function getNativeObjectMethodCppName(string $method): string
    {
        return $this->escapeVarName(strtolower($method));
    }

    /**
     * Validate the completed declaration graph at the convert boundary.
     * prepare() deliberately permits arbitrary source order; by this point
     * every parent and composed Trait is available, so inheritance-wide name
     * rules do not depend on preparation order.
     */
    protected function validateNativeObjectMemberNames(): void
    {
        foreach ($this->getNativeObjectClassesInDeclarationOrder() as $class) {
            $lineage = [];
            $current = $class;
            while (true) {
                if (in_array($current, $lineage, true)) {
                    $this->error('Circular Native class inheritance involving ' . $current->getNamespacedName(false));
                }
                $lineage[] = $current;
                if ($current->extends === '' || !$this->hasClass($current->extends)) {
                    break;
                }
                $current = $this->getClass($current->extends);
            }

            foreach ($class->properties as $property) {
                foreach ($lineage as $owner) {
                    foreach ([...$owner->methods, ...$owner->abstractMethodDefs] as $method) {
                        if (strcasecmp($property->name, $method->name) !== 0) {
                            continue;
                        }
                        if ($property->node !== null) {
                            $this->fatalError(
                                $property->node,
                                "Native class property `\${$property->name}` conflicts with method `"
                                    . $owner->getNamespacedName(false) . "::{$method->name}()`",
                            );
                        }
                    }
                }
            }

            foreach ([...$class->methods, ...$class->abstractMethodDefs] as $method) {
                if (str_starts_with(strtolower($method->name), '__typephp_')
                    && $method->node?->getAttribute(
                        PropertyHookLowering::INTERNAL_METHOD_ATTRIBUTE,
                    ) !== true
                    && $method->node !== null
                ) {
                    $this->fatalError(
                        $method->node,
                        "Native class method `{$method->name}()` uses a compiler-reserved name",
                    );
                }
                foreach ($lineage as $owner) {
                    foreach ($owner->properties as $property) {
                        if (strcasecmp($method->name, $property->name) !== 0) {
                            continue;
                        }
                        if ($method->node !== null) {
                            $this->fatalError(
                                $method->node,
                                "Native class method `{$method->name}()` conflicts with property `"
                                    . $owner->getNamespacedName(false) . "::\${$property->name}`",
                            );
                        }
                    }
                }
            }
        }
    }

    /** @return list<string> */
    protected function getNativeMethodArgumentNames(FunctionDef $function): array
    {
        return array_map(
            static fn (ArgInfo $argument): string => $argument->name,
            $function->argInfoList,
        );
    }

    protected function getNativeStorageType(string|ClassDef $class): string
    {
        if ($class instanceof ClassDef ? $class->nativeEnum : $this->isNativeEnum($class)) {
            return $this->nativeEnumType($class);
        }
        return $this->getNativeObjectCppName($class) . ' *';
    }

    /**
     * A statically typed base pointer may hold any Native subclass. Only such
     * inheritance hierarchies need a vtable entry for clone; standalone/final
     * object layouts retain the zero-overhead static clone path.
     */
    protected function nativeObjectUsesVirtualClone(string|ClassDef $class): bool
    {
        $classDef = $class instanceof ClassDef ? $class : $this->getClass(ltrim($class, '\\'));
        if ($classDef->nativeStub?->isCxxNative()) {
            return false;
        }
        if ($classDef->extends !== '' && $this->isNativeObjectClass($classDef->extends)) {
            return true;
        }
        $className = $classDef->getNamespacedName(false);
        foreach ($this->symbols->classes() as $candidate) {
            if (!$candidate->nativeObject
                || $this->isSameClassName($candidate->getNamespacedName(false), $className)
            ) {
                continue;
            }
            $parent = $candidate->extends;
            while ($parent !== '' && $this->isNativeObjectClass($parent)) {
                if ($this->isSameClassName($parent, $className)) {
                    return true;
                }
                $parent = $this->getClass($parent)->extends;
            }
        }
        return false;
    }

    /** Whether this class declares or overrides a Native virtual method slot. */
    protected function nativeObjectHasVirtualMethods(ClassDef $class): bool
    {
        foreach ([...$class->methods, ...$class->abstractMethodDefs] as $method) {
            if ($this->getNativeVirtualMethodSlots($class, $method) !== []) {
                return true;
            }
        }
        return false;
    }

    protected function getNativeObjectArgumentType(ArgInfo $argument): ?string
    {
        $class = $argument->declaredClass ?: $argument->class;
        if ($argument->type !== Type::OBJECT || !$this->isNativeObjectClass($class)) {
            return null;
        }
        return $this->getNativeStorageType($class);
    }

    /**
     * A virtual adapter may widen value parameters, but C++ cannot safely
     * adapt T*& to Base*&: the callee could replace it with a Base that is not
     * a T. Native objects intentionally carry no runtime class tag, so reject
     * that one PHP variance case at the declaration boundary.
     */
    protected function assertNativeVirtualByRefStorageCompatible(
        NodeAbstract $node,
        FunctionDef $child,
        FunctionDef $parent,
    ): void {
        foreach ($parent->argInfoList as $index => $parentArgument) {
            if (!$parentArgument->byRef || !isset($child->argInfoList[$index])) {
                continue;
            }
            $childArgument = $child->argInfoList[$index];
            $parentStorage = $this->getNativeObjectArgumentType($parentArgument)
                ?? $parentArgument->type;
            $childStorage = $this->getNativeObjectArgumentType($childArgument)
                ?? $childArgument->type;
            if ($parentStorage !== $childStorage) {
                $this->fatalError(
                    $node,
                    'Native virtual by-reference parameters must keep the same storage type',
                );
            }
        }
    }

    protected function resolveNullableNativeObjectType(?NodeAbstract $type, int $declarationKind): ?array
    {
        $inner = $type instanceof Node\NullableType ? $type->type : null;
        if (!$inner instanceof Node\Name) {
            return null;
        }
        [$innerType, $class] = $this->resolveTypeDecl($inner, $declarationKind);
        if ($innerType !== Type::OBJECT || !$this->isNativeObjectClass($class)) {
            return null;
        }
        return [Type::OBJECT, $class];
    }

    /** @return list<string> */
    protected function getNativeObjectClassesFromTypeNode(?NodeAbstract $type, int $declarationKind): array
    {
        if ($type === null || $type instanceof Node\Identifier) {
            return [];
        }
        if ($type instanceof Node\NullableType) {
            return $this->getNativeObjectClassesFromTypeNode($type->type, $declarationKind);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $classes = [];
            foreach ($type->types as $member) {
                foreach ($this->getNativeObjectClassesFromTypeNode($member, $declarationKind) as $class) {
                    $classes[strtolower($class)] = $class;
                }
            }
            return array_values($classes);
        }
        if (!$type instanceof Node\Name) {
            return [];
        }
        [$resolvedType, $class] = $this->resolveTypeDecl($type, $declarationKind);
        return $resolvedType === Type::OBJECT && $this->isNativeObjectClass($class) ? [$class] : [];
    }

    /**
     * Resolve a common Native pointer type for value-selection branches.
     * Null is accepted as the empty state; any Zend/non-object branch makes
     * the expression unsuitable for the Native object model.
     *
     * @param list<NodeAbstract> $expressions
     */
    protected function getCommonNativeObjectExpressionClass(array $expressions): string
    {
        $common = '';
        foreach ($expressions as $expression) {
            if ($this->isNull($expression)) {
                continue;
            }
            $class = $this->detectClassOfExpr($expression);
            if (!$this->isNativeObjectClass($class)) {
                return '';
            }
            if ($common === '') {
                $common = $class;
                continue;
            }
            $common = $this->getCommonNativeObjectClass($common, $class);
            if ($common === '') {
                return '';
            }
        }
        return $common;
    }

    protected function getCommonNativeObjectClass(string $left, string $right): string
    {
        $leftAncestors = [];
        while ($this->isNativeObjectClass($left)) {
            $definition = $this->getClass($left);
            $canonical = $definition->getNamespacedName(false);
            $leftAncestors[strtolower($canonical)] = $canonical;
            $left = $definition->extends;
        }

        while ($this->isNativeObjectClass($right)) {
            $definition = $this->getClass($right);
            $canonical = $definition->getNamespacedName(false);
            $key = strtolower($canonical);
            if (isset($leftAncestors[$key])) {
                return $leftAncestors[$key];
            }
            $right = $definition->extends;
        }
        return '';
    }

    protected function assertSupportedNativeObjectTypeNode(
        ?NodeAbstract $type,
        int $declarationKind,
        NodeAbstract $errorNode,
    ): void {
        if (!$type instanceof Node\UnionType && !$type instanceof Node\IntersectionType) {
            return;
        }
        $nativeClasses = $this->getNativeObjectClassesFromTypeNode($type, $declarationKind);
        if ($nativeClasses !== []) {
            $this->fatalError(
                $errorNode,
                'Native object types do not support union or intersection declarations; use nullable ?Class syntax',
            );
        }
    }

    protected function assertNativeObjectFunctionSignature(
        Node\Stmt\Function_|Node\Stmt\ClassMethod $node,
        FunctionDef $function,
    ): void {
        if ($this->classDef?->nativeObject && $function->returnTypeKeyword === 'static') {
            $this->fatalError(
                $node,
                'Native classes do not support late static binding in return types',
            );
        }
        if ($this->isNativeObjectClass($function->returnClass) && $function->returnsByRef) {
            $this->fatalError($node, 'Native objects cannot be returned by reference');
        }
        foreach ($function->argInfoList as $index => $argument) {
            $class = $argument->declaredClass ?: $argument->class;
            if (!$this->isNativeObjectClass($class)) {
                continue;
            }
            $parameter = $node->params[$index] ?? $node;
            if ($argument->byRef) {
                $this->fatalError($parameter, 'Native object parameters cannot be passed by reference');
            }
            if ($argument->variadic) {
                $this->fatalError($parameter, 'Native object parameters cannot be variadic');
            }
            if ($parameter instanceof Node\Param
                && $parameter->default !== null
                && $this->isNull($parameter->default)
                && !$argument->nullable
            ) {
                $this->fatalError(
                    $parameter,
                    'A Native object parameter with a null default must use explicit nullable ?Class syntax',
                );
            }
        }
    }

    /**
     * Lower a fixed Native property directly to the matching typed-reference
     * ABI. The receiver is materialized as a precise Native root before the
     * final C++ call so argument evaluation order cannot rebind or collect it.
     *
     * This is intentionally narrower than PHP reference acquisition: the
     * resulting T& exists only for the statically resolved call. It does not
     * make `$alias =& $object->property` or std::ref($object->property) legal.
     */
    protected function parseNativeTypedPropertyReferenceArg(
        NodeAbstract $expr,
        string $referenceType,
        NodeAbstract $errorNode,
    ): ?string {
        if (!$expr instanceof Node\Expr\PropertyFetch) {
            return null;
        }

        $receiverClass = $this->detectClassOfExpr($expr->var);
        if (!$this->isNativeObjectClass($receiverClass)) {
            return null;
        }
        if (!$expr->name instanceof Node\Identifier) {
            $this->fatalError($errorNode, 'Dynamic native object property access is not supported');
        }

        $property = $expr->name->toString();
        $resolution = $this->resolveNativeInstanceProperty($expr, $property, $receiverClass);
        if ($resolution === null) {
            $this->fatalError(
                $errorNode,
                "Native class `{$receiverClass}` has no property `\${$property}`",
            );
        }
        $this->applyNativePropertyAccessResult($expr, $resolution);
        $definition = $resolution->propertyDef;

        if ($definition->nullable
            || $definition->nativeStorageType !== ''
            || $definition->getter !== null
            || $definition->setter !== null
            || Type::getReferenceType($definition->type) !== $referenceType
        ) {
            return null;
        }

        $this->assertReadonlyPropertyReferenceForbidden($expr, $errorNode, false);
        $this->assertPropertySetVisibility($expr);

        $receiver = $this->materializeNativeObjectReceiver($expr->var, $receiverClass);
        $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_VAR);
        return $this->getNativeObjectMemberReceiver($receiver)
            . $this->getNativeObjectPropertyCppName($definition, $resolution->classDef);
    }

    /**
     * Validate a Native reference entirely from compile-time metadata.
     *
     * A Native object variable is a typed pointer and must never expose its
     * pointer slot as a PHP reference. A Native property may expose a Zend
     * reference only when it was explicitly declared `any`: that field
     * intentionally permits arbitrary PHP values. Fixed fields passed directly
     * to an exact typed-reference parameter are handled before this check and
     * never expose a Zend reference. Every other declaration, including
     * `mixed`, must reject references because dynamic Zend code could replace
     * the referenced value with one that violates the Native field contract.
     */
    protected function assertNativeObjectReferenceForbidden(
        NodeAbstract $expr,
        NodeAbstract $errorNode,
    ): void {
        if ($expr instanceof Node\Expr\PropertyFetch) {
            $receiverClass = $this->detectClassOfExpr($expr->var);
            if ($this->isNativeObjectClass($receiverClass)) {
                if (!$expr->name instanceof Node\Identifier) {
                    $this->fatalError($errorNode, 'Dynamic native object property access is not supported');
                }
                $property = $expr->name->toString();
                $resolution = $this->resolveNativeInstanceProperty($expr, $property, $receiverClass);
                if ($resolution === null) {
                    $this->fatalError(
                        $errorNode,
                        "Native class `{$receiverClass}` has no property `\${$property}`",
                    );
                }
                $this->applyNativePropertyAccessResult($expr, $resolution);
                $definition = $resolution->propertyDef;
                if (!$definition->explicitAny || $definition->getter !== null || $definition->setter !== null) {
                    $this->fatalError(
                        $errorNode,
                        'Only Native object properties declared as any can be referenced',
                    );
                }
                return;
            }
        }
        $class = $this->detectDeclaredClassOfExpr($expr);
        if ($this->isNativeObjectClass($class)) {
            $this->fatalError(
                $errorNode,
                'Native objects cannot be referenced; object assignment already shares identity',
            );
        }
    }

    /**
     * Reflection constructors accept a class name string, so the ordinary
     * Native-pointer Zend boundary check cannot see this escape. Reject known
     * Native class literals before generating a lookup for a class which is
     * intentionally absent from the Zend class table.
     */
    protected function assertNativeClassNotUsedWithReflection(
        Node\Expr\New_ $expr,
        string $constructedClass,
    ): void {
        $reflectionClass = strtolower(ltrim($constructedClass, '\\'));
        if (!in_array($reflectionClass, [
            'reflectionclass',
            'reflectionmethod',
            'reflectionproperty',
            'reflectionclassconstant',
            'reflectionenum',
            'reflectionenumunitcase',
            'reflectionenumbackedcase',
        ], true) || $expr->args === []) {
            return;
        }

        $target = $expr->args[0]->value;
        $nativeClass = '';
        if ($this->isScalarString($target)) {
            // Reflection string arguments are runtime names, not names relative
            // to the current PHP namespace.
            $candidate = ltrim($target->value, '\\');
            if ($this->isNativeObjectClass($candidate)) {
                $nativeClass = $candidate;
            }
        } elseif ($this->isClassConstFetch($target)
            && $this->isNameExpr($target->class)
            && $this->isIdExpr($target->name)
            && strtolower($this->parseIdentifier($target->name)) === 'class'
        ) {
            $candidate = $this->parseIdentifier($target->class);
            if ($candidate === 'self' || $candidate === 'static') {
                $candidate = $this->getFullClassName();
            } elseif ($candidate === 'parent') {
                $candidate = $this->classDef?->extends ?? '';
            } else {
                $candidate = $this->getNamespacedClassName($candidate);
            }
            if ($this->isNativeObjectClass($candidate)) {
                $nativeClass = $candidate;
            }
        }

        if ($nativeClass !== '') {
            $reflectionName = strrchr($constructedClass, '\\');
            $reflectionName = $reflectionName === false
                ? $constructedClass
                : substr($reflectionName, 1);
            $this->fatalError(
                $target,
                "Native class `{$nativeClass}` cannot be used with {$reflectionName}",
            );
        }
    }

    protected function getNativeObjectReturnType(FunctionDef $function): ?string
    {
        if ($function->returnType !== Type::OBJECT || !$this->isNativeObjectClass($function->returnClass)) {
            return null;
        }
        return $this->getNativeStorageType($function->returnClass);
    }

    protected function getNativeObjectMethodThisType(FunctionDef $function): ?string
    {
        if (!$function->method || !$this->isNativeObjectClass($function->declaringClass)) {
            return null;
        }
        if ($this->isNativeEnum($function->declaringClass)) {
            return $this->nativeEnumType($function->declaringClass) . ' ';
        }
        return $this->getNativeObjectCppName($function->declaringClass) . ' &';
    }

    protected function functionUsesNativeObject(FunctionDef $function): bool
    {
        if ($this->isNativeCallback($function->callbackReturn)
            || $this->nativeContainerResultType($function) !== null
            || $this->getNativeObjectReturnType($function) !== null
            || $this->getNativeObjectMethodThisType($function) !== null
        ) {
            return true;
        }
        foreach ($function->argInfoList as $argument) {
            if ($this->isNativeCallback($argument->callbackSignature)
                || $this->getNativeObjectArgumentType($argument) !== null
                || $this->isStdContainerType($argument->type)
            ) {
                return true;
            }
        }
        return false;
    }

    protected function genNativeObjectParameterChecks(FunctionDef $function): string
    {
        $code = '';
        foreach ($function->argInfoList as $argument) {
            $class = $argument->declaredClass ?: $argument->class;
            if (!$argument->nullable && $this->isNativeObjectClass($class)) {
                if ($this->isNativeEnum($class)) {
                    $code .= $this->getIndent() . $this->requireNativeValue($class, $argument->name) . ';' . PHP_EOL;
                    continue;
                }
                $code .= $this->getIndent() . 'php::nativeGcRequireObject('
                    . $argument->name . ', "' . addslashes($class) . '");' . PHP_EOL;
            }
        }
        return $code;
    }

    protected function addNativeObject(string $name, string $class): void
    {
        $this->context->bindNativeObjectClass($name, $class);
    }

    protected function isNativeObjectVar(string $name): bool
    {
        return isset($this->context->nativeObjects[$name]);
    }

    protected function getNativeObjectVarClass(string $name): string
    {
        return $this->context->nativeObjects[$name] ?? '';
    }

    protected function markNativeObjectNonNull(string $name): void
    {
        $this->context->markNativeObjectNonNull($name);
    }

    protected function forgetNativeObjectNonNull(string $name): void
    {
        $this->context->forgetNativeObjectNonNull($name);
    }

    protected function isNativeObjectKnownNonNull(string $name): bool
    {
        return isset($this->context->nonNullNativeObjects[$name]);
    }

    /**
     * Conservative straight-line non-null proof for a Native pointer value.
     * This deliberately excludes properties (a non-nullable Native field has
     * a nullptr zero value) and control-flow expressions. The caller may only
     * retain the proof at function top level, where no branch merge is needed.
     */
    protected function isNativeObjectExpressionKnownNonNull(NodeAbstract $expr): bool
    {
        if ($expr instanceof Node\Expr\ErrorSuppress) {
            return $this->isNativeObjectExpressionKnownNonNull($expr->expr);
        }
        if ($expr instanceof Node\Expr\New_ || $expr instanceof Node\Expr\Clone_) {
            return $this->isNativeObjectClass($this->detectClassOfExpr($expr));
        }
        if ($expr instanceof Node\Expr\Variable && is_string($expr->name)) {
            return $this->isNativeObjectKnownNonNull($this->parseIdentifier($expr));
        }
        if ($expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Expr && !$expr->isFirstClassCallable()) {
            return $this->isNativeObjectClass($this->callbackValueSignature($expr->name)['classes'][0] ?? '');
        }
        if ($expr instanceof Node\Expr\FuncCall
            && ($this->isNameExpr($expr->name) || $this->isFullNameExpr($expr->name))
        ) {
            $native = $this->findNativeFunction($this->parseIdentifier($expr->name));
            if ($native !== false) {
                $function = $this->getFunction($native);
                return $this->isNativeObjectClass($function->returnClass)
                    && !$function->returnNullable;
            }
        }
        if ($expr instanceof Node\Expr\MethodCall
            && $this->isIdExpr($expr->name)
        ) {
            $receiverClass = $this->detectClassOfExpr($expr->var);
            if ($this->isNativeObjectClass($receiverClass)) {
                $method = $this->findNativeObjectMethod(
                    $receiverClass,
                    $this->parseIdentifier($expr->name),
                );
                return $method !== null
                    && $this->isNativeObjectClass($method->functionDef->returnClass)
                    && !$method->functionDef->returnNullable;
            }
        }
        return false;
    }

    protected function getNativeObjectReceiver(string $name): string
    {
        if ($name === 'this_') {
            return 'this_';
        }
        if ($this->isNativeObjectKnownNonNull($name)) {
            return '(*' . $name . ')';
        }
        $class = $this->getNativeObjectVarClass($name);
        return 'php::nativeDeref(' . $name . ', "' . addslashes($class) . '")';
    }

    /**
     * Native method bodies receive `this_` by C++ reference so direct member
     * access remains zero-cost. In a PHP value context, however, `$this` is an
     * object handle and must therefore become the address of that reference.
     * Keep this conversion out of parseIdentifier(): receiver contexts need
     * the reference itself, while assignments, returns, arguments and
     * comparisons need the typed pointer.
     */
    protected function normalizeNativeObjectValueExpr(Node $expr, string $value): string
    {
        if ($this->classDef?->nativeObject
            && $this->isVarExpr($expr)
            && $this->parseVariable($expr) === 'this_'
        ) {
            return '&this_';
        }
        return $value;
    }

    protected function getNativeObjectMemberReceiver(string $name): string
    {
        if ($name === 'this_') {
            return 'this_.';
        }
        if ($this->isNativeObjectKnownNonNull($name)) {
            return $name . '->';
        }
        $class = $this->getNativeObjectVarClass($name);
        return 'php::nativeRequireObject(' . $name . ', "' . addslashes($class) . '")->';
    }

    /**
     * Materialize a Native-producing expression as a precisely rooted local.
     * This is shared by chained method and property access so neither path can
     * accidentally pass a Native pointer through php::Variant.
     */
    protected function materializeNativeObjectReceiver(NodeAbstract $expr, string $class): string
    {
        $site = spl_object_id($expr);
        if ($expr instanceof Node\Expr\New_ && ($this->context->nativeTemporaryReceivers[$site] ?? null) === $class) {
            $object = $this->addObjectTmpVar($class);
            $promotion = [
                'class' => $class,
                'slot' => $object . '__native_stack_slot',
                'allocationId' => $site,
                'repeated' => true,
            ];
            // The slot is declared at this evaluation point. A second
            // lowering of the same AST node cannot reuse that declaration.
            unset($this->context->nativeTemporaryReceivers[$site]);
            $this->context->nativeStackPromotions[$object] = $promotion;
            try {
                [$receiver, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr);
            } finally {
                unset($this->context->nativeStackPromotions[$object]);
            }
            $this->context->nativeStackAliases[$object] = true;
            $this->appendCapturedStmtLinesToContext($beforeStmts);
            $this->addBeforeStmtLine($this->nativeStackSlotDeclaration($promotion));
            $this->addBeforeStmtLine('auto *const ' . $object . ' = ' . $receiver . ';');
            $this->appendCapturedStmtLinesToContext($afterStmts);
            $this->markNativeObjectNonNull($object);
            return $object;
        }
        [$receiver, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr);
        $this->appendCapturedStmtLinesToContext($beforeStmts);
        // Keep the temporary in the precise root frame while the complete PHP
        // statement executes, then release that root at statement end.
        $object = $this->addObjectTmpVar($class);
        $this->materializeStatementTemporary($object, $receiver, $afterStmts);
        return $object;
    }

    /**
     * Lower a nullsafe chain whose root and every intermediate receiver are
     * Native pointers. The generic implementation deliberately uses
     * php::Object/Variant and therefore cannot represent this object model.
     */
    protected function parseNativeNullsafeAccess(
        Node\Expr\PropertyFetch|Node\Expr\MethodCall|Node\Expr\NullsafePropertyFetch|Node\Expr\NullsafeMethodCall $expr,
    ): ?string {
        $steps = [];
        $base = $expr;
        while ($base instanceof Node\Expr\PropertyFetch
            || $base instanceof Node\Expr\MethodCall
            || $base instanceof Node\Expr\NullsafePropertyFetch
            || $base instanceof Node\Expr\NullsafeMethodCall
        ) {
            array_unshift($steps, $base);
            $base = $base->var;
        }

        $baseClass = $this->detectClassOfExpr($base);
        if ($baseClass === '' && $this->isVarExpr($base)) {
            $baseName = $this->parseIdentifier($base);
            if ($this->isNativeObjectVar($baseName)) {
                $baseClass = $this->getNativeObjectVarClass($baseName);
            }
        }
        if (!$this->isNativeObjectClass($baseClass)) {
            return null;
        }

        $current = $this->isVarExpr($base)
            ? $this->parseIdentifier($base)
            : $this->materializeNativeObjectReceiver($base, $baseClass);
        if ($this->isVarExpr($base) && !$this->hasVar($current) && $current !== 'this_') {
            $this->errorUndefinedVariable($base);
        }

        $body = '';
        $last = array_key_last($steps);
        $finalClass = '';
        $finalType = Type::VAR;
        $nullToken = '__TYPEPHP_NATIVE_NULLSAFE_NULL__';
        $currentClass = $baseClass;

        foreach ($steps as $index => $step) {
            $nullsafe = $step instanceof Node\Expr\NullsafePropertyFetch
                || $step instanceof Node\Expr\NullsafeMethodCall;
            if ($nullsafe) {
                $body .= $this->getIndent() . 'if (' . $current . ' == ' . $this->nativeNull($currentClass) . ') { return '
                    . $nullToken . '; }' . PHP_EOL;
            }

            $receiver = new Node\Expr\Variable($current, $step->var->getAttributes());
            if ($step instanceof Node\Expr\PropertyFetch || $step instanceof Node\Expr\NullsafePropertyFetch) {
                if (!$step->name instanceof Node\Identifier) {
                    $this->fatalError($step, 'Dynamic native object property access is not supported');
                }
                $access = new Node\Expr\PropertyFetch($receiver, clone $step->name, $step->getAttributes());
            } else {
                if (!$step->name instanceof Node\Identifier) {
                    $this->fatalError($step, 'Dynamic native object method calls are not supported');
                }
                $access = new Node\Expr\MethodCall(
                    $receiver,
                    clone $step->name,
                    $step->args,
                    $step->getAttributes(),
                );
            }

            [$value, $before, $after] = $this->parseExprWithCapturedStmts($access);
            $valueClass = $this->detectClassOfExpr($access);
            $valueType = $this->detectTypeOfExpr($access);
            $body .= $this->formatCapturedStmtLines($before);

            if ($index !== $last) {
                if (!$this->isNativeObjectClass($valueClass)) {
                    $this->fatalError(
                        $step,
                        'A Native nullsafe chain cannot continue through a non-Native value',
                    );
                }
                $next = $this->genTmpVarName();
                $this->addLocalVar($next, $this->getNativeStorageType($valueClass));
                $this->addNativeObject($next, $valueClass);
                $body .= $this->getIndent() . $next . ' = ' . $value . ';' . PHP_EOL;
                $body .= $this->formatCapturedStmtLines($after);
                $current = $next;
                $currentClass = $valueClass;
                continue;
            }

            $finalClass = $valueClass;
            $finalType = $valueType;
            if ($finalType === Type::VOID) {
                $body .= $this->getIndent() . $value . ';' . PHP_EOL;
                $body .= $this->formatCapturedStmtLines($after);
                $body .= $this->getIndent() . 'return php::null;' . PHP_EOL;
                continue;
            }

            if ($after !== []) {
                if ($this->isNativeObjectClass($finalClass)) {
                    $result = $this->genTmpVarName();
                    $this->addLocalVar($result, $this->getNativeStorageType($finalClass));
                    $this->addNativeObject($result, $finalClass);
                    $body .= $this->getIndent() . $result . ' = ' . $value . ';' . PHP_EOL;
                } else {
                    $result = $this->genTmpVarName();
                    $body .= $this->getIndent() . 'auto ' . $result . ' = ' . $value . ';' . PHP_EOL;
                }
                $body .= $this->formatCapturedStmtLines($after);
                $value = $result;
            }
            $body .= $this->getIndent() . 'return '
                . ($this->isNativeObjectClass($finalClass) ? $value : 'php::Var(' . $value . ')')
                . ';' . PHP_EOL;
        }

        $nativeResult = $this->isNativeObjectClass($finalClass);
        $returnType = $nativeResult ? $this->getNativeStorageType($finalClass) : Type::VAR;
        $nullValue = $nativeResult ? $this->nativeNull($finalClass) : 'php::null';
        $body = str_replace($nullToken, $nullValue, $body);
        return '[&]() -> ' . $returnType . ' {' . PHP_EOL
            . $body
            . $this->getIndent() . '}()';
    }

    protected function findNativeObjectProperty(string $class, string $property): ?PropertyDef
    {
        while ($class !== '' && $this->hasClass($class)) {
            $classDef = $this->getClass($class);
            if ($classDef->hasProperty($property)) {
                return $classDef->getProperty($property);
            }
            $class = $classDef->extends;
        }
        return null;
    }

    protected function findNativeObjectMethod(string $class, string $method): ?MethodDef
    {
        while ($class !== '' && $this->isNativeObjectClass($class)) {
            $classDef = $this->getClass($class);
            if ($classDef->hasMethod($method)) {
                return $classDef->getMethod($method);
            }
            if ($classDef->hasAbstractMethod($method)
                && isset($classDef->abstractMethodDefs[strtolower($method)])
            ) {
                return $classDef->getAbstractMethod($method);
            }
            $class = $classDef->extends;
        }
        return null;
    }

    /**
     * Native objects cannot fall back to PHPX/Zend conversion helpers. A
     * keyword conversion is therefore a statically checked ordinary Native
     * method call. __toString() is accepted as the PHP-compatible spelling of
     * toString().
     */
    protected function resolveNativeObjectKeywordMethod(
        NodeAbstract $node,
        string $class,
        string $method,
    ): string {
        $expectedType = self::KEYWORD_METHOD_MAP[$method] ?? null;
        if ($expectedType === null) {
            return $method;
        }
        $resolvedMethod = $method;
        $methodDef = $this->findNativeObjectMethod($class, $resolvedMethod);
        if ($method === 'toString' && $methodDef === null) {
            $resolvedMethod = '__toString';
            $methodDef = $this->findNativeObjectMethod($class, $resolvedMethod);
        }
        if ($methodDef === null) {
            $this->fatalError($node, "Native class `{$class}` must define `{$method}()` for this conversion");
        }
        $this->assertKeywordConversionMethodSignature(
            $node,
            $class,
            $resolvedMethod,
            $methodDef->functionDef,
            $expectedType,
            true,
        );
        return $resolvedMethod;
    }

    protected function assertKeywordConversionMethodSignature(
        NodeAbstract $node,
        string $class,
        string $method,
        FunctionDef $function,
        string $expectedType,
        bool $nativeClass,
    ): void {
        $kind = $nativeClass ? 'Native conversion method' : 'Conversion method';
        if ($function->argInfoList !== []) {
            $this->fatalError($node, "{$kind} `{$class}::{$method}()` must not accept arguments");
        }
        $hasExactReturnType = $function->returnType === $expectedType;
        if ($expectedType === Type::VAR) {
            // Type::VAR also represents an omitted return type and several
            // other dynamic PHP types internally. A Native toAny() bridge is
            // only valid when the author explicitly opts into mixed/any.
            $hasExactReturnType = in_array(
                strtolower($function->returnTypeStr),
                ['mixed', 'any'],
                true,
            );
        }
        if ($function->returnsByRef || $function->returnNullable || !$hasExactReturnType) {
            $expectedTypeName = match ($expectedType) {
                Type::INT => 'int',
                Type::FLOAT => 'float',
                Type::STR => 'string',
                Type::BOOL => 'bool',
                Type::ARRAY => 'array',
                Type::STREAM => 'Stream',
                Type::BIGINT => 'BigInt',
                Type::BIGFLOAT => 'BigFloat',
                Type::DECIMAL => 'Decimal',
                Type::OBJECT => 'object',
                Type::VAR => 'mixed` or `any',
                default => $expectedType,
            };
            $this->fatalError(
                $node,
                "{$kind} `{$class}::{$method}()` must return exactly `{$expectedTypeName}`",
            );
        }
    }

    protected function parseNativeObjectExplicitConversion(NodeAbstract $expr, string $method): ?string
    {
        $class = $this->detectClassOfExpr($expr);
        if (!$this->isNativeObjectClass($class)) {
            return null;
        }
        if ($this->isNativeEnum($class) && $method === 'toBool') {
            return 'static_cast<bool>(' . $this->parseExprAsValue($expr) . ')';
        }
        return $this->parseMethodCall(new Node\Expr\MethodCall(
            $expr,
            new Node\Identifier($method),
            [],
            $expr->getAttributes(),
        ));
    }

    protected function getNativeVirtualMethodName(string|ClassDef $slotClass, string $method): string
    {
        return '__typephp_virtual_' . strtolower($this->getNativeObjectCppName($slotClass))
            . '__' . strtolower($method);
    }

    /** Whether this declaration owns a virtual dispatch slot. */
    protected function isNativeVirtualMethod(ClassDef $class, MethodDef $method): bool
    {
        if ($method->flags & (Modifiers::STATIC | Modifiers::PRIVATE | Modifiers::FINAL)) {
            return false;
        }
        if ($method->flags & Modifiers::ABSTRACT) {
            return true;
        }
        if (in_array(strtolower($method->name), ['__construct', '__destruct', '__clone'], true)) {
            return false;
        }
        if ($this->isOverrideMethod($class->getNamespacedName(false) . '::' . $method->name)) {
            return true;
        }
        return false;
    }

    /**
     * Return every virtual slot a declaration must implement. PHP permits
     * contravariant parameters and covariant returns, so one C++ virtual
     * signature cannot represent the whole family. Each source declaration
     * owns a stable slot; an override supplies adapters for all ancestor slots.
     *
     * @return list<array{ClassDef, MethodDef}>
     */
    protected function getNativeVirtualMethodSlots(ClassDef $class, MethodDef $method): array
    {
        $slots = [];
        $current = $class;
        while (true) {
            $declaration = null;
            if ($current->hasMethod($method->name)) {
                $declaration = $current->getMethod($method->name);
            } elseif ($current->hasAbstractMethod($method->name)
                && isset($current->abstractMethodDefs[strtolower($method->name)])
            ) {
                $declaration = $current->getAbstractMethod($method->name);
            }
            if ($declaration !== null && $this->isNativeVirtualMethod($current, $declaration)) {
                $slots[] = [$current, $declaration];
            }
            if ($current->extends === '' || !$this->isNativeObjectClass($current->extends)) {
                break;
            }
            $current = $this->getClass($current->extends);
        }
        return $slots;
    }

    protected function getNativeMethodReturnCppType(FunctionDef $function): string
    {
        if ($this->nativeContainerResultType($function) !== null) {
            return Type::VOID;
        }
        return $function->returnsByRef
            ? Type::REF
            : ($this->nativeCallbackType($function->callbackReturn) ?? $this->getNativeObjectReturnType($function) ?? $function->returnType);
    }

    protected function getNativeMethodParameterDeclarations(
        FunctionDef $function,
        ?int $parameterCount = null,
        bool $useDegradedArgumentNames = false,
    ): string
    {
        $result = $this->nativeContainerResultType($function);
        $args = $result === null ? [] : [$result . ' &typephp_result'];
        $arguments = $parameterCount === null
            ? $function->argInfoList
            : array_slice($function->argInfoList, 0, $parameterCount);
        foreach ($arguments as $argument) {
            if ($useDegradedArgumentNames
                && isset($this->context->varTypeDegradations[$argument->name])
            ) {
                $argument = clone $argument;
                $argument->name = $this->getDegradedArgumentStorageName($argument->name);
            }
            if ($argument->variadic) {
                $declaration = Type::ARRAY . ' ' . $argument->name;
            } else {
                $declaration = $this->genArgumentDeclaration($argument);
            }
            $args[] = $declaration;
        }
        return implode(', ', $args);
    }

    /**
     * C++ binds a default argument from the receiver's static type, while PHP
     * uses the default declared by the dynamically selected override. Emit an
     * overload for every positional arity instead of putting C++ defaults on
     * a virtual declaration. Each override adapter can then call its concrete
     * concrete C++ member function with the supplied prefix and let that declaration provide
     * the correct dynamic defaults.
     *
     * @return list<int>
     */
    protected function getNativeVirtualMethodArities(FunctionDef $function): array
    {
        $total = count($function->argInfoList);
        return range(min($function->argCountRequired, $total), $total);
    }

    protected function getNativeObjectPropertyType(PropertyDef $property): string
    {
        if (($callback = $this->nativeCallbackType($property->callbackSignature)) !== null) {
            return $callback;
        }
        if ($property->stdContainer !== null) {
            return $property->stdContainer['decl'];
        }
        if ($property->nativeStorageType !== '') {
            return $property->nativeStorageType;
        }
        if ($property->type === Type::OBJECT && $this->isNativeObjectClass($property->class)) {
            return $this->getNativeStorageType($property->class);
        }
        return match ($property->type) {
            // These language values use PHPX's boxed Variant ABI. Embedding
            // the implementation classes by value would be incompatible with
            // every arithmetic/conversion helper, all of which accepts and
            // returns Variant while preserving immutable value semantics.
            Type::STREAM, Type::BOX, Type::BIGINT, Type::BIGFLOAT, Type::DECIMAL => Type::VAR,
            default => $property->type,
        };
    }

    protected function promoteNativeObjectPropertyValue(PropertyDef $property, string $expression): string
    {
        if ($property->nativeStorageType === '') {
            return $expression;
        }
        return 'static_cast<' . $property->type . '>(' . $expression . ')';
    }

    protected function getNativeObjectInitializerName(string|ClassDef $class): string
    {
        // Keep compiler-owned helpers outside the php_* user symbol namespace.
        // A PHP method named initialize() previously collided with
        // php_<class>__initialize and produced duplicate C++ definitions.
        return 'typephp_native_initialize_fields__' . $this->getNativeObjectCppName($class);
    }

    protected function getNativeObjectPropertyCppName(
        string|PropertyDef $property,
        string|ClassDef|null $declaringClass = null,
    ): string
    {
        $name = $property instanceof PropertyDef ? $property->name : $property;
        if (!$property instanceof PropertyDef || !$property->isPrivate()) {
            return $this->escapeVarName($name);
        }
        if ($declaringClass === null) {
            throw new \LogicException('Native private property field requires its declaring class');
        }
        return '__private_' . $this->getNativeObjectCppName($declaringClass)
            . '__' . $this->escapeVarName($name);
    }

    protected function isNativeObjectForbiddenPropertyType(PropertyDef $property): bool
    {
        if (in_array($property->type, [
            Type::BOX,
            Type::STD_ARRAY,
            Type::STD_VECTOR,
            Type::STD_MAP,
            Type::STD_ORDERED_MAP,
        ], true)) {
            return true;
        }
        return in_array(strtolower(ltrim($property->class, '\\')), [
            'std\\array',
            'std\\vector',
            'std\\map',
            'std\\orderedmap',
        ], true);
    }

    protected function isNativeObjectInheritedPropertyRedeclaration(
        ClassDef $class,
        PropertyDef $property,
    ): bool {
        $parent = $class->extends;
        while ($parent !== '' && $this->isNativeObjectClass($parent)) {
            $parentDef = $this->getClass($parent);
            if ($parentDef->hasProperty($property->name)) {
                $parentProperty = $parentDef->getProperty($property->name);
                if ($property->isPrivate() || $parentProperty->isPrivate()) {
                    return false;
                }
                // Property compatibility is validated separately. TypePHP
                // treats a compatible public/protected redeclaration as the
                // same inherited slot, so a Native child must not emit a
                // second C++ field with the same PHP property name.
                return true;
            }
            $parent = $parentDef->extends;
        }
        return false;
    }

    /**
     * C++ requires a base struct to be complete before defining a derived
     * struct. PHP source order has no such restriction, so emit Native class
     * definitions in inheritance order while retaining source order between
     * unrelated classes.
     *
     * @return list<ClassDef>
     */
    protected function getNativeObjectClassesInDeclarationOrder(): array
    {
        $classes = array_values(array_filter(
            $this->symbols->classes(),
            static fn (ClassDef $class): bool => $class->nativeObject,
        ));
        $byName = [];
        foreach ($classes as $class) {
            $byName[strtolower(ltrim($class->getNamespacedName(false), '\\'))] = $class;
        }

        $ordered = [];
        $visited = [];
        foreach ($classes as $class) {
            $this->appendNativeObjectClassInDeclarationOrder($class, $byName, $ordered, $visited);
        }
        return $ordered;
    }

    /**
     * @param array<string, ClassDef> $byName
     * @param list<ClassDef> $ordered
     * @param array<string, bool> $visited
     */
    private function appendNativeObjectClassInDeclarationOrder(
        ClassDef $class,
        array $byName,
        array &$ordered,
        array &$visited,
    ): void {
        $key = strtolower(ltrim($class->getNamespacedName(false), '\\'));
        if (isset($visited[$key])) {
            return;
        }
        $visited[$key] = true;
        $parent = strtolower(ltrim($class->extends, '\\'));
        if ($parent !== '' && isset($byName[$parent])) {
            $this->appendNativeObjectClassInDeclarationOrder($byName[$parent], $byName, $ordered, $visited);
        }
        $ordered[] = $class;
    }

    private function hasNativeScalarConstructor(ClassDef $class): bool
    {
        return !$this->debug && !$this->varIntTypes && !$this->bigintTypes && !$this->decimalTypes
            && NativeScalarConstructor::supports($class);
    }

    protected function genNativeObjectDeclarations(?string $sourceFile = null, ?ClassDef $stubClass = null): string
    {
        if ($stubClass === null) {
            $this->validateNativeObjectMemberNames();
        }
        $classes = $stubClass === null ? $this->getNativeObjectClassesInDeclarationOrder() : [$stubClass];
        if ($sourceFile !== null) {
            $classes = array_values(array_filter(
                $classes,
                static fn (ClassDef $class): bool => $class->sourceFile === $sourceFile,
            ));
        }
        if ($classes === []) {
            return '';
        }

        $code = '// TypePHP Native Object declarations' . PHP_EOL;
        if ($sourceFile === null && $stubClass === null) {
            $code .= $this->genNativeObjectForwardDeclarations();
        }

        foreach ($classes as $class) {
            $name = $this->getNativeObjectCppName($class);
            if ($class->nativeStub !== null && $stubClass === null) {
                $code .= '#include <' . $name . '.h>' . PHP_EOL;
                continue;
            }
            $cxx = $class->nativeStub?->isCxxNative() ?? false;
            $usesVirtualClone = $this->nativeObjectUsesVirtualClone($class);
            $usesVtable = $usesVirtualClone || $this->nativeObjectHasVirtualMethods($class);
            $hasNativeDestructor = $this->findNativeObjectMethod(
                $class->getNamespacedName(false),
                '__destruct',
            ) !== null;
            $parent = $class->extends !== '' && $this->isNativeObjectClass($class->extends)
                ? ' : public ' . $this->getNativeObjectCppName($class->extends)
                : '';
            if ($cxx) {
                $parent = ' final' . ($class->nativeStub->cppBase === null ? '' : ' : public ' . $class->nativeStub->cppBase);
            }
            $code .= 'class ' . $name . $parent . ' {' . PHP_EOL;
            $code .= 'public:' . PHP_EOL;
            if (!$cxx) {
                $code .= '    explicit ' . $name . '(typephp_native_storage_constructor_t) noexcept;' . PHP_EOL;
            }
            $constructor = $this->findNativeObjectMethod($class->getNamespacedName(false), '__construct');
            $scalar = $this->hasNativeScalarConstructor($class);
            $code .= '    ' . $name . '(';
            if ($constructor !== null && $constructor->functionDef !== null) {
                $code .= $this->getNativeMethodParameterDeclarations($constructor->functionDef);
            }
            $code .= ($scalar ? ') noexcept;' : ');') . PHP_EOL;
            // The concrete type descriptor invokes the exact destructor, so
            // destruction alone must not add a vptr to an otherwise flat class.
            $code .= $cxx ? $this->cxxLifetimeDeclarations($name)
                : '    ' . ($usesVtable ? 'virtual ' : '') . '~' . $name . '() '
                . ($hasNativeDestructor ? 'noexcept(false)' : 'noexcept')
                . ($usesVtable
                    && $class->extends !== ''
                    && $this->isNativeObjectClass($class->extends) ? ' override' : '')
                . ';' . PHP_EOL;
            if ($class->hasMethod('__destruct')) {
                $code .= '    void __typephp_finalize_destructor();' . PHP_EOL;
                $code .= '    void __typephp_suppress_destructor() noexcept;' . PHP_EOL;
                $code .= '    php::NativeDestructorState __typephp_destructor_state;' . PHP_EOL;
            }
            foreach ($class->properties as $property) {
                if ($property->flags & Modifiers::STATIC
                    || $this->isNativeObjectInheritedPropertyRedeclaration($class, $property)
                ) {
                    continue;
                }
                if ($cxx && $property->stdContainer === null) {
                    $code .= $this->cxxFieldDeclaration($class, $property);
                    continue;
                }
                $type = $this->getNativeObjectPropertyType($property);
                // Only storage defaults independent of file-local literal
                // tables can be emitted in this shared declaration header.
                $default = null;
                if ($property->type === Type::OBJECT && $this->isNativeObjectClass($property->class)) {
                    $default = $this->nativeNull($property->class);
                } elseif ($this->isEmptyNativeArrayField($property)) {
                    // Do not allocate a mutable hash table just to discard it.
                    $default = 'php::Array::emptyValue()';
                } elseif (in_array($property->type, [Type::INT, Type::FLOAT, Type::BOOL], true)) {
                    $default = '0';
                }
                $code .= '    ' . $type . ' ' . $this->getNativeObjectPropertyCppName($property, $class);
                if ($default !== null) {
                    $code .= ' = ' . $default;
                }
                $code .= ';' . PHP_EOL;
            }
            foreach ($class->methods as $method) {
                if (($method->flags & Modifiers::ABSTRACT) || ($cxx && strtolower($method->name) === '__construct')) {
                    continue;
                }
                $function = $method->functionDef;
                if ($function === null) {
                    continue;
                }
                $code .= '    ' . (($method->flags & Modifiers::STATIC) ? 'static ' : '')
                    . $this->getNativeMethodReturnCppType($function)
                    . ' ' . $this->getNativeObjectMethodCppName($method->name) . '('
                    . $this->getNativeMethodParameterDeclarations($function) . ');' . PHP_EOL;
            }
            foreach ([...$class->methods, ...$class->abstractMethodDefs] as $method) {
                foreach ($this->getNativeVirtualMethodSlots($class, $method) as [$slotClass, $slotMethod]) {
                    $ownsSlot = $this->isSameClassName(
                        $slotClass->getNamespacedName(false),
                        $class->getNamespacedName(false),
                    );
                    foreach ($this->getNativeVirtualMethodArities($slotMethod->functionDef) as $arity) {
                        $code .= '    virtual ' . $this->getNativeMethodReturnCppType($slotMethod->functionDef)
                            . ' ' . $this->getNativeVirtualMethodName($slotClass, $method->name) . '('
                            . $this->getNativeMethodParameterDeclarations($slotMethod->functionDef, $arity) . ')'
                            . ($ownsSlot ? '' : ' override')
                            . (($method->flags & Modifiers::ABSTRACT) ? ' = 0' : '')
                            . ';' . PHP_EOL;
                    }
                }
            }
            if ($usesVirtualClone) {
                $code .= '    virtual ' . $name . ' *' . self::NATIVE_VIRTUAL_CLONE_METHOD . '() const';
                if ($class->extends !== '' && $this->isNativeObjectClass($class->extends)) {
                    $code .= ' override';
                }
                if ($class->isAbstract()) {
                    $code .= ' = 0';
                }
                $code .= ';' . PHP_EOL;
            }
            $code .= '};' . PHP_EOL;
            if ($scalar) {
                // Keep the proof on the defining header. All callers, including
                // other translation units, instantiate the same PHPX templates.
                $code .= 'template <> struct php::NativeScalarObject<' . $name . '> : std::true_type {};' . PHP_EOL;
            }
            if ($cxx) {
                $code .= $this->cxxLayoutChecks($class, $name);
            } else {
                $code .= 'void ' . $this->getNativeObjectInitializerName($class)
                    . '(' . $name . ' &object);' . PHP_EOL;
            }
            $code .= 'void ' . $name . '__gc_trace(void *object, php::NativeMarker &marker);' . PHP_EOL;
            $code .= 'extern const php::NativeTypeDescriptor '
                . $this->getNativeObjectDescriptorName($class) . ';' . PHP_EOL . PHP_EOL;
        }
        return $code;
    }

    protected function nativeStaticPropertySymbol(ClassDef $class, string $property): string
    {
        $cpp = $this->getNativeObjectCppName($class);
        return 'native_static_' . strlen($cpp) . '_' . $cpp . '_' . $property;
    }

    /** @return array<string, PropertyDef> One request slot per declaration, including explicit redeclarations. */
    protected function nativeStaticProperties(array $classes): array
    {
        $slots = [];
        foreach ($classes as $class) {
            foreach ($class->properties as $property) {
                if ($property->isStatic()) {
                    $slots[$this->nativeStaticPropertySymbol($class, $property->name)] = $property;
                }
            }
        }
        return $slots;
    }

    protected function genNativeObjectForwardDeclarations(): string
    {
        $classes = $this->getNativeObjectClassesInDeclarationOrder();
        if ($classes === []) {
            return '';
        }
        $code = 'struct typephp_native_storage_constructor_t {};' . PHP_EOL;
        foreach ($classes as $class) {
            $code .= 'class ' . $this->getNativeObjectCppName($class) . ';' . PHP_EOL;
        }
        $statics = $this->nativeStaticProperties($classes);
        if ($statics !== []) {
            $code .= 'namespace ' . $this->getProjectNamespace() . ' {' . PHP_EOL;
            foreach ($statics as $symbol => $property) {
                $code .= $this->getNativeObjectPropertyType($property) . ' &get_' . $symbol . '();' . PHP_EOL;
            }
            $code .= '}' . PHP_EOL;
        }
        return $code . PHP_EOL;
    }

    private function genNativeObjectConstruction(ClassDef $class, string $inline): string
    {
        $cpp = $this->getNativeObjectCppName($class);
        $hasNativeDestructor = $this->findNativeObjectMethod(
            $class->getNamespacedName(false),
            '__destruct',
        ) !== null;
        $code = '';
        $code .= $inline . 'void ' . $this->getNativeObjectInitializerName($class)
            . '(' . $cpp . ' &this_) {' . PHP_EOL;
        if ($class->extends !== '' && $this->isNativeObjectClass($class->extends)) {
            $code .= '    ' . $this->getNativeObjectInitializerName($class->extends)
                . '(this_);' . PHP_EOL;
        }
        foreach ($class->properties as $property) {
            if ($property->isStatic()) {
                continue;
            }
            if (($property->stdContainer['kind'] ?? '') === 'array'
                && ($initial = $this->getStdContainerDefaultValueExpr($property->stdContainer['type'])) !== null
            ) {
                $field = $this->getNativeObjectPropertyCppName($property, $class);
                $code .= "    php::initializeStdContainer(this_.{$field}, {$initial});" . PHP_EOL;
            }
            if ($property->default === null || $this->isEmptyNativeArrayField($property)) {
                continue;
            }
            if ($property->type === Type::OBJECT && $this->isNativeObjectClass($property->class)) {
                $value = $this->isNativeEnum($property->class) ? $property->default : 'nullptr';
            } else {
                $value = $property->default;
            }
            $code .= '    this_.' . $this->getNativeObjectPropertyCppName($property, $class) . ' = ' . $value . ';' . PHP_EOL;
        }
        $code .= '}' . PHP_EOL . PHP_EOL;
        $baseConstructor = $class->extends !== '' && $this->isNativeObjectClass($class->extends)
            ? ' : ' . $this->getNativeObjectCppName($class->extends) . '(typephp_native_storage_constructor_t{})'
            : '';
        $code .= $inline . $cpp . '::' . $cpp . '(typephp_native_storage_constructor_t) noexcept'
            . $baseConstructor . ' {}' . PHP_EOL . PHP_EOL;

        $constructor = $this->findNativeObjectMethod($class->getNamespacedName(false), '__construct');
        $constructorFunction = $constructor?->functionDef;
        $code .= $inline . $cpp . '::' . $cpp . '(';
        if ($constructorFunction !== null) {
            $code .= $this->getNativeMethodParameterDeclarations($constructorFunction);
        }
        $scalar = $this->hasNativeScalarConstructor($class);
        $code .= ($scalar ? ') noexcept' : ')') . $baseConstructor . ' {' . PHP_EOL;
        $indent = $scalar ? '    ' : '        ';
        if (!$scalar) {
            $code .= '    PHPX_TRY {' . PHP_EOL;
        }
        $code .= $indent . $this->getNativeObjectInitializerName($class) . '(*this);' . PHP_EOL;
        if ($constructorFunction !== null) {
            $call = 'this->' . $this->getNativeObjectMethodCppName('__construct') . '('
                . implode(', ', $this->getNativeMethodArgumentNames($constructorFunction)) . ')';
            $code .= $indent . $this->externalNativeCall($class, $call, '__construct') . ';' . PHP_EOL;
        }
        if (!$scalar) {
            $code .= '    } PHPX_CATCH_ALL {' . PHP_EOL;
            $code .= '        php::nativeConstructorFailed();' . PHP_EOL;
            $code .= '    }' . PHP_EOL;
        }
        $code .= '}' . PHP_EOL . PHP_EOL;

        $code .= $inline . $cpp . '::~' . $cpp . '() '
            . ($hasNativeDestructor ? 'noexcept(false)' : 'noexcept') . ' {' . PHP_EOL;
        if ($class->hasMethod('__destruct')) {
            $code .= '    __typephp_finalize_destructor();' . PHP_EOL;
        }
        $code .= '}' . PHP_EOL . PHP_EOL;
        return $code;
    }

    protected function genNativeObjectRuntimeDefinition(ClassDef $class): string
    {
        $cpp = $this->getNativeObjectCppName($class);
        $prefix = $cpp . '__gc';
        $cxx = $class->nativeStub?->isCxxNative() ?? false;
        $inline = $class->nativeStub !== null && !$cxx ? 'inline ' : '';
        $local = $inline ?: 'static ';
        $code = $cxx ? '' : $this->genNativeObjectConstruction($class, $inline);
        if ($class->hasMethod('__destruct')) {
            $code .= $inline . 'void ' . $cpp . '::__typephp_finalize_destructor() {' . PHP_EOL;
            $code .= '    if (!__typephp_destructor_state.beginFinalize()) {' . PHP_EOL;
            $code .= '        return;' . PHP_EOL;
            $code .= '    }' . PHP_EOL;
            $call = $this->getNativeObjectMethodCppName('__destruct') . '()';
            $code .= '    ' . $this->externalNativeCall($class, $call, '__destruct') . ';' . PHP_EOL;
            $code .= '}' . PHP_EOL . PHP_EOL;
            $code .= $inline . 'void ' . $cpp . '::__typephp_suppress_destructor() noexcept {' . PHP_EOL;
            $code .= '    __typephp_destructor_state.suppress();' . PHP_EOL;
            $code .= '}' . PHP_EOL . PHP_EOL;
        }

        foreach ($class->methods as $method) {
            foreach ($this->getNativeVirtualMethodSlots($class, $method) as [$slotClass, $slotMethod]) {
                $slotFunction = $slotMethod->functionDef;
                $returnType = $this->getNativeMethodReturnCppType($slotFunction);
                foreach ($this->getNativeVirtualMethodArities($slotFunction) as $arity) {
                    $args = array_map(
                        static fn (ArgInfo $arg): string => $arg->name,
                        array_slice($slotFunction->argInfoList, 0, $arity),
                    );
                    $methodFunction = $method->functionDef;
                    if ($this->nativeContainerResultType($slotFunction) !== null) {
                        array_unshift($args, 'typephp_result');
                    }
                    $methodNativeName = $this->getNativeName(
                        $method->name,
                        $class->namespace,
                        $class->name,
                    );
                    for ($i = $arity; $i < count($methodFunction->argInfoList); $i++) {
                        $args[] = $this->genDefaultArgumentExpr($methodNativeName, $i);
                    }
                    $code .= $inline . $returnType . ' ' . $cpp . '::'
                        . $this->getNativeVirtualMethodName($slotClass, $method->name)
                        . '(' . $this->getNativeMethodParameterDeclarations($slotFunction, $arity) . ') {' . PHP_EOL;
                    $call = 'this->' . $this->getNativeObjectMethodCppName($method->name)
                        . '(' . implode(', ', $args) . ')';
                    $code .= '    ' . ($returnType === Type::VOID ? '' : 'return ')
                        . $this->externalNativeCall($class, $call, $method->name) . ';' . PHP_EOL;
                    $code .= '}' . PHP_EOL . PHP_EOL;
                }
            }
        }

        if ($this->nativeObjectUsesVirtualClone($class) && !$class->isAbstract()) {
            $initializer = '';
            $cloneMethod = $this->findNativeObjectMethod($class->getNamespacedName(false), '__clone');
            if ($cloneMethod !== null) {
                $declaringClass = $this->getClass($cloneMethod->functionDef->declaringClass);
                $call = 'this_.' . $this->getNativeObjectMethodCppName('__clone') . '()';
                $initializer = $this->externalNativeCall($declaringClass, $call, '__clone') . '; ';
            }
            $code .= $inline . $cpp . ' *' . $cpp . '::' . self::NATIVE_VIRTUAL_CLONE_METHOD . '() const {' . PHP_EOL;
            $code .= '    return php::nativeClone<' . $cpp . '>('
                . $this->getNativeObjectDescriptorName($class) . ', *this, '
                . '[&](auto &this_) { ' . $initializer . '});' . PHP_EOL;
            $code .= '}' . PHP_EOL . PHP_EOL;
        }
        $code .= $inline . 'void ' . $prefix . '_trace(void *object, php::NativeMarker &marker) {' . PHP_EOL;
        $hasParentTrace = $class->extends !== '' && $this->isNativeObjectClass($class->extends);
        $nativeProperties = array_filter(
            $class->properties,
            fn (PropertyDef $property): bool => !$property->isStatic()
                && !$this->isNativeObjectInheritedPropertyRedeclaration($class, $property)
                && ($this->isNativePointerClass($property->stdContainer['class'] ?? '')
                    || ($property->type === Type::OBJECT && $this->isNativePointerClass($property->class))),
        );
        if ($hasParentTrace || $nativeProperties !== []) {
            $code .= '    auto &this_ = *static_cast<' . $cpp . ' *>(object);' . PHP_EOL;
        } else {
            $code .= '    (void) object;' . PHP_EOL;
            $code .= '    (void) marker;' . PHP_EOL;
        }
        if ($hasParentTrace) {
            $code .= '    ' . $this->getNativeObjectCppName($class->extends)
                . '__gc_trace(static_cast<' . $this->getNativeObjectCppName($class->extends) . ' *>(&this_), marker);'
                . PHP_EOL;
        }
        foreach ($nativeProperties as $property) {
            $field = 'this_.' . $this->getNativeObjectPropertyCppName($property, $class);
            if ($property->stdContainer !== null) {
                // Follow the owner's edges, never register a field as a separate root.
                $code .= "    for (const auto &entry : {$field}) { php::markNativeContainerEntry(entry, marker); }" . PHP_EOL;
            } else {
                $code .= "    marker.mark({$field});" . PHP_EOL;
            }
        }
        $code .= '}' . PHP_EOL;

        $destructors = [];
        $destructorClass = $class;
        while (true) {
            if ($destructorClass->hasMethod('__destruct')) {
                $destructors[] = [
                    '__typephp_finalize_destructor',
                    $this->getNativeObjectCppName($destructorClass),
                ];
            }
            if ($destructorClass->extends === '' || !$this->isNativeObjectClass($destructorClass->extends)) {
                break;
            }
            $destructorClass = $this->getClass($destructorClass->extends);
        }
        if ($destructors !== []) {
            $code .= $local . 'void ' . $prefix . '_finalize(void *object) {' . PHP_EOL;
            if (count($destructors) === 1) {
                [$destructor, $destructorCpp] = $destructors[0];
                $code .= '    static_cast<' . $destructorCpp . ' *>(object)->'
                    . $destructor . '();' . PHP_EOL;
            } else {
                $code .= '    php::NativeFinalizerChain chain;' . PHP_EOL;
                foreach ($destructors as [$destructor, $destructorCpp]) {
                    $code .= '    chain.run([&] { static_cast<' . $destructorCpp
                        . ' *>(object)->' . $destructor . '(); });' . PHP_EOL;
                }
                $code .= '    chain.rethrow();' . PHP_EOL;
            }
            $code .= '}' . PHP_EOL;
        }
        if ($destructors !== []) {
            $code .= $local . 'void ' . $prefix . '_suppress_finalize(void *object) noexcept {' . PHP_EOL;
            foreach ($destructors as [, $destructorCpp]) {
                $code .= '    static_cast<' . $destructorCpp
                    . ' *>(object)->__typephp_suppress_destructor();' . PHP_EOL;
            }
            $code .= '}' . PHP_EOL;
        }
        $code .= $local . 'void ' . $prefix . '_destroy(void *object) noexcept {' . PHP_EOL;
        $code .= '    static_cast<' . $cpp . ' *>(object)->~' . $cpp . '();' . PHP_EOL;
        $code .= '}' . PHP_EOL;
        $code .= $inline . 'const php::NativeTypeDescriptor ' . $this->getNativeObjectDescriptorName($class) . ' = {' . PHP_EOL;
        $code .= '    "' . addslashes($class->getNamespacedName(false)) . '",' . PHP_EOL;
        $code .= '    sizeof(' . $cpp . '),' . PHP_EOL;
        $code .= '    alignof(' . $cpp . '),' . PHP_EOL;
        $code .= '    ' . $prefix . '_trace,' . PHP_EOL;
        $code .= '    ' . ($destructors !== [] ? $prefix . '_finalize' : 'nullptr') . ',' . PHP_EOL;
        $code .= '    ' . ($destructors !== [] ? $prefix . '_suppress_finalize' : 'nullptr') . ',' . PHP_EOL;
        $code .= '    ' . $prefix . '_destroy,' . PHP_EOL;
        $code .= '};' . PHP_EOL . PHP_EOL;
        return $code;
    }
}
