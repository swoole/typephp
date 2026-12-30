<?php
/**
 * This file is part of TypePHP.
 *
 * Resolves object and static method calls, including native and magic fallbacks.
 */

namespace TypePhp\Parser;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\NodeAbstract;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use TypePhp\Analysis\MethodDispatchAnalysis;
use TypePhp\Entity\FunctionDef;
use TypePhp\Exception\DynamicCall;
use TypePhp\Exception\PlaceHolder;
use TypePhp\Generator\Symbol;
use TypePhp\Resolver\Reflection;
use TypePhp\Transform\NativePropertyTypeLowering;
use TypePhp\Transform\PropertyHookLowering;
use TypePhp\Syntax\GenericLowering;
use TypePhp\Type;

trait MethodCallTrait
{
    // Bound code growth at each site. Larger families use the runtime cache.
    private const int MAX_GUARDED_RECEIVERS = 3;

    private function parseParentPropertyHookCall(Expr\StaticCall $expr): ?string
    {
        if (!$expr->class instanceof Expr\StaticPropertyFetch
            || !$expr->class->class instanceof Node\Name
            || strtolower($expr->class->class->toString()) !== 'parent'
            || !$expr->class->name instanceof Node\VarLikeIdentifier
            || !$expr->name instanceof Node\Identifier
        ) {
            return null;
        }

        $kind = strtolower($expr->name->toString());
        if ($kind !== 'get' && $kind !== 'set') {
            return null;
        }
        if ($expr->isFirstClassCallable()) {
            $this->fatalError($expr, 'Cannot create Closure for parent property hook call');
        }

        $property = $expr->class->name->toString();
        $activeHook = $this->methodDef?->node?->getAttribute(PropertyHookLowering::METHOD_ATTRIBUTE);
        if (!is_array($activeHook)) {
            $this->fatalError(
                $expr,
                "Must not use parent::\${$property}::{$kind}() outside a property hook",
            );
        }
        if (($activeHook['property'] ?? null) !== $property) {
            $this->fatalError(
                $expr,
                "Must not use parent::\${$property}::{$kind}() in a different property (\$"
                    . ($activeHook['property'] ?? '') . ')',
            );
        }
        if (($activeHook['kind'] ?? null) !== $kind) {
            $this->fatalError(
                $expr,
                "Must not use parent::\${$property}::{$kind}() in a different property hook ("
                    . ($activeHook['kind'] ?? '') . ')',
            );
        }
        if (!$this->classDef?->extends) {
            $this->fatalError($expr, 'Cannot use "parent" when current class scope has no parent');
        }

        $parentClass = $this->classDef->extends;
        $declaringClass = $parentClass;
        $parentProperty = null;
        while ($declaringClass !== '') {
            $parentDef = $this->getClassDef($declaringClass);
            if ($parentDef === null) {
                break;
            }
            if ($parentDef->hasProperty($property)) {
                $parentProperty = $parentDef->getProperty($property);
                break;
            }
            $declaringClass = $parentDef->extends;
        }
        if ($parentProperty === null) {
            $this->fatalError($expr, "Undefined property {$parentClass}::\${$property}");
        }
        if ($parentProperty->isPrivate()) {
            $this->fatalError($expr, "Cannot access private property {$declaringClass}::\${$property}");
        }

        $hookKind = $kind === 'get' ? 'ZEND_PROPERTY_HOOK_GET' : 'ZEND_PROPERTY_HOOK_SET';
        $function = 'typephp_get_parent_property_hook('
            . $this->getClassEntryPtr($parentClass) . ', '
            . $this->getLiteralString($property) . ', ' . $hookKind . ')';
        if ($expr->args === []) {
            return 'this_.call(' . $function . ')';
        }
        return 'this_.call(' . $function . ', ' . $this->parseCallArgs($expr->args) . ')';
    }

    protected function runtimeMethodRequiresDynamicScope(
        string $class,
        string $method,
        bool $magicMethod = false,
        bool $currentObject = false,
    ): bool {
        if ($method === '' || $magicMethod) {
            return true;
        }

        if ($class !== '') {
            $flags = $this->getMethodFlags($class, $method);
            if ($flags !== 0) {
                return !($flags & Modifiers::PUBLIC);
            }

            $modifiers = Reflection::getClassMethodModifiers($class, $method);
            if ($modifiers !== null) {
                return !($modifiers & \ReflectionMethod::IS_PUBLIC);
            }
        }

        // Late-bound receivers such as `new static()` do not have an exact
        // class in the local type map. A matching current-class method still
        // carries the lexical visibility rules of that class.
        if ($this->classDef !== null) {
            $flags = $this->getMethodFlags($this->getFullClassName(), $method);
            if ($flags !== 0) {
                return !($flags & Modifiers::PUBLIC);
            }
        }

        // An unresolved method on `$this` may be declared by a runtime
        // subclass.  The compiler itself exercises this when a method
        // inherited from CompilerBase calls a protected helper supplied by
        // Translator.  Calls on other receivers retain the public fast path.
        return $currentObject && $this->methodDef !== null;
    }

    protected function isOverrideMethod(string $fullMethodName): bool
    {
        $fullMethodNameLower = strtolower($fullMethodName);
        return isset($this->classMethodOverride[$fullMethodNameLower]) and $this->classMethodOverride[$fullMethodNameLower];
    }

    protected function isCurrentClassFinal(): bool
    {
        return $this->classDef && ($this->classDef->flags & Modifiers::FINAL) !== 0;
    }

    protected function isFinalClass(string $class): bool
    {
        return $this->hasClass($class) && ($this->getClass($class)->flags & Modifiers::FINAL) !== 0;
    }

    /**
     * A declared type (a property type or a method's return type) can describe
     * call arguments without proving the receiver's concrete runtime class.
     * Private methods are the one exception: a child may declare an unrelated
     * public method with the same name and a different signature, so an
     * inaccessible private declaration cannot be used as the runtime call's
     * signature contract.
     */
    protected function getDeclaredMethodSignatureClass(string $class, string $method): string
    {
        if ($class === '' || $method === '') {
            return '';
        }

        if ($this->hasInterface($class)) {
            return $this->findAotMethodFunctionDef($class, $method) !== null ? $class : '';
        }
        if (!$this->hasClass($class)) {
            return '';
        }

        $classDef = $this->getClass($class);
        while (true) {
            if ($classDef->hasMethod($method) || $classDef->hasAbstractMethod($method)) {
                $flags = $classDef->getMethodFlags($method);
                // Protected overrides must keep the parent's by-reference
                // contract even when they widen visibility to public. Private
                // methods are unrelated declarations and cannot describe a
                // runtime child method or __call() arguments.
                return ($flags & Modifiers::PRIVATE) && !$this->checkAccessible($classDef, $flags)
                    ? ''
                    : $class;
            }
            if (!$classDef->extends || !$this->hasClass($classDef->extends)) {
                break;
            }
            $classDef = $this->getClass($classDef->extends);
        }

        // A class may inherit its declaration from an implemented interface.
        return $this->findAotMethodFunctionDef($class, $method) !== null ? $class : '';
    }

    /**
     * A declared receiver class is exact enough for a native call only when its
     * resolved method is accessible from the current lexical scope. An
     * inaccessible method may instead dispatch to a subclass override or to
     * __call() at runtime.
     */
    protected function hasInaccessibleDeclaredMethod(string $class, string $method): bool
    {
        if ($class === '' || $method === '' || !$this->hasClass($class)) {
            return false;
        }

        $classDef = $this->getClass($class);
        while (true) {
            if ($classDef->hasMethod($method) || $classDef->hasAbstractMethod($method)) {
                return !$this->checkAccessible($classDef, $classDef->getMethodFlags($method));
            }
            if (!$classDef->extends || !$this->hasClass($classDef->extends)) {
                return false;
            }
            $classDef = $this->getClass($classDef->extends);
        }
    }

    protected function getMethodFlags(string $class, string $method): int
    {
        if (!$this->hasClass($class)) {
            return 0;
        }
        $classDef = $this->getClass($class);
        while (true) {
            $flags = $classDef->getMethodFlags($method);
            if ($flags !== 0) {
                return $flags;
            }
            if (!$classDef->extends || !$this->hasClass($classDef->extends)) {
                return 0;
            }
            $classDef = $this->getClass($classDef->extends);
        }
    }

    protected function guardAbstractMethod(string $class, string $method, Node $expr): void
    {
        $flags = $this->getMethodFlags($class, $method);
        if ($flags & Modifiers::ABSTRACT) {
            $this->fatalError($expr, "Cannot call abstract method `{$class}::{$method}()`");
        }
    }

    /**
     * Materialize a non-variable receiver as an object temporary carrying its
     * statically detected class, keeping PHP's evaluation order (receiver before
     * arguments). Dispatching directly is still up to findNativeMethod().
     */
    protected function materializeUserObjectReceiver(Node\Expr $expr, string $class): string
    {
        [$receiver, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr);
        $this->appendCapturedStmtLinesToContext($beforeStmts);
        $object = $this->addObjectTmpVar($class);
        $this->materializeStatementTemporary($object, $receiver, $afterStmts);
        return $object;
    }

    protected function findNativeMethod(
        CallLike $expr,
        string $object,
        string $method,
        bool $exactReceiver = false,
    ): string|false
    {
        if ($object === 'this_') {
            $class = $this->getFullClassName();
        } elseif (isset($this->context->exactObjects[$object])) {
            $class = $this->context->exactObjects[$object];
        } elseif (isset($this->context->objects[$object])) {
            $class = $this->context->objects[$object];
            // SSA-stable: use exact type from stableObjects (more specific than declared type)
            if (isset($this->context->stableObjects[$object])) {
                $class = $this->context->stableObjects[$object];
            }
        } else {
            // Signature-only declarations do not authorize native dispatch.
            // Nullsafe chains use them for normal hops that must still reject
            // a null receiver. Only explicit dispatch/refinement facts qualify.
            $class = $this->context->getRefinedObjectClass($object);
            if ($class === '') {
                return false;
            }
        }

        if ($this->hasInaccessibleDeclaredMethod($class, $method)) {
            // The receiver's declared class may resolve to a subclass override
            // or to __call() at runtime. A direct call cannot represent that,
            // and the inaccessible declaration must not raise a compile error.
            return false;
        }

        $analysis = $this->methodDispatchAnalysis ??= new MethodDispatchAnalysis($this->symbols);
        $declaration = $analysis->resolve($class, $method);
        if ($declaration === null) {
            // Preserve inherited internal-method and magic dispatch handling.
            $this->getNativeMethod($expr, $class, $method);
            if ($this->hasClass($class) and $this->getNativeMethod($expr, $class, '__call', false)) {
                throw new DynamicCall();
            }
            return false;
        }

        // Exact objects select their declaration even when descendants override
        // it. Other receivers need one implementation across their whole subtree.
        // Private methods retain lexical binding rather than child redeclarations.
        if ($exactReceiver || isset($this->context->exactObjects[$object]) || $this->isFinalClass($class)
            || ($declaration->flags & (Modifiers::FINAL | Modifiers::PRIVATE))) {
            $target = $declaration;
        } elseif ($this->isBuildModeLib()) {
            // Consumers can override methods outside the library's class graph.
            // Keep this mode-dependent decision out of the cached analysis.
            return false;
        } else {
            $target = $analysis->uniqueImplementation($class, $method);
        }
        if ($target === null || ($target->flags & Modifiers::ABSTRACT) || $target->functionDef === null) {
            return false;
        }
        $nativeFunc = $this->getNativeMethod($expr, $target->functionDef->declaringClass, $method);
        if ($nativeFunc !== false) {
            $this->checkFunction($nativeFunc);
            if ($this->hasFunction($nativeFunc)) {
                // The selected implementation may live in a descendant file
                // absent from the receiver's original declaration dependencies.
                $this->recordSymbolUse($this->file, $this->getNativeFunctionDependencySymbol($nativeFunc));
                return $nativeFunc;
            }
        }
        return false;
    }

    /**
     * Directly invoke a TypePHP-compiled __call() only when the receiver's
     * exact runtime class is statically proven. A declared class is not enough:
     * a subclass may provide the requested real method instead of invoking the
     * parent's __call().
     */
    protected function parseDirectNativeMagicCall(
        Expr\MethodCall $expr,
        string $object,
        string $class,
        string $method,
    ): ?string {
        if ($class === '' || !$this->hasClass($class)) {
            return null;
        }

        $exactClass = null;
        if ($object === 'this_' && $this->isCurrentClassFinal()) {
            $exactClass = $this->getFullClassName();
        } elseif (isset($this->context->exactObjects[$object])) {
            $exactClass = $this->context->exactObjects[$object];
        } elseif ($this->isFinalClass($class)) {
            $exactClass = $class;
        }

        if ($exactClass === null || strcasecmp(ltrim($exactClass, '\\'), ltrim($class, '\\')) !== 0) {
            return null;
        }

        // A DynamicCall is also used for real methods inherited from an
        // internal Zend class. Only attempt __call devirtualization when the
        // TypePHP class hierarchy actually provides a compiled __call method;
        // otherwise getNativeMethod() would continue into the internal parent
        // and incorrectly diagnose the absent magic method.
        $currentClass = $exactClass;
        while (true) {
            if (!$this->hasClass($currentClass)) {
                return null;
            }
            $currentDef = $this->getClass($currentClass);
            if ($currentDef->hasMethod('__call')) {
                break;
            }
            if ($currentDef->extends === '' || !$this->hasClass($currentDef->extends)) {
                return null;
            }
            $currentClass = $currentDef->extends;
        }

        // Start from the class that actually declares the compiled method.
        // This keeps getNativeMethod() out of an internal Zend parent: a real
        // inherited internal method also uses DynamicCall, but an internal
        // parent without __call must not be diagnosed while probing this
        // optimization.
        $nativeFunc = $this->getNativeMethod($expr, $currentClass, '__call', false);
        if ($nativeFunc === false || !$this->hasFunction($nativeFunc)) {
            return null;
        }
        $this->checkFunction($nativeFunc);

        if ($this->getVarType($object) !== Type::OBJECT) {
            $tmpObject = $this->genTmpVarName();
            $this->addBeforeStmtLine(Type::OBJECT . ' ' . $tmpObject . ' = ' . $object . ';');
            $object = $tmpObject;
        }

        // __call receives one PHP array containing positional and named
        // arguments. Reuse the dynamic call argument builder so evaluation
        // order, unpacking and named keys remain identical to the Zend path.
        $arguments = $this->parseCallArgs(
            $expr->args,
            separateNamedArgs: false,
            forceArrayArgs: true,
        );

        // The argument array is a compiler-owned temporary used only by this
        // direct call. Transfer its zval instead of incrementing/decrementing
        // the array refcount at the generated __call() boundary.
        return self::PREFIX . $nativeFunc . '('
            . $object . ', ' . $method . ', std::move(' . $arguments . '))';
    }

