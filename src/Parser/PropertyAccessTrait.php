<?php
/**
 * This file is part of TypePHP.
 *
 * Lowers instance property reads, writes, hooks, references, and unset operations.
 */

namespace TypePhp\Parser;

use TypePhp\Type;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeAbstract;
use TypePhp\Entity\PropertyDef;
use TypePhp\Transform\PropertyHookLowering;
use TypePhp\Resolver\InstancePropertyFetchTarget;
use TypePhp\Resolver\NativePropertyAccess;
use TypePhp\Resolver\PropertyAccessResult;
use TypePhp\Resolver\PropertyAssignTypeInfo;
use TypePhp\Resolver\PropertyWriteTarget;
use TypePhp\Resolver\StaticPropertyFetchResolution;
use TypePhp\Resolver\StaticPropertyFetchTarget;
use TypePhp\Generator\Symbol;

trait PropertyAccessTrait
{
    /** Only the offset is invariant. PHPX checks the object and array on every access. */
    private function arrayPropertyIndexSite(Expr\ArrayDimFetch $expr, bool $read = false): ?string
    {
        if (!$expr->dim || $this->context->getMaterializedExpression($expr->dim) !== null
            || $this->context->getMaterializedExpression($expr) !== null
            || !($this->isNativeIntegerValue($expr->dim)
                || (!$this->noLiteralStrings && $this->isExactStringKey($expr->dim))
                || ($expr->dim instanceof Expr\Variable && $this->isPureCompositionValue($expr->dim, Type::STR)))) {
            return null;
        }
        $base = $expr->var;
        if ($base instanceof Expr\PropertyFetch && $base->var instanceof Expr\Variable && $base->var->name === 'this'
            && $base->name instanceof Node\Identifier && $this->classDef && !$this->classDef->trait
            && !$this->classDef->nativeObject && !$this->context->inClosure && !$this->functionDef?->generator
            && !$this->debug && !$this->isWasiTarget() && !$this->isNanoMode()
            && $this->context->getMaterializedExpression($base) === null
            && ($field = $this->findReadablePropertyDefinition($base)) !== null
            && $field->type === Type::ARRAY && !$field->nullable && !$field->typedArray && !$field->virtual
            && $field->isPublic() && !$field->isStatic() && !$field->getter && !$field->setter
            && !$field->isReadonly() && !$field->isPrivateSet() && !$field->isProtectedSet()) {
            $class = $this->getFullClassName();
            return 'this_, ' . $this->getLocalClassEntryPtr($class) . ', ' . $this->getPropertyOffset($class, $base->name->name);
        }
        if ($read && $base instanceof Expr\MethodCall && $base->name instanceof Node\Identifier
            && $base->var instanceof Expr\Variable && $this->context->getMaterializedExpression($base) === null) {
            $owner = $this->detectDeclaredClassOfExpr($base->var);
            if (!$this->hasClass($owner) || $this->isNativeObjectClass($owner)
                || ($base = $this->simplePropertyGetter($base, $owner, Type::ARRAY)) === null) {
                return null;
            }
        }
        return !$read && $base instanceof Expr\NullsafePropertyFetch ? null : $this->arrayPropertySite($base);
    }

    /** Probe only stable keys. A null pointer requests the original expression. */
    private function propertyDimensionProbe(Expr\ArrayDimFetch $read): ?string
    {
        if ($this->noLiteralStrings || !$this->canOptimizeRowBuiltins()) {
            return null;
        }
        $keys = [];
        $current = $read;
        do {
            $key = $current->dim;
            if (!$key || count($keys) >= 4 || $this->context->getMaterializedExpression($current) !== null
                || $this->context->getMaterializedExpression($key) !== null
                || $this->getTypedArrayAccessDefinition($current) !== null) {
                return null;
            }
            if (!$this->isExactStringKey($key) && !$this->isNativeIntegerValue($key) && !$this->isComputedNativeInteger($key)
                && !($key instanceof Expr\Variable && $this->isPureCompositionValue($key, Type::STR))) {
                return null;
            }
            $keys[] = $key;
            $current = $current->var;
        } while ($current instanceof Expr\ArrayDimFetch);
        if (!$current instanceof Expr\PropertyFetch && !$current instanceof Expr\NullsafePropertyFetch) {
            return null;
        }
        $child = $current->var instanceof Expr\PropertyFetch || $current->var instanceof Expr\NullsafePropertyFetch
            || $current->var instanceof Expr\MethodCall;
        $site = $child ? $this->chainedPropertySite($current, Type::ARRAY) : $this->arrayPropertySite($current);
        $dynamic = $site === null ? $this->indexedObjectField($current) : null;
        if ($dynamic === null && $site === null) {
            return null;
        }
        // Hoisting a literal allocates a local, so wait until the entire path is eligible.
        $args = [$dynamic !== null ? $dynamic[1] : $site];
        foreach (array_reverse($keys) as $part) {
            $value = $this->parseIdentifier($part);
            $args[] = $this->isExactStringKey($part) ? $this->literalStringPointer($value) : $value;
        }
        if ($dynamic !== null) {
            return $dynamic[0] . '.probeIndexAt(' . implode(', ', $args) . ')';
        }
        $probe = $child ? 'probeChildIndex' : 'probePropertyIndex';
        return 'php::detail::' . $probe . '(' . implode(', ', $args) . ')';
    }

    /** Both offsets must refer to the same stable CV on the same local object. */
    private function repeatedPropertyIndex(Expr\ArrayDimFetch $target, Expr $read): ?string
    {
        if (!$target->var instanceof Expr\PropertyFetch || !$target->dim instanceof Expr\Variable
            || !$read instanceof Expr\ArrayDimFetch || !$read->var instanceof Expr\PropertyFetch
            || !$read->dim instanceof Expr\Variable || $read->dim->name !== $target->dim->name
            || !$target->var->name instanceof Node\Identifier || !$read->var->name instanceof Node\Identifier
            || $target->var->name->name !== $read->var->name->name
            || !$target->var->var instanceof Expr\Variable || !$read->var->var instanceof Expr\Variable
            || $target->var->var->name !== $read->var->var->name || !$this->canOptimizeRowBuiltins()
            || !($this->isNativeIntegerValue($target->dim) || $this->isPureCompositionValue($target->dim, Type::STR))
            || $this->context->getMaterializedExpression($target) !== null
            || $this->context->getMaterializedExpression($target->dim) !== null
            || $this->context->getMaterializedExpression($read) !== null
            || $this->context->getMaterializedExpression($read->dim) !== null
            || $this->context->getMaterializedExpression($read->var) !== null
            || $this->context->getMaterializedExpression($read->var->var) !== null
            || ($site = $this->arrayPropertySite($target->var)) === null) {
            return null;
        }
        return $site . ', ' . $this->parseIdentifier($target->dim);
    }

    private function arrayPropertySite(Expr $property): ?string
    {
        return $this->plainLoopPropertySite($property, Type::ARRAY);
    }