    /** Probe only after normal method resolution and argument validation. */
    private function guardedArrayMethod(Expr\MethodCall $call, string $class, FunctionDef $function, string $ordinary): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || !$call->var instanceof Expr\Variable
            || !$call->name instanceof Node\Identifier || $call->getAttribute('typephpAsync')
            || !$this->isPureCompositionValue($call->var, Type::OBJECT)
            || $this->context->getMaterializedExpression($call) !== null
            || !$this->hasClass($class) || $this->isNativeObjectClass($class)
            || $this->detectDeclaredClassOfExpr($call->var) !== $class
            || $function->stub || $function->returnTypeCheck || $function->generator || $function->hasMultiReturn()
            || !in_array(count($call->args), [1, 2], true) || count($call->args) !== count($function->argInfoList)) {
            return null;
        }
        $stmt = $this->singleMethodStatement($call, $class, $function);
        if (!$stmt) {
            return null;
        }
        $index = $function->argInfoList[0];
        if (!in_array($index->type, [Type::INT, Type::STR], true)
            || ($key = $this->referenceKey($call->args[0]->value, $index->type)) === null) {
            return null;
        }
        if (count($call->args) === 1 && $function->returnType === Type::INT && $stmt instanceof Node\Stmt\Return_
            && $stmt->expr instanceof Expr\BinaryOp\Coalesce && $stmt->expr->right instanceof Node\Scalar\Int_) {
            $field = $this->methodArrayField($stmt->expr->left, $index->phpName, $call->var);
            if (!$field) {
                return null;
            }
            $probe = $this->propertyDimensionProbe(new Expr\ArrayDimFetch($field, $call->args[0]->value));
            return $probe === null ? null : '[](TypePhpIntegerTerm term, auto fallback) -> php::Int { '
                . 'return term.valid ? term.value : fallback(); }(typephp_integer_dim(' . $probe . ', {'
                . $this->genIntegerLiteral($stmt->expr->right->value) . ', true}), [&]() { return ' . $ordinary . '; })';
        }
        if (count($call->args) !== 2 || $function->returnType !== Type::VOID
            || !$call->getAttribute(self::ATTR_STATEMENT_EXPRESSION) || !$stmt instanceof Node\Stmt\Expression
            || !$stmt->expr instanceof Expr\Assign || $function->argInfoList[1]->type !== Type::INT
            || !$this->isPureNativeIntegerExpression($call->args[1]->value)) {
            return null;
        }
        $op = $stmt->expr->expr;
        if (!($op instanceof Expr\BinaryOp\Plus || $op instanceof Expr\BinaryOp\Minus)
            || !$op->left instanceof Expr\BinaryOp\Coalesce || !$op->left->right instanceof Node\Scalar\Int_
            || !$op->right instanceof Expr\Variable || $op->right->name !== $function->argInfoList[1]->phpName) {
            return null;
        }
        $dest = $this->methodArrayField($stmt->expr->var, $index->phpName, $call->var);
        $source = $this->methodArrayField($op->left->left, $index->phpName, $call->var);
        if (!$dest instanceof Expr\PropertyFetch || !$source instanceof Expr\PropertyFetch
            || !$source->var instanceof Expr\Variable || $dest->name->name !== $source->name->name
            || ($site = $this->arrayPropertySite($dest)) === null) {
            return null;
        }
        return 'if (!typephp_try_update_property_index<' . $this->escapeBool($op instanceof Expr\BinaryOp\Minus)
            . '>(' . $site . ', ' . $key . ', ' . $this->genIntegerLiteral($op->left->right->value) . ', '
            . $this->parseExpr($call->args[1]->value) . ')) { ' . $ordinary . '; }';
    }

    private function singleMethodStatement(
        Expr\MethodCall|Expr\NullsafeMethodCall $call, string $class, FunctionDef $function,
    ): ?Node\Stmt {
        $owner = $this->getClass($class);
        $name = $call->name->toString();
        if ($owner->extends !== '' || $owner->usedTraits || $owner->trait || !$owner->hasMethod($name)
            || ($method = $owner->getMethod($name))->functionDef !== $function
            || !($node = $method->node) || !$node->isPublic() || $node->isStatic() || $node->byRef
            || $node->attrGroups || !$node->stmts || count($node->stmts) !== 1) {
            return null;
        }
        foreach ($call->args as $i => $arg) {
            $param = $function->argInfoList[$i];
            if (!$arg instanceof Node\Arg || $arg->byRef || $arg->unpack || $arg->name || $param->byRef
                || $param->variadic || $param->typeCheck || $node->params[$i]->attrGroups
                || $this->context->getMaterializedExpression($arg->value) !== null) {
                return null;
            }
        }
        return $node->stmts[0];
    }

    /** Substitute only the receiver of a plain $this field path indexed by the key parameter. */
    private function methodArrayField(Expr $read, string $key, Expr\Variable $receiver): ?Expr
    {
        if (!$read instanceof Expr\ArrayDimFetch || !$read->dim instanceof Expr\Variable || $read->dim->name !== $key
            || !($read->var instanceof Expr\PropertyFetch || $read->var instanceof Expr\NullsafePropertyFetch)
            || !$read->var->name instanceof Node\Identifier) {
            return null;
        }
        $base = $read->var->var;
        $link = $base instanceof Expr\PropertyFetch ? $base : null;
        $root = $link ? $link->var : $base;
        if (!$root instanceof Expr\Variable || $root->name !== 'this' || ($link && !$link->name instanceof Node\Identifier)) {
            return null;
        }
        $object = $link ? new Expr\PropertyFetch($receiver, $link->name) : $receiver;
        return $read->var instanceof Expr\NullsafePropertyFetch
            ? new Expr\NullsafePropertyFetch($object, $read->var->name)
            : new Expr\PropertyFetch($object, $read->var->name);
    }

    protected function parseNativeMethodCall(string $object, string $nativeFunc, array $args): string
    {
        if ($this->getVarType($object) != Type::OBJECT) {
            $tmpVar = $this->genTmpVarName();
            $this->addBeforeStmtLine(Type::OBJECT . ' ' . $tmpVar . ' = ' . $object . ';');
            $object = $tmpVar;
        }
        if (count($args) === 0) {
            return self::PREFIX . $nativeFunc . '(' . $object . ')';
        }
        return self::PREFIX . $nativeFunc . '(' . $object . ', ' . $this->parseNativeCallArgs($args, $nativeFunc) . ')';
    }

    protected function parseStdCall(Expr\StaticCall $expr): string
    {
        if ($expr->hasAttribute(GenericLowering::FACTORY)) {
            return $this->parseGenericFactory($expr);
        }
        $func = strtolower($this->parseIdentifier($expr->name));
        if ($func === 'buffer') {
            $this->fatalError($expr, 'std::buffer() was removed. Use std::readBuffer($str) or std::writeBuffer()');
        }
        if ($func === 'readbuffer' || $func === 'writebuffer') {
            if ($this->isWasiTarget() || $this->isNanoMode()) {
                $this->fatalError($expr, 'std::' . $expr->name->toString() . '() requires the Zend runtime');
            }
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::OBJECT);
            $writer = $func === 'writebuffer';
            if ($writer && !$expr->args) {
                return 'php::buffer::createWriter()';
            }
            $arg = $expr->args[0] ?? null;
            $parameter = $writer ? 'capacity' : 'str';
            if (count($expr->args) !== 1 || !$arg instanceof Node\Arg || $arg->unpack || $arg->byRef
                || ($arg->name !== null && $arg->name->name !== $parameter)) {
                $this->fatalError($expr, $writer
                    ? 'std::writeBuffer() accepts one optional integer argument named $capacity'
                    : 'std::readBuffer() expects one string argument named $str');
            }
            $source = $arg->value;
            if (!in_array($this->detectTypeOfExpr($source), [$writer ? Type::INT : Type::STR, Type::VAR, Type::REF], true)) {
                $this->fatalError($source, $writer
                    ? 'std::writeBuffer() expects an integer capacity'
                    : 'std::readBuffer() expects a string');
            }
            $factory = $writer ? 'createWriter' : 'createReader';
            return 'php::buffer::' . $factory . '(' . $this->parseExprAsValue($source) . ')';
        }
        if ($func === 'any') {
            return $this->parseAnyCompileTimeCall($expr);
        }
        if ($func === 'object') {
            return $this->parseObjectCompileTimeCall($expr);
        }
        if ($func === 'expected' || $func === 'unexpected') {
            if (count($expr->args) !== 1
                || !$expr->args[0] instanceof Node\Arg
                || $expr->args[0]->unpack
            ) {
                $this->fatalError($expr, "The std::{$func} function expects exactly one non-unpacked argument");
            }
            $condition = $this->parseExprAsValue($expr->args[0]->value);
            return 'static_cast<bool>(' . strtoupper($func) . '((' . $condition . ')))';
        }
        if ($func === 'ref') {
            $this->fatalError($expr, 'The std::ref function may only be used as a call argument reference wrapper');
        }
        $type = match ($func) {
            'int' => Type::INT,
            'float' => Type::FLOAT,
            'bool' => Type::BOOL,
            'bigint' => Type::BIGINT,
            'decimal' => Type::DECIMAL,
            'bigfloat' => Type::BIGFLOAT,
            default => '',
        };
        if ($type) {
            $expr->setAttribute('nativeType', $type);
            $valueExpr = $this->parseExpr($expr->args[0]->value);
            if (in_array($type, [Type::INT, Type::FLOAT, Type::BOOL])) {
                return $this->convertExprFromType($type, $valueExpr);
            }
            $argType = $this->detectTypeOfExpr($expr->args[0]->value);
            if ($argType === $type) {
                return $valueExpr;
            }
            if ($type === Type::BIGINT) {
                if ($argType === Type::FLOAT) {
                    $this->fatalError($expr, 'Cannot construct BigInt from float, use string or int instead');
                }
                                if ($argType === Type::INT) {
                    return 'php::toBigInt(' . $valueExpr . ')';
                }
                return 'php::BigInt::newInstance(' . $valueExpr . ')';
            }
            if ($type === Type::DECIMAL) {
                if ($argType === Type::FLOAT) {
                    $argNode = $expr->args[0]->value;
                    if ($argNode instanceof Node\Scalar\Float_) {
                        $rawValue = $argNode->getAttribute('rawValue');
                        $clean = $rawValue !== null ? $this->stripNumericUnderscores($rawValue) : (string)$argNode->value;
                                                return 'php::toDecimal(' . $this->getLiteralString($clean) . ')';
                    }
                    $this->fatalError($expr, 'Cannot construct Decimal from float variable, use string or int instead');
                }
                                if ($argType === Type::INT) {
                    return 'php::toDecimal(' . $valueExpr . ')';
                }
                return 'php::Decimal::newInstance(' . $valueExpr . ')';
            }
            if ($type === Type::BIGFLOAT) {
                                if ($argType === Type::INT) {
                    return 'php::toBigFloat(php::toInt(' . $valueExpr . '))';
                }
                if ($argType === Type::FLOAT) {
                    return 'php::toBigFloat(' . $valueExpr . ')';
                }
                return 'php::BigFloat::newInstance(' . $valueExpr . ')';
            }
            return $valueExpr;
        } else {
            $this->fatalError($expr, 'Unknown std method: ' . $func);
        }
    }


    /** Select the lexical implementation but forward the receiver for static:: inside it. */
    private function directParentCall(Expr\StaticCall $expr, string $parent, string $method): ?string
    {
        if ($this->debug || $expr->args || !$this->methodDef || ($this->methodDef->flags & Modifiers::STATIC)
            || $this->context->inClosure || $this->classDef->trait || !$this->hasClass($parent)) {
            return null;
        }
        $class = $this->getClass($parent);
        $definition = $class->methods[strtolower($method)] ?? null;
        $function = $definition?->functionDef;
        if (!$function || $function->stub || $definition->traitOrigin !== '' || $definition->node?->attrGroups
            || $function->argInfoList || $function->returnsByRef || $function->generator || $function->hasMultiReturn()
            || !in_array($function->returnType, [Type::INT, Type::BOOL, Type::FLOAT], true)) {
            return null;
        }
        $native = $this->getNativeMethodName($class, $definition);
        if (!$this->hasFunction($native)) {
            return null;
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $function->returnType);
        return self::PREFIX . $native . '(this_)';
    }

    /** Native classes have no Zend class entry, including for scoped calls. */
    private function parseNativeScopedCall(Expr\StaticCall $expr, string $class, bool $lexical): string
    {
        if (!$this->isIdExpr($expr->name)) {
            $this->fatalError($expr, 'Dynamic method names are not supported for Native classes');
        }
        if ($expr->isFirstClassCallable()) {
            $this->fatalError($expr, 'Native object methods cannot be converted to Zend closures');
        }
        $method = $this->parseIdentifier($expr->name);
        if (strtolower($method) === '__destruct') {
            $this->fatalError($expr, 'Explicit calls to native object destructors are not supported');
        }
        $native = $this->getNativeMethod($expr, $class, $method);
        if ($native === false) {
            $this->fatalError($expr, "Native class `{$class}` has no method `{$method}()`");
        }
        $function = $this->getFunction($native);
        $owner = $this->getClass($function->declaringClass);
        $static = $owner->getMethod($method)->flags & Modifiers::STATIC;
        if (!$static && (!$lexical || !$this->methodDef || ($this->methodDef->flags & Modifiers::STATIC))) {
            $this->fatalError($expr, "Non-static Native method `{$class}::{$method}()` cannot be called statically");
        }
        if ($this->shouldUseDynamicCallForNativeArgs($native, $expr->args)) {
            $this->fatalError($expr, 'Native methods cannot use argument unpacking that requires dynamic dispatch');
        }
        $expr->setAttribute('nativeCall', $native);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $this->getNativeCallResultStorageType($function));
        $args = $this->parseNativeCallArgs($expr->args, $native, materializeTrailingDefaults: true);
        $call = ($static ? '' : 'this_.') . $this->getNativeObjectCppName($owner) . '::'
            . $this->getNativeObjectMethodCppName($method) . '('
            . $this->nativeResultArguments($expr, $function, $args) . ')';
        return $this->checkNativeStubResult($function, $this->externalNativeCall($owner, $call, $method));
    }

    protected function parseParentMethodCall(Expr\StaticCall $expr): string
    {
        if (!$this->classDef->extends) {
            $this->fatalError($expr, 'Cannot call parent method because class `' . $this->classDef->name . '` does not extend any class');
        }
        $parentClass = $this->classDef->extends;
        if ($this->classDef->nativeObject) {
            return $this->parseNativeScopedCall($expr, $parentClass, true);
        }
        $staticCall = false;
        if ($this->isIdExpr($expr->name)) {
            $method = $this->parseIdentifier($expr->name);
            $this->guardAbstractMethod($parentClass, $method, $expr);
            // A private parent method is not reachable via parent:: — PHP throws
            // "Call to private method" at runtime, so report it at compile time.
            if ($this->getMethodFlags($parentClass, $method) & Modifiers::PRIVATE) {
                $this->fatalError($expr, "Cannot access private method `{$parentClass}::{$method}()` via parent::");
            }
            $staticCall = (bool) ($this->getMethodFlags($parentClass, $method) & Modifiers::STATIC);
            if (!$staticCall && ($direct = $this->directParentCall($expr, $parentClass, $method)) !== null) {
                return $direct;
            }
            $methodPtr = $this->getMethodPtr($parentClass, $method);
        } else {
            $method = '';
            // parent:: is bound to the lexical parent class, not the runtime
            // object's parent. Resolve the method there; the receiver below is
            // selected from the current static/instance context.
            $methodPtr = 'php::getMethod(' . $this->getClassEntryPtr($parentClass) . ', '
                . $this->methodNameToStr($expr->name) . ')';
            // A dynamic parent call made from a static method cannot have an
            // object receiver. Zend validates the resolved method at runtime.
            $staticCall = (bool) ($this->methodDef->flags & Modifiers::STATIC);
        }
        if ($staticCall) {
            $callable = $this->getCalledCeExpr() . ', ' . $methodPtr;
            if (empty($expr->args)) {
                return 'php::call(' . $callable . ')';
            }
            return $this->genRuntimeFunctionCall($callable, $expr->args, $method, $parentClass);
        }
        if (empty($expr->args)) {
            return 'this_.call(' . $methodPtr . ')';
        }
        // Pass the method name and parent class so the method signature can be resolved when detecting by-reference arguments
        return 'this_.call(' . $methodPtr . ', ' . $this->parseCallArgs($expr->args, $method, $parentClass) . ')';
    }


    protected function genToObjectCall(Expr\MethodCall $expr, string $receiver): string
    {
        if (empty($expr->args)) {
            return 'php::toObject(' . $receiver . ')';
        }
        $className = $this->resolveClassNameArg($expr->args[0]->value);
        return 'php::toObject(' . $receiver . ', ' . $this->getClassEntryPtr($className) . ')';
    }

    protected function genToRefCall(Expr\MethodCall $expr): string
    {
        if (!empty($expr->args)) {
            $this->fatalError($expr, 'The toRef method does not accept parameters');
        }
        return $this->parseChainedExpr($expr->var, self::OP_REFVAL);
    }

    private function canBindConstantMethod(Expr\MethodCall $call, string $class, string $name): bool
    {
        $method = $this->getClass($class)->getMethod($name);
        $function = $method->functionDef;
        if (($method->flags & (Modifiers::STATIC | Modifiers::PROTECTED | Modifiers::PRIVATE))
            || !$function || $function->returnsByRef || $function->stub || !$function->returnTypeUndeclared
            || count($function->argInfoList) !== count($call->args)) {
            return false;
        }
        foreach ($function->argInfoList as $i => $parameter) {
            $arg = $call->args[$i];
            if (!$parameter->undeclared || $parameter->byRef || $parameter->variadic
                || !$arg instanceof Node\Arg || $arg->name || $arg->byRef || $arg->unpack) {
                return false;
            }
        }
        return true;
    }

    /** @return array{string, string, list<Node\Arg>, ?string}|null Native name, result, arguments and capture type. */
    private function directBufferMethod(Expr\MethodCall $expr): ?array
    {
        if (!$expr->name instanceof Node\Identifier || $this->isWasiTarget() || $this->isNanoMode()) {
            return null;
        }
        $method = strtolower($expr->name->name);
        $takesLength = $method === 'slice' || $method === 'truncate';
        $count = count($expr->args);
        $signature = match ($method) {
            'length', 'tell' => [$method, Type::INT, [], ''],
            'tostring', '__tostring' => ['toString', Type::STR, [], ''],
            'rewind' => [$method, Type::VOID, [], ''],
            'seek' => [$method, Type::VOID, $count === 1 ? [Type::INT] : [Type::INT, Type::INT], ''],
            'remaining' => [$method, Type::INT, [], 'std\\readbuffer'],
            'eof' => [$method, Type::BOOL, [], 'std\\readbuffer'],
            'readbyte' => ['readByte', Type::INT, [], 'std\\readbuffer'],
            'readbytes' => ['readBytes', Type::STR, $count ? [Type::INT] : [], 'std\\readbuffer'],
            'slice' => ['slice', Type::OBJECT, [Type::INT], 'std\\readbuffer'],
            'readint' => ['readInt', Type::INT, ['Bin'], 'std\\readbuffer'],
            'readbigint' => ['readBigInt', Type::BIGINT, ['Bin'], 'std\\readbuffer'],
            'readfloat' => ['readFloat', Type::FLOAT, ['Bin'], 'std\\readbuffer'],
            'capacity' => [$method, Type::INT, [], 'std\\writebuffer'],
            'clear' => [$method, Type::VOID, [], 'std\\writebuffer'],
            'truncate' => [$method, Type::VOID, [Type::INT], 'std\\writebuffer'],
            'reserve' => [$method, Type::VOID, [Type::INT], 'std\\writebuffer'],
            'fill' => [$method, Type::VOID, [Type::INT, Type::INT], 'std\\writebuffer'],
            'writebyte' => ['writeByte', Type::VOID, [Type::INT], 'std\\writebuffer'],
            'writebytes' => ['writeBytes', Type::VOID, [Type::STR], 'std\\writebuffer'],
            'writeint' => ['writeInt', Type::VOID, [Type::INT, 'Bin'], 'std\\writebuffer'],
            'writebigint' => ['writeBigInt', Type::VOID, [Type::BIGINT, 'Bin'], 'std\\writebuffer'],
            'writefloat' => ['writeFloat', Type::VOID, [Type::FLOAT, 'Bin'], 'std\\writebuffer'],
            default => null,
        };
        if ($signature === null) {
            return null;
        }
        [$name, $result, $types, $owner] = $signature;
        // Bin is the final parameter in the source signature only. Erase it before lowering runtime arguments.
        $number = end($types) === 'Bin';
        if (!$number && !$takesLength && (!$expr->var instanceof Expr\Variable || !is_string($expr->var->name))) {
            return null;
        }
        $class = strtolower($this->detectClassOfExpr($expr->var));
        if ($class !== 'std\\readbuffer' && $class !== 'std\\writebuffer') {
            return null;
        }
        if ($owner !== '' && $class !== $owner) {
            $receiver = $class === 'std\\readbuffer' ? 'Std\\ReadBuffer' : 'Std\\WriteBuffer';
            $this->fatalError($expr, "Undefined method {$receiver}::{$name}()");
        }
        $args = $expr->args;
        if ($number) {
            if ($count !== count($types) || $expr->isFirstClassCallable()) {
                $this->fatalError($expr, "{$name}() requires a literal Bin enum case");
            }
            array_pop($types);
            if ($count === 2 && $args[0] instanceof Node\Arg && $args[1] instanceof Node\Arg
                && $args[0]->name?->name === 'format' && $args[1]->name?->name === 'value') {
                $args = [$args[1], $args[0]];
            }
            $arg = array_pop($args);
            if (!$arg instanceof Node\Arg || $arg->byRef || $arg->unpack
                || ($arg->name && $arg->name->name !== 'format')
                || !$arg->value instanceof Expr\ClassConstFetch
                || !$arg->value->name instanceof Node\Identifier || !$this->isBinFormatName($arg->value->class)) {
                $this->fatalError($expr, "{$name}() requires a literal Bin enum case");
            }
            $format = $arg->value->name;
            $name = $this->bufferCodec($format, $name);
        } elseif ($count !== count($types) || $expr->isFirstClassCallable()) {
            return null;
        }
        $capture = null;
        $parameter = $takesLength ? 'length' : ($number ? 'value' : null);
        foreach ($types as $i => $type) {
            $arg = $args[$i];
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef
                || ($arg->name && $arg->name->name !== $parameter)) {
                if ($number) {
                    $this->fatalError($expr, 'Expected a single value before the Bin enum case');
                }
                return null;
            }
            $value = $arg->value;
            // Fuse only direct calls on typed variables with a side-effect-free length.
            if ($method === 'writebytes' && $value instanceof Expr\MethodCall
                && $value->name instanceof Node\Identifier && strcasecmp($value->name->name, 'readBytes') === 0
                && $this->context->getMaterializedExpression($value) === null
                && ($read = $this->directBufferMethod($value)) !== null) {
                return ['transfer', Type::VOID, [new Node\Arg($value->var), ...$read[2]], null];
            }
            if (($value instanceof Expr\UnaryMinus || $value instanceof Expr\UnaryPlus)
                && ($value->expr instanceof Node\Scalar\Int_ || $value->expr instanceof Node\Scalar\Float_)) {
                $value = $value->expr;
            }
            if (($value instanceof Expr\Variable || $value instanceof Node\Scalar\Int_
                || $value instanceof Node\Scalar\Float_ || $value instanceof Node\Scalar\String_)
                && ($this->isPureCompositionValue($value, $type)
                    || ($type === Type::FLOAT && $this->isPureCompositionValue($value, Type::INT)))) {
                continue;
            }
            if (!$number && !$takesLength) {
                return null;
            }
            // An expression may rebind the receiver. Capture it before evaluating the value.
            $capture = $this->detectTypeOfExpr($arg->value);
            if ($capture !== $type && !($type === Type::FLOAT && $capture === Type::INT)) {
                if ($takesLength) {
                    return null;
                }
                if ($type === Type::BIGINT) {
                    $this->fatalError($arg->value, 'writeBigInt() expects a BigInt value');
                }
                $this->fatalError($arg->value, 'Expected a statically typed numeric value for ' . $method . '()');
            }
        }
        return [$name, $result, $args, $capture];
    }

    private function isBinFormatName(Node $class): bool
    {
        return $class instanceof Node\Name
            && strcasecmp(($class->getAttribute('resolvedName') ?? $class)->toString(), 'Bin') === 0;
    }

    private function bufferCodec(Node\Identifier $format, string $method): string
    {
        $case = $format->name;
        $floating = str_ends_with($method, 'Float');
        $big = str_ends_with($method, 'BigInt');
        $direction = str_starts_with($method, 'read') ? 'read' : 'write';
        if (!$big && in_array($case, ['VarInt', 'UVarInt', 'VLQ'], true)) {
            if ($floating) {
                $this->fatalError($format, "Incompatible Bin::{$case} for float");
            }
            return $direction . $case;
        }
        $order = match (substr($case, -2)) {
            'BE' => 'Big',
            'LE' => 'Little',
            default => 'Native',
        };
        $base = $order === 'Native' ? $case : substr($case, 0, -2);
        if ($big) {
            $layout = match ($base) {
                'UInt64' => '8, false',
                'Int128' => '16, true',
                'UInt128' => '16, false',
                default => null,
            };
            if ($layout === null) {
                $this->fatalError($format, "Incompatible Bin::{$case} for {$method}(), expected UInt64, Int128 or UInt128");
            }
            return $method . '<' . $layout . ', php::binary::Order::' . $order . '>';
        }
        if ($base === 'Int128' || $base === 'UInt128') {
            $this->fatalError($format, "Bin::{$case} requires {$direction}BigInt()");
        }
        if (preg_match('/^BCD(8|16|24|32|40|48|56|64)$/D', $base, $parts)) {
            if ($parts[1] === '8' && $order !== 'Native') {
                $this->fatalError($format, "Unknown Bin::{$case}");
            }
            if ($floating) {
                $this->fatalError($format, "Incompatible Bin::{$case} for float");
            }
            return $direction . 'BCD<' . intdiv((int) $parts[1], 8) . ', php::binary::Order::' . $order . '>';
        }
        $cpp = match ($base) {
            'Float16', 'BFloat16' => 'php::binary::' . $base,
            'Float32' => 'float',
            'Float64' => 'double',
            default => null,
        };
        $width = '';
        if ($cpp !== null) {
            if (!$floating) {
                $this->fatalError($format, "Incompatible Bin::{$case} for int");
            }
        } else {
            if (!preg_match('/^(U?Int)(8|16|24|32|48|64)$/D', $base, $parts)
                || ($parts[2] === '8' && $order !== 'Native')) {
                $this->fatalError($format, "Unknown Bin::{$case}");
            }
            if ($floating) {
                $this->fatalError($format, "Incompatible Bin::{$case} for float");
            }
            // Narrow fields use the next wider C++ integer with an explicit wire width.
            [$bits, $width] = match ($parts[2]) {
                '24' => ['32', ', 3'],
                '48' => ['64', ', 6'],
                default => [$parts[2], ''],
            };
            $cpp = strtolower($parts[1]) . $bits . '_t';
        }
        return $method . '<' . $cpp . ', php::binary::Order::' . $order . $width . '>';
    }

    protected function parseMethodCall(Expr\MethodCall $expr): string
    {
        $first = $expr->args[0] ?? null;
        if ($first instanceof Node\Arg && $first->value->hasAttribute(NativePropertyTypeLowering::INLINE_WIDTHS)
            && !isset($this->stdMethodReceiver($expr)['decl'])) {
            $this->fatalError($first, 'Fixed-width callbacks require a C++ Std container algorithm');
        }
        if ($expr->hasAttribute(GenericLowering::CLOSURE_CONVERSION)) {
            return $this->parseClosureConversion($expr);
        }
        if ($expr->hasAttribute(GenericLowering::BOX_CONVERSION)) {
            $info = $this->parseStdContract($expr->getAttribute(GenericLowering::BOX_CONVERSION));
            $box = $this->parseStdBoxConversion($expr, $info);
            $info = $this->addStdTypeId($info);
            return "php::checkedStdContainerBox<{$info['decl']}>($box, {$info['typeId']})";
        }
        if ($this->isInstanceofKeywordCall($expr)) {
            if ($this->containsNullsafeChain($expr->var)) {
                return $this->parseNullsafeExpr($expr);
            }
            $code = $this->parseInstanceof($this->createInstanceofKeywordExpression($expr));
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
            return $code;
        }
        $this->validateImmutableCall($expr);
        if ($this->containsNullsafeChain($expr->var)) {
            return $this->parseNullsafeExpr($expr);
        }
        if (($bufferMethod = $this->directBufferMethod($expr)) !== null) {
            [$name, $result, $args, $capture] = $bufferMethod;
            $receiver = $this->parseIdentifier($expr->var);
            if ($capture !== null) {
                $snapshot = $this->addTmpVar(Type::VAR);
                $this->materializeStatementTemporary($snapshot, 'php::copyValue(' . $receiver . ')');
                // BigInt expressions produce boxed PHP values, including nested buffer reads.
                $bufferArgs = [$snapshot, $this->binaryArgument($args[0], $capture === Type::BIGINT ? Type::VAR : $capture)];
            } else {
                $bufferArgs = [$receiver];
                foreach ($args as $arg) {
                    $bufferArgs[] = $this->parseExprAsValue($arg->value);
                }
            }
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, $result);
            return 'php::buffer::' . $name . '(' . implode(', ', $bufferArgs) . ')';
        }
        if ($this->nativeEnumDeclarations && $this->isNativeEnum($enum = $this->detectClassOfExpr($expr->var))) {
            return $this->parseNativeEnumCall($expr, $enum);
        }
        if (($container = $this->stdMethodReceiver($expr)) !== null) {
            return $this->parseStdMethod($expr, $container);
        }
        if ($expr->name instanceof Node\Identifier && strcasecmp($expr->name->name, 'clear') === 0
            && $this->isFixedContainerBinding($expr->var)) {
            return $this->parseContainerClear($expr);
        }
        if ($expr->name instanceof Node\Identifier && strcasecmp($expr->name->name, 'reserve') === 0
            && ($this->isFixedContainerBinding($expr->var) || $this->boxedContract($expr->var) !== null)) {
            return $this->parseContainerReserve($expr);
        }
        $normalized = $this->parseNormalizedBuiltinSyntax($expr);
        if ($normalized !== false) {
            return $normalized;
        }
        if ($expr->hasAttribute(GenericLowering::ARRAY_CONVERSION)) {
            return $this->parseTypedArrayConversionCall($expr);
        }

        $class = '';
        $materializedNativeReceiver = false;
        $materializedTypedPropertyReceiver = false;
        $materializedUserReceiver = false;
        $typedPropertyReceiver = false;
        $typedPropertyFinalClass = '';
        // C++17 sequences a member-call receiver before its arguments, but
        // lowering an argument may hoist captured prelude statements ahead of the
        // whole call. Materialize an effectful receiver before parsing args.
        $receiverClass = !$this->isVarExpr($expr->var) ? $this->detectClassOfExpr($expr->var) : '';
        if ($this->isNativeObjectClass($receiverClass)) {
            $object = $this->materializeNativeObjectReceiver($expr->var, $receiverClass);
            $class = $receiverClass;
            $materializedNativeReceiver = true;
        } elseif (($expr->var instanceof Expr\PropertyFetch || $expr->var instanceof Expr\StaticPropertyFetch)
            && $this->isIdExpr($expr->var->name)) {
            // A declared object property supplies a method signature, but only
            // a non-nullable final class proves the concrete receiver needed
            // for a direct native call. Materialize either kind of property
            // once before arguments (including hook getters).
            $resolvedStaticProperty = false;
            if ($expr->var instanceof Expr\PropertyFetch) {
                $this->getPropertyIdentifier($expr->var, $expr->var->var, $expr->var->name);
            } else {
                $resolution = $this->resolveNativeStaticPropertyFetch($expr->var);
                $resolvedStaticProperty = $resolution !== null && $resolution->class !== null;
            }
            $property = $this->getNativePropertyDef($expr->var);
            if ($property !== null
                && ($property->type === Type::OBJECT
                    || ($property->nullable && $property->type === Type::VAR))
                && $property->class !== ''
                && ($this->hasClass($property->class) || $this->hasInterface($property->class))
                && !$this->isNativeObjectClass($property->class)
                && ($expr->var instanceof Expr\PropertyFetch || $resolvedStaticProperty)
            ) {
                $object = $this->parseOrderedOperand($expr->var, false, true);
                $class = $property->class;
                $typedPropertyReceiver = true;
                if (!$property->nullable && $this->isFinalClass($property->class)) {
                    $typedPropertyFinalClass = $property->class;
                }
            } else {
                $object = empty($expr->args)
                    ? $this->parseIdentifier($expr->var)
                    : $this->parseOrderedOperand($expr->var, false);
                if (empty($expr->args)) {
                    $object = '(' . $object . ')';
                }
            }
        } elseif ($receiverClass !== ''
            && $this->isNamedMethod($expr->name)
            && ($this->hasClass($receiverClass) || $this->hasInterface($receiverClass))
        ) {
            // parseOrderedOperand() types call results as php::Var, dropping the
            // receiver class this expression still proves. Keep it in an object
            // temporary; devirtualization below decides if a direct call is safe.
            // Interface types also stay available for guarded dispatch below.
            $object = $this->materializeUserObjectReceiver($expr->var, $receiverClass);
            $class = $receiverClass;
            $materializedUserReceiver = true;
        } elseif ($receiverClass === '' && $expr->args && $expr->name instanceof Node\Identifier
            && !$expr->isFirstClassCallable() && !isset(self::KEYWORD_METHOD_MAP[strtolower($expr->name->name)])
            && $expr->var instanceof Expr\ArrayDimFetch && ($slot = $this->propertyDimensionProbe($expr->var)) !== null) {
            $object = $this->addTmpVar(Type::VAR);
            $this->addBeforeStmtLine('typephp_read_object_link(' . $object . ', ' . $slot
                . ', [&]() { return ' . $this->parseIdentifier($expr->var) . '; });');
            $this->scheduleTemporaryCleanup($object);
        } elseif ($this->canOptimizeRowBuiltins() && $receiverClass === '' && $expr->args
            && $expr->name instanceof Node\Identifier && !$expr->isFirstClassCallable()
            && !isset(self::KEYWORD_METHOD_MAP[strtolower($expr->name->name)])
            && $expr->var instanceof Expr\ArrayDimFetch && $expr->var->var instanceof Expr\Variable
            && $this->isPureCompositionValue($expr->var->var, Type::ARRAY)
            && $this->canSnapshotField($expr->var, allowArray: true)
            && ($read = $this->mixedDimensionReadArguments($expr->var, allowArray: true)) !== null) {
            // Pin the receiver before evaluating any argument. Even a reference
            // in the bucket can be rebound by an argument or by the callee.
            $object = $this->addTmpVar(Type::VAR);
            $this->addBeforeStmtLine('typephp_snapshot_field(' . $object . ', ' . $read . ');');
            $this->addAfterStmtLine('typephp_release_field(' . $object . ');');
        } else {
            $object = empty($expr->args)
                ? $this->parseIdentifier($expr->var)
                : $this->parseOrderedOperand($expr->var, false);
            // Preserve the receiver expression boundary for no-argument
            // calls. Without these parentheses, C++ member access binds more
            // tightly than assignment, so `($b = $a)->method()` was emitted
            // as `b = a.call(...)` instead of `(b = a).call(...)`.
            if (empty($expr->args) && !$this->isVarExpr($expr->var)) {
                $object = '(' . $object . ')';
            }
        }
        if ($this->isVarExpr($expr->var)) {
            if (!$this->hasVar($object)) {
                $this->errorUndefinedVariable($expr->var);
            }
            if ($this->isNativeObjectVar($object)) {
                $class = $this->getNativeObjectVarClass($object);
            } elseif ($this->isTypedObject($object)) {
                $class = $this->getObjectType($object);
            } elseif ($object === 'this_') {
                // $this is statically typed as the current class inside a constructor/method, so abstract methods and other by-reference parameter signatures can be resolved
                $class = $this->classDef !== null ? $this->classDef->getNamespacedName(false) : $this->class;
            } else {
                // Variables of interface or abstract-class type have no concrete object type, but by-reference parameters can still be resolved from the declared signature.
                $class = $this->getDeclaredObjectType($object);
            }
        }

        if ($this->isNamedMethod($expr->name)
            && in_array(strtolower($expr->name->toString()), ['call', 'bind', 'bindto'], true)
            && strtolower(ltrim($class, '\\')) === 'closure') {
            $closureMethod = $expr->name->toString();
            $this->fatalError(
                $expr,
                'Closure::' . $closureMethod . '() is not supported'
            );
        }

        if ($class !== '' && $this->isNativeObjectClass($class)) {
            if ($expr->isFirstClassCallable()) {
                $this->fatalError($expr, 'Native object methods cannot be converted to Zend closures');
            }
            if (!$this->isNamedMethod($expr->name)) {
                $this->fatalError($expr, 'Dynamic native object method calls are not supported');
            }
            $nativeMethodName = strtolower($expr->name->toString());
            if ($nativeMethodName === 'jsonencode' && $this->hasImplicitNativeJsonEncode($class)) {
                return $this->parseNativeJsonEncode($expr, $class, $object);
            }
            if ($nativeMethodName === '__construct') {
                $this->fatalError($expr, 'Explicit calls to native object constructors are not supported');
            }
            if ($nativeMethodName === '__destruct') {
                $this->fatalError($expr, 'Explicit calls to native object destructors are not supported');
            }
            $nativeKeyword = $expr->name->toString();
            if ($nativeKeyword === 'toRef') {
                $this->assertNativeObjectReferenceForbidden($expr->var, $expr);
            }
            if (isset(self::KEYWORD_METHOD_MAP[$nativeKeyword])) {
                if (!isset(self::KEYWORD_METHOD_WITH_ARGUMENTS[$nativeKeyword]) && $expr->args !== []) {
                    $this->fatalError($expr, "The {$nativeKeyword} method does not accept parameters");
                }
                $resolvedKeyword = $this->resolveNativeObjectKeywordMethod($expr, $class, $nativeKeyword);
                if ($resolvedKeyword !== $nativeKeyword) {
                    $expr->name = new Node\Identifier($resolvedKeyword, $expr->name->getAttributes());
                }
                $expr->setAttribute('nativeKeywordCall', true);
            }
        }

        // A typed Object slot may hold null, and its declared class is not
        // proof of the runtime subclass. Reuse the property receiver's safe
        // signature/visibility fallback for these handles as well.
        $typedObjectReceiver = $this->isVarExpr($expr->var)
            && $object !== 'this_'
            && $this->isTypedObject($object)
            && !$this->isNativeObjectClass($class);
        $typedPropertyReceiver = $typedPropertyReceiver || $typedObjectReceiver;

        // A constant name alone never proves the receiver. Only use a real
        // public declaration on an exact object, after keyword resolution.
        if ($typedObjectReceiver && isset($this->context->exactObjects[$object])
            && $expr->name instanceof Expr\Variable && !$expr->isFirstClassCallable()
            && ($name = $this->knownCallName($expr->name)) !== null
            && !isset(self::KEYWORD_METHOD_MAP[$name]) && !str_starts_with($name, '__')
            && $this->hasClass($class) && $this->getClass($class)->hasMethod($name)
            && $this->canBindConstantMethod($expr, $class, $name)) {
            $expr = clone $expr;
            $expr->name = new Node\Identifier($name, $expr->name->getAttributes());
        }
        $magicMethod = false;
        $method = $this->methodNameToStr($expr->name, literal: true);
        // Keep the statically named method available to every later branch.
        // Re-checking isNamedMethod() does not prove the earlier assignment to
        // static analyzers and previously left the object path uninitialized.
        $methodName = $this->isNamedMethod($expr->name) ? $expr->name->toString() : '';
        $typedPropertyLexicalPrivateClass = '';
        if ($typedPropertyReceiver
            && $methodName !== ''
            && $this->classDef !== null
            && $this->methodDef !== null
        ) {
            $scopeClass = $this->classDef->getNamespacedName(false);
            // Private methods are lexically scoped. Check only this class's
            // own declaration: an inherited private method has a different
            // lexical scope and must not affect this call.
            if ($this->classDef->hasMethod($methodName)
                && ($this->classDef->getMethodFlags($methodName) & Modifiers::PRIVATE)
                && $this->isSameOrSubclassOf($class, $scopeClass)
            ) {
                $typedPropertyLexicalPrivateClass = $scopeClass;
            }
        }
        // The declared class of a receiver only bounds the runtime class, so an
        // inaccessible method declaration must not decide the argument
        // contract: the runtime object may be a subclass with a public override
        // or may dispatch to __call().
        $declaredSignatureClass = $this->getDeclaredMethodSignatureClass($class, $methodName);
        $typedPropertyHasInaccessibleMethod = $typedPropertyReceiver
            && $typedPropertyLexicalPrivateClass === ''
            && $this->hasInaccessibleDeclaredMethod($class, $methodName);
        $typedPropertySignatureClass = $typedPropertyReceiver
            ? ($typedPropertyLexicalPrivateClass !== ''
                ? $typedPropertyLexicalPrivateClass
                : $declaredSignatureClass)
            : $class;
        if ($typedPropertyFinalClass !== ''
            && $typedPropertyLexicalPrivateClass === ''
            && !$typedPropertyHasInaccessibleMethod
        ) {
            $this->addObject($object, $typedPropertyFinalClass);
            $materializedTypedPropertyReceiver = true;
        }

        $pythonFacadeCall = $this->parsePythonNativeFacadeMethodCall($expr, $object);
        if ($pythonFacadeCall !== null) {
            return $pythonFacadeCall;
        }

        // Keyword methods are dispatched before all receiver-specific logic.
        if ($this->isNamedMethod($expr->name)) {
            $receiverType = $this->isVarExpr($expr->var) ? $this->getVarType($object) : $this->detectTypeOfExpr($expr->var);
            if ($receiverType === Type::VOID) {
                $receiverType = Type::VAR;
            }
            $keywordType = $this->findKeywordMethod($methodName);
            if ($keywordType !== null
                && isset(self::KEYWORD_METHOD_MAP[$methodName])
                && !$expr->getAttribute('nativeKeywordCall', false)
            ) {
                if ($this->isVarExpr($expr->var)) {
                    $this->assertStdContainerDoesNotEscapeNativeObjects($expr, $object);
                }
                if (!isset(self::KEYWORD_METHOD_WITH_ARGUMENTS[$methodName]) && $expr->args !== []) {
                    $this->fatalError($expr, "The {$methodName} method does not accept parameters");
                }
                if ($methodName === 'toObject') {
                    return $this->genToObjectCall($expr, $object);
                }
                if ($methodName === 'toRef') {
                    return $this->genToRefCall($expr);
                }
                $receiverClass = $class;
                if ($receiverClass === '' && !$this->isVarExpr($expr->var)) {
                    $receiverClass = $this->detectClassOfExpr($expr->var);
                }
                // A class-declared keyword method (same signature as the
                // keyword, enforced at declaration) takes precedence and is
                // called as an ordinary method. Dynamic (mixed/object) receivers
                // look the method up at runtime for objects only; every other
                // value keeps the direct default conversion.
                $useDeclaredMethod = isset(self::KEYWORD_METHOD_CUSTOMIZABLE[$methodName])
                    && $receiverClass !== ''
                    && $this->compiledTypeDeclaresMethod($receiverClass, $methodName);
                if (!$useDeclaredMethod) {
                    $dynamicFn = [
                        'toInt' => 'typephp_keyword_to_int',
                        'toFloat' => 'typephp_keyword_to_float',
                        'toString' => 'typephp_keyword_to_string',
                        'toBool' => 'typephp_keyword_to_bool',
                    ][$methodName] ?? null;
                    if ($dynamicFn !== null && in_array($receiverType, [Type::VAR, Type::OBJECT], true)) {
                        return $dynamicFn . '(' . $object . ')';
                    }
                    return $this->genToConvertCall($object, $methodName, $receiverType);
                }
            }
            // MethodsFor('*') extensions apply to every receiver type.
            $kwExt = $this->findKeywordExtensionMethod($methodName);
            if ($kwExt) {
                return $this->parseUniversalMethodCall($expr, $object, $methodName, $kwExt, $this->isVarExpr($expr->var));
            }
            // A provider targeting Type::Any only applies when
            // the receiver's static type is actually mixed/any.
            if ($receiverType === Type::VAR) {
                $anyExtension = $this->findExtensionMethod(Type::VAR, $methodName);
                if ($anyExtension) {
                    return $this->parseUniversalMethodCall($expr, $object, $methodName, $anyExtension, $this->isVarExpr($expr->var));
                }
            }
        }

        // A statically named Python member can bypass PyObject::__call and
        // zend_call_function(). Variable method names remain fully dynamic and
        // intentionally continue through ZendVM.
        if ($this->isNamedMethod($expr->name)
            && $this->isPythonDynamicMethodCall($expr->var, $expr->name->toString())
        ) {
            $name = $this->getLiteralString($expr->name->toString());
            if ($expr->args === []) {
                return 'php::python::callMember(' . $object . ', ' . $name . ')';
            }
            return 'php::python::callMember(' . $object . ', ' . $name . ', '
                . $this->parseCallArgs($expr->args) . ')';
        }

        // Method calls that can be lowered to a native call
        if (($this->isVarExpr($expr->var) || $materializedNativeReceiver || $materializedTypedPropertyReceiver || $materializedUserReceiver)
            && !$typedPropertyHasInaccessibleMethod
            && $typedPropertyLexicalPrivateClass === ''
            && $this->isNamedMethod($expr->name)) {
            $type = $this->getVarType($object);
            if ($class !== '' && $this->isNativeObjectClass($class)) {
                // Native objects have their own C++ virtual thunk for an
                // overridden family; do not let the Zend-object devirtualizer
                // downgrade this call to the dynamic path.
                $nativeMethodDef = $this->findNativeObjectMethod($class, $methodName);
                $nativeFunc = $this->getNativeMethod($expr, $class, $methodName);
                if ($nativeFunc === false) {
                    if ($nativeMethodDef === null || !($nativeMethodDef->flags & Modifiers::ABSTRACT)) {
                        $this->fatalError($expr, "Native class `{$class}` has no method `{$methodName}()`");
                    }
                    $declaringClassName = $nativeMethodDef->functionDef->declaringClass;
                    $declaringClass = $this->getClass($declaringClassName);
                    if (!$this->checkAccessible($declaringClass, $nativeMethodDef->flags)) {
                        $this->fatalError(
                            $expr,
                            "Method `{$declaringClassName}::{$methodName}()` is not accessible",
                        );
                    }
                    $nativeFunc = $this->getNativeName(
                        $methodName,
                        $declaringClass->namespace,
                        $declaringClass->name,
                    );
                    $this->checkNativeCallArgs(
                        $expr,
                        $nativeMethodDef->functionDef,
                        $expr->args,
                        $declaringClassName . '::' . $methodName,
                    );
                }
                $expr->setAttribute('nativeCall', $nativeFunc);
                $nativeFunctionDef = $this->getFunction($nativeFunc);
                $declaringClass = $this->getClass($nativeFunctionDef->declaringClass);
                $declaringMethod = $nativeMethodDef ?? $declaringClass->getMethod($methodName);
                if ($this->isNativeVirtualMethod($declaringClass, $declaringMethod)) {
                    $call = $this->getNativeObjectMemberReceiver($object)
                        . $this->getNativeVirtualMethodName($declaringClass, $methodName);
                    $args = $expr->args === [] ? '' : $this->parseNativeCallArgs(
                        $expr->args,
                        $nativeFunc,
                        deferTrailingDefaults: true,
                    );
                    return $call . '(' . $this->nativeResultArguments($expr, $nativeFunctionDef, $args) . ')';
                }
                $call = $this->getNativeObjectMemberReceiver($object)
                    . $this->getNativeObjectMethodCppName($methodName);
                $args = $this->parseNativeCallArgs($expr->args, $nativeFunc, materializeTrailingDefaults: true);
                $call .= '(' . $this->nativeResultArguments($expr, $nativeFunctionDef, $args) . ')';
                return $this->checkNativeStubResult(
                    $nativeFunctionDef,
                    $this->externalNativeCall($declaringClass, $call, $methodName),
                );
            }
            // Method calls are allowed on references: use a native call when class info is available, otherwise a dynamic call
            if (!$this->checkArgType($type, Type::OBJECT) and $type !== Type::REF) {
                // Non-object types can use built-in methods
                $fn = $this->findUniversalMethodAnyType($type, $methodName);
                if ($fn) {
                    if ($type === Type::STREAM) {
                        return $this->genStreamNullGuard($expr, $object, $methodName, $fn);
                    }
                    return $this->parseUniversalMethodCall($expr, $object, $methodName, $fn);
                }
                $this->fatalError($expr, "Cannot call method `{$methodName}()` on variable of type {$type}");
            }
            if ($this->debug) {
                $this->addBeforeStmtLine($this->formatCppLineComment(
                    'Method Call: ',
                    $object . '->' . $this->parseIdentifier($expr->name) . '()'
                ));
            }
            $nativeFunc = false;
            try {
                $exactReceiver = $materializedUserReceiver && $expr->var instanceof Expr\New_
                    && $expr->var->class instanceof Node\Name
                    && strtolower($expr->var->class->toString()) !== 'static';
                $nativeFunc = $this->findNativeMethod($expr, $object, $this->parseIdentifier($expr->name), $exactReceiver);
                if ($nativeFunc) {
                    $expr->setAttribute('nativeCall', $nativeFunc);
                    try {
                        if ($this->shouldUseDynamicCallForNativeArgs($nativeFunc, $expr->args)) {
                            return $this->genRuntimeObjectMethodCall($object, $this->getMethodPtr($class, $methodName), $expr->args, $methodName, $class);
                        }
                        $call = $this->parseNativeMethodCall($object, $nativeFunc, $expr->args);
                        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $this->getNativeCallResultStorageType($this->getFunction($nativeFunc)));
                        return $this->guardedArrayMethod($expr, $class, $this->getFunction($nativeFunc), $call) ?? $call;
                    } catch (PlaceHolder) {
                        return $this->genPlaceHolder($this->genArray([$object, $method]));
                    }
                }
            } catch (DynamicCall) {
                $extension = $this->findObjectExtensionMethod(
                    $class,
                    $methodName,
                    $this->isDefinitelyObjectReceiver($expr->var, $object, $class, $type),
                    $expr,
                );
                if ($extension !== null) {
                    return $this->parseUniversalMethodCall($expr, $object, $methodName, $this->guardExtensionReceiver($extension, $expr->var, $methodName));
                }
                try {
                    $directMagicCall = $this->parseDirectNativeMagicCall($expr, $object, $class, $method);
                    if ($directMagicCall !== null) {
                        return $directMagicCall;
                    }
                } catch (PlaceHolder) {
                    return $this->genPlaceHolder($this->genArray([$object, $method]));
                }
                $magicMethod = true;
            }
            if (!$nativeFunc) {
                if ($this->isPythonDynamicMethodCall($expr->var, $methodName)) {
                    $magicMethod = true;
                }
                $extension = $this->findObjectExtensionMethod(
                    $class,
                    $methodName,
                    $this->isDefinitelyObjectReceiver($expr->var, $object, $class, $type),
                    $expr,
                );
                if ($extension !== null) {
                    return $this->parseUniversalMethodCall($expr, $object, $methodName, $this->guardExtensionReceiver($extension, $expr->var, $methodName));
                }
            }
        }

        // Expression results can also use built-in methods: fn()->method(), $obj->fn()->method(), Foo::fn()->method(), $obj->prop->method()
        if (!$this->isVarExpr($expr->var) and $this->isNamedMethod($expr->name)) {
            $type = $this->detectTypeOfExpr($expr->var);
            if ($type === Type::VOID) {
                $type = Type::VAR;
            }
            if ($type !== Type::VAR && !$this->checkArgType($type, Type::OBJECT)) {
                $fn = $this->findUniversalMethodAnyType($type, $methodName);
                if ($fn) {
                    // Wrap receiver in type conversion for direct_method handlers
                    // since the raw expression (often from php::call()) is php::Variant
                    $receiver = $object;
                    if ($fn['handler'] === 'direct_method') {
                        $receiver = $this->wrapUniversalReceiver($type, $object);
                    }
                    if ($type === Type::STREAM) {
                        return $this->genStreamNullGuard($expr, $receiver, $methodName, $fn);
                    }
                    return $this->parseUniversalMethodCall($expr, $receiver, $methodName, $fn, false);
                }
            }

            $extensionClass = $this->detectClassOfExpr($expr->var);
            $extension = $this->findObjectExtensionMethod(
                $extensionClass,
                $methodName,
                $this->isDefinitelyObjectReceiver($expr->var, $object, $extensionClass, $type),
                $expr,
            );
            if ($extension !== null) {
                return $this->parseUniversalMethodCall($expr, $object, $methodName, $this->guardExtensionReceiver($extension, $expr->var, $methodName), false);
            }
        }

        if ($this->isNamedMethod($expr->name)) {
            $funcName = $this->parseIdentifier($expr->name);
        } else {
            $funcName = '';
        }
        $requiresDynamicScope = $this->runtimeMethodRequiresDynamicScope(
            $class,
            $funcName,
            $magicMethod,
            $this->isVarExpr($expr->var) && $this->parseIdentifier($expr->var) === 'this_',
        ) || $typedPropertyLexicalPrivateClass !== '';
        $closureInvoke = false;
        if (strcasecmp($funcName, '__invoke') === 0) {
            $closureClass = $class !== '' ? $class : $receiverClass;
            $closureInvoke = strcasecmp(ltrim($closureClass, '\\'), 'Closure') === 0;
        }
        $resolvedMethodPtr = false;
        if ($class && $funcName && !$magicMethod) {
            if (!$closureInvoke && $this->isInternalClass($class) && Reflection::hasMethod($class, $funcName)) {
                $methodPtr = $this->getMethodPtr($class, $funcName);
                $resolvedMethodPtr = true;
            } else {
                $methodPtr = $method;
            }
        } else {
            $methodPtr = $method;
        }

        if ($resolvedMethodPtr && !$requiresDynamicScope && !$this->debug && !$this->isWasiTarget() && !$this->isNanoMode()
            && $expr->var instanceof Expr\Variable && $this->isPureCompositionValue($expr->var, Type::OBJECT)) {
            $builtin = strtolower(ltrim($class, '\\'));
            $operation = strtolower($funcName);
            $linkedList = in_array($builtin, ['splstack', 'splqueue', 'spldoublylinkedlist'], true);
            if ($linkedList && !$expr->args && in_array($operation, ['isempty', 'count'], true)) {
                return 'php::linkedListSize<' . $this->escapeBool($operation === 'isempty') . '>(' . $object
                    . ', ' . $this->getLocalClassEntryPtr($class) . ', ' . $this->loopMethodPtr($class, $funcName) . ')';
            }
            $input = $this->internalMethodArgs($expr, $linkedList ? 'list' : $builtin, $operation);
            if ($input !== null) {
                return 'php::callBuiltinMethod(' . $object . ', ' . $this->getLocalClassEntryPtr($class)
                    . ', ' . $this->loopMethodPtr($class, $funcName) . ', ' . $input . ')';
            }
        }
        if (empty($expr->args)) {
            if ($closureInvoke) {
                return 'typephp_call_closure(' . $object . ')';
            }
            if ($requiresDynamicScope && $this->methodDef) {
                if (!$resolvedMethodPtr) {
                    return 'typephp_call_method_scoped_cached(' . $object . ', ' . $methodPtr . ', '
                        . $this->getCallableScopeExpr() . ', ' . $this->getMethodCallCache() . ')';
                }
                // Scoped dispatch resolves a name; its Variant overload
                // must never receive the cached zend_function* pointer.
                return 'php::callScoped(' . $object . ', ' . $method . ', ' . $this->getCallableScopeExpr() . ')';
            }
            if (!$resolvedMethodPtr) {
                if (isset($this->context->weakReferenceLocals[$object]) && strcasecmp($funcName, 'get') === 0) {
                    $fallback = $this->genVirtualCall($expr, $object, $class, $funcName, $methodPtr);
                    return '(' . $object . '.isObject() && ' . $object . '.ce() == zend_ce_weakref'
                        . ' ? php::getWeakReference(' . $this->loopMethodPtr('WeakReference', 'get')
                        . ', ' . $object . ') : ' . $fallback . ')';
                }
                return $this->genVirtualCall($expr, $object, $class, $funcName, $methodPtr);
            }
            if (!$this->debug && !$this->isWasiTarget() && !$this->isNanoMode()
                && $expr->var instanceof Expr\Variable && is_string($expr->var->name)
                && $this->isPureCompositionValue($expr->var, Type::OBJECT)
                && in_array(strtolower(ltrim($class, '\\') . '::' . $funcName),
                    ['reflectionclass::getattributes', 'reflectionclass::newinstance',
                        'exception::getmessage', 'error::getmessage'], true)) {
                return 'php::callBuiltinMethod(' . $object . ', ' . $this->loopMethodPtr($class, $funcName) . ')';
            }
            return $object . '.call(' . $methodPtr . ')';
        }
        try {
            $class = empty($class) ? self::DYNAMIC_CALLED_CLASS : $class;
            if (!$resolvedMethodPtr) {
                $callArgClass = $typedPropertyReceiver
                    ? ($typedPropertySignatureClass === ''
                        ? self::DYNAMIC_CALLED_CLASS
                        : $typedPropertySignatureClass)
                    : ($declaredSignatureClass === ''
                        ? self::DYNAMIC_CALLED_CLASS
                        : $declaredSignatureClass);
                // INIT_METHOD_CALL reads the target before SEND_* evaluates
                // arguments. A nested call may replace either CV via an alias.
                if ($this->callArgumentsMayRebindTarget($expr->args, $expr->var, $expr->name)) {
                    if ($funcName === '') {
                        $methodPtr = $this->snapshotCallOperand($methodPtr);
                    }
                    if ($object !== 'this_' && $this->isVarExpr($expr->var)) {
                        $object = $this->snapshotCallOperand($object);
                    }
                }
                $callArgs = $this->parseCallArgs(
                    $expr->args,
                    $funcName,
                    $callArgClass,
                );
                if ($closureInvoke) {
                    return 'typephp_call_closure(' . $object . ', ' . $callArgs . ')';
                }
                if ($requiresDynamicScope && $this->methodDef) {
                    return 'typephp_call_method_scoped_cached(' . $object . ', ' . $methodPtr . ', '
                        . $this->getCallableScopeExpr() . ', ' . $this->getMethodCallCache() . ', '
                        . $callArgs . ')';
                }
                return $this->genVirtualCall($expr, $object, $class, $funcName, $methodPtr, $callArgs);
            }
            return $this->genRuntimeObjectMethodCall(
                $object,
                $methodPtr,
                $expr->args,
                $funcName,
                $class,
                $requiresDynamicScope,
            );
        } catch (PlaceHolder) {
            return $this->genPlaceHolder($this->genArray([$object, $method]));
        }
    }

    protected function isInstanceofKeywordCall(NodeAbstract $expr): bool
    {
        return $expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier
            && strcasecmp($expr->name->toString(), 'instanceOf') === 0;
    }

    protected function createInstanceofKeywordExpression(Expr\MethodCall $expr): Expr\Instanceof_
    {
        if ($expr->isFirstClassCallable()) {
            $this->fatalError($expr, 'The instanceOf keyword method cannot be converted to a callable');
        }
        if (count($expr->args) !== 1 || !$expr->args[0] instanceof Node\Arg || $expr->args[0]->unpack) {
            $this->fatalError($expr, 'The instanceOf method expects exactly one non-unpacked class argument');
        }
        $argument = $expr->args[0];
        if ($argument->name !== null && $argument->name->toString() !== 'class') {
            $this->fatalError($argument, 'Unknown named parameter $' . $argument->name->toString() . ' for instanceOf()');
        }
        $target = $argument->value;
        if ($target instanceof Expr\ClassConstFetch && $target->class instanceof Node\Name
            && $target->name instanceof Node\Identifier && strcasecmp($target->name->toString(), 'class') === 0) {
            $class = $this->resolveCompileTimeInstanceofClass($target->class);
            if ($this->isNativeObjectClass($this->detectClassOfExpr($expr->var))
                || ($class !== null && $class !== ''
                    && ($this->hasClass($class) || $this->isInterface($class) || $this->isInternalClass($class)))) {
                // A known class literal has the same class entry and branch
                // refinement as the named instanceof operator, without lookup
                // by string or boxing a Native pointer.
                $target = clone $target->class;
            }
        }
        return new Expr\Instanceof_($expr->var, $target, $expr->getAttributes());
    }

    /** @return array<string, string> Exact receiver class => native method symbol. */
    private function guardedMethodTargets(string $class, string $method, array $args): array
    {
        if ($method === '' || (str_starts_with($method, '__') && $method !== '__invoke')) {
            return [];
        }
        foreach ($args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->name !== null || $arg->unpack || $arg->byRef) {
                return [];
            }
        }

        $analysis = $this->methodDispatchAnalysis ??= new MethodDispatchAnalysis($this->symbols);
        $targets = [];
        foreach ($analysis->declaringClasses($method) as $candidate) {
            $name = $candidate->getNamespacedName(false);
            $implementation = $candidate->getMethod($method);
            $function = $implementation->functionDef;
            if (!($implementation->flags & Modifiers::PUBLIC)
                || ($implementation->flags & (Modifiers::STATIC | Modifiers::ABSTRACT))
                || $function === null || !$this->canGuardMethodSignature($function, count($args))
                || ($class !== '' && $class !== self::DYNAMIC_CALLED_CLASS
                    && !$this->isObjectClassStaticallyAssignableTo($name, $class))) {
                continue;
            }
            $native = $this->getNativeName($implementation->name, $candidate->namespace, $candidate->name);
            if (!$this->hasFunction($native)) {
                continue;
            }
            $targets[$name] = $native;
            if (count($targets) > self::MAX_GUARDED_RECEIVERS) {
                return [];
            }
        }
        return $targets;
    }

    /** Reuse a pure array getter only inside an exact-class dispatch branch. */
    private function integerGetterTerm(
        Expr\MethodCall|Expr\NullsafeMethodCall $call, string $class, FunctionDef $function,
        string $receiver, string $key,
    ): ?string {
        $stmt = $this->singleMethodStatement($call, $class, $function);
        if (!$stmt instanceof Node\Stmt\Return_ || !$stmt->expr instanceof Expr\BinaryOp\Coalesce
            || !$stmt->expr->right instanceof Node\Scalar\Int_ || $function->returnTypeCheck
            || !$this->isNativeIntegerValue($stmt->expr->right)) {
            return null;
        }
        $field = $this->methodArrayField($stmt->expr->left, $function->argInfoList[0]->phpName, new Expr\Variable($receiver));
        $owner = $this->getClass($class);
        if (!$field || !$field->var instanceof Expr\Variable || !$owner->hasProperty($field->name->name)) {
            return null;
        }
        $prop = $owner->getProperty($field->name->name);
        if (!$prop->isPublic() || $prop->isStatic() || $prop->getter || $prop->setter || $prop->virtual
            || $prop->typedArray || $prop->type !== Type::ARRAY || $prop->nullable) {
            return null;
        }
        $probe = 'php::detail::probePropertyIndex(' . $receiver . ', ' . $this->loopPropertySite($class, $field)
            . ', ' . $key . ')';
        return 'typephp_integer_dim(' . $probe . ', {' . $this->genIntegerLiteral($stmt->expr->right->value) . ', true})';
    }

    /** A failed probe can replay the whole expression, so never invoke user code here. */
    private function integerArithmeticTerm(
        Expr\MethodCall $call, string $class, FunctionDef $function, string $entry, string $argument,
    ): ?string {
        $stmt = $this->singleMethodStatement($call, $class, $function);
        if (!$stmt instanceof Node\Stmt\Return_ || $function->returnTypeCheck
            || $function->argInfoList[0]->type !== Type::INT) {
            return null;
        }
        $expr = $stmt->expr;
        $check = match (true) {
            $expr instanceof Expr\BinaryOp\Plus => 'intAddOverflow',
            $expr instanceof Expr\BinaryOp\Minus => 'intSubOverflow',
            $expr instanceof Expr\BinaryOp\Mul => 'intMulOverflow',
            default => null,
        };
        if (!$check || !$expr->left instanceof Expr\PropertyFetch || !$expr->left->var instanceof Expr\Variable
            || $expr->left->var->name !== 'this' || !$expr->left->name instanceof Node\Identifier
            || !$expr->right instanceof Expr\Variable || $expr->right->name !== $function->argInfoList[0]->phpName) {
            return null;
        }
        $owner = $this->getClass($class);
        $name = $expr->left->name->name;
        if (!$owner->hasProperty($name) || !($prop = $owner->getProperty($name))->isPublic() || $prop->isStatic()
            || $prop->getter || $prop->setter || $prop->virtual || $prop->type !== Type::INT || $prop->nullable) {
            return null;
        }
        $field = 'php::detail::plainProperty<false>(' . $entry . ', ' . $this->loopPropertySite($class, $expr->left) . ')';
        return 'typephp_integer_binary<php::detail::' . $check . '>(typephp_integer_dim(' . $field
            . '), {' . $argument . ', true})';
    }

    /** Dispatch one indexed method at its original evaluation point.
     * A null target requests a pure term for a larger expression. Only a standalone
     * accumulation may run the method and commit its result immediately.
     */
    private function guardedIndexedIntegerCall(
        Expr $value, ?string $target, ?string $binding = null, ?string $row = null,
    ): ?string
    {
        $call = $value instanceof Expr\BinaryOp\Coalesce ? $value->left : $value;
        if ($this->class || !($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall)
            || !$call->name instanceof Node\Identifier
            || $call->isFirstClassCallable() || $call->getAttribute('typephpAsync')
            || isset(self::KEYWORD_METHOD_MAP[strtolower($call->name->name)])
            || $this->context->getMaterializedExpression($value) !== null
            || $this->context->getMaterializedExpression($call) !== null
            || $this->context->getMaterializedExpression($call->var) !== null) {
            return null;
        }
        $base = $call->var;
        $class = $this->detectClassOfExpr($base);
        if ($base instanceof Expr\PropertyFetch && $base->var instanceof Expr\Variable
            && $base->name instanceof Node\Identifier && !$this->noLiteralStrings
            && $this->context->getMaterializedExpression($base->var) === null) {
            if ($binding !== null) {
                if ($this->rowLocal($base->var) !== $binding || count($call->args) !== 1) {
                    return null;
                }
                $owner = $row;
            } elseif ($this->isPureCompositionValue($base->var, Type::OBJECT)
                && !$this->isNativeObjectClass($this->detectClassOfExpr($base->var))
                && !$this->isNativeObjectClass($class)) {
                $owner = $this->parseIdentifier($base->var) . '.const_ptr()';
            } else {
                return null;
            }
            $cache = $this->localLoopCallCache('php::IntegerPropertyCache');
            if ($cache === null) {
                return null;
            }
            $probe = $cache . '.objectLink(' . $owner . ', '
                . $this->loopStringLiteral($this->getLiteralString($base->name->name)) . ')';
        } else {
            if ($binding !== null || $class !== '' || ($indexed = $this->indexedReceiverProbe($base)) === null) {
                return null;
            }
            $probe = (string) $indexed;
        }
        $targets = $this->guardedMethodTargets($class, $call->name->name, $call->args);
        $entry = $this->genTmpVarName();
        $receiver = $this->genTmpVarName();
        $body = '';
        foreach ($targets as $name => $native) {
            $function = $this->getFunction($native);
            if ($function->returnType !== Type::INT || $function->returnNullable) {
                continue;
            }
            $args = [$receiver];
            $checks = '';
            foreach ($function->argInfoList as $index => $param) {
                $arg = $call->args[$index]->value;
                if ($binding !== null && $param->type === Type::INT && $arg instanceof Expr\PropertyFetch
                    && $arg->name instanceof Node\Identifier && $this->rowLocal($arg->var) === $binding
                    && ($column = $this->localLoopCallCache('php::IntegerPropertyCache')) !== null) {
                    $slot = $this->genTmpVarName();
                    $checks .= 'const auto *' . $slot . ' = ' . $column . '.columnInteger(' . $row . ', '
                        . $this->loopStringLiteral($this->getLiteralString($arg->name->name)) . '); '
                        . 'if (!' . $slot . ') return {0, false}; ';
                    $args[] = 'Z_LVAL_P(' . $slot . ')';
                } elseif ($binding !== null && !$arg instanceof Node\Scalar\String_ && !$arg instanceof Node\Scalar\Int_) {
                    continue 2;
                } elseif ($param->type === Type::INT && $this->isPureNativeIntegerExpression($arg)) {
                    $args[] = $this->parseExpr($arg);
                } elseif ($target !== null && $param->type === Type::INT && $arg instanceof Expr\BinaryOp\Coalesce
                    && ($arg->left instanceof Expr\PropertyFetch || $arg->left instanceof Expr\ArrayDimFetch)
                    && $arg->right instanceof Node\Scalar\Int_
                    && $this->context->getMaterializedExpression($arg) === null
                    && ($term = $this->integerDimensionTerm($arg)) !== null) {
                    $slot = $this->genTmpVarName();
                    // Reuse the validated receiver while evaluating pure arguments.
                    $read = $arg->left;
                    if ($read instanceof Expr\ArrayDimFetch && $this->isRowFieldKey($read->dim)
                        && $read->var instanceof Expr\PropertyFetch && $read->var->name instanceof Node\Identifier
                        && $this->sameIndexedReceiver($call->var, $read->var->var)
                        && ($site = $this->indexedObjectField($read->var)) !== null) {
                        $term[0] = $site[0] . '.probeIndexAt(' . $entry . ', '
                            . $this->loopStringLiteral($this->getLiteralString($read->var->name->name)) . ', '
                            . $this->parseIdentifier($read->dim) . ')';
                    }
                    $input = $arg->getAttribute('storedMethodArgument') ?? $term[1] . '(' . $term[0] . $term[2] . ')';
                    $checks .= 'const auto ' . $slot . ' = ' . $input . '; if (!' . $slot . '.valid) return false; ';
                    $args[] = $slot . '.value';
                } elseif ($param->type === Type::STR && ($key = $this->referenceKey($arg, Type::STR)) !== null) {
                    $args[] = $key;
                } else {
                    continue 2;
                }
            }
            $this->recordSymbolUse($this->file, $this->getClassDependencySymbol($name));
            $this->recordSymbolUse($this->file, $this->getNativeFunctionDependencySymbol($native));
            $branch = 'if (Z_OBJCE_P(' . $entry . ') == ' . $this->getLocalClassEntryPtr($name) . ') { ';
            $object = 'php::Object ' . $receiver . '(' . $entry . '); ';
            $getter = count($args) === 2 ? $this->integerGetterTerm($call, $name, $function, $receiver, $args[1]) : null;
            if ($target === null) {
                if ($getter !== null) {
                    $body .= $branch . $checks . $object . 'return ' . $getter . '; } ';
                } elseif (count($args) === 2 && $call instanceof Expr\MethodCall
                    && ($term = $this->integerArithmeticTerm($call, $name, $function, $entry, $args[1])) !== null) {
                    $body .= $branch . $checks . 'return ' . $term . '; } ';
                }
                continue;
            }
            if (count($args) === 2 && $call instanceof Expr\MethodCall
                && ($term = $this->integerArithmeticTerm($call, $name, $function, $entry, $args[1])) !== null) {
                $body .= $branch . $checks . 'return typephp_accumulate_integers(' . $target . ', ' . $term . '); } ';
                continue;
            }
            $result = self::PREFIX . $native . '(' . implode(', ', $args) . ')';
            if ($getter !== null) {
                $result = '[&](TypePhpIntegerTerm term) -> php::Int { return term.valid ? term.value : ' . $result
                    . '; }(' . $getter . ')';
            }
            $body .= $branch . $checks . $object . $target . ' = typephp_int_add(' . $target
                . ', php::Var(' . $result . ')); return true; } ';
        }
        if ($target === null) {
            return $body === '' ? null : '[&](const zval *' . $entry . ') -> TypePhpIntegerTerm { if (' . $entry
                . ' && Z_TYPE_P(' . $entry . ') == IS_OBJECT && php::detail::hasStableMethods(Z_OBJ_P(' . $entry
                . '))) { ' . $body . '} return {0, false}; }(' . $probe . ')';
        }
        // A nullsafe miss, including a null receiver, keeps the original
        // short circuit. Once a method runs even an overflow must not retry it.
        return $body === '' ? null : '[&](const zval *' . $entry . ') { if (!' . $entry . ' || Z_TYPE_P('
            . $entry . ') != IS_OBJECT || !php::detail::hasStableMethods(Z_OBJ_P(' . $entry
            . '))) return false; ' . $body . 'return false; }(' . $probe . ')';
    }

    private function canGuardMethodSignature(FunctionDef $function, int $arity): bool
    {
        if ($function->stub || $function->returnsByRef || $function->generator || $function->hasMultiReturn()
            || count($function->argInfoList) !== $arity || $this->functionRequiresNativeAbi($function)
            || (!$this->isStrictScalarType($function->returnType)
                && !in_array($function->returnType, [Type::VAR, Type::VOID], true))) {
            return false;
        }
        foreach ($function->argInfoList as $param) {
            if ($param->byRef || $param->variadic || $param->typeCheck || $param->stdContainer !== null) {
                return false;
            }
            if ($param->type === Type::VAR && ($param->undeclared || $param->explicitMixed)) {
                continue;
            }
            if ($param->nullable || !$this->isStrictScalarType($param->type)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Share one evaluated argument list between all exact-class branches and
     * the Zend fallback. Never re-parse operands or apply coercions on a miss.
     */
    private function genVirtualCall(
        Expr\MethodCall $expr,
        string $object,
        string $class,
        string $method,
        string $methodPtr,
        string $callArgs = '',
    ): string {
        $fallback = 'typephp_call_method_cached(' . $object . ', ' . $methodPtr . ', '
            . $this->getMethodCallCache();
        $targets = $this->hasVar($object) && in_array($this->getVarType($object), [Type::VAR, Type::OBJECT], true)
            ? $this->guardedMethodTargets($class, $method, $expr->args) : [];
        if (!$targets) {
            return $fallback . ($callArgs === '' ? '' : ', ' . $callArgs) . ')';
        }

        return $this->emitGuardedCall($object, $targets, $fallback, $callArgs);
    }

    private function emitGuardedCall(string $object, array $targets, string $fallback, string $callArgs): string
    {
        $list = $callArgs === '' ? '' : $this->genTmpVarName();
        $receiver = $this->genTmpVarName();
        $code = '[&](' . ($list === '' ? '' : 'auto &&' . $list) . ') -> php::Var { ';
        foreach ($targets as $name => $native) {
            $this->recordSymbolUse($this->file, $this->getClassDependencySymbol($name));
            $this->recordSymbolUse($this->file, $this->getNativeFunctionDependencySymbol($native));
            $match = 'php::matchMethodReceiver(' . $object . ', ' . $this->getLocalClassEntryPtr($name) . ')';
            $guard = $receiver . '.isObject()';
            $args = [$receiver];
            $function = $this->getFunction($native);
            foreach ($function->argInfoList as $index => $param) {
                $value = 'php::callArgument<' . $index . '>(' . $list . ')';
                if ($param->type === Type::VAR) {
                    $args[] = 'php::copyValue(' . $value . ')';
                    continue;
                }
                $guard .= ' && ' . $this->genStrictScalarCondition($value, $param->type);
                $args[] = $this->convertExprFromType($param->type, $value);
            }
            $call = self::PREFIX . $native . '(' . implode(', ', $args) . ')';
            $result = match ($function->returnType) {
                Type::VOID => $call . '; return php::null;',
                Type::VAR => 'return php::copyValue(' . $call . ');',
                default => 'return php::Var(' . $call . ');',
            };
            $code .= 'if (auto ' . $receiver . ' = ' . $match . '; ' . $guard . ') { ' . $result . ' } ';
        }
        return $code . 'return ' . $fallback . ($list === '' ? '' : ', ' . $list) . '); }(' . $callArgs . ')';
    }

    /**
     * Static types cannot prove an object receiver is non-null: a local may
     * have been assigned null on some path. Mark the extension call so the
     * receiver is checked at runtime, matching PHP's member-call-on-null Error.
     */
    private function guardExtensionReceiver(array $extension, Expr $receiver, string $method): array
    {
        if ($extension['handler'] !== 'provider_extension' || $receiver instanceof Expr\New_) {
            return $extension;
        }
        if ($this->isVarExpr($receiver) && $this->parseIdentifier($receiver) === 'this_') {
            return $extension;
        }
        $extension['null_guard'] = $method;
        return $extension;
    }

    private function isDefinitelyObjectReceiver(
        Expr $receiver,
        string $object,
        string $class,
        string $type,
    ): bool {
        if ($type !== Type::OBJECT && $class === '') {
            return false;
        }

        if ($this->isVarExpr($receiver)) {
            foreach ($this->functionDef?->argInfoList ?? [] as $argument) {
                if ($argument->name === $object && $argument->nullable) {
                    return false;
                }
            }
        }

        if ($this->isPropertyFetch($receiver) && $this->getNativePropertyDef($receiver)?->nullable) {
            return false;
        }

        $calledFunction = $this->resolveCalledFunctionDef($receiver);
        if ($calledFunction !== null && $this->typeNodeAllowsNull($calledFunction->returnTypeNode)) {
            return false;
        }

        return true;
    }

    private function typeNodeAllowsNull(?Node $type): bool
    {
        if ($type instanceof Node\NullableType) {
            return true;
        }
        if (!$type instanceof Node\UnionType) {
            return false;
        }
        foreach ($type->types as $member) {
            if ($member instanceof Node\Identifier && strtolower($member->name) === 'null') {
                return true;
            }
            if ($member instanceof Node\Name && strtolower($member->toString()) === 'null') {
                return true;
            }
        }
        return false;
    }

    /**
     * Materialize a dynamic static-call target exactly once before evaluating
     * arguments. The snapshot is required even for a plain variable because
     * an argument may mutate that variable by reference.
     *
     * PHP permits both an object and a class-name string before `::`. A
     * declared object type is only an upper bound, so using it directly would
     * lose late static binding when the runtime object is a subclass.
     */
    private function materializeDynamicStaticCallTarget(Expr $target): string
    {
        [$value, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($target);
        $this->appendCapturedStmtLinesToContext($beforeStmts);
        $classVar = $this->addTmpVar(Type::VAR);
        $this->addBeforeStmtLine($classVar . ' = ' . $value . ';');
        $this->appendCapturedStmtLinesToContext($afterStmts);

        return $classVar;
    }

    /**
     * Fast-path a zero-argument late-static call when the runtime called class
     * is exactly the lexical TypePHP class.
     *
     * `static::method()` cannot normally be devirtualized because a subclass
     * may override the method. The exact-class guard makes the direct branch
     * provably safe, while inherited/subclass calls retain normal Zend
     * dispatch. Calls with arguments and special return representations stay
     * on the general path until they can share one materialized argument list.
     */
    private function parseExactLateStaticCall(
        Expr\StaticCall $expr,
        string $method,
        string $methodPtr,
    ): ?string {
        if ($expr->args !== [] || !$this->classDef || !$this->methodDef || $this->context->inClosure) {
            return null;
        }

        $class = $this->getFullClassName();
        try {
            $nativeFunc = $this->getNativeMethod($expr, $class, $method);
        } catch (DynamicCall) {
            return null;
        }
        if ($nativeFunc === false || !$this->hasFunction($nativeFunc)) {
            return null;
        }

        $function = $this->getFunction($nativeFunc);
        if ($function->returnsByRef
            || $function->generator
            || $function->hasMultiReturn()
            || $function->returnType === Type::VOID
            || $this->isStdContainerType($function->returnType)
            || ($function->returnClass !== '' && $this->isNativeObjectClass($function->returnClass))
        ) {
            return null;
        }

        $this->recordSymbolUse($this->file, $this->getNativeFunctionDependencySymbol($nativeFunc));
        $calledCe = $this->getCalledCeExpr();
        $direct = 'php::Var(' . self::PREFIX . $nativeFunc . '(this_))';
        $fallback = $this->parseLateStaticRuntimeCall($expr, $method, $methodPtr);
        return '(EXPECTED(' . $calledCe . ' == ' . $this->getClassEntryPtr($class) . ')'
            . ' ? ' . $direct . ' : ' . $fallback . ')';
    }

    /** Resolve before evaluating arguments and own the target until cleanup. */
    private function parseLateStaticRuntimeCall(
        Expr\StaticCall $expr,
        string $method,
        string $methodPtr,
        array $nameBefore = [],
        array $nameAfter = [],
    ): string {
        $caller = $this->context->inClosure
            ? 'execute_data->func'
            : $this->getMethodPtr($this->getFullClassName(), $this->methodDef->name);
        // A static closure carries its outer object only to preserve the
        // called class. Its compilation context deliberately has no $this.
        $receiver = $this->context->inClosure && !$this->hasLocalVar('this_') ? 'php::Object{}' : 'this_';
        [$args, $before, $after] = $this->captureStmtLines(fn () => $this->parseCallArgs(
            $expr->args,
            $method,
            $method === '' ? self::DYNAMIC_CALLED_CLASS : $this->getFullClassName(),
        ));
        $target = $this->genTmpVarName();
        $result = $this->genTmpVarName();
        // The lambda gives the resolved receiver and any magic trampoline a
        // bounded lifetime even if argument evaluation or invocation throws.
        return '[&]() -> php::Var { ' . implode(' ', $nameBefore)
            . ' auto ' . $target . ' = typephp_resolve_late_static_method('
            . $this->getCalledCeExpr() . ', ' . $methodPtr . ', ' . $caller . ', ' . $receiver . '); '
            . implode(' ', $nameAfter) . ' ' . implode(' ', $before)
            . ' php::Var ' . $result . ' = ' . $target . '.call(' . $args . '); '
            . implode(' ', $after) . ' return ' . $result . '; }()';
    }

    /** Exact internal receivers only. All arguments must be independent of evaluation order. */
    private function internalMethodArgs(Expr\MethodCall $call, string $class, string $method): ?string
    {
        $arity = match ($class . '::' . $method) {
            'list::pop', 'list::dequeue', 'list::shift', 'list::top', 'list::bottom',
            'splminheap::top', 'splmaxheap::top', 'splpriorityqueue::top',
            'arrayiterator::current', 'arrayiterator::key', 'arrayiterator::valid',
            'reflectionfunction::getnumberofparameters', 'reflectionmethod::getnumberofparameters' => 0,
            'list::push', 'list::unshift', 'list::enqueue', 'splminheap::insert', 'splmaxheap::insert',
            'reflectionproperty::getvalue', 'reflectionmethod::invoke' => 1,
            'splpriorityqueue::insert', 'reflectionproperty::setvalue' => 2,
            default => null,
        };
        if ($arity !== count($call->args)) {
            return null;
        }
        if ($arity === 0) {
            return 'php::BuiltinArgs<0>{}';
        }
        foreach ($call->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->name || $arg->unpack || $arg->byRef
                || $this->context->getMaterializedExpression($arg->value) !== null
                || !($this->isPureCompositionValue($arg->value, Type::STR)
                    || ($arg->value instanceof Expr\Variable && $this->isPureCompositionValue($arg->value, Type::OBJECT)
                        && !$this->isNativeObjectVar($this->parseIdentifier($arg->value)))
                    || ($this->usesNativeScalarStorage(Type::INT) && $this->isPureNativeIntegerExpression($arg->value)))) {
                return null;
            }
        }
        $args = [];
        foreach ($call->args as $arg) {
            $args[] = $this->parseExprAsValue($arg->value);
        }
        return 'php::BuiltinArgs{{}, php::VarList{' . implode(', ', $args) . '}}';
    }

    private function loopMethodPtr(string $class, string $method): string
    {
        $target = $this->getMethodPtr($class, $method);
        $slot = $this->localLoopCallCache('zend_function *');
        return $slot === null ? $target : "({$slot} ? {$slot} : ({$slot} = {$target}))";
    }

    /** Preserve Zend argument coercion for any non-exact backing type. */
    private function directEnumFrom(Expr\StaticCall $call, string $class, bool $nullable = false): ?string
    {
        if ($this->debug || $this->isWasiTarget() || $this->isNativeEnum($class) || !$call->name instanceof Node\Identifier
            || strcasecmp($call->name->name, $nullable ? 'tryFrom' : 'from') !== 0 || count($call->args) !== 1
            || !($arg = $call->args[0]) instanceof Node\Arg || $arg->name || $arg->unpack || $arg->byRef
            || !$this->hasClass($class) || !($enum = $this->getClass($class))->enum || !$enum->enumBackingType) {
            return null;
        }
        $string = $enum->enumBackingType === 'string';
        if ((!$arg->value instanceof Expr\Variable && !$arg->value instanceof Node\Scalar\Int_
                && !$arg->value instanceof Node\Scalar\String_)
            || (!$string && !$this->usesNativeScalarStorage(Type::INT))
            || !$this->isPureCompositionValue($arg->value, $string ? Type::STR : Type::INT)
            || $this->context->getMaterializedExpression($arg->value) !== null) {
            return null;
        }
        $value = $this->parseExprAsValue($arg->value);
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::OBJECT);
        return 'typephp_enum_from' . ($nullable ? '<true>' : '') . '('
            . $this->getLocalClassEntryPtr($class) . ', ' . $value . ')';
    }

    /**
     * Keep the actual called class for overrides and late static binding.
     * @param list<string> $classes
     */
    private function directInstanceStaticCall(Expr\StaticCall $expr, string $receiver, array $classes): ?string
    {
        if ($this->debug || $expr->args || $this->isWasiTarget()
            || $this->context->getMaterializedExpression($expr->class) !== null) {
            return null;
        }
        $name = $this->parseIdentifier($expr->name);
        $calls = [];
        foreach (array_unique($classes) as $class) {
            if (!$this->hasClass($class) || $this->isNativeObjectClass($class)) {
                return null;
            }
            $definition = $this->getClass($class);
            while (!$definition->hasMethod($name)) {
                if (!$definition->extends || !$this->hasClass($definition->extends)) {
                    return null;
                }
                $definition = $this->getClass($definition->extends);
            }
            $method = $definition->getMethod($name);
            $fn = $method->functionDef;
            if (!($method->flags & Modifiers::STATIC) || !($method->flags & Modifiers::PUBLIC)
                || ($method->flags & Modifiers::ABSTRACT) || !$fn || $fn->argInfoList || $fn->returnsByRef
                || $fn->generator || $fn->hasMultiReturn() || $this->functionRequiresNativeAbi($fn)
                || !in_array($fn->returnType, [Type::INT, Type::BOOL, Type::STR, Type::FLOAT, Type::VAR], true)) {
                return null;
            }
            $native = $this->getNativeMethod($expr, $class, $name);
            if (!$native || !$this->hasFunction($native)) {
                return null;
            }
            $calls[$class] = $native;
        }
        if (!$calls) {
            return null;
        }
        $call = 'php::callStaticMethod(' . $receiver . ', ' . $this->getLiteralString($name) . ')';
        foreach ($calls as $class => $native) {
            $this->recordSymbolUse($this->file, $this->getNativeFunctionDependencySymbol($native));
            $direct = self::PREFIX . $native . '(' . $this->getCeWrapper($class) . ')';
            $call = '(EXPECTED(' . $receiver . '.isObject() && ' . $receiver . '.ce() == '
                . $this->getLocalClassEntryPtr($class) . ') ? php::Var(' . $direct . ') : ' . $call . ')';
        }
        return $call;
    }

    protected function parseStaticCall(Expr\StaticCall $expr): string
    {
        if ($this->isBinFormatName($expr->class)) {
            $this->fatalError($expr, 'Bin is a compile-time format enum');
        }
        if (\TypePhp\Transform\ThreadValidationVisitor::isFactory($expr)) {
            return $this->genThreadCall($expr);
        }
        if (($enum = $this->nativeEnumTarget($expr->class)) !== '') {
            return $this->parseNativeEnumCall($expr, $enum);
        }
        if ($expr->getAttribute('typephpAsync') === 'async') {
            $expr = $this->prepareAsyncCall($expr);
        }
        $this->validateImmutableCall($expr);
        $parentPropertyHookCall = $this->parseParentPropertyHookCall($expr);
        if ($parentPropertyHookCall !== null) {
            return $parentPropertyHookCall;
        }
        if (!$this->isNameExpr($expr->class)) {
            $this->assertNotNativeObjectDynamicClassTarget($expr->class, $expr);
        }
        $pythonCall = $this->parsePythonModuleStaticCall($expr);
        if ($pythonCall !== null) {
            return $pythonCall;
        }

        $self = false;
        $callScope = [];
        $rtFunc = '';
        $rtClass = '';
        $cacheCallable = false;
        $directStaticCall = false;
        $scopedStaticCall = false;
        $staticCallTarget = '';
        $staticCallMethod = '';
        $canUseDirectCallScope = $this->isNameExpr($expr->class) && $this->isIdExpr($expr->name);
        $class = ($this->isNameExpr($expr->class) || $this->isVarExpr($expr->class))
            ? $this->parseIdentifier($expr->class)
            : '';

        if ($this->isNameExpr($expr->class)
            && $this->isIdExpr($expr->name)
            && strtolower(ltrim($expr->class->toString(), '\\')) === 'closure'
            && in_array(strtolower($expr->name->toString()), ['bind', 'bindto', 'call'], true)) {
            $closureMethod = $expr->name->toString();
            $this->fatalError(
                $expr,
                'Closure::' . $closureMethod . '() is not supported'
            );
        }

        // parent::$method() still has a lexical parent class even when the
        // method name itself is dynamic. Handle it before the generic dynamic
        // static-call branch below.
        if ($this->isNameExpr($expr->class) && $class === 'parent') {
            return $this->parseParentMethodCall($expr);
        }

        if ($class === 'static' && $this->isNameExpr($expr->class)) {
            if (!$this->classDef || !$this->methodDef) {
                $this->fatalError($expr, 'Cannot use static:: outside class scope');
            }
            if ($this->classDef?->nativeObject) {
                $this->fatalError(
                    $expr,
                    'Native classes do not support late static binding; use `self::` or a concrete class name',
                );
            }
            // First-class callable creation is a separate operation from
            // invoking a method; keep its existing scoped-Closure lowering.
            if ($expr->isFirstClassCallable()) {
                return $this->genPlaceHolder($this->genArray([
                    $this->getCalledClassExpr(), $this->methodNameToStr($expr->name, literal: true),
                ]));
            }
            if ($this->isIdExpr($expr->name)) {
                $method = $this->parseIdentifier($expr->name);
                $methodPtr = $this->methodNameToStr($expr->name, literal: true);
                return $this->parseExactLateStaticCall($expr, $method, $methodPtr)
                    ?? $this->parseLateStaticRuntimeCall($expr, $method, $methodPtr);
            }
            [$methodPtr, $before, $after] = $this->parseExprWithCapturedStmts($expr->name);
            return $this->parseLateStaticRuntimeCall($expr, '', $methodPtr, $before, $after);
        }

        if (!$this->isNameExpr($expr->class)) {
            if ($this->isVarExpr($expr->class)
                && isset($this->context->exactObjects[$class])
                && $this->isIdExpr($expr->name)
            ) {
                $exact = $this->context->exactObjects[$class];
                if ($this->getVarType($class) === Type::OBJECT
                    && ($direct = $this->directInstanceStaticCall($expr, $class, [$exact])) !== null) {
                    return $direct;
                }
                $class = $exact;
                goto _do_call;
            }
            $classTarget = $this->materializeDynamicStaticCallTarget($expr->class);
            if (!$this->methodDef && $this->isVarExpr($expr->class) && $this->isIdExpr($expr->name)
                && isset($this->context->objectAlternatives[$class])
                && ($direct = $this->directInstanceStaticCall(
                    $expr, $classTarget, $this->context->objectAlternatives[$class],
                )) !== null) {
                return $direct;
            }
            $staticCallTarget = $classTarget;
            $staticCallMethod = $this->methodNameToStr($expr->name, literal: true);
            $fn = 'php::concat({(' . $classTarget . '.isObject() ? php::fn::get_class(' . $classTarget
                . ') : php::toString(' . $classTarget . ')), "::", ' . $staticCallMethod . '})';
            if ($this->isVarExpr($expr->class) && $this->isIdExpr($expr->name)) {
                $declaredClass = $this->getDeclaredObjectType($class);
                if ($declaredClass !== '') {
                    // Dispatch remains runtime-bound, but PHP requires an
                    // overriding method to keep the reference signature
                    // compatible with the declared base method.
                    $rtFunc = $this->parseIdentifier($expr->name);
                    $rtClass = $declaredClass;
                }
            }
            $placeHolder = $fn;
            if ($this->methodDef !== null) {
                $scopedStaticCall = true;
            } else {
                $directStaticCall = true;
            }
        } elseif ($this->isVarExpr($expr->name)) {
            $resolvedClass = $class === 'self' ? $this->getFullClassName() : $this->getNamespacedClassName($class);
            if ($this->isNativePointerClass($resolvedClass)) {
                $this->fatalError($expr, 'Dynamic method names are not supported for Native classes');
            }
            $staticCallMethod = $this->methodNameToStr($expr->name, literal: true);
            if ($class !== 'self') {
                $staticCallTarget = $this->getLocalClassEntryPtr($resolvedClass);
            }
            $fn = 'php::concat({' . $this->identifierToStr($expr->class) . ', "::", ' . $staticCallMethod . '})';
            $placeHolder = $fn;
            if ($staticCallTarget !== '') {
                $directStaticCall = true;
            } else {
                // `self::$method()` carries a lexical lookup class and a
                // potentially different late-bound called scope. Keep the
                // existing scoped callable resolution until the lookup class
                // and called scope can both be represented explicitly.
                $cacheCallable = true;
            }
        } else {
            if ($class === 'self') {
                $class = $this->getFullClassName();
                $self = true;
            } elseif ($this->isStdClassExpr($expr->class)) {
                return $this->parseStdCall($expr);
            } else {
                $class = $this->getNamespacedClassName($class);
            }

            _do_call:
            if ($this->isNativePointerClass($class)) {
                return $this->parseNativeScopedCall($expr, $class, $self);
            }
            $method = $this->parseIdentifier($expr->name);
            if ($canUseDirectCallScope && !$this->debug && !$this->isWasiTarget() && !$this->isNanoMode()
                && strcasecmp(ltrim($class, '\\'), 'WeakReference') === 0 && strcasecmp($method, 'create') === 0
                && count($expr->args) === 1 && ($arg = $expr->args[0]) instanceof Node\Arg
                && !$arg->name && !$arg->unpack && !$arg->byRef && $arg->value instanceof Expr\Variable
                && $this->isPureCompositionValue($arg->value, Type::OBJECT)
                && !$this->isNativeObjectVar($this->parseIdentifier($arg->value))) {
                $expr->setAttribute('weakReferenceFactory', true);
                return 'php::createWeakReference(' . $this->loopMethodPtr('WeakReference', 'create')
                    . ', ' . $this->parseExprAsValue($arg->value) . ')';
            }
            if ($canUseDirectCallScope && ($direct = $this->directEnumFrom($expr, $class, strcasecmp($method, 'tryFrom') === 0)) !== null) {
                return $direct;
            }
            if ($canUseDirectCallScope && !$this->classDef && !$this->debug && !$this->isWasiTarget()
                && strcasecmp(ltrim($class, '\\'), 'Closure') === 0 && strcasecmp($method, 'fromCallable') === 0
                && count($expr->args) === 1 && ($arg = $expr->args[0]) instanceof Node\Arg
                && !$arg->name && !$arg->unpack && !$arg->byRef && $arg->value instanceof Node\Scalar\String_
                && ($target = $this->literalIntegerLeaf($arg->value->value)) !== null) {
                $expr->setAttribute('literalClosureTarget', $target);
                return 'typephp_function_closure(' . $this->getFuncPtr($this->getFunction($target)->getNamespacedName()) . ')';
            }
            $rtFunc = $method;
            $rtClass = $class;
            if ($this->debug) {
                $this->addBeforeStmtLine($this->formatCppLineComment(
                    'Static Method Call: ',
                    $class . '::' . $method . '()'
                ));
            }

            if ($canUseDirectCallScope) {
                $callScope = [$this->genCharPtr($class, true), $this->genCharPtr($method)];
            }

            if ($callScope) {
                $nativeFunc = $this->getNativeMethod($expr, $class, $method);
                if ($nativeFunc) {
                    try {
                        if ($this->shouldUseDynamicCallForNativeArgs($nativeFunc, $expr->args)) {
                            return $this->genRuntimeFunctionCall(
                                $this->getClassEntryPtr($class) . ', ' . $this->getMethodPtr($class, $method),
                                $expr->args,
                                $method,
                                $class
                            );
                        }
                        $args = $this->parseNativeCallArgs($expr->args, $nativeFunc);
                        $expr->setAttribute('nativeCall', $nativeFunc);
                    } catch (PlaceHolder) {
                        return $this->genPlaceHolder($this->genArray($callScope));
                    }
                    // The implementation may be inherited from a file the caller never names.
                    $this->recordSymbolUse($this->file, $this->getNativeFunctionDependencySymbol($nativeFunc));
                    // When a method definition calls a current-class method via self::method(), the this_ pointer must still be passed
                    if ($this->methodDef and $self) {
                        $object = 'this_';
                    } else {
                        $object = $this->getCeWrapper($class);
                    }
                    if ($args) {
                        return self::PREFIX . $nativeFunc . '(' . $object . ', ' . $args . ')';
                    } else {
                        return self::PREFIX . $nativeFunc . '(' . $object . ')';
                    }
                }
            }

            // Reaching this fallback means no concrete native method was
            // proven above. Keep the callable dynamic so Zend can resolve a
            // runtime-defined method or __callStatic(). PHPX only caches real,
            // reusable handlers and never stores transient trampolines.
            $fn = $this->getLiteralString($class . '::' . $method);
            $placeHolder = $this->genArray($callScope);
            $cacheCallable = true;
        }

        if (empty($expr->args)) {
            if ($scopedStaticCall) {
                return 'php::callScoped(' . $fn . ', ' . $this->getCallableScopeExpr() . ')';
            }
            if ($directStaticCall) {
                return 'php::callStaticMethod(' . $staticCallTarget . ', ' . $staticCallMethod . ')';
            }
            if ($cacheCallable) {
                return 'typephp_call_cached(' . $fn . ', ' . $this->getFunctionCallCache() . ')';
            }
            return 'php::call(' . $fn . ')';
        }
        try {
            if ($scopedStaticCall) {
                return 'php::callScoped(' . $fn . ', ' . $this->getCallableScopeExpr() . ', '
                    . $this->parseCallArgs($expr->args, $rtFunc, $rtClass) . ')';
            }
            if ($directStaticCall) {
                return 'php::callStaticMethod(' . $staticCallTarget . ', ' . $staticCallMethod . ', '
                    . $this->parseCallArgs($expr->args, $rtFunc, $rtClass) . ')';
            }
            if ($cacheCallable) {
                return 'typephp_call_cached(' . $fn . ', ' . $this->getFunctionCallCache() . ', '
                    . $this->parseCallArgs($expr->args, $rtFunc, $rtClass) . ')';
            }
            return $this->genRuntimeFunctionCall($fn, $expr->args, $rtFunc, $rtClass);
        } catch (PlaceHolder) {
            return $this->genPlaceHolder($placeHolder);
        }
    }

}