    private function nullableIntegerSite(Expr\PropertyFetch $field): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || ($site = $this->integerCoalesceSite($field)) === null
            || !($def = $this->findReadablePropertyDefinition($field))
            || $def->isReadonly() || $def->isPrivateSet() || $def->isProtectedSet()
            || !in_array($def->typeStr, ['?int', 'int|null', 'null|int'], true)) {
            return null;
        }
        return $site;
    }

    private function plainLoopPropertySite(Expr $property, string $type): ?string
    {
        $class = $this->plainLoopPropertyClass($property, $type);
        return $class === null ? null : $this->parseIdentifier($property->var) . ', ' . $this->loopPropertySite($class, $property);
    }

    /** Check a candidate without allocating cache slots for a rejected expression. */
    private function plainLoopPropertyClass(Expr $property, string $type): ?string
    {
        if (!$this->context->inContinuableLoop || $this->debug || $this->isWasiTarget()
            || $this->context->inClosure || $this->functionDef?->generator || !$this->allowLocalClassEntryHoisting
            || !($property instanceof Expr\PropertyFetch || $property instanceof Expr\NullsafePropertyFetch)
            || !$property->name instanceof Node\Identifier
            || !$property->var instanceof Expr\Variable || !$this->isPureCompositionValue($property->var, Type::OBJECT)
            || $this->context->getMaterializedExpression($property) !== null
            || $this->context->getMaterializedExpression($property->var) !== null) {
            return null;
        }
        $class = $this->detectClassOfExpr($property->var);
        if (!$this->hasClass($class) || $this->isNativeObjectClass($class)) {
            return null;
        }
        $field = $this->findReadablePropertyDefinition($property);
        if (!$field || !$field->isPublic() || $field->isStatic() || $field->isReadonly()
            || $field->isPrivateSet() || $field->isProtectedSet() || $field->virtual || ($field->nullable && $type !== Type::OBJECT)
            || $field->getter !== null || $field->setter !== null || $field->typedArray || $field->type !== $type) {
            return null;
        }
        return $class;
    }

    private function loopPropertySite(string $class, Expr\PropertyFetch|Expr\NullsafePropertyFetch $property): string
    {
        $offset = $this->getPropertyOffset($class, $property->name->toString());
        if (!isset($this->context->loopPropertyOffsets[$offset])) {
            $slot = $this->addTmpVar('const uint32_t');
            $this->context->localVarInitializers[$slot] = $offset;
            $this->context->loopPropertyOffsets[$offset] = $slot;
        }
        return $this->getLocalClassEntryPtr($class) . ', ' . $this->context->loopPropertyOffsets[$offset];
    }

    /** Re-read each link on every use, including the current static property value. */
    private function indexedReceiverProbe(Expr $receiver, int $depth = 0): ?string
    {
        if ($depth > 3 || $this->context->getMaterializedExpression($receiver) !== null) {
            return null;
        }
        if ($receiver instanceof Expr\StaticPropertyFetch && $receiver->class instanceof Node\Name
            && $receiver->name instanceof Node\VarLikeIdentifier && $this->canOptimizeRowBuiltins()
            && $this->resolveNativeStaticPropertyFetch($receiver)?->nativeProperty
            && ($def = $this->getNativePropertyDef($receiver)) && $def->isStatic() && $def->isPublic()
            && $def->type === Type::OBJECT && !$this->isNativeObjectClass($def->class)) {
            return $this->parseNativeStaticPropertyFetch($receiver) . '.unwrap_ptr()';
        }
        if ($receiver instanceof Expr\ArrayDimFetch && $receiver->var instanceof Expr\PropertyFetch
            && $this->detectClassOfExpr($receiver) === '') {
            return $this->propertyDimensionProbe($receiver);
        }
        if ($receiver instanceof Expr\PropertyFetch
            && ($site = $this->indexedObjectField($receiver, $depth + 1)) !== null) {
            return $site[0] . '.objectLink(' . $site[1] . ')';
        }
        return null;
    }

    /** Compare replayable receivers before allocating separate cache slots for their members. */
    private function sameIndexedReceiver(Expr $a, Expr $b): bool
    {
        if ($a instanceof Expr\PropertyFetch && $b instanceof Expr\PropertyFetch
            && $a->name instanceof Node\Identifier && $b->name instanceof Node\Identifier
            && $a->name->name === $b->name->name && $this->context->getMaterializedExpression($a) === null
            && $this->context->getMaterializedExpression($b) === null) {
            return $this->sameIndexedReceiver($a->var, $b->var);
        }
        return (($a instanceof Expr\ArrayDimFetch && $b instanceof Expr\ArrayDimFetch)
            || ($a instanceof Expr\StaticPropertyFetch && $b instanceof Expr\StaticPropertyFetch))
            && ($probe = $this->indexedReceiverProbe($a)) !== null && $probe === $this->indexedReceiverProbe($b);
    }

    /** @return array{string, string}|null Cache and lookup arguments for an object in an array property. */
    private function indexedObjectField(Expr\PropertyFetch|Expr\NullsafePropertyFetch $field, int $depth = 0): ?array
    {
        if ($this->class || $this->noLiteralStrings || !$this->canOptimizeRowBuiltins()
            || !$field->name instanceof Node\Identifier || $this->context->getMaterializedExpression($field) !== null
            || ($item = $this->indexedReceiverProbe($field->var, $depth)) === null) {
            return null;
        }
        // Identical paths share a bounded two-class cache. The PHPX probe still
        // validates the receiver, handlers and current slot type at each use.
        $path = $item . ', ' . $this->loopStringLiteral($this->getLiteralString($field->name->toString()));
        $cache = $this->context->indexedPropertyCaches[$path] ??= $this->localLoopCallCache('php::IntegerPropertyCache');
        return $cache === null ? null : [$cache, $path];
    }

    /** @return array{string, string}|null */
    private function integerPropertyArraySite(Expr\PropertyFetch|Expr\NullsafePropertyFetch $expr): ?array
    {
        $item = $expr->var;
        if ($this->class || $this->debug || $this->isWasiTarget() || $this->noLiteralStrings
            || !$this->context->inContinuableLoop || !$expr->name instanceof Node\Identifier
            || !$item instanceof Expr\ArrayDimFetch || !$item->var instanceof Expr\Variable
            || !$item->dim || !$this->isPureNativeIntegerExpression($item->dim)
            || $this->context->getMaterializedExpression($expr) !== null
            || $this->context->getMaterializedExpression($item) !== null
            || $this->context->getMaterializedExpression($item->var) !== null
            || !$this->isPureCompositionValue($item->var, Type::ARRAY)
            || $this->getTypedArrayAccessDefinition($item) !== null || $this->detectClassOfExpr($item) !== ''
            || ($cache = $this->localLoopCallCache('php::IntegerPropertyCache')) === null) {
            return null;
        }
        return [$cache, $this->parseIdentifier($item->var) . ', ' . $this->parseIdentifier($item->dim)
            . ', ' . $this->getLiteralString($expr->name->toString())];
    }

    /** @return array{string, string, string}|null */
    private function integerPropertySite(Expr\PropertyFetch $expr, bool $read = false): ?array
    {
        if ($this->class || $this->isWasiTarget() || !$this->context->inContinuableLoop || $this->debug
            || !$expr->var instanceof Expr\Variable || !is_string($expr->var->name)
            || $this->context->getMaterializedExpression($expr) !== null
            || $this->context->getMaterializedExpression($expr->name) !== null
            || $this->context->getMaterializedExpression($expr->var) !== null) {
            return null;
        }
        if ($expr->name instanceof Node\Identifier) {
            $field = $this->getNativePropertyDef($expr);
            if ($this->noLiteralStrings || (!$field && $this->propertyProbeReceiver($expr) === null)) {
                return null;
            }
            // Unknown receivers use the same checked offset lookup. A readonly
            // slot may be read after initialization, never written directly.
            if ($field && (!$field->isPublic() || $field->isStatic() || $field->nullable
                || $field->type !== Type::INT || $field->getter !== null || $field->setter !== null
                || $field->virtual || ($field->isReadonly() ? !$read : $this->getNativePropertyVar($expr) !== null))) {
                return null;
            }
            $member = $this->getLiteralString($expr->name->toString());
        } elseif ($expr->name instanceof Expr\Variable && $this->isPureCompositionValue($expr->name, Type::STR)
            && $this->context->getConstantLiteral($expr->name->name) === null) {
            $member = $this->parseIdentifier($expr->name);
        } else {
            return null;
        }
        $object = $this->parseIdentifier($expr->var);
        if (!$this->hasLocalVar($object) || $this->isNativeObjectVar($object)
            || $this->hasScopeGlobalVar($object) || $this->hasStaticVar($object)
            || !in_array($this->getRawVarType($object), [Type::OBJECT, Type::VAR], true)
            || ($cache = $this->localLoopCallCache('php::IntegerPropertyCache')) === null) {
            return null;
        }
        return [$cache, $object, $member];
    }

    /** The caller must guard the exact receiver class before bypassing dispatch. */
    private function simpleGetterResult(Expr\MethodCall|Expr\NullsafeMethodCall $base, string $owner, string $type): ?Expr
    {
        if (!$base->name instanceof Node\Identifier || $this->context->getMaterializedExpression($base) !== null) {
            return null;
        }
        $class = $this->getClass($owner);
        $name = $base->name->toString();
        if ($base->args || $base->getAttribute('typephpAsync') || $class->extends !== '' || $class->usedTraits
            || $class->trait || !$class->hasMethod($name) || str_starts_with($name, '__')) {
            return null;
        }
        $method = $class->getMethod($name);
        $node = $method->node;
        if (!$node || !$node->isPublic() || $node->isStatic() || $node->byRef || $node->attrGroups
            || $node->params || !$node->stmts || count($node->stmts) !== 1
            || !$node->stmts[0] instanceof Node\Stmt\Return_
            || !$method->functionDef || $method->functionDef->stub) {
            return null;
        }
        // chainedPropertySite verifies the declared return class against the
        // backing property. The runtime probe only succeeds for an actual
        // object of that exact class. A null link still evaluates the call.
        $nullableObject = $type === Type::OBJECT && $node->returnType instanceof Node\NullableType
            && $node->returnType->type instanceof Node\Name && $method->functionDef->returnClass !== '';
        if ($method->functionDef->returnType !== $type || ($method->functionDef->returnTypeCheck && !$nullableObject)
            || $method->functionDef->containerReturn || $method->functionDef->hasMultiReturn()) {
            return null;
        }
        return $node->stmts[0]->expr;
    }

    private function simplePropertyGetter(Expr\MethodCall $base, string $owner, string $type): ?Expr\PropertyFetch
    {
        $read = $this->simpleGetterResult($base, $owner, $type);
        if (!$read instanceof Expr\PropertyFetch || !$read->name instanceof Node\Identifier
            || !$read->var instanceof Expr\Variable || $read->var->name !== 'this') {
            return null;
        }
        return new Expr\PropertyFetch($base->var, $read->name);
    }

    /** A literal null return short-circuits the rest of a nullsafe chain. */
    private function nullsafeGetterMiss(Expr $read): ?string
    {
        if ($read instanceof Expr\NullsafePropertyFetch && $read->name instanceof Node\Identifier
            && $this->context->getMaterializedExpression($read) === null) {
            return $this->nullsafeGetterMiss($read->var);
        }
        if (!$read instanceof Expr\NullsafeMethodCall || !($base = $read->var) instanceof Expr\MethodCall
            || !$base->var instanceof Expr\Variable || $this->class || !$this->allowLocalClassEntryHoisting
            || $this->context->inClosure || $this->functionDef?->generator
            || !$this->isPureCompositionValue($base->var, Type::OBJECT)) {
            return null;
        }
        $owner = $this->detectDeclaredClassOfExpr($base->var);
        if (!$this->hasClass($owner) || $this->isNativeObjectClass($owner)
            || !($property = $this->simplePropertyGetter($base, $owner, Type::OBJECT))
            || !($link = $this->findReadablePropertyDefinition($property)) || !$link->class
            || !$this->hasClass($link->class) || $this->isNativeObjectClass($link->class)
            || $this->getClass($owner)->getMethod($base->name->name)->functionDef->returnClass !== $link->class
            || !($result = $this->simpleGetterResult($read, $link->class, Type::OBJECT))
            || !$result instanceof Expr\ConstFetch || !$this->isNullExpr($result)
            || !$this->getClass($link->class)->getMethod($read->name->name)->node->returnType instanceof Node\NullableType
            || ($site = $this->plainLoopPropertySite($property, Type::OBJECT)) === null) {
            return null;
        }
        return 'typephp_exact_child(' . $site . ', ' . $this->getLocalClassEntryPtr($link->class) . ')';
    }

    private function integerGetterChain(Expr\NullsafeMethodCall $call): ?string
    {
        $owner = $this->detectDeclaredClassOfExpr($call->var);
        if (!$this->hasClass($owner) || $this->isNativeObjectClass($owner) || $call->getAttribute('typephpAsync')) {
            return null;
        }
        $getter = new Expr\MethodCall($call->var, $call->name, $call->args);
        $read = $this->simplePropertyGetter($getter, $owner, Type::INT);
        return $read ? $this->chainedPropertySite($read, Type::INT, $owner) : null;
    }

    /** Check the exact class at each link, including the owner of a folded getter. */
    private function chainedPropertySite(
        Expr\PropertyFetch|Expr\NullsafePropertyFetch $expr,
        string $type = Type::INT,
        string $getterOwner = '',
    ): ?string
    {
        $base = $expr->var;
        $outer = null;
        if ($type === Type::INT && ($base instanceof Expr\PropertyFetch || $base instanceof Expr\NullsafePropertyFetch)
            && ($base->var instanceof Expr\PropertyFetch || $base->var instanceof Expr\NullsafePropertyFetch)) {
            $outer = $base;
            $base = $base->var;
        }
        if ($this->class || !$this->canOptimizeRowBuiltins() || !$this->allowLocalClassEntryHoisting
            || !$this->context->inContinuableLoop || $this->context->inClosure || $this->functionDef?->generator
            || $expr->getAttribute('ordinaryChildAccess') || !$expr->name instanceof Node\Identifier
            || (!$base instanceof Expr\PropertyFetch && !$base instanceof Expr\NullsafePropertyFetch && !$base instanceof Expr\MethodCall)
            || !$base->name instanceof Node\Identifier || !$base->var instanceof Expr\Variable
            || !$this->isPureCompositionValue($base->var, Type::OBJECT)
            || $this->context->getMaterializedExpression($expr) !== null
            || $this->context->getMaterializedExpression($base) !== null
            || $this->context->getMaterializedExpression($base->var) !== null) {
            return null;
        }
        $owner = $this->detectDeclaredClassOfExpr($base->var);
        if (!$this->hasClass($owner) || $this->isNativeObjectClass($owner)) {
            return null;
        }
        $property = $base;
        if ($base instanceof Expr\MethodCall) {
            $property = $this->simplePropertyGetter($base, $owner, Type::OBJECT);
            if (!$property) {
                return null;
            }
            $method = $this->getClass($owner)->getMethod($base->name->toString());
        }
        $link = $this->findReadablePropertyDefinition($property);
        if (!$link || !$link->isPublic() || $link->isStatic() || $link->virtual || $link->getter !== null
            || $link->setter !== null || $link->type !== Type::OBJECT || !$link->class
            || !$this->hasClass($link->class) || $this->isNativeObjectClass($link->class)
            || ($base instanceof Expr\MethodCall && $method->functionDef->returnClass !== $link->class)) {
            return null;
        }
        $site = $this->parseIdentifier($base->var) . ', ' . $this->loopPropertySite($owner, $property);
        $child = $this->getClass($link->class);
        if ($outer !== null) {
            if (!$outer->name instanceof Node\Identifier || !$child->hasProperty($outer->name->name)
                || $this->context->getMaterializedExpression($outer) !== null) {
                return null;
            }
            $next = $child->getProperty($outer->name->name);
            if (!$next->isPublic() || $next->isStatic() || $next->virtual || $next->getter || $next->setter
                || $next->type !== Type::OBJECT || !$next->class || !$this->hasClass($next->class)
                || $this->isNativeObjectClass($next->class)) {
                return null;
            }
            $site .= ', ' . $this->loopPropertySite($link->class, $outer);
            $link = $next;
        }
        if ($getterOwner !== '' && $getterOwner !== $link->class) {
            return null;
        }
        // The slot can be declared on a parent. Keep the exact receiver
        // guard and resolve overrides against the child's effective property.
        $field = $this->createPropertyAccessResolver()->findReadableProperty(
            $link->class, $expr->name->toString(), '', false,
        );
        if (!$field || !$field->isPublic() || $field->isStatic() || $field->isReadonly() || $field->isPrivateSet()
            || $field->isProtectedSet() || $field->virtual || $field->getter !== null || $field->setter !== null
            || $field->typedArray) {
            return null;
        }
        // Every integer consumer checks the actual tag, including nullable
        // slots. A null value must take the ordinary path for writes and ++/--.
        if ($field->nullable ? ($type !== Type::INT || !in_array($field->typeStr, ['?int', 'int|null', 'null|int'], true))
            : $field->type !== $type) {
            return null;
        }
        return $site . ', ' . $this->loopPropertySite($link->class, $expr);
    }

    /** Only plain declared fields may participate in a replayable arithmetic expression. */
    private function integerPropertyProbe(Expr\PropertyFetch|Expr\NullsafePropertyFetch $read): ?string
    {
        if (!$read->var instanceof Expr\Variable) {
            $chain = $this->chainedPropertySite($read);
            return $chain === null ? null : 'php::detail::probeChildProperty<false>(' . $chain . ')';
        }
        if (!$this->canOptimizeRowBuiltins() || !$this->allowLocalClassEntryHoisting || $this->class
            || $this->context->inClosure || $this->functionDef?->generator || !$read->name instanceof Node\Identifier
            || !$this->isPureCompositionValue($read->var, Type::OBJECT)
            || $this->context->getMaterializedExpression($read) !== null
            || $this->context->getMaterializedExpression($read->var) !== null
            || !($field = $this->findReadablePropertyDefinition($read))
            || !$field->isPublic() || $field->isStatic() || !in_array($field->type, [Type::INT, Type::VAR], true)
            || $field->virtual || $field->typedArray
            || $field->getter !== null || $field->setter !== null) {
            return null;
        }
        $class = $this->detectDeclaredClassOfExpr($read->var);
        if (!$this->hasClass($class) || $this->isNativeObjectClass($class)) {
            return null;
        }
        return 'php::detail::plainProperty<false>(' . $this->parseIdentifier($read->var) . '.const_ptr(), '
            . $this->loopPropertySite($class, $read) . ')';
    }

    private function propertyProbeReceiver(NodeAbstract $expr): ?string
    {
        if (!$expr instanceof Expr\PropertyFetch || !$expr->name instanceof Node\Identifier
            || !$expr->var instanceof Expr\Variable || !is_string($expr->var->name)
            || $this->classDef?->trait || $this->classDef?->nativeObject
            || $this->isWasiTarget() || $this->isSuperGlobal($expr->var->name)
            || $this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        $receiver = $this->parseIdentifier($expr->var);
        if (!$this->isPlainMixedLocal($expr->var, $receiver)
            || $this->detectDeclaredClassOfExpr($expr->var) !== '') {
            return null;
        }
        return $receiver;
    }

    /** A cache site must have one literal name and one lexical scope. */
    protected function propertyProbeArguments(NodeAbstract $expr): ?string
    {
        $receiver = $this->propertyProbeReceiver($expr);
        if ($receiver === null) {
            return null;
        }
        return $receiver . ', ' . $this->propertyProbeMember($expr->name);
    }

    private function propertyProbeMember(Node\Identifier $name): string
    {
        $cache = $this->localLoopCallCache('php::PropertyCacheSlot') ?? $this->getPropertyAccessCache();
        return $this->getLiteralString($name->toString()) . ', ' . $this->getLexicalPropertyScope() . ', ' . $cache;
    }

    private function emitDeclaredScalarPropertyWrite(Expr $left, Expr $right, string $value, PropertyDef $property): ?string
    {
        if (!$left instanceof Expr\PropertyFetch || !$this->isVarExpr($left->var)
            || !$this->isIdExpr($left->name) || !$this->isNativePropertyAccess($left)
            || $this->getNativePropertyVar($left) !== null
            || !in_array($property->type, [Type::BOOL, Type::FLOAT], true)
            || $property->nullable || $property->isStatic() || $property->isReadonly()
            || $property->getter !== null || $property->setter !== null || $property->virtual
            || $this->shouldMaterializeOrderedOperand($right)) {
            return null;
        }
        $storage = $this->getNativeScalarOperandType($right, $value);
        if ($storage !== $property->type && !($property->type === Type::FLOAT && $storage === Type::INT)) {
            return null;
        }
        $object = $this->parseIdentifier($left->var);
        $class = $this->detectDeclaredClassOfExpr($left->var);
        if ($class === '' || $this->isNativeObjectClass($class) || $this->usesTraitPropertyScope($object)
            || $this->hasScopeGlobalVar($object) || $this->hasStaticVar($object)
            || ($object !== 'this_' && $this->getRawVarType($object) !== Type::OBJECT)) {
            return null;
        }
        $offset = $this->getPropertyIdentifier($left, $left->var, $left->name);
        $value = $this->convertNativePropertyWriteExpr($property->type, $storage, $value);
        $helper = $property->type === Type::BOOL ? 'typephp_write_bool_property' : 'typephp_write_float_property';
        return $helper . '(' . $object . ', ' . $offset . ', ' . $this->getClassEntryPtr($class)
            . ', ' . $this->getLexicalPropertyScope() . ', ' . $value . ')';
    }

    /**
     * Resolve a direct TypePHP magic-property body only for an exact, simple
     * compiled class. The runtime helper still rechecks handlers, lazy state,
     * declared/dynamic properties, and Zend's recursion guard before calling
     * this function; otherwise it falls back to the standard handler.
     *
     * @return array{function: string, classEntry: string}|null
     */
    private function resolveDirectMagicPropertyAccess(
        Expr\PropertyFetch $expr,
        string $object,
        string $magicMethod,
        bool $integerWrite = false,
    ): ?array {
        if (!$this->isIdExpr($expr->name)
            || !$this->isVarExpr($expr->var)
            || $this->getVarType($object) !== Type::OBJECT
        ) {
            return null;
        }

        $class = $this->detectClassOfExpr($expr->var);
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
        if ($exactClass === null
            || strcasecmp(ltrim($exactClass, '\\'), ltrim($class, '\\')) !== 0
            || !$this->hasClass($exactClass)
        ) {
            return null;
        }

        $classDef = $this->getClass($exactClass);
        $property = $this->parseIdentifier($expr->name);
        // Keep the first implementation deliberately narrow. An internal or
        // compiled parent may install custom object handlers; inherited magic
        // methods also need a different generated receiver ABI.
        if ($classDef->extends !== ''
            || $classDef->nativeObject
            || $classDef->trait
            || $classDef->hasProperty($property)
            || !$classDef->hasMethod($magicMethod)
        ) {
            return null;
        }

        $method = $classDef->getMethod($magicMethod);
        if ($method->functionDef === null
            || $method->functionDef->returnsByRef
        ) {
            return null;
        }
        if ($magicMethod === '__set') {
            // Direct calls bypass the Zend parameter binder. A typed setter
            // needs a proven matching operand even for an exact receiver.
            $argument = $method->functionDef->argInfoList[1] ?? null;
            if (!$argument || $argument->byRef || $argument->variadic
                || !(($argument->type === Type::VAR && ($argument->undeclared || $argument->explicitMixed))
                    || ($integerWrite && $argument->type === Type::INT))) {
                return null;
            }
        }
        $nativeFunction = $this->getNativeName(
            $magicMethod,
            $classDef->namespace,
            $classDef->name,
        );
        if (!$this->hasFunction($nativeFunction)) {
            return null;
        }

        $this->recordSymbolUse($this->file, $this->getNativeFunctionDependencySymbol($nativeFunction));
        return [
            'function' => self::PREFIX . $nativeFunction,
            'classEntry' => $this->getLocalClassEntryPtr($exactClass),
        ];
    }

    private function directMagicIsset(Expr\PropertyFetch $expr): ?string
    {
        if ($this->isWasiTarget() || $this->classDef?->trait || !$expr->var instanceof Expr\Variable
            || !is_string($expr->var->name) || $this->isSuperGlobal($expr->var->name)
            || $this->context->getMaterializedExpression($expr) !== null
            || $this->context->getMaterializedExpression($expr->var) !== null) {
            return null;
        }
        $object = $this->parseIdentifier($expr->var);
        if (!$this->hasVar($object) || $this->isNativeObjectVar($object)) {
            return null;
        }
        $direct = $this->resolveDirectMagicPropertyAccess($expr, $object, '__isset');
        if ($direct === null) {
            return null;
        }
        $cache = $this->localLoopCallCache('php::PropertyCacheSlot') ?? $this->getPropertyAccessCache();
        return 'typephp_isset_magic_property_direct(' . $object . ', ' . $this->getLiteralString($expr->name->name)
            . ', ' . $direct['classEntry'] . ', ' . $this->getLexicalPropertyScope() . ', ' . $cache
            . ', ' . $direct['function'] . ')';
    }

    protected function usesTraitPropertyScope(string $object): bool
    {
        return $this->classDef?->trait && $object === 'this_';
    }

    protected function emitDynamicPropertyRead(string $object, string $property, ?string $cache = null): string
    {
        if ($cache === null && !$this->class) {
            return "{$object}.getProperty({$property})";
        }
        return $this->emitDynamicPropertySlotRead($object, $property, false, $cache);
    }

    protected function emitDynamicPropertySlotRead(
        string $object,
        string $property,
        bool $update,
        ?string $cache = null,
    ): string {
        $mode = $this->escapeAttrMode($update);
        if ($cache !== null && !$this->usesTraitPropertyScope($object)) {
            return 'typephp_read_property_cached(' . $object . ', ' . $property . ', ' . $mode . ', ' . $cache . ')';
        }
        if ($this->class) {
            return 'typephp_read_property_scoped('
                . $object . ', ' . $property . ', ' . $this->getLexicalPropertyScope() . ', ' . $mode . ')';
        }
        return "{$object}.attr({$property}, {$mode})";
    }

    private function getLexicalPropertyScope(): string
    {
        if ($this->classDef?->trait !== null) {
            return 'php::FakeScopeGuard::current()';
        }
        return $this->class ? $this->getLocalClassEntryPtr($this->getFullClassName()) : 'nullptr';
    }

    protected function emitDynamicPropertyWrite(
        string $object,
        string $property,
        string $value,
        ?string $cache = null,
    ): string
    {
        $scope = $this->usesTraitPropertyScope($object)
            ? 'php::FakeScopeGuard::current()'
            : ($this->class ? $this->getLocalClassEntryPtr($this->getFullClassName()) : 'nullptr');
        if ($cache !== null && !$this->usesTraitPropertyScope($object)) {
            return 'typephp_write_property_cached('
                . $object . ', ' . $property . ', ' . $value . ', ' . $scope . ', ' . $cache . ')';
        }
        return 'typephp_write_property_scoped('
            . $object . ', ' . $property . ', ' . $value . ', ' . $scope . ')';
    }

    protected function emitDynamicPropertyTargetRead(PropertyWriteTarget $target, ?string $cache = null): string
    {
        $this->assertDynamicPropertyTarget($target);

        return $this->emitDynamicPropertyRead(
            $target->getDynamicObjectExpr(),
            $target->getDynamicPropertyExpr(),
            $cache,
        );
    }

    protected function emitDynamicPropertyTargetWrite(
        PropertyWriteTarget $target,
        string $value,
        ?string $cache = null,
    ): string
    {
        $this->assertDynamicPropertyTarget($target);

        return $this->emitDynamicPropertyWrite(
            $target->getDynamicObjectExpr(),
            $target->getDynamicPropertyExpr(),
            $value,
            $cache,
        );
    }

    protected function emitDynamicPropertyTargetUnset(PropertyWriteTarget $target): string
    {
        $this->assertDynamicPropertyTarget($target);

        return $target->getDynamicObjectExpr() . '.unsetProperty(' . $target->getDynamicPropertyExpr() . ')';
    }

    protected function emitDynamicPropertyTargetAppendArray(
        PropertyWriteTarget $target,
        string $value,
        ?string $cache = null,
    ): string
    {
        $this->assertDynamicPropertyTarget($target);

        return $this->emitDynamicPropertyAppendArray(
            $target->getDynamicObjectExpr(),
            $target->getDynamicPropertyExpr(),
            $value,
            $cache,
        );
    }

    protected function emitDynamicPropertyTargetUpdateArray(
        PropertyWriteTarget $target,
        string $dim,
        string $value,
        ?string $cache = null,
    ): string
    {
        $this->assertDynamicPropertyTarget($target);

        return $this->emitDynamicPropertyUpdateArray(
            $target->getDynamicObjectExpr(),
            $target->getDynamicPropertyExpr(),
            $dim,
            $value,
            $cache,
        );
    }

    protected function canEmitDynamicPropertyTarget(?PropertyWriteTarget $target): bool
    {
        return $target !== null && $target->isDynamicObjectProperty();
    }

    protected function emitDynamicPropertyFetchRead(Expr\PropertyFetch $expr, ?PropertyWriteTarget $target = null): string
    {
        $cache = $this->isIdExpr($expr->name) && !$this->isNativePropertyAccess($expr)
            ? $this->getPropertyAccessCache()
            : null;
        if ($this->canEmitDynamicPropertyTarget($target)) {
            return $this->emitDynamicPropertyTargetRead($target, $cache);
        }

        return $this->emitDynamicPropertyRead(
            $this->parseIdentifier($expr->var),
            $this->propertyNameToStr($expr->name, literal: true),
            $cache,
        );
    }

    protected function emitDynamicPropertyFetchWrite(
        Expr\PropertyFetch $expr,
        string $value,
        ?PropertyWriteTarget $target = null,
        bool $integerWrite = false,
    ): string {
        $cache = $this->isIdExpr($expr->name) && !$this->isNativePropertyAccess($expr)
            ? ($this->localLoopCallCache('php::PropertyCacheSlot') ?? $this->getPropertyAccessCache())
            : null;
        $object = $this->canEmitDynamicPropertyTarget($target)
            ? $target->getDynamicObjectExpr()
            : $this->parseIdentifier($expr->var);
        if ($this->callbackPropertySignature($expr) !== null) {
            $member = $this->propertyNameToStr($expr->name, literal: true);
            return 'typephp_write_checked_callback(' . $object . ', ' . $member . ', ' . $value . ', '
                . $this->getLexicalPropertyScope() . ')';
        }
        $direct = $cache !== null && ($integerWrite || ($this->hasVar($value) && $this->getVarType($value) === Type::VAR))
            ? $this->resolveDirectMagicPropertyAccess($expr, $object, '__set', $integerWrite)
            : null;
        if ($direct !== null) {
            $property = $this->propertyNameToStr($expr->name, literal: true);
            $scope = $this->class
                ? $this->getLocalClassEntryPtr($this->getFullClassName())
                : 'nullptr';
            return 'typephp_write_magic_property_direct('
                . $object . ', ' . $property . ', ' . $value . ', ' . $scope . ', '
                . $direct['classEntry'] . ', ' . $cache . ', ' . $direct['function'] . ')';
        }
        if ($this->canEmitDynamicPropertyTarget($target)) {
            return $this->emitDynamicPropertyTargetWrite($target, $value, $cache);
        }

        return $this->emitDynamicPropertyWrite(
            $object,
            $this->propertyNameToStr($expr->name, literal: true),
            $value,
            $cache,
        );
    }

    protected function getDynamicPropertyFetchObjectExpr(Expr\PropertyFetch $expr, ?PropertyWriteTarget $target = null): string
    {
        if ($this->canEmitDynamicPropertyTarget($target)) {
            return $target->getDynamicObjectExpr();
        }

        return $this->parseIdentifier($expr->var);
    }

    protected function emitDynamicPropertyFetchUnset(Expr\PropertyFetch $expr, ?PropertyWriteTarget $target = null): string
    {
        if ($this->canEmitDynamicPropertyTarget($target)) {
            return $this->emitDynamicPropertyTargetUnset($target);
        }

        return $this->parseIdentifier($expr->var) . '.unsetProperty(' . $this->propertyNameToStr($expr->name, literal: true) . ')';
    }

    protected function emitDynamicPropertyFetchAppendArray(Expr\PropertyFetch $expr, string $value, ?PropertyWriteTarget $target = null): string
    {
        if ($this->isNativePropertyAccess($expr)) {
            return $this->parseWritableIdentifier($expr) . ".newItem() = {$value}";
        }
        if ($this->canEmitDynamicPropertyTarget($target)) {
            return $this->emitDynamicPropertyTargetAppendArray(
                $target,
                $value,
                $this->isIdExpr($expr->name) ? $this->getPropertyAccessCache() : null,
            );
        }

        return $this->emitDynamicPropertyAppendArray(
            $this->parseIdentifier($expr->var),
            $this->propertyNameToStr($expr->name, literal: true),
            $value,
            $this->isIdExpr($expr->name) ? $this->getPropertyAccessCache() : null,
        );
    }

    protected function emitDynamicPropertyFetchUpdateArray(Expr\PropertyFetch $expr, string $dim, string $value, ?PropertyWriteTarget $target = null): string
    {
        if ($this->isNativePropertyAccess($expr)) {
            return $this->parseWritableIdentifier($expr) . ".item({$dim}, true) = {$value}";
        }
        if ($this->canEmitDynamicPropertyTarget($target)) {
            return $this->emitDynamicPropertyTargetUpdateArray(
                $target,
                $dim,
                $value,
                $this->isIdExpr($expr->name) ? $this->getPropertyAccessCache() : null,
            );
        }

        return $this->emitDynamicPropertyUpdateArray(
            $this->parseIdentifier($expr->var),
            $this->propertyNameToStr($expr->name, literal: true),
            $dim,
            $value,
            $this->isIdExpr($expr->name) ? $this->getPropertyAccessCache() : null,
        );
    }

    protected function emitDynamicPropertyAppendArray(
        string $object,
        string $property,
        string $value,
        ?string $cache = null,
    ): string
    {
        return $this->emitDynamicPropertySlotRead($object, $property, true, $cache) . ".newItem() = {$value}";
    }

    protected function emitDynamicPropertyUpdateArray(
        string $object,
        string $property,
        string $dim,
        string $value,
        ?string $cache = null,
    ): string
    {
        return $this->emitDynamicPropertySlotRead($object, $property, true, $cache) . ".item({$dim}, true) = {$value}";
    }

    protected function assertDynamicPropertyTarget(PropertyWriteTarget $target): void
    {
        if (!$target->isDynamicObjectProperty()) {
            $this->fatalError($target->node, 'Internal error: property write target is not a dynamic object property');
        }
    }

    protected function emitDynamicPropertyFetchRef(Expr\PropertyFetch $expr, NodeAbstract $errorNode): string
    {
        $receiverClass = $this->detectClassOfExpr($expr->var);
        if ($this->isNativeObjectClass($receiverClass)) {
            $this->assertNativeObjectReferenceForbidden($expr, $errorNode);
            return $this->parsePropertyFetch($expr) . '.toReference()';
        }

        // Reference diagnostics are more specific than the generic readonly
        // mutation error emitted by preparePropertyWriteTarget().
        $target = $this->preparePropertyWriteTarget($expr, true);
        if ($this->canEmitDynamicPropertyTarget($target)) {
            $object = $target->getDynamicObjectExpr();
            $property = $target->getDynamicPropertyExpr();
        } else {
            $object = $this->isVarExpr($expr->var) ? $this->parseIdentifier($expr->var) : $this->parseExpr($expr->var);
            $property = $this->propertyNameToStr($expr->name);
        }
        if ($this->isVarExpr($expr->var) && !$this->hasVar($object)) {
            $this->fatalError($errorNode, 'Undefined variable `$' . $object . '`');
        }

        $receiver = $this->parenthesizeOpenOperand($object);
        $scope = $this->getLexicalPropertyScope();

        $access = $this->getNativePropertyAccess($expr);
        if ($access !== null) {
            $definition = $access->getPropertyDef();
            if (!$definition->isReadonly()
                && !$definition->isPrivateSet()
                && !$definition->isProtectedSet()
                && !$definition->virtual
                && $definition->getter === null
                && $definition->setter === null
            ) {
                $fallbackName = $this->genCharPtr($access->resolution->property, true);
                return $receiver . '.attrRef(' . $access->offset . ', ' . $fallbackName . ', ' . $scope . ')';
            }
        }
        return $receiver . '.attrRef(' . $property . ', ' . $scope . ')';
    }

    protected function emitStaticPropertyFetchRef(Expr\StaticPropertyFetch $expr, NodeAbstract $errorNode): string
    {
        if ($this->nativeClassStaticProperty($expr) !== null) {
            $this->fatalError($expr, 'Native static properties cannot be bound to PHP references');
        }
        $resolution = $this->resolveNativeStaticPropertyFetch($expr);
        if ($this->isIdExpr($expr->name)) {
            $this->assertPropertySetVisibility($expr);
        }

        if ($resolution !== null) {
            $property = $this->propertyNameToStr($expr->name, literal: true);
            // Reference acquisition must run getStaticPropertyRef(): it
            // converts the live slot to IS_REFERENCE and attaches a typed
            // property's zend_property_info as a reference type source. The
            // ordinary value-slot cache deliberately does neither operation.
            if ($resolution->class !== null) {
                $classPtr = $this->getClassEntryPtr($resolution->class);
                return Symbol::getStaticPropertyRef() . '(' . $classPtr . ', ' . $property . ')';
            }
            if ($resolution->expression !== null) {
                // Dynamic target, e.g. `self` resolved through the called class inside a trait.
                return Symbol::getStaticPropertyRef() . '(' . $this->getCalledCeExpr() . ', ' . $property . ')';
            }
        }

        // Fully dynamic path: `static` keyword, dynamic class name, or dynamic property name.
        return $this->parseDynamicStaticPropertyFetch($expr, true);
    }


    /** Resolve AOT-only storage before considering Zend property slots. */
    protected function nativeClassStaticProperty(Expr\StaticPropertyFetch $expr): ?PropertyAccessResult
    {
        $access = $this->getNativePropertyAccess($expr);
        if ($access !== null) {
            return $access->getClassDef()->nativeObject ? $access->resolution : null;
        }
        $target = $this->resolveStaticPropertyFetchTarget($expr);
        if ($target?->class === null || !$this->isNativeObjectClass($target->class)) {
            return null;
        }
        $result = $this->resolveNativeStaticProperty($expr, $target->property, $target->class);
        if ($result === null) {
            $this->fatalError($expr, "Unknown Native static property `{$target->class}::\${$target->property}`");
        }
        $symbol = $this->nativeStaticPropertySymbol($result->classDef, $result->property);
        $expr->setAttribute('nativePropertyAccess', new NativePropertyAccess('get_' . $symbol . '()', $result));
        return $result;
    }

    protected function resolveNativeStaticPropertyFetch(Expr\StaticPropertyFetch $expr): ?StaticPropertyFetchResolution
    {
        $target = $this->resolveStaticPropertyFetchTarget($expr);
        if ($target === null) {
            return null;
        }
        if ($target->isDynamic()) {
            return new StaticPropertyFetchResolution(null, $target->dynamicExpression, false);
        }
        $class = $target->class;
        if ($class === null) {
            return null;
        }
        if ($this->isNativeObjectClass($class)) {
            $this->nativeClassStaticProperty($expr);
            return null;
        }
        $result = $this->resolveNativeStaticProperty($expr, $target->property, $class);
        if ($result !== null) {
            $expression = $this->applyNativePropertyAccessResult($expr, $result);
            return new StaticPropertyFetchResolution($class, $expression, true);
        }
        return null;
    }

    private function resolveStaticPropertyFetchTarget(Expr\StaticPropertyFetch $expr): ?StaticPropertyFetchTarget
    {
        if (!$this->isNameExpr($expr->class) or !$this->isIdExpr($expr->name)) {
            return null;
        }

        $class = $this->parseIdentifier($expr->class);
        $propertyName = $this->parseIdentifier($expr->name);
        if ($class === 'static') {
            return null;
        }
        if ($class === 'self') {
            if ($this->classDef->trait) {
                $expression = Symbol::getStaticProperty() . '(' . $this->getCalledCeExpr() . ', ' . $this->getLiteralString($propertyName) . ')';
                return new StaticPropertyFetchTarget($propertyName, null, $expression);
            }
            return new StaticPropertyFetchTarget($propertyName, $this->getFullClassName(), null);
        }
        if ($class === 'parent') {
            if (!$this->classDef->extends) {
                $this->fatalError($expr, 'Cannot access parent:: when current class does not extend any class');
            }
            return new StaticPropertyFetchTarget($propertyName, $this->classDef->extends, null);
        }

        return new StaticPropertyFetchTarget($propertyName, $this->getNamespacedClassName($class), null);
    }


    protected function parseNativeStaticPropertyFetch(Expr\StaticPropertyFetch $expr): ?string
    {
        if ($this->isNameExpr($expr->class)
            && $this->parseIdentifier($expr->class) === 'static'
            && $this->isIdExpr($expr->name)
        ) {
            if ($this->classDef?->nativeObject) {
                $this->fatalError(
                    $expr,
                    'Native classes do not support late static binding; use `self::` or a concrete class name',
                );
            }
            if (!$this->methodDef) {
                $this->fatalError($expr, "The 'static' keyword can only be used as the class name in class methods");
            }
            $propertyName = $this->parseIdentifier($expr->name);
            $slot = $this->context->registerStaticPropertySlot(
                'static::$' . $propertyName,
                'typephp_get_static_property_slot(' . $this->getCalledCeExpr() . ', '
                    . $this->getLiteralString($propertyName) . ')',
            );
            $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_DYNAMIC);
            return $slot;
        }

        $native = $this->nativeClassStaticProperty($expr);
        if ($native !== null) {
            if ($native->propertyDef->stdContainer !== null) {
                $this->fatalError($expr, 'Native static containers cannot be used as PHP values');
            }
            $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_VAR);
            return $this->getNativePropertyAccess($expr)->offset;
        }

        $resolution = $this->resolveNativeStaticPropertyFetch($expr);
        if ($resolution !== null) {
            $nativeProp = $resolution->expression;
            $def = $this->getNativePropertyDef($expr);
            $class = $resolution->class;
            if ($def && $class !== null && $this->usesNativeScalarStorage($def->type)) {
                $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_VAR);
                return $this->emitNativeStaticPropertyTypedFetch($expr, $class, $def, $nativeProp);
            }

            if ($resolution->nativeProperty && $class !== null) {
                $slot = $this->nativeStaticSlot($expr, $class, $nativeProp);
                $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_DYNAMIC);
                return $slot;
            } elseif ($resolution->expression !== null && $this->isIdExpr($expr->name)) {
                // A trait's self::$property binds to the consuming class. The
                // called CE is stable for this function invocation, just like
                // static::$property, but not across separate invocations.
                $propertyName = $this->parseIdentifier($expr->name);
                $slot = $this->context->registerStaticPropertySlot(
                    'trait-self::$' . $propertyName,
                    'typephp_get_static_property_slot(' . $this->getCalledCeExpr() . ', '
                        . $this->getLiteralString($propertyName) . ')',
                );
                $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_DYNAMIC);
                return $slot;
            } else {
                $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_DYNAMIC);
                return $nativeProp;
            }
        }
        return null;
    }

    private function staticIntegerCounterSlot(Expr\StaticPropertyFetch $expr): ?string
    {
        if (!$expr->class instanceof Node\Name || $expr->class->isSpecialClassName()
            || !$expr->name instanceof Node\VarLikeIdentifier
            || !($resolution = $this->resolveNativeStaticPropertyFetch($expr)) || !$resolution->nativeProperty
            || $resolution->class === null || !($def = $this->getNativePropertyDef($expr))
            || !$def->isStatic() || !$def->isPublic() || $def->type !== Type::INT || $def->nullable
            || $def->isReadonly() || $def->isPrivateSet() || $def->isProtectedSet()) {
            return null;
        }
        return $this->nativeStaticSlot($expr, $resolution->class, $resolution->expression) . '.direct_ptr()';
    }

    private function nativeStaticSlot(Expr\StaticPropertyFetch $expr, string $class, string $nativeProp): string
    {
        return $this->context->registerStaticPropertySlot(
            $class . '::$' . $this->parseIdentifier($expr->name),
            'typephp_get_static_property_slot(' . $this->getClassEntryPtr($class) . ', ' . $nativeProp . ')',
        );
    }

    private function emitNativeStaticPropertyTypedFetch(
        Expr\StaticPropertyFetch $expr,
        string $class,
        PropertyDef $def,
        string $nativeProp,
    ): string {
        $info = $this->getHoistedObjectPropInfo($def->type);
        $slot = $this->nativeStaticSlot($expr, $class, $nativeProp);

        if ($info['kind'] === 'zval') {
            $helper = $def->type === Type::FLOAT ? 'typephp_static_float_ref' : 'typephp_static_int_ref';
            return $helper . '(' . $slot . '.direct_ptr())';
        }

        return $slot;
    }

    protected function parseStaticPropertyFetch(Expr\StaticPropertyFetch $expr): string
    {
        $pythonProperty = $this->parsePythonModuleStaticPropertyFetch($expr);
        if ($pythonProperty !== null) {
            return $pythonProperty;
        }

        $native = $this->parseNativeStaticPropertyFetch($expr);
        if ($native !== null) {
            return $native;
        }

        return $this->parseDynamicStaticPropertyFetch($expr);
    }

    /**
     * Resolve a static-property target through the runtime path.
     *
     * PHP permits the class operand to be either a class-name string or an
     * object. Materialising both operands preserves PHP's left-to-right
     * evaluation order and avoids ambiguous C++ overload resolution for Var.
     */
    private function parseDynamicStaticPropertyFetch(
        Expr\StaticPropertyFetch $expr,
        bool $reference = false,
        ?Expr $write = null,
    ): string
    {
        $classValue = $this->getDynamicStaticClassValue($expr->class);
        $propertyValue = $this->propertyNameToStr($expr->name, literal: true);

        $classVar = $this->addTmpVar(Type::VAR);
        $propertyVar = $this->addTmpVar(Type::VAR);
        $this->addBeforeStmtLine($classVar . ' = ' . $classValue . ';');
        $this->addBeforeStmtLine($propertyVar . ' = ' . $propertyValue . ';');

        $className = '(' . $classVar . '.isObject() ? php::fn::get_class(' . $classVar . ') : php::toString(' . $classVar . '))';
        if ($write !== null) {
            return 'typephp_write_dynamic_static_property(' . $className . ', php::toString(' . $propertyVar
                . '), php::copyValue(' . $this->parseExprAsValue($write) . '), ' . $this->getLexicalPropertyScope() . ')';
        }
        $helper = $reference ? Symbol::getStaticPropertyRef() : Symbol::getStaticProperty();
        return $helper . '(' . $className . ', php::toString(' . $propertyVar . '))';
    }

    private function getDynamicStaticClassValue(NodeAbstract $class): string
    {
        if (!$this->isNameExpr($class)) {
            return $this->parseExprAsValue($class);
        }

        $name = $this->parseIdentifier($class);
        if ($name === 'static') {
            if ($this->classDef?->nativeObject) {
                $this->fatalError(
                    $class,
                    'Native classes do not support late static binding; use `self::` or a concrete class name',
                );
            }
            if (!$this->methodDef) {
                $this->fatalError($class, "The 'static' keyword can only be used as the class name in class methods");
            }
            return $this->getCalledClassExpr();
        }

        if ($name === 'parent' && !$this->classDef?->extends) {
            $this->fatalError($class, 'Cannot access parent:: when current class does not extend any class');
        }
        $resolved = match ($name) {
            'self' => $this->getFullClassName(),
            'parent' => $this->classDef->extends,
            default => $this->getNamespacedClassName($name),
        };
        if ($this->isNativeObjectClass($resolved)) {
            $this->fatalError($class, 'Native static properties require a named property and are only available to AOT code');
        }
        return $this->getLiteralString($resolved);
    }

    /** @return array{string, list<string>, list<string>, list<string>} */
    private function parseStaticArrayWriteContainer(Expr\StaticPropertyFetch $expr): array
    {
        [$container, $before, $after] = $this->captureStmtLines(function () use ($expr): ?string {
            return $this->parsePythonModuleStaticPropertyFetch($expr) ?? $this->parseNativeStaticPropertyFetch($expr);
        });
        if ($container !== null) {
            return [$container, $before, $after, []];
        }

        // FETCH_CLASS precedes the RHS (and may autoload/throw), whereas a
        // static property's CV name is read later by FETCH_STATIC_PROP_W.
        [$class, $before, $classAfter] = $this->captureStmtLines(fn() => $this->getDynamicStaticClassValue($expr->class));
        $classValue = $this->genTmpVarName();
        $classEntry = $this->genTmpVarName();
        $before[] = 'php::Var ' . $classValue . ' = ' . $class . ';';
        $before[] = 'auto* ' . $classEntry . ' = ' . $classValue . '.isObject() ? ' . $classValue . '.ce() : '
            . Symbol::getClassEntrySafe() . '(php::toString(' . $classValue . '));';
        foreach ($classAfter as $line) {
            $before[] = $line;
        }
        [$property, $nameBefore, $nameAfter] = $this->captureStmtLines(fn() => $this->propertyNameToStr($expr->name, literal: true));
        $resolve = [];
        if ($expr->name instanceof Expr\Variable && is_string($expr->name->name)) {
            $resolve = $nameBefore;
            $after = $nameAfter;
        } else {
            foreach ($nameBefore as $line) {
                $before[] = $line;
            }
            $propertyValue = $this->genTmpVarName();
            $before[] = 'php::Var ' . $propertyValue . ' = ' . $property . ';';
            foreach ($nameAfter as $line) {
                $before[] = $line;
            }
            $property = 'php::toString(' . $propertyValue . ')';
        }
        return [Symbol::getStaticProperty() . '(' . $classEntry . ', ' . $property . ')', $before, $after, $resolve];
    }


    protected function getFixedObjectPropDefaultValue(PropertyDef $def): ?string
    {
        return (new PropertyAssignTypeInfo())->getFixedDefaultValue($def);
    }

    protected function isFixedObjectProp(PropertyDef $def): bool
    {
        return (new PropertyAssignTypeInfo())->isFixed($def);
    }

    protected function preparePropertyWriteTarget(NodeAbstract $left, bool $allowReadonlyAssignment = false): ?PropertyWriteTarget
    {
        if ($left instanceof Expr\PropertyFetch) {
            if (!$left->name instanceof Node\Identifier && $this->isNativeObjectClass($this->detectClassOfExpr($left->var))) {
                $this->fatalError($left, 'Dynamic native object property access is not supported');
            }
            if ($this->stdContainerOperand($left) !== null) {
                $this->fatalError($left, 'Native instance containers cannot be replaced');
            }
            $objectExpr = null;
            $propertyExpr = null;
            if (!$this->isNativePropertyAccess($left) && $this->isVarExpr($left->var)) {
                $objectExpr = $this->parseIdentifier($left->var);
                $propertyExpr = $this->propertyNameToStr($left->name, literal: true);
            }
            if ($this->isIdExpr($left->name)) {
                $this->getPropertyIdentifier($left, $left->var, $left->name);
                $this->assertPropertySetVisibility($left);
                if (!$allowReadonlyAssignment) {
                    $this->assertReadonlyPropertyDirectAssignmentOnly($left);
                }
            }
            return new PropertyWriteTarget($left, 'object property', $objectExpr, $propertyExpr);
        }

        if ($left instanceof Expr\StaticPropertyFetch) {
            if ($this->stdContainerOperand($left) !== null) {
                $this->fatalError($left, 'Native static containers cannot be replaced');
            }
            if ($this->isIdExpr($left->name)) {
                $this->resolveNativeStaticPropertyFetch($left);
                $this->assertPropertySetVisibility($left);
            }
            return new PropertyWriteTarget($left, 'static property');
        }

        return null;
    }

    private function assertReadonlyPropertyDirectAssignmentOnly(Expr\PropertyFetch $property): void
    {
        $access = $this->getNativePropertyAccess($property);
        if ($access === null || !$access->getPropertyDef()->isReadonly()) {
            return;
        }

        $declaringClass = $access->resolution->declaringClass;
        $propertyName = $this->parseIdentifier($property->name);
        $display = $declaringClass . '::$' . $propertyName;

        $this->fatalError($property, "Readonly property `{$display}` only supports direct assignment");
    }

    protected function assertReadonlyPropertyReferenceForbidden(
        NodeAbstract $expr,
        NodeAbstract $errorNode,
        bool $assignmentTarget,
    ): void {
        while ($expr instanceof Expr\ArrayDimFetch) {
            $expr = $expr->var;
        }
        if (!$expr instanceof Expr\PropertyFetch || !$this->isIdExpr($expr->name)) {
            return;
        }

        $this->getPropertyIdentifier($expr, $expr->var, $expr->name);
        $access = $this->getNativePropertyAccess($expr);
        if ($access === null || !$access->getPropertyDef()->isReadonly()) {
            return;
        }

        $display = $access->resolution->declaringClass . '::$' . $this->parseIdentifier($expr->name);
        $message = $assignmentTarget
            ? "Cannot assign readonly property `{$display}` by reference"
            : "Cannot take reference to readonly property `{$display}`";
        $this->fatalError($errorNode, $message);
    }

    private function assertPropertySetVisibility(NodeAbstract $property): void
    {
        if ($this->isPropertyHookBackingAccess($property)) {
            return;
        }
        $access = $this->getNativePropertyAccess($property);
        if ($access === null) {
            return;
        }
        $def = $access->getPropertyDef();
        $declaringClass = $access->resolution->declaringClass;
        $scope = $this->class ? $this->getFullClassName() : '';
        $propertyName = $this->parseIdentifier($property->name);
        if ($def->isPrivateSet() && !$this->isSameClassName($scope, $declaringClass)) {
            $this->fatalError($property, "Cannot modify private(set) property `{$declaringClass}::\${$propertyName}`");
        }
        if ($def->isProtectedSet() && !$this->canAccessProtectedProperty($scope, $declaringClass)) {
            $this->fatalError($property, "Cannot modify protected(set) property `{$declaringClass}::\${$propertyName}`");
        }
    }

    protected function assertCanAssignPropertyWrite(PropertyWriteTarget $target, Expr $right): void
    {
        $this->assertCanAssignObjectProperty($target->node, $right, $target->label);
    }

    protected function wrapPropertyWriteTypeCheck(PropertyWriteTarget $target, Expr $right, string $rightExpr): string
    {
        return $this->wrapObjectPropertyAssignTypeCheck($target->node, $right, $rightExpr);
    }

    private function assertCanAssignObjectProperty(NodeAbstract $left, Expr $right, string $label): void
    {
        $signature = $this->callbackPropertySignature($left);
        if ($signature !== null) {
            $this->checkCallbackPropertyAssignment($right, $signature);
            return;
        }
        $def = $this->getNativePropertyDef($left);
        if (!$def) {
            return;
        }

        $propName = $this->parseIdentifier($left->name);

        if ($this->isNull($right)) {
            // Untyped properties retain normal PHP mixed semantics: assigning
            // null is valid. Only an explicitly typed non-nullable property
            // can be rejected at compile time.
            if ($def->type !== Type::VAR && !$def->nullable) {
                $typeStr = $this->getObjectPropertyTypeCheckTypeString($def);
                $this->fatalError(
                    $left,
                    "Cannot assign null to {$label} `{$propName}` of type `{$typeStr}`"
                );
            }
            return;
        }

        $rightType = $this->detectTypeOfExpr($right);
        if ($this->isFixedObjectProp($def) && $rightType !== Type::VAR) {
            if (!$this->canAssignStaticTypeToObjectProperty($def, $rightType)) {
                $this->fatalError(
                    $left,
                    'Cannot assign ' . $this->getPropertyAssignmentTypeName($rightType)
                    . ' to property ' . $this->getObjectPropertyTypeCheckDisplayName($left)
                    . ' of type ' . $this->getObjectPropertyTypeCheckTypeString($def)
                );
            }
            return;
        }

        if ($def->type !== Type::OBJECT) {
            return;
        }

        if ($rightType !== Type::VAR && $rightType !== Type::OBJECT) {
            $this->fatalError(
                $left,
                "Cannot assign value of type `{$rightType}` to {$label} `{$propName}` of type `{$def->type}`"
            );
        }

        if ($def->class === '' or $this->isAbstractClass($def->class) or $this->isInterface($def->class) or !$this->hasClass($def->class)) {
            // If the property's declared class is an interface, abstract class, or dynamic class, the current property layout optimization cannot statically determine the final object type.
            // Do not report a fatal error here; wrapObjectPropertyAssignTypeCheck() inserts a runtime check later when needed.
            return;
        }

        $rightClass = $this->detectClassOfExpr($right);
        // TODO: the exact type cannot be determined at the static compilation stage; a runtime check is required
        if ($rightClass === '') {
            return;
        }
        if (!$this->isObjectClassStaticallyAssignableTo($rightClass, $def->class)) {
            // `static` is late-bound and may yield a subclass satisfying the
            // property type, so defer this to the runtime check.
            if ($this->getCallReturnKeyword($right) === 'static') {
                return;
            }
            $this->fatalError(
                $left,
                "Cannot assign object of class `{$rightClass}` to {$label} `{$propName}` of class `{$def->class}`"
            );
        }
    }

    protected function wrapObjectPropertyAssignTypeCheck(NodeAbstract $left, Expr $right, string $rightExpr): string
    {
        $signature = $this->callbackPropertySignature($left);
        if ($signature !== null) {
            if ($this->isNull($right)) {
                return 'php::Object{}';
            }
            return $this->callbackValueSignature($right) === $signature
                ? $rightExpr : $this->checkedCallbackProperty($signature, $rightExpr);
        }
        $def = $this->getNativePropertyDef($left);
        if (!$def) {
            return $rightExpr;
        }

        if ($def->type === Type::STREAM) {
            return $this->detectTypeOfExpr($right) === Type::STREAM
                ? $rightExpr
                : 'php::toStream(' . $rightExpr . ')';
        }

        $typeCheck = $this->getObjectPropertyAssignTypeCheck($def);
        if (empty($typeCheck)) {
            return $rightExpr;
        }

        $rightType = $this->detectTypeOfExpr($right);
        $compositeRelation = null;
        if (!empty($def->typeCheck)) {
            $compositeRelation = $this->checkCompositeTypeAssignment(
                $left,
                $def->typeCheck,
                $def->typeStr,
                $right,
                'property assignment'
            );
        }
        if ($compositeRelation === self::COMPOSITE_TYPE_MATCH && $rightType !== Type::VAR) {
            // A statically known member of the composite type needs no
            // Variant runtime guard on this property write.
            return $rightExpr;
        }

        $rightClass = $this->detectClassOfExpr($right);
        // "object" matches any class by storage type alone; keep the runtime is-a check.
        $unknownObjectIntoTypedProperty = $rightType === Type::OBJECT && $def->class !== '' && $rightClass === '';
        if ($rightType !== Type::VAR && $this->canAssignStaticTypeToObjectProperty($def, $rightType) && !$unknownObjectIntoTypedProperty) {
            return $rightExpr;
        }
        if ($rightType === Type::VAR && ($helper = $this->getFixedPropertyTypeCheckHelper($def)) !== null) {
            return $helper . '(' . $rightExpr . ', ' . $this->genCharPtr($this->getObjectPropertyTypeCheckDisplayName($left), true) . ')';
        }

        if ($rightClass !== '' && $compositeRelation === null) {
            return $rightExpr;
        }

        $tmpVar = $this->addTmpVar(Type::VAR);
        $conditions = [];
        foreach ($typeCheck as $entry) {
            $cond = $this->genSingleTypeCondition($tmpVar, $entry);
            if ($cond !== '') {
                $conditions[] = $cond;
            }
        }
        if (empty($conditions)) {
            return $rightExpr;
        }

        $propDisplay = $this->getObjectPropertyTypeCheckDisplayName($left);
        $typeStr = $this->getObjectPropertyTypeCheckTypeString($def);
        if ($this->usesPhpStylePropertyAssignTypeError($def)) {
            $throwExpr = 'php::throwExceptionEx(zend_ce_type_error, 0, '
                . $this->genCharPtr('Cannot assign %s to property ' . $propDisplay . ' of type ' . $typeStr, true)
                . ', ' . $tmpVar . '.typeStr())';
        } else {
            $throwExpr = 'php::throwExceptionEx(zend_ce_type_error, 0, '
                . $this->genCharPtr($propDisplay . ' must be of type ' . $typeStr . ', %s given', true)
                . ', ' . $tmpVar . '.typeStr())';
        }

        $code = '([&]() -> ' . Type::VAR . ' {' . PHP_EOL;
        $this->indentLevel++;
        $code .= $this->getIndent() . $tmpVar . ' = ' . $rightExpr . ';' . PHP_EOL;
        if ($this->compositeTypeNeedsIntToFloatCoercion($typeCheck)) {
            $code .= $this->getIndent() . 'if (' . $tmpVar . '.isInt()) {' . PHP_EOL;
            $this->indentLevel++;
            $code .= $this->getIndent() . $tmpVar . ' = php::toFloat(' . $tmpVar . ');' . PHP_EOL;
            $this->indentLevel--;
            $code .= $this->getIndent() . '}' . PHP_EOL;
        }
        $code .= $this->getIndent() . 'if (UNEXPECTED(!(' . implode(' || ', $conditions) . '))) {' . PHP_EOL;
        $this->indentLevel++;
        $code .= $this->getIndent() . $throwExpr . ';' . PHP_EOL;
        $this->indentLevel--;
        $code .= $this->getIndent() . '}' . PHP_EOL;
        $code .= $this->getIndent() . 'return ' . $tmpVar . ';' . PHP_EOL;
        $this->indentLevel--;

        return $code . $this->getIndent() . '}())';
    }

    private function getObjectPropertyAssignTypeCheck(PropertyDef $def): array
    {
        return (new PropertyAssignTypeInfo())->getRuntimeTypeCheck($def);
    }

    private function getObjectPropertyTypeCheckDisplayName(NodeAbstract $left): string
    {
        $propName = $this->parseIdentifier($left->name);
        $classDef = $this->getNativePropertyClassDef($left);
        if ($classDef) {
            $class = $classDef->getNamespacedName(false);
            return $class . '::$' . $propName;
        }

        if ($left instanceof Expr\StaticPropertyFetch) {
            return $this->identifierToStr($left->class, literal: true) . '::$' . $propName;
        }

        return '$' . $propName;
    }

    private function getObjectPropertyTypeCheckTypeString(PropertyDef $def): string
    {
        return (new PropertyAssignTypeInfo())->getTypeString($def);
    }

    private function usesPhpStylePropertyAssignTypeError(PropertyDef $def): bool
    {
        return empty($def->typeCheck) && $def->class === '' && in_array($def->type, [
            Type::INT,
            Type::FLOAT,
            Type::BOOL,
            Type::STR,
            Type::ARRAY,
        ], true);
    }

    protected function getFixedPropertyTypeCheckHelper(PropertyDef $def): ?string
    {
        if (!empty($def->typeCheck) || $def->class !== '' || $def->nullable) {
            return null;
        }

        return match ($def->type) {
            Type::INT => 'php::toIntExact',
            Type::FLOAT => 'php::toFloatExact',
            Type::BOOL => 'php::toBoolExact',
            Type::STR => 'php::toStringExact',
            Type::ARRAY => 'php::toArrayExact',
            default => null,
        };
    }

    protected function canAssignStaticTypeToObjectProperty(PropertyDef $def, string $rightType): bool
    {
        return match ($def->type) {
            Type::FLOAT => $rightType === Type::FLOAT || $rightType === Type::INT,
            default => $rightType === $def->type,
        };
    }

    protected function getPropertyAssignmentTypeName(string $type): string
    {
        return match ($type) {
            Type::INT => 'int',
            Type::FLOAT => 'float',
            Type::BOOL => 'bool',
            Type::STR => 'string',
            Type::ARRAY => 'array',
            Type::OBJECT => 'object',
            default => 'value',
        };
    }

    protected function parseUnset(Node\Stmt\Unset_ $node): string
    {
        $vars = $node->vars;
        $lines = [];
        foreach ($vars as $var) {
            if ($var instanceof Expr\Variable && is_string($var->name)
                && isset($this->context->callbackSignatures[$this->parseVariable($var)])) {
                $this->fatalError($var, 'Cannot unset a std::func variable');
            }
            if ($this->isFixedContainerBinding($var)) {
                if ($this->isVarExpr($var)
                    && isset($this->context->getStdStorageInfo($name = $this->parseVariable($var))['checkedBinding'])) {
                    $this->assertImmutableMutationTarget($var, false);
                    $this->assertStdContainerStructureMutable($var, $name);
                    $this->context->setStdBound($name, false);
                    $owner = !isset($this->context->getStdStorageInfo($name)['localStorage'])
                        && $this->getStdContainerNativeObjectClass($name) === '' ? $name : '';
                    $lines[] = "{$name}_ref.reset($owner);";
                    continue;
                }
                $this->fatalError($var, 'Std container bindings cannot be unset; use clear() instead');
            }
            $callback = $this->callbackPropertySignature($var);
            $this->assertImmutableMutationTarget($var, $callback !== null);
            $this->assertNotNullsafeWriteContext($var);
            $this->assertNativePropertyHookDirectWriteTarget($var);
            if ($callback !== null) {
                // Reset through the ordinary assignment path. This preserves
                // set visibility and never leaves an undefined Zend slot.
                $this->preparePropertyWriteTarget($var);
                $lines[] = $this->parseAssignFinally($var, new Expr\ConstFetch(new Node\Name('null')), false, true) . ';';
                continue;
            }
            if ($this->isArrayDimFetch($var)) {
                if ($var->dim === null) {
                    $this->fatalError($var, 'Cannot use [] for array unset');
                }
                if ($this->isNativeObjectClass($this->detectClassOfExpr($var->var))) {
                    $lines[] = $this->parseNativeArrayAccessCall(
                        $var,
                        'offsetUnset',
                        [new Node\Arg($var->dim)],
                    ) . ';';
                } elseif ($this->getTypedArrayAccessDefinition($var) !== null) {
                    $lines[] = $this->parseTypedArrayUnset($var) . ';';
                } elseif ($this->isStdContainerExpr($var)) {
                    $lines[] = $this->parseStdContainerOffsetUnset($var) . ';';
                } elseif ($var->var instanceof Expr\ArrayDimFetch) {
                    $lines[] = $this->parseNestedArrayUnset($var) . ';';
                } else {
                    $array = $this->parseIdentifier($var->var);
                    $dim = $this->parseIdentifier($var->dim);
                    if (($this->isExactStringKey($var->dim) || ($var->dim instanceof Expr\Variable && $this->isPureCompositionValue($var->dim, Type::STR)))
                        && ($site = $this->arrayPropertyIndexSite($var)) !== null) {
                        $lines[] = 'if (!typephp_try_unset_property_key(' . $site . ', (' . $dim . ').str())) { '
                            . $array . '.offsetUnset(' . $dim . '); }';
                    } elseif ($var->var instanceof Expr\PropertyFetch && $var->dim instanceof Expr\Variable
                        && $this->isPureCompositionValue($var->dim, Type::STR)
                        && $this->context->getMaterializedExpression($var->dim) === null
                        && ($chain = $this->chainedPropertySite($var->var, Type::ARRAY)) !== null) {
                        $lines[] = 'if (!typephp_try_unset_scalar_key(php::detail::writableChildArray(' . $chain
                            . '), (' . $dim . ').str())) { ' . $array . '.offsetUnset(' . $dim . '); }';
                    } elseif (!$this->isWasiTarget() && $this->getDirectArrayOperandType($var->var, $array) === Type::ARRAY
                        && (in_array($this->getDirectArrayOperandType($var->dim, $dim), [Type::INT, Type::STR], true)
                            || ($this->usesNativeScalarStorage(Type::INT) && $this->isPureNativeIntegerExpression($var->dim)))) {
                        $lines[] = 'typephp_unset_index(' . $array . ', ' . $dim . ');';
                    } else {
                        $lines[] = $array . '.offsetUnset(' . $dim . ');';
                    }
                }
            } elseif ($this->isPropertyFetch($var)) {
                if ($this->isVarExpr($var->var)) {
                    $nativeObject = $this->parseIdentifier($var->var);
                    if ($this->isNativeObjectVar($nativeObject)) {
                        $this->fatalError($var, 'Native object properties cannot be unset');
                    }
                }
                // unset has its own unconditional readonly diagnostic below;
                // it is forbidden even while __construct is running.
                $propertyWriteTarget = $this->preparePropertyWriteTarget($var, true);
                $object = $this->getDynamicPropertyFetchObjectExpr($var, $propertyWriteTarget);
                $restoreDefault = null;
                if ($this->isIdExpr($var->name)) {
                    $propertyId = $this->getPropertyIdentifier($var, $var->var, $var->name);
                    $def = $this->getNativePropertyDef($var);
                    if ($def) {
                        if ($def->isReadonly()) {
                            $this->fatalError(
                                $var,
                                'Cannot unset readonly property `'
                                . $this->getObjectPropertyTypeCheckDisplayName($var)
                                . '`'
                            );
                        }
                        // Object typed properties are backed by Zend object
                        // properties, so PHP can represent their uninitialized
                        // state after unset(). Keep that behavior instead of
                        // restoring a fixed default value.
                        if ($this->isFixedObjectProp($def) && $def->type !== Type::OBJECT) {
                            $restoreDefault = $this->getFixedObjectPropDefaultValue($def);
                            if ($restoreDefault === null) {
                                $this->fatalError($var, "Cannot unset object property `{$this->parseIdentifier($var->name)}` of fixed type `{$def->type}` without default value");
                            }
                            $this->warning($var, "Object property `{$this->parseIdentifier($var->name)}` of fixed type cannot be unset; restoring its default value");
                            $propName = $this->parseIdentifier($var->name);
                            $propVar = $this->getObjectPropVarName($object, $propName);
                            if ($this->hasObjectPropVar($propVar)) {
                                $lines[] = $propVar . ' = ' . $restoreDefault . ';';
                            } else {
                                $lines[] = $object . '.attr(' . $propertyId . ', php::AttrMode::Update) = ' . $restoreDefault . ';';
                            }
                        }
                    }
                }
                if ($restoreDefault === null) {
                    $lines[] = $this->emitDynamicPropertyFetchUnset($var, $propertyWriteTarget) . ';';
                }
            } elseif ($this->isStaticPropertyFetch($var)) {
                $this->fatalError($var, 'Attempt to unset static property ' . $this->parseIdentifier($var->class) . '::$' . $this->parseIdentifier($var->name));
            } elseif ($this->isVarExpr($var)) {
                $name = $this->parseIdentifier($var);
                $this->assertStdContainerDoesNotEscapeNativeObjects($var, $name);
                if (!$this->hasVar($name)) {
                    $this->errorUndefinedVariable($var);
                }
                if ($this->isTypedRefLocal($name)) {
                    $this->fatalError($var, 'Cannot unset typed reference variable `$' . $this->unescapeVarName($name) . '`');
                }
                if ($this->isTypedRefRoot($name)) {
                    $this->fatalError($var, 'Cannot unset variable `$' . $this->unescapeVarName($name) . '` while typed references point to it');
                }
                $type = $this->getVarType($name);
                if ($this->isNativeObjectVar($name)) {
                    $this->forgetNativeObjectNonNull($name);
                    $lines[] = "{$name} = nullptr;";
                } elseif ($type === Type::STR || $type === Type::ARRAY) {
                    // String and Array reset to Zend's immutable empty
                    // singletons. This releases the previous value without
                    // allocating a replacement that will usually stay empty.
                    $lines[] = "{$name}.unset();";
                } elseif (($defaultValue = Type::getDefaultValueExpression($type)) !== null) {
                    // A fixed value type must preserve its storage invariant.
                    // unset() releases the previous value and restores the
                    // type's initial state instead of introducing UNDEF.
                    $lines[] = "{$name} = {$defaultValue};";
                } elseif ($type === Type::OBJECT) {
                    // Objects have no empty object value. Null is their valid
                    // initial state; keep the declared class constraint so a
                    // later assignment must still contain a compatible object.
                    $lines[] = "{$name} = php::null;";
                } else {
                    // Dynamic storage retains PHP's true undefined state.
                    $lines[] = "{$name}.unset();";
                }
            } else {
                $this->fatalError($var, "Unsupported unset type `{$var->getType()}`");
            }
        }

        return implode(PHP_EOL . $this->getIndent(), $lines);
    }

    /**
     * Lower nested unset as one operation chain. Unlike an assignment, unset
     * must neither copy an intermediate array nor create a missing offset.
     * Materialize the root and every key in PHP evaluation order, even when
     * a missing intermediate slot later makes the mutation a no-op.
     */
    private function parseNestedArrayUnset(Expr\ArrayDimFetch $expr): string
    {
        if ($this->canConsumeNestedArrayWrite($expr) && $this->isExactStringKey($expr->dim)
            && $this->isRowFieldKey($expr->var->dim) && !$this->noLiteralStrings
            && $this->context->getMaterializedExpression($expr->var->dim) === null
            && $this->context->getMaterializedExpression($expr->dim) === null) {
            $outer = $this->parseIdentifier($expr->var->dim);
            if ($this->isExactStringKey($expr->var->dim)) {
                $outer = $this->literalStringPointer($outer);
            }
            return 'typephp_unset_nested_index(' . $this->parseIdentifier($expr->var->var) . ', ' . $outer
                . ', ' . $this->literalStringPointer($this->parseIdentifier($expr->dim)) . ')';
        }
        $dimensions = [];
        $root = $expr;
        while ($root instanceof Expr\ArrayDimFetch) {
            if ($root->dim === null) {
                $this->fatalError($root, 'Cannot use [] for array unset');
            }
            array_unshift($dimensions, $root->dim);
            $root = $root->var;
        }

        [$rootCode, $rootBefore, $rootAfter] = $this->parseExprWithCapturedStmts($root);
        $rootName = $this->genTmpVarName();
        $body = $rootBefore;
        $body[] = 'auto &&' . $rootName . ' = ' . $rootCode . ';';
        $operations = [];
        $cleanup = [];
        $stablePair = count($dimensions) === 2 && $this->canOptimizeRowBuiltins() && !$this->noLiteralStrings
            && ($this->isRowFieldKey($dimensions[0]) || $this->isStableLocalIndex($dimensions[0]))
            && $this->isStableLocalIndex($dimensions[1])
            && $this->context->getMaterializedExpression($dimensions[0]) === null;
        foreach ($dimensions as $dimension) {
            // List initialization snapshots both plain keys in source order.
            if ($stablePair) {
                $operations[] = '{php::ArrayDimFetch, php::Var(' . $this->parseIdentifier($dimension) . ')}';
                continue;
            }
            [$keyCode, $keyBefore, $keyAfter] = $this->parseExprWithCapturedStmts($dimension);
            array_push($body, ...$keyBefore);
            $keyName = $this->genTmpVarName();
            $body[] = 'php::Var ' . $keyName . ' = ' . $keyCode . ';';
            $operations[] = '{php::ArrayDimFetch, ' . $keyName . '}';
            array_push($cleanup, ...$keyAfter);
        }
        $body[] = 'php::unset(' . $rootName . ', {' . implode(', ', $operations) . '});';
        array_push($body, ...$cleanup, ...$rootAfter);

        $ordinary = '[&]() {' . PHP_EOL . implode(PHP_EOL, $body) . PHP_EOL . '}()';
        if ($stablePair) {
            $base = null;
            if ($this->canConsumeNestedArrayWrite($expr)) {
                $base = $this->parseIdentifier($root) . '.ptr()';
            } elseif ($root instanceof Expr\PropertyFetch && ($site = $this->arrayPropertyIndexSite($expr->var)) !== null) {
                $base = 'php::detail::propertyArray<true>(' . $site . ')';
            }
            if ($base !== null) {
                return 'if (!typephp_try_unset_nested(' . $base . ', ' . $this->parseIdentifier($dimensions[0])
                    . ', ' . $this->parseIdentifier($dimensions[1]) . ')) ' . $ordinary;
            }
        }
        return $ordinary;
    }

    /** Look up declaration metadata without lowering the receiver or emitting diagnostics. */
    protected function findReadablePropertyDefinition(NodeAbstract $expr, bool $includeNative = false): ?PropertyDef
    {
        $static = $expr instanceof Expr\StaticPropertyFetch;
        if (($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch)
            && $expr->name instanceof Node\Identifier) {
            $class = $this->detectDeclaredClassOfExpr($expr->var);
        } elseif ($static && $expr->class instanceof Node\Name && $expr->name instanceof Node\VarLikeIdentifier) {
            $class = $this->parseIdentifier($expr->class);
            if ($class === 'static' || ($class === 'self' && $this->classDef?->trait)) {
                return null;
            }
            $class = match ($class) {
                'self' => $this->getFullClassName(),
                'parent' => $this->classDef?->extends ?? '',
                default => $this->getNamespacedClassName($class),
            };
        } else {
            return null;
        }
        if ($class === '' || (!$includeNative && $this->isNativeObjectClass($class))) {
            return null;
        }
        return $this->createPropertyAccessResolver()->findReadableProperty(
            $class, $expr->name->toString(), $this->classDef ? $this->getFullClassName() : '', $static,
        );
    }

    protected function getPropertyIdentifier(Expr\PropertyFetch $expr, NodeAbstract $object, NodeAbstract $property): ?string
    {
        $target = $this->resolveInstancePropertyFetchTarget($object, $property);
        if ($target !== null) {
            $result = $this->resolveNativeInstanceProperty($expr, $target->property, $target->class);
            if ($result !== null) {
                return $this->applyNativePropertyAccessResult($expr, $result);
            }
            if ($this->isNativeObjectClass($target->class)) {
                $this->fatalError($expr, "Native class `{$target->class}` has no property `\${$target->property}`");
            }
        }

        return $this->propertyNameToStr($property, literal: true);
    }

    private function resolveInstancePropertyFetchTarget(
        NodeAbstract $object,
        NodeAbstract $property,
    ): ?InstancePropertyFetchTarget {
        if (!$this->isIdExpr($property)) {
            return null;
        }
        if (!$this->isVarExpr($object)) {
            // Resolve writes such as $items[$key]->value++ without evaluating
            // the receiver. The writable fetch later evaluates it exactly once.
            $class = $this->detectClassOfExpr($object);
            return $this->isNativeObjectClass($class)
                ? new InstancePropertyFetchTarget($this->parseIdentifier($property), $class)
                : null;
        }

        $objectName = $this->parseIdentifier($object);
        $propertyName = $this->parseIdentifier($property);
        if ($objectName === 'this_') {
            if ($this->classDef->trait) {
                return null;
            }
            return new InstancePropertyFetchTarget($propertyName, $this->getFullClassName());
        }
        // A Native foreach target keeps its storage class even when
        // foreach invalidates the previous dispatch class of the variable.
        if ($this->isNativeObjectVar($objectName)) {
            return new InstancePropertyFetchTarget($propertyName, $this->getNativeObjectVarClass($objectName));
        }
        if ($this->isTypedObject($objectName)) {
            return new InstancePropertyFetchTarget($propertyName, $this->getObjectType($objectName));
        }

        return null;
    }

    /** Value reads are distinct from writable slots and isset/empty probes. */
    protected function parsePropertyValue(Expr\PropertyFetch|Expr\StaticPropertyFetch $expr): string
    {
        $static = $expr instanceof Expr\StaticPropertyFetch;
        $value = $static ? $this->parseStaticPropertyFetch($expr) : $this->parsePropertyFetch($expr);
        $signature = $this->callbackPropertySignature($expr);
        if ($signature === null) {
            return $value;
        }

        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::OBJECT);
        if ($this->isNativeCallback($signature)) {
            $this->fatalError($expr, 'Native callbacks cannot cross a Zend boundary');
        }
        // Native slots cannot be rebound by the VM. An empty Object is null.
        if ($this->getNativePropertyClassDef($expr)?->nativeObject) {
            return $value;
        }
        // Zend static properties have no write_property handler. Reflection
        // and external PHP may have replaced a previously checked closure.
        if ($static) {
            return $this->checkedCallbackProperty($signature, $value);
        }
        return 'typephp_read_callback_property(' . $value . ', ' . $this->emitCallbackSignature($signature) . ')';
    }

    protected function parsePropertyFetchUpdate(Expr\PropertyFetch $expr): string
    {
        return $this->parsePropertyFetchWithUpdate($expr, true);
    }

    protected function parsePropertyFetchWithUpdate(Expr\PropertyFetch $expr, bool $update): string
    {
        return $this->parseNodeWithUpdateAttribute(
            $expr,
            self::ATTR_PROPERTY_FETCH_UPDATE,
            $update,
            fn() => $this->parsePropertyFetch($expr)
        );
    }

    protected function isPropertyFetchUpdate(Expr\PropertyFetch|Expr\NullsafePropertyFetch $expr): bool
    {
        return $expr->getAttribute(self::ATTR_PROPERTY_FETCH_UPDATE, false) === true;
    }

    protected function parsePropertyFetch(Expr\PropertyFetch $expr, ?string $targetStorage = null): string
    {
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, null);
        if ($this->containsNullsafeChain($expr->var)) {
            return $this->parseNullsafeExpr($expr);
        }

        if ($this->nativeEnumDeclarations && $this->isNativeEnum($enum = $this->detectClassOfExpr($expr->var))) {
            return $this->parseNativeEnumProperty($expr, $enum);
        }
        if ($this->stdContainerOperand($expr) !== null) {
            $this->fatalError($expr, 'Native instance containers cannot be used as PHP values');
        }
        $pythonProperty = $this->parsePythonObjectPropertyFetch($expr);
        if ($pythonProperty !== null) {
            return $pythonProperty;
        }

        $object = $expr->var;
        $property = $expr->name;
        $nativeExpressionClass = !$this->isVarExpr($object) ? $this->detectClassOfExpr($object) : '';
        if ($this->isNativeObjectClass($nativeExpressionClass)) {
            if (!$property instanceof Node\Identifier) {
                $this->fatalError($expr, 'Dynamic native object property access is not supported');
            }
            $propertyName = $property->toString();
            $resolution = $this->resolveNativeInstanceProperty($expr, $propertyName, $nativeExpressionClass);
            if ($resolution === null) {
                $this->fatalError(
                    $expr,
                    "Native class `{$nativeExpressionClass}` has no property `\${$propertyName}`"
                );
            }
            $id = $this->applyNativePropertyAccessResult($expr, $resolution);
        } else {
            $id = $this->getPropertyIdentifier($expr, $object, $property);
        }
        $hook = $this->getPropertyHookGetter($expr);
        if ($hook !== null) {
            return $this->emitPropertyHookGetterCall($expr, $hook);
        }

        if ($this->isNativeObjectClass($nativeExpressionClass)) {
            $objectName = $this->materializeNativeObjectReceiver($object, $nativeExpressionClass);
            $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_VAR);
            $field = $this->getNativeObjectMemberReceiver($objectName)
                . $this->getNativeObjectPropertyCppName($resolution->propertyDef, $resolution->classDef);
            return $this->isPropertyFetchUpdate($expr) || $targetStorage === $resolution->propertyDef->nativeStorageType
                ? $field
                : $this->promoteNativeObjectPropertyValue($resolution->propertyDef, $field);
        }

        $update = $this->isPropertyFetchUpdate($expr);
        $objectName = $update ? $this->parseWritableIdentifier($object) : $this->parseIdentifier($object);
        if ($this->isVarExpr($object) and !$this->hasVar($objectName)) {
            $this->errorUndefinedVariable($object);
        }
        if ($this->isVarExpr($object) && $this->isNativeObjectVar($objectName)) {
            if (!$property instanceof Node\Identifier) {
                $this->fatalError($expr, 'Dynamic native object property access is not supported');
            }
            $propertyName = $property->toString();
            $class = $this->getNativeObjectVarClass($objectName);
            $resolution = $this->resolveNativeInstanceProperty($expr, $propertyName, $class);
            if ($resolution === null) {
                $this->fatalError($expr, "Native class `{$class}` has no property `\${$propertyName}`");
            }
            $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_VAR);
            $field = $this->getNativeObjectMemberReceiver($objectName)
                . $this->getNativeObjectPropertyCppName($resolution->propertyDef, $resolution->classDef);
            return $this->isPropertyFetchUpdate($expr) || $targetStorage === $resolution->propertyDef->nativeStorageType
                ? $field
                : $this->promoteNativeObjectPropertyValue($resolution->propertyDef, $field);
        }
        $objectVar = $this->parenthesizeOpenOperand($objectName);
        $declared = $this->findReadablePropertyDefinition($expr);
        if (!$update && $expr->getAttribute('aotIntegerPropertyOperand', false)
            && $this->isNativePropertyAccess($expr)
            && $declared !== null && $declared->type === Type::INT && !$declared->nullable
            && $declared->getter === null && !$declared->virtual && !$declared->isReadonly()
            && ($declared->default === null
                || !$this->canHoistObjectProp($objectVar, $property->toString(), $declared))
            && $this->usesNativeScalarStorage(Type::INT)) {
            $class = $this->detectDeclaredClassOfExpr($object);
            if ($class !== '') {
                $scope = $this->usesTraitPropertyScope($objectVar)
                    ? 'php::FakeScopeGuard::current()'
                    : ($this->classDef ? $this->getClassEntryPtr($this->getFullClassName()) : 'nullptr');
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return 'typephp_read_integer_property(' . $objectVar . ', ' . $id . ', '
                    . $this->getClassEntryPtr($class) . ', '
                    . $this->getLiteralString($property->toString()) . ', ' . $scope . ')';
            }
        }
        $directMagic = !$update && !$this->isNativePropertyAccess($expr)
            ? $this->resolveDirectMagicPropertyAccess($expr, $objectVar, '__get')
            : null;
        if ($directMagic !== null) {
            $getProperty = 'typephp_read_magic_property_direct('
                . $objectVar . ', ' . $id . ', ' . $directMagic['classEntry'] . ', '
                . ($this->localLoopCallCache('php::PropertyCacheSlot') ?? $this->getPropertyAccessCache()) . ', [&]() {'
                . ' return ' . $directMagic['function'] . '(' . $objectVar . ', ' . $id . '); })';
        } elseif ($this->isNativePropertyAccess($expr)) {
            $getProperty = $objectVar . '.attr(' . $id . ', ' . $this->escapeAttrMode($update) . ')';
        } else {
            $cache = $this->isIdExpr($property) && !$this->usesTraitPropertyScope($objectVar)
                ? $this->getPropertyAccessCache()
                : null;
            $getProperty = $this->emitDynamicPropertySlotRead($objectVar, $id, $update, $cache);
        }
        $def = $this->getNativePropertyDef($expr);
        if ($def === null && $nativeExpressionClass !== '') {
            // Expression receivers use dynamic lookup, but a readable readonly
            // declaration still proves the scalar storage of a successful read.
            $declared = $this->findReadablePropertyDefinition($expr);
            if ($declared !== null && $declared->isReadonly()
                && $this->usesNativeScalarStorage($declared->type)) {
                $def = $declared;
            }
        }
        if ($def && $this->usesNativeScalarStorage($def->type)) {
            $propName = $this->parseIdentifier($property);
            $typedFetch = $this->emitNativeInstancePropertyTypedFetch(
                $expr,
                $objectVar,
                $propName,
                $id,
                $def,
                $getProperty,
            );
            if ($typedFetch !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, $def->type);
                return $typedFetch;
            }
        }
        if ($def) {
            $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_DYNAMIC);
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        return $getProperty;
    }

    protected function isPropertyHookBackingAccess(NodeAbstract $expr): bool
    {
        if ($expr->getAttribute(PropertyHookLowering::BACKING_ACCESS_ATTRIBUTE, false) === true) {
            return true;
        }
        if (!$expr instanceof Expr\PropertyFetch
            || !$expr->var instanceof Expr\Variable
            || $expr->var->name !== 'this'
            || !$expr->name instanceof Node\Identifier) {
            return false;
        }

        $property = $expr->name->toString();
        return $this->method === PropertyHookLowering::getterName($property)
            || $this->method === PropertyHookLowering::setterName($property);
    }

    protected function getPropertyHookGetter(NodeAbstract $expr): ?string
    {
        if ($this->isPropertyHookBackingAccess($expr)) {
            return null;
        }
        return $this->getNativePropertyDef($expr)?->getter;
    }

    protected function getPropertyHookSetter(NodeAbstract $expr): ?string
    {
        if ($this->isPropertyHookBackingAccess($expr)) {
            return null;
        }
        return $this->getNativePropertyDef($expr)?->setter;
    }

    protected function isNativeObjectPropertyHook(NodeAbstract $expr): bool
    {
        $class = $this->getNativePropertyClassDef($expr);
        $property = $this->getNativePropertyDef($expr);
        return $class?->nativeObject === true
            && $property !== null
            && ($property->getter !== null || $property->setter !== null);
    }

    /**
     * Native hooks lower to ordinary getter/setter calls. An indirect write
     * would only mutate the value returned by the getter and cannot reliably
     * invoke the setter, so only a direct property assignment is meaningful.
     */
    protected function assertNativePropertyHookDirectWriteTarget(NodeAbstract $expr): void
    {
        while ($expr instanceof Expr\ArrayDimFetch) {
            $expr = $expr->var;
        }
        if ($expr instanceof Expr\PropertyFetch && $this->isIdExpr($expr->name)) {
            // Resolve the property before querying its hook metadata. Indirect
            // write paths reach this guard before normal property lowering.
            $this->getPropertyIdentifier($expr, $expr->var, $expr->name);
        }
        if ($expr instanceof Expr\PropertyFetch && $this->isNativeObjectPropertyHook($expr)) {
            $this->fatalError(
                $expr,
                'Native property hooks only support direct reads and assignments',
            );
        }
    }

    protected function isReadOnlyPropertyHook(NodeAbstract $expr): bool
    {
        if ($this->isPropertyHookBackingAccess($expr)) {
            return false;
        }
        $def = $this->getNativePropertyDef($expr);
        return $def !== null && $def->getter !== null && $def->setter === null;
    }

    protected function emitPropertyHookGetterCall(Expr\PropertyFetch $expr, string $getter): string
    {
        $call = new Expr\MethodCall($expr->var, $getter, [], $expr->getAttributes());
        return $this->parseMethodCall($call);
    }

    protected function emitPropertyHookSetterCall(Expr\PropertyFetch $expr, string $setter, Expr $value): string
    {
        $call = new Expr\MethodCall($expr->var, $setter, [new Node\Arg($value)], $expr->getAttributes());
        return $this->parseMethodCall($call);
    }

    private function emitNativeInstancePropertyTypedFetch(
        Expr\PropertyFetch $expr,
        string $objectVar,
        string $propName,
        string $propertyId,
        PropertyDef $def,
        string $getter,
    ): ?string {
        if ($this->isPropertyFetchUpdate($expr) && !in_array($def->type, [Type::INT, Type::FLOAT], true)) {
            return null;
        }

        // Readonly properties cannot use hoisted references, regardless of
        // the receiver. A checked read must report uninitialized properties
        // before scalar conversion, rather than treating their slots as zero.
        if ($def->isReadonly()) {
            $scope = 'nullptr';
            if ($this->usesTraitPropertyScope($objectVar)) {
                $scope = 'php::FakeScopeGuard::current()';
            } elseif ($this->classDef !== null) {
                $scope = $this->getClassEntryPtr($this->getFullClassName());
            }
            $getter = 'typephp_read_property_scoped(' . $objectVar . ', '
                . $this->getLiteralString($propName) . ', ' . $scope . ', '
                . $this->escapeAttrMode($this->isPropertyFetchUpdate($expr)) . ')';
            $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_DYNAMIC);
            return $this->convertExprFromType($def->type, $getter);
        }

        if ($def->type === Type::BOOL) {
            $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_DYNAMIC);
            return $this->convertBoolExpr($getter);
        }

        $propVar = $this->getObjectPropVarName($objectVar, $propName);
        if ($objectVar === 'this_') {
            if (!$this->canHoistObjectProp($objectVar, $propName, $def)) {
                return null;
            }
            if ($def->type === Type::INT) {
                $getter = $objectVar . '.attrInt(' . $propertyId . ')';
            } elseif ($def->type === Type::FLOAT) {
                $getter = $objectVar . '.attrFloat(' . $propertyId . ')';
            }
            $this->registerHoistedObjectPropVar($propVar, $def->type, $getter);
            $this->setNativePropertyVar($expr, $propVar);
            $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_VAR);
            return $propVar;
        }

        if (!$this->canHoistStableObjectProp($objectVar, $propName, $def)) {
            return null;
        }

        // SSA-stable object: lazily create reference at first access point.
        $result = $this->hoistStableObjectProp($objectVar, $propName, $propertyId, $def->type);
        $this->setNativePropertyVar($expr, $result);
        $this->setNativePropertyValueSource($expr, self::NATIVE_PROPERTY_VALUE_VAR);
        return $result;
    }


    /**
     * A folded constant value can be a full C++ expression (e.g. the ternary
     * of `const VALUE = cond ? E::A : E::B;`). Appending `.attr(...)` to it
     * unparenthesized would bind the member access to the last operand only,
     * so any operand with top-level operators is wrapped first. Simple
     * identifiers and closed call chains stay untouched.
     */
    private function parenthesizeOpenOperand(string $code): string
    {
        $depth = 0;
        $inString = false;
        $length = strlen($code);
        for ($i = 0; $i < $length; $i++) {
            $char = $code[$i];
            if ($inString) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($char === '"') {
                $inString = true;
            } elseif ($char === '(' || $char === '{' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === '}' || $char === ']') {
                $depth--;
            } elseif ($depth === 0 && ($char === ' ' || $char === '?')) {
                return '(' . $code . ')';
            }
        }
        return $code;
    }
}
