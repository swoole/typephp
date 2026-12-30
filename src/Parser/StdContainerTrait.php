<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Parser;

use TypePhp\Analysis\LocalStdContainerAnalyzer;
use TypePhp\Type;

use TypePhp\Generator\Symbol;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\NodeAbstract;
use PhpParser\Node;
use TypePhp\Entity\FunctionDef;
use TypePhp\Transform\CompileTimeAttribute;
use TypePhp\Syntax\FixedWidthType;
use TypePhp\Syntax\GenericLowering;

trait StdContainerTrait
{
    use StdContainerMethodTrait;

    /** @return array{?array, ?array} C++ container or typed PHP array. */
    protected function parseContainerDeclaration(Node\Param|Node\Stmt\Property $node): array
    {
        $attribute = CompileTimeAttribute::find($node, GenericLowering::CONTAINER_ATTRIBUTE);
        if ($attribute === null) {
            return [null, null];
        }
        $info = $this->parseStdContract($attribute);
        $boxed = isset($info['decl']);
        if ($node->type !== null) {
            $this->fatalError($node, 'A generic declaration cannot specify another storage type');
        }
        if ($node instanceof Node\Param) {
            if ($node->variadic || $node->default !== null || $node->isPromoted() || ($node->byRef && $boxed)) {
                $this->fatalError($node, $boxed
                    ? 'Std container does not support reference, variadic, defaulted or promoted parameters'
                    : 'Typed array does not support variadic, defaulted or promoted parameters');
            }
        }
        return $boxed ? [$info, null] : [null, $info];
    }

    /** The same normalized payload is used for factories, declarations and library imports. */
    protected function parseStdContract(Node\Attribute $attribute): array
    {
        $this->assertGenericOrigin($attribute);
        $name = $attribute->args[0]->value ?? null;
        if (!$name instanceof Node\Scalar\String_ || !in_array($name->value, GenericLowering::CONTAINERS, true)) {
            $this->fatalError($attribute, 'Unknown generic container type');
        }
        return $this->parseContainerTypes($name->value, array_slice($attribute->args, 1), $attribute);
    }

    private function parseContainerTypes(string $kind, array $args, NodeAbstract $declaration): array
    {
        if ($kind === 'list' || $kind === 'dict') {
            return $this->parseTypedArrayDefinition($kind, $args, $declaration);
        }
        $expected = $kind === 'vector' ? 1 : 2;
        $owner = 'std::' . $kind;
        if (count($args) !== $expected) {
            $this->fatalError($declaration, $owner . ' expects ' . $expected . ' type argument(s)');
        }
        if ($kind === 'array') {
            return $this->stdArrayInfo($args[0]->value, $args[1]->value, $declaration);
        }
        $value = $this->parseStdValueTypeInfo($args[$expected - 1]->value, $owner);
        if ($kind === 'vector') {
            return $this->stdVectorInfo($value);
        }
        $keyStorage = $this->stdFixedWidthType($args[0]->value);
        if ($keyStorage === 'float32') {
            $this->fatalError($args[0]->value, "{$owner} cannot use float32 as a key");
        }
        $key = $keyStorage === null ? $this->parseStdMapKeyType($args[0]->value, $owner) : Type::INT;
        return $this->stdMapInfo($kind === 'map' ? 'map' : 'ordered_map', $key, $value, $keyStorage);
    }

    private function stdFixedWidthType(NodeAbstract $expr): ?string
    {
        if (!$this->isClassConstFetch($expr) || !$this->isNameExpr($expr->class) || !$this->isIdExpr($expr->name)
            || strcasecmp(ltrim($expr->class->toString(), '\\'), 'Type') !== 0) {
            return null;
        }
        $name = strtolower($expr->name->name);
        return isset(FixedWidthType::TYPES[$name]) ? $name : null;
    }

    private function stdValueStorage(array $info): string
    {
        return isset($info['valueStorage']) ? FixedWidthType::TYPES[$info['valueStorage']]['cpp'] : $info['type'];
    }

    private function stdVectorInfo(array $value): array
    {
        $element = $this->getStdContainerElementType($this->stdValueStorage($value), $value['class']);
        return $value + [
            'kind' => 'vector',
            'decl' => Type::STD_VECTOR . '<' . $element . '>',
            'size' => null,
        ];
    }

    private function stdMapInfo(string $kind, string $key, array $value, ?string $keyStorage = null): array
    {
        if ($keyStorage !== null) {
            $value['keyStorage'] = $keyStorage;
        }
        return $value + [
            'kind' => $kind,
            'decl' => $this->getStdMapDecl(
                Type::stdContainerType($kind),
                $keyStorage === null ? $key : FixedWidthType::TYPES[$keyStorage]['cpp'],
                $this->stdValueStorage($value),
                $value['class'],
            ),
            'keyType' => $key,
        ];
    }

    private function stdArrayInfo(Expr $element, Expr $shape, NodeAbstract $owner): array
    {
        $typeInfo = $this->parseStdValueTypeInfo($element, 'std::array');
        $dimensions = $this->parseStdArrayDimensions($shape);
        $totalElements = 1;
        foreach ($dimensions as $dimension) {
            if ($dimension !== 0 && $totalElements > intdiv(PHP_INT_MAX, $dimension)) {
                $this->fatalError($owner, 'std::array dimensions are too large');
            }
            $totalElements *= $dimension;
        }
        $storage = $this->stdValueStorage($typeInfo);
        $bytesPerElement = $this->getStdValueTypeBytes($typeInfo);
        if ($totalElements !== 0 && $totalElements > intdiv(PHP_INT_MAX, $bytesPerElement)) {
            $this->fatalError($owner, 'std::array dimensions exceed the supported storage size');
        }

        return $typeInfo + [
            'kind' => 'array',
            'decl' => $this->getStdArrayDecl($storage, $dimensions, $typeInfo['class']),
            // Existing std::array lowering stores sizes inner-to-outer. Keep
            // that representation while exposing the canonical declaration
            // order explicitly for caches, diagnostics, and future consumers.
            'sizes' => array_reverse($dimensions),
            'dimensions' => $dimensions,
            'bytes' => $totalElements * $bytesPerElement,
        ];
    }

    /** @return list<int> */
    protected function parseStdArrayDimensions(NodeAbstract $expr): array
    {
        if ($this->isScalarInt($expr)) {
            $dimensions = [$expr->value];
        } elseif ($expr instanceof Expr\Array_) {
            if ($expr->items === []) {
                $this->fatalError($expr, 'std::array dimensions cannot be empty');
            }
            $dimensions = [];
            foreach ($expr->items as $item) {
                if ($item->key !== null || $item->unpack || !$this->isScalarInt($item->value)) {
                    $this->fatalError($item, 'std::array dimensions must be a positional array of integer literals');
                }
                $dimensions[] = $item->value->value;
            }
        } else {
            $this->fatalError($expr, 'std::array expects an integer size or a dimensions array');
        }
        foreach ($dimensions as $dimension) {
            if ($dimension < 0) {
                $this->fatalError($expr, 'std::array dimensions cannot be negative');
            }
        }
        return $dimensions;
    }

    protected function initializeStdContainerParameters(FunctionDef $function): string
    {
        $code = '';
        foreach ($function->argInfoList as $argument) {
            if ($argument->stdContainer === null) {
                continue;
            }
            $info = $argument->stdContainer;
            $info['parameter'] = true;
            if ($this->context->needsStdBindingSlot($this->unescapeVarName($argument->name), true)) {
                $info['checkedBinding'] = true;
            }
            $info = $this->registerStdStorage($argument->name, $info);
            if ($this->isStdContainerType($argument->type)) {
                $code .= isset($info['checkedBinding'])
                    ? $this->genNativeStdContainerLocal($argument->name, $info) . PHP_EOL
                    : '[[maybe_unused]] auto &' . $argument->name . '_ref = ' . $argument->name . ';' . PHP_EOL;
                continue;
            }
            $code .= 'if (UNEXPECTED(!' . $argument->name . '.isBox())) { php::throwStdContainerTypeMismatch(); }' . PHP_EOL;
            // A forwarding call only needs the owner, but the parameter still needs type validation.
            $ref = 'php::toStdContainer<' . $info['decl'] . '>(' . $argument->name . ', ' . $info['typeId'] . ')';
            $code .= isset($info['checkedBinding'])
                ? "php::StdContainerRef<{$info['decl']}> {$argument->name}_ref($ref);" . PHP_EOL
                : "[[maybe_unused]] auto &{$argument->name}_ref = $ref;" . PHP_EOL;
        }
        return $code;
    }

    protected function isFixedContainerBinding(Expr $expr): bool
    {
        if ($this->isVarExpr($expr)) {
            $name = $this->parseVariable($expr);
            return $this->isStdContainer($name) || $this->context->getTypedArrayContract($name) !== null;
        }
        $property = $this->findReadablePropertyDefinition($expr, true);
        return $property?->stdContainer !== null || $property?->typedArray !== null;
    }

    protected function parseContainerClear(Expr\MethodCall $call): string
    {
        if ($call->args) {
            $this->fatalError($call, 'Container clear() takes no arguments');
        }
        $this->assertImmutableMutationTarget($call->var);
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::VOID);
        $name = $this->stdContainerOperand($call->var);
        if ($name === null) {
            if ($this->isVarExpr($call->var)) {
                return '(void) (' . $this->parseWritableIdentifier($call->var) . ' = php::Array::emptyValue())';
            }
            if ($this->getTypedArrayPropertyDefinition($call->var) !== null) {
                return '(void) (' . $this->parseAssignFinally($call->var, new Expr\Array_(), false, true) . ')';
            }
            $info = $this->boxedContract($call->var);
            if ($info === null) {
                $this->fatalError($call, 'clear() requires a writable container');
            }
            return $this->withTemporaryContainer([$call->var, $info, []], $this->clearStdStorage(...));
        }
        $this->assertStdContainerStructureMutable($call, $name);
        return $this->clearStdStorage($name);
    }

    protected function parseContainerReserve(Expr\MethodCall $call): string
    {
        if (count($call->args) !== 1 || !$call->args[0] instanceof Node\Arg
            || $call->args[0]->unpack || $call->args[0]->name !== null) {
            $this->fatalError($call, 'reserve() expects one positional integer capacity');
        }
        $this->assertImmutableMutationTarget($call->var);
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::VOID);
        $capacity = $call->args[0]->value;
        $emit = function (string $name) use ($call, $capacity): string {
            if (!$this->isStdMap($name) && !$this->isStdVector($name)) {
                $this->fatalError($call, 'reserve() requires std::map or std::vector');
            }
            $this->assertStdContainerStructureMutable($call, $name);
            $this->assertExprCanBeUsedAsValue($capacity, 'capacity');
            $type = Type::getReferencedType($this->detectTypeOfExpr($capacity));
            if ($this->isNull($capacity) || !in_array($type, [Type::INT, Type::VAR], true)) {
                $this->fatalError($capacity, 'reserve() capacity must be int');
            }
            $ref = $this->stdContainerRef($name);
            $count = $this->checkedGenericValue(Type::INT, '', $this->parseExprAsValue($capacity));
            return $ref . '.reserve(' . $count . ')';
        };
        $name = $this->stdContainerOperand($call->var);
        if ($name !== null) {
            return $emit($name);
        }
        $info = $this->boxedContract($call->var);
        if ($info === null) {
            $this->fatalError($call, 'reserve() requires std::map or std::vector');
        }
        return $this->withTemporaryContainer([$call->var, $info, []], $emit);
    }

    private function clearStdStorage(string $name): string
    {
        $ref = $this->stdContainerRef($name);
        if (!$this->isStdArray($name)) {
            return $ref . '.clear()';
        }
        $info = $this->getStdContainerVarInfo($name);
        $default = $this->getStdContainerDefaultValueExpr($info['type'])
            ?? ($this->isNativeObjectClass($info['class'] ?? '') ? $this->nativeNull($info['class'])
                : $this->getStdContainerElementType($this->stdValueStorage($info)) . '{}');
        return "php::initializeStdContainer($ref, $default)";
    }

    /**
     * Resolve the Native value class of a std container factory without
     * creating container metadata. This is used before assignment lowering so
     * a global/static destination cannot accidentally outlive the temporary
     * NativeContainerRootFrame generated for function-local containers.
     */
    protected function getStdContainerFactoryNativeClass(NodeAbstract $expr): string
    {
        if (!$expr instanceof StaticCall
            || !$this->isNameExpr($expr->class)
            || !$this->isIdExpr($expr->name)
            || !$this->isStdClassExpr($expr->class)
        ) {
            return '';
        }

        $attribute = $expr->getAttribute(GenericLowering::FACTORY);
        if ($attribute === null) {
            return '';
        }
        $class = $this->parseStdContract($attribute)['class'] ?? '';
        return $this->isNativeObjectClass($class) ? $class : '';
    }

    protected function assertNativeStdContainerFunctionLocal(NodeAbstract $expr): void
    {
        if ($this->getStdContainerFactoryNativeClass($expr) !== '') {
            $this->fatalError(
                $expr,
                'Std containers holding Native objects must be function-local',
            );
        }
    }

    protected function isStdContainerIterating(string $var): bool
    {
        return $this->context->isStdContainerIterating($var);
    }

    protected function assertStdContainerStructureMutable(NodeAbstract $node, string $var): void
    {
        if ($this->isStdContainerIterating($var)) {
            $label = isset($this->getStdContainerVarInfo($var)['accessor']) ? $var : '$' . $var;
            $this->fatalError($node, "Cannot structurally modify std container `{$label}` during foreach");
        }
    }

    /**
     * Keep the declaring class in the storage key. Inherited accesses must
     * share the same foreach guard and must never alias a PHP local.
     */
    protected function stdContainerOperand(NodeAbstract $expr): ?string
    {
        if ($this->isVarExpr($expr)) {
            $var = $this->parseVariable($expr);
            return $this->isStdContainer($var) ? $var : null;
        }
        if ($expr instanceof Expr\PropertyFetch && $expr->name instanceof Node\Identifier) {
            $class = $this->detectClassOfExpr($expr->var);
            if (!$this->isNativeObjectClass($class)) {
                return null;
            }
            $result = $this->resolveNativeInstanceProperty($expr, $expr->name->name, $class);
            if ($result?->propertyDef->stdContainer === null) {
                return null;
            }
            // Type queries must not execute the receiver. Keep the expression
            // until code generation, distinguishing different objects of one class.
            $key = '->' . spl_object_id($expr);
            $info = $result->propertyDef->stdContainer;
            $info['receiver'] = $expr->var;
            $info['receiverClass'] = $class;
            $field = $this->getNativeObjectPropertyCppName($result->propertyDef, $result->classDef);
            $this->context->registerStdAccessor($key, $info, $field);
            return $key;
        }
        if (!$expr instanceof Expr\StaticPropertyFetch) {
            return null;
        }
        $result = $this->nativeClassStaticProperty($expr);
        if ($result === null || $result->propertyDef->stdContainer === null) {
            return null;
        }
        $key = $result->classDef->getNamespacedName(false) . '::$' . $result->property;
        $this->context->registerStdAccessor($key, $result->propertyDef->stdContainer, $this->getNativePropertyAccess($expr)->offset);
        return $key;
    }

    private function stdContainerOwner(string $name): string
    {
        $info = $this->context->getStdStorageInfo($name);
        if (($info['localStorage'] ?? null) === LocalStdContainerAnalyzer::LAZY) {
            return $name . '_ref.owner("' . $this->escapeString($this->unescapeVarName($name)) . '")';
        }
        // Passing or returning the Box must also reject an unbound local.
        return isset($info['checkedBinding']) && !$this->context->isStdBound($name)
            ? '((void) ' . $this->stdContainerRef($name) . ', ' . $name . ')' : $name;
    }

    private function stdContainerRef(string $key): string
    {
        $info = $this->getStdContainerVarInfo($key);
        if (isset($info['checkedBinding'])) {
            if ($this->context->isStdBound($key)) {
                return $key . '_ref.value()';
            }
            return $key . '_ref.get("' . $this->escapeString($this->unescapeVarName($key)) . '")';
        }
        if (!isset($info['receiver'])) {
            return $info['accessor'] ?? $key . '_ref';
        }
        // A callee or loop body may rebind the receiver while borrowing the
        // field. Pin its owner for the whole statement, including the loop.
        $receiver = $info['receiver'];
        $owner = $this->isVarExpr($receiver) ? $this->parseVariable($receiver) : null;
        if ($owner === null || ($owner !== 'this_' && !$this->isStableObject($owner))) {
            $owner = $this->materializeNativeObjectReceiver($receiver, $info['receiverClass']);
        }
        return $this->getNativeObjectMemberReceiver($owner) . $info['accessor'];
    }

    private function stdStorageType(string $key): string
    {
        if ($this->hasLocalVar($key)) {
            return $this->getVarType($key);
        }
        $info = $this->context->getStdStorageInfo($key);
        return $info !== null ? Type::stdContainerType($info['kind']) : '';
    }

    protected function isStdContainer(string $var): bool
    {
        return $this->isStdContainerType($this->stdStorageType($var));
    }

    protected function isStdContainerType(string $type): bool
    {
        return in_array($type, [
            Type::STD_ARRAY,
            Type::STD_VECTOR,
            Type::STD_MAP,
            Type::STD_ORDERED_MAP,
        ], true);
    }

    protected function isStdArray(string $var): bool
    {
        return $this->stdStorageType($var) === Type::STD_ARRAY;
    }

    protected function isStdVector(string $var): bool
    {
        return $this->stdStorageType($var) === Type::STD_VECTOR;
    }

    protected function isStdMap(string $var): bool
    {
        return $this->stdStorageType($var) === Type::STD_MAP;
    }

    protected function isStdOrderedMap(string $var): bool
    {
        return $this->stdStorageType($var) === Type::STD_ORDERED_MAP;
    }

    protected function getStdTypeKey(array $info): string
    {
        $parts = [
            'kind=' . $info['kind'],
            'decl=' . $info['decl'],
            'type=' . $info['type'],
            'class=' . ($info['class'] ?? ''),
        ];
        if (isset($info['keyType'])) {
            $parts[] = 'keyType=' . $info['keyType'];
        }
        return implode(';', $parts);
    }

    protected function addStdTypeId(array $info): array
    {
        $info['typeId'] = $this->registerStdType($this->getStdTypeKey($info));
        return $info;
    }

    protected function registerStdStorage(string $var, array $info): array
    {
        if (($info['localStorage'] ?? null) !== LocalStdContainerAnalyzer::DIRECT && !$this->isNativeObjectClass($info['class'] ?? '')) {
            $info = $this->addStdTypeId($info);
        }
        $this->context->registerStdStorage($var, $info);
        return $info;
    }

    protected function getStdContainerVarInfo(string $var): array
    {
        return $this->context->getStdStorageInfo($var)
            ?? throw new \LogicException('Missing std container storage: ' . $var);
    }

    protected function getStdContainerNativeObjectClass(string $var): string
    {
        if (!$this->isStdContainer($var)) {
            return '';
        }
        $class = $this->getStdContainerVarInfo($var)['class'] ?? '';
        return is_string($class) && $this->isNativeObjectClass($class) ? $class : '';
    }

    protected function assertStdContainerDoesNotEscapeNativeObjects(
        NodeAbstract $node,
        string $var,
    ): void {
        if ($this->getStdContainerNativeObjectClass($var) !== '') {
            $this->fatalError(
                $node,
                'Std containers holding Native objects cannot cross a PHP/ZendVM value boundary',
            );
        }
    }

    protected function genNativeStdContainerLocal(string $name, array $info): string
    {
        $decl = $info['decl'];
        $ref = $name . '_ref';
        if (isset($info['resultStorage'])) {
            // The caller already owns and roots this fixed array.
            return "[[maybe_unused]] auto &$ref = typephp_result;";
        }
        if (isset($info['checkedBinding'])) {
            $trace = $this->isNativeEnum($info['class']) ? ', false, true' : '';
            $initial = isset($info['parameter']) ? "($name)" : '';
            return "php::NativeContainerSlot<$decl$trace> $ref$initial;";
        }
        $code = $this->genDirectStdContainerLocal($name, $info);
        if ($this->isNativeEnum($info['class'] ?? '')) {
            return $code;
        }
        // Destroy the root before its storage.
        return $code . PHP_EOL . $this->getIndent() . "php::NativeContainerRootFrame<$decl> {$name}_native_root_frame($ref);";
    }

    protected function genDirectStdContainerLocal(string $name, array $info): string
    {
        $decl = $info['decl'];
        if (($info['localStorage'] ?? null) === LocalStdContainerAnalyzer::LAZY) {
            return "php::LazyStdContainerSlot<$decl> {$name}_ref({$info['typeId']});";
        }
        if (isset($info['checkedBinding'])) {
            return "php::NativeContainerSlot<$decl, false> {$name}_ref;";
        }
        $unused = isset($info['localStorage']) ? '[[maybe_unused]] ' : '';
        if ($info['kind'] === 'array') {
            // Fixed arrays embed their elements. Keep large allocations off the stack.
            return "auto $name = std::make_unique<$decl>();" . PHP_EOL . $this->getIndent()
                . $unused . "auto &{$name}_ref = *$name;";
        }
        $size = isset($info['size']) ? '(' . $info['size'] . ')' : '';
        return $unused . "$decl {$name}_ref$size;";
    }

    /** @param list<Expr\PropertyFetch> $properties */
    protected function parseNativeStdContainerPresence(Expr\ArrayDimFetch $node, string $op, array $properties = []): ?string
    {
        if (($access = $this->temporaryContainerAccess($node)) !== null) {
            if ($properties && !$this->isNativePointerClass($access[1]['class'] ?? '')) {
                return null;
            }
            return $this->withTemporaryContainer($access, fn(string $ref) =>
                $this->parseNativeStdContainerPresence($this->temporaryDimension($ref, $access[2]), $op, $properties));
        }
        $base = $this->stdDimensionBase($node);
        if ($base === null) {
            return null;
        }
        $info = $this->getStdContainerVarInfo($base);
        $class = $info['class'] ?? '';
        if ($properties && !$this->isNativePointerClass($class)) {
            return null;
        }

        $dims = [];
        for ($part = $node; $part instanceof Expr\ArrayDimFetch; $part = $part->var) {
            if ($part->dim === null) {
                $this->fatalError($part, 'Cannot use [] for reading');
            }
            $dims[] = $part->dim;
        }
        $depth = count($dims);
        $rank = count($info['dimensions'] ?? [1]);
        if ($depth > $rank) {
            $this->fatalError($node, $info['kind'] === 'array'
                ? 'std::array access level exceeds array dimensions' : 'Nested std container access is not supported');
        }
        if ($properties && $depth !== $rank) {
            return null;
        }

        $pointer = isset($info['checkedBinding']) && !$this->context->isStdBound($base)
            ? "({$base}_ref.isDefined() ? &{$base}_ref.value() : nullptr)"
            : '&' . $this->stdContainerRef($base);
        $indices = [];
        foreach (array_reverse($dims) as $dim) {
            // Keep any hoisted effects inside this operand of a multi-argument
            // isset(). C++ list initialization sequences dimensions left to right.
            [$key, $pre, $post] = $this->captureStmtLines(fn() => $this->stdIndex($info, $dim));
            $indices[] = $pre || $post
                ? $this->finishStdValueLambda('[&]() {' . PHP_EOL . $this->formatCapturedStmtLines($pre), $key, $post)
                : $key;
        }
        $index = $info['kind'] === 'array'
            ? "std::array<php::Int, $depth>{" . implode(', ', $indices) . '}'
            : $indices[0];

        if ($properties) {
            $test = $this->formatNativePropertyPresence('entry', $class, $properties,
                $op === self::OP_ISSET ? self::OP_ISSET : self::OP_NOT_EMPTY);
        } elseif ($depth < $rank) {
            $test = $op === self::OP_ISSET ? 'true' : 'entry.size() != 0';
        } elseif ($this->isNativeObjectClass($class)) {
            $test = 'static_cast<bool>(entry)';
        } else {
            $test = ($op === self::OP_ISSET ? 'php::exists' : 'php::notEmpty')
                . '(' . $this->promoteStdValue($info, 'entry') . ')';
        }
        $present = "php::stdTestElement($pointer, $index, [](const auto &entry) { return $test; })";
        return $op === self::OP_EMPTY ? '!' . $present : $present;
    }

    private function stdForeachValueType(array $info, string $valueVar): string
    {
        if (count($info['sizes'] ?? []) > 1) {
            return Type::ARRAY;
        }
        if ($info['type'] === Type::OBJECT && $this->isNativeObjectClass($info['class'] ?? '')) {
            $this->addNativeObject($valueVar, $info['class']);
            $this->context->forgetObjectDispatchClass($valueVar);
            return $this->getNativeStorageType($info['class']);
        }
        if ($info['type'] === Type::OBJECT and $info['class']) {
            $this->addObject($valueVar, $info['class']);
        } else {
            $this->context->forgetObjectDispatchClass($valueVar);
        }
        return $info['type'];
    }

    protected function getStdArrayDecl(string $type, array $sizes, ?string $class = null): string
    {
        $decl = str_repeat(Type::STD_ARRAY . '<', count($sizes));
        $decl .= $this->getStdContainerElementType($type, $class);
        for ($i = count($sizes) - 1; $i >= 0; $i--) {
            $decl .= ', ' . $sizes[$i] . '>';
        }
        return $decl;
    }

    private function getStdValueTypeBytes(array $info): int
    {
        if (isset($info['valueStorage'])) {
            return FixedWidthType::TYPES[$info['valueStorage']]['bytes'];
        }
        return match ($info['type']) {
            Type::BOOL => 1,
            Type::INT, Type::FLOAT => 8,
            default => 16,
        };
    }

    protected function getNestedStdArrayInfo(array $info, int $accessLevel): ?array
    {
        $sizes = array_reverse($info['sizes']);
        if ($accessLevel >= count($sizes)) {
            return null;
        }

        $nestedSizes = array_slice($sizes, $accessLevel);
        $storage = $this->stdValueStorage($info);
        return [
            'kind' => 'array',
            'decl' => $this->getStdArrayDecl($storage, $nestedSizes, $info['class']),
            'type' => $info['type'],
            'class' => $info['class'],
            'valueStorage' => $info['valueStorage'] ?? null,
            'sizes' => array_reverse($nestedSizes),
            'dimensions' => $nestedSizes,
            'bytes' => array_product($nestedSizes) * $this->getStdValueTypeBytes($info),
        ];
    }

    protected function getStdArrayDimFetchContainerInfo(Expr\ArrayDimFetch $expr): ?array
    {
        $info = $this->getStdArrayInfo($expr);
        return $info === null ? null : $this->getNestedStdArrayInfo($info, $this->stdAccessDepth($expr));
    }

    /** A proper prefix of the dimensions denotes an embedded fixed array. */
    private function stdRowContract(Expr\ArrayDimFetch $expr): ?array
    {
        $row = $this->getStdArrayDimFetchContainerInfo($expr);
        if ($row === null && ($access = $this->temporaryContainerAccess($expr)) !== null
            && $access[1]['kind'] === 'array') {
            $row = $this->getNestedStdArrayInfo($access[1], count($access[2]));
        }
        return $row === null ? null : $this->stdResultContract($row);
    }

    /** Copy the row while its parent is alive. Never expose an interior reference as an owner. */
    private function emitStdRow(Expr\ArrayDimFetch $expr, array $info, ?string $slot = null): string
    {
        $copy = function (Expr\ArrayDimFetch $row) use ($info, $slot): string {
            $source = $this->parseStdArrayDimFetch($row);
            if ($slot !== null) {
                return "(void) ($slot = $source)";
            }
            $id = $this->addStdTypeId($info)['typeId'];
            return "php::copyStdContainer($id, $source)";
        };
        if ($this->isStdArrayExpr($expr)) {
            return $copy($expr);
        }
        $access = $this->temporaryContainerAccess($expr);
        return $this->withTemporaryContainer($access,
            fn(string $ref) => $copy($this->temporaryDimension($ref, $access[2])), void: $slot !== null);
    }

    private function stdAccessDepth(Expr\ArrayDimFetch $expr): int
    {
        $depth = 1;
        while ($expr->var instanceof Expr\ArrayDimFetch) {
            $expr = $expr->var;
            $depth++;
        }
        return $depth;
    }

    /** Inspect a subscript without lowering the receiver or its indices. */
    protected function stdElementInfo(Expr\ArrayDimFetch $expr): ?array
    {
        $key = $this->stdDimensionBase($expr);
        if ($key === null) {
            return null;
        }
        $info = $this->getStdContainerVarInfo($key);
        if ($info['kind'] === 'array' && $this->stdAccessDepth($expr) < count($info['dimensions'])) {
            return ['type' => Type::ARRAY, 'class' => null];
        }
        return $info;
    }

    protected function isSameStdContainerInfo(array $leftInfo, array $rightInfo): bool
    {
        return $this->getStdTypeKey($leftInfo) === $this->getStdTypeKey($rightInfo);
    }

    protected function getStdContainerExprInfo(NodeAbstract $expr): ?array
    {
        if (($operand = $this->stdContainerOperand($expr)) !== null) {
            return $this->getStdContainerVarInfo($operand);
        }
        if ($this->isArrayDimFetch($expr) and $this->isStdArrayExpr($expr)) {
            return $this->getStdArrayDimFetchContainerInfo($expr);
        }
        return null;
    }

    protected function assertStdContainerArithmeticOperands(NodeAbstract $left, NodeAbstract $right, string $operator): void
    {
        if (!in_array(rtrim($operator, '='), ['+', '-', '*', '/', '%', '**', '&', '|', '^', '<<', '>>'], true)) {
            return;
        }

        foreach ([$left, $right] as $operand) {
            $info = $this->getStdContainerOperatorInfo($operand);
            if ($info === null) {
                continue;
            }
            $container = match ($info['kind']) {
                'array' => 'std::array',
                'vector' => 'std::vector',
                'map' => 'std::map',
                'ordered_map' => 'std::orderedMap',
            };
            $this->fatalError($operand, "Operator '{$operator}' is not supported for {$container} containers; operate on individual elements instead");
        }
    }

    private function getStdContainerOperatorInfo(NodeAbstract $expr): ?array
    {
        if ($expr instanceof Expr\ErrorSuppress) {
            return $this->getStdContainerOperatorInfo($expr->expr);
        }
        if (($info = $this->getStdContainerExprInfo($expr)) !== null) {
            return $info;
        }
        if ($expr instanceof Expr\ArrayDimFetch) {
            $info = $this->getStdContainerOperatorInfo($expr->var);
            return $info !== null && $info['kind'] === 'array'
                ? $this->getNestedStdArrayInfo($info, 1)
                : null;
        }
        if (($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch)
            && $expr->name instanceof Node\Identifier
        ) {
            $class = $this->detectClassOfExpr($expr->var);
            if ($class === '' && $expr->var instanceof Expr\Variable) {
                $class = $this->getDeclaredObjectType($this->parseVariable($expr->var));
            }
            return $class !== ''
                ? $this->resolveNativeInstanceProperty($expr, $expr->name->name, $class)?->propertyDef?->stdContainer
                : null;
        }
        if ($expr instanceof Expr\StaticPropertyFetch && $expr->name instanceof Node\VarLikeIdentifier) {
            $this->resolveNativeStaticPropertyFetch($expr);
            return $this->getNativePropertyDef($expr)?->stdContainer;
        }
        return null;
    }

    protected function parseStdContainerCopyExpr(NodeAbstract $expr): string
    {
        if (($operand = $this->stdContainerOperand($expr)) !== null) {
            return $this->stdContainerRef($operand);
        }
        if ($this->isArrayDimFetch($expr) and $this->isStdArrayExpr($expr)) {
            return $this->parseStdArrayDimFetch($expr);
        }
        return $this->parseExpr($expr);
    }

    protected function isStdArrayExpr(Expr\ArrayDimFetch $expr): bool
    {
        $info = $this->getStdArrayInfo($expr);
        return $info !== null;
    }

    protected function isStdContainerExpr(Expr\ArrayDimFetch $expr): bool
    {
        return $this->stdDimensionBase($expr) !== null || $this->temporaryContainerAccess($expr) !== null;
    }

    protected function getStdArrayInfo(Expr\ArrayDimFetch $expr): ?array
    {
        $var = $this->stdDimensionBase($expr);
        return $var !== null && $this->isStdArray($var) ? $this->getStdContainerVarInfo($var) : null;
    }

    private function stdDimensionBase(Expr\ArrayDimFetch $expr): ?string
    {
        $base = $expr->var;
        while ($base instanceof Expr\ArrayDimFetch) {
            $base = $base->var;
        }
        return $this->stdContainerOperand($base);
    }

    protected function getStdContainerInfo(Expr\ArrayDimFetch $expr): ?array
    {
        $var = $this->stdDimensionBase($expr);
        return $var !== null && !$this->isStdArray($var) ? $this->getStdContainerVarInfo($var) : null;
    }

    protected function parseStdArrayAssign(NodeAbstract $left, NodeAbstract $right): string
    {
        $info = $this->getStdArrayInfo($left);
        $arrayDimFetch = $this->parseStdArrayDimFetch($left);
        $depth = $this->stdAccessDepth($left);
        if ($depth < count($info['dimensions'])) {
            $leftInfo = $this->getNestedStdArrayInfo($info, $depth);
            $rightInfo = $this->getStdContainerExprInfo($right);
            if ($rightInfo !== null and $this->isSameStdContainerInfo($leftInfo, $rightInfo)) {
                return $arrayDimFetch . ' = ' . $this->parseStdContainerCopyExpr($right);
            }
            $this->fatalError($right, 'Cannot assign non-matching value to nested std::array');
        }
        return $arrayDimFetch . ' = ' . $this->convertStdValueExpr($info, $right);
    }

    protected function parseStdContainerAssign(Expr\ArrayDimFetch $left, NodeAbstract $right): string
    {
        if (($access = $this->temporaryContainerAccess($left)) !== null) {
            return $this->withTemporaryContainer($access, fn(string $ref) =>
                $this->parseStdContainerAssign($this->temporaryDimension($ref, $access[2]), $right));
        }
        if ($this->isStdArrayExpr($left)) {
            return $this->parseStdArrayAssign($left, $right);
        }

        $info = $this->getStdContainerInfo($left);
        if ($info['kind'] === 'vector' && $left->dim === null) {
            if (($vector = $this->stdContainerOperand($left->var)) === null) {
                $this->fatalError($left, 'std::vector append only supports a vector variable');
            }
            $this->assertStdContainerStructureMutable($left, $vector);
            return $this->stdContainerRef($vector) . '.push_back(' . $this->convertStdValueExpr($info, $right) . ')';
        }
        if ($left->dim === null) {
            $this->fatalError($left, 'std map expects a key');
        }

        return $this->parseStdContainerOffsetSet($left, $this->convertStdValueExpr($info, $right));
    }

    protected function parseStdArrayAssignOp(Expr\AssignOp $expr, string $op): string
    {
        $binaryOp = $this->removeAssignOp($op);
        if ($binaryOp === '.') {
            $this->fatalError($expr, 'Cannot concat string to std::array');
        }

        $info = $this->getStdArrayInfo($expr->var);
        $arrayDimFetch = $this->parseStdArrayDimFetch($expr->var);
        if ($this->stdAccessDepth($expr->var) < count($info['dimensions'])) {
            $this->fatalError($expr, 'Cannot use assign operator on nested std::array');
        }
        $rightExpr = $this->parseExpr($expr->expr);
        if (in_array($info['type'], [Type::BIGINT, Type::BIGFLOAT, Type::DECIMAL], true)) {
            $rightType = $this->detectTypeOfExpr($expr->expr);
            $item = $this->genTmpVarName();
            $bigExpr = $this->parseBigAssignOpExpr(
                $item,
                $info['type'],
                $rightExpr,
                $rightType,
                $binaryOp,
                $expr->var,
                $expr->expr
            );
            return '([&](php::Var &' . $item . ') -> php::Var & { return ' . $item . ' = ' . $bigExpr . '; })('
                . $arrayDimFetch . ')';
        }
        $rhs = $this->convertParsedStdValueExpr($info, $expr->expr, $rightExpr);
        return $this->stdCompoundAssignment($info, $arrayDimFetch, $binaryOp, $rhs);
    }

    /** A literal RHS cannot change the key before the map lookup. */
    private function canBorrowMapUpdateKey(Expr\AssignOp $node): bool
    {
        $slot = $node->var;
        if (!$slot instanceof Expr\ArrayDimFetch || !$slot->var instanceof Expr\Variable
            || !$slot->dim instanceof Expr\Variable || !is_string($slot->dim->name)
            || !($node->expr instanceof Node\Scalar\Int_ || $node->expr instanceof Node\Scalar\Float_)) {
            return false;
        }
        $key = $this->escapeVarName($slot->dim->name);
        return $this->hasLocalVar($key) && $this->getRawVarType($key) === Type::STR
            && ($this->getStdContainerInfo($slot)['kind'] ?? null) === 'map';
    }

    protected function parseStdContainerAssignOp(Expr\AssignOp $expr, string $op): string
    {
        if (($access = $this->temporaryContainerAccess($expr->var)) !== null) {
            return $this->withTemporaryContainer($access, function (string $ref) use ($access, $expr, $op): string {
                $update = clone $expr;
                $update->var = $this->temporaryDimension($ref, $access[2]);
                return $this->parseStdContainerAssignOp($update, $op);
            });
        }
        if ($this->isStdArrayExpr($expr->var)) {
            return $this->parseStdArrayAssignOp($expr, $op);
        }

        $binaryOp = $this->removeAssignOp($op);
        if ($binaryOp === '.') {
            $this->fatalError($expr, 'Cannot concat string to std container');
        }

        $info = $this->getStdContainerInfo($expr->var);
        $containerDimFetch = $this->parseStdContainerDimFetch($expr->var, true);
        if (in_array($info['type'], [Type::BIGINT, Type::BIGFLOAT, Type::DECIMAL], true)) {
            // A call on the RHS may reserve or grow the same container.
            // Evaluate it before borrowing the element for arithmetic.
            $rightExpr = $this->parseOrderedOperand($expr->expr, false, !$expr->expr instanceof Node\Scalar);
            $rightType = $this->detectTypeOfExpr($expr->expr);
            $item = $this->genTmpVarName();
            $bigExpr = $this->parseBigAssignOpExpr(
                $item,
                $info['type'],
                $rightExpr,
                $rightType,
                $binaryOp,
                $expr->var,
                $expr->expr
            );
            return '([&](php::Var &' . $item . ') -> php::Var { return ' . $item . ' = ' . $bigExpr . '; })('
                . $containerDimFetch . ')';
        }
        $rightExpr = $this->parseExpr($expr->expr);
        $rhs = $this->convertParsedStdValueExpr($info, $expr->expr, $rightExpr);
        return $this->stdCompoundAssignment($info, $containerDimFetch, $binaryOp, $rhs);
    }

    private function stdCompoundAssignment(array $info, string $left, string $op, string $right): string
    {
        if (!isset($info['valueStorage'])) {
            return "$left $op= $right";
        }
        return $this->fixedWidthCompoundAssignment($info['type'], $this->stdValueStorage($info), $left, $op, $right);
    }

    protected function parseStdArrayDimFetch(Expr\ArrayDimFetch $expr): string
    {
        $tmp = $expr;
        $dims = [];
        $info = $this->getStdArrayInfo($expr);

        while (true) {
            if ($this->isArrayDimFetch($tmp)) {
                if ($tmp->dim === null) {
                    $this->fatalError($tmp, 'std::array expects an index');
                }
                $dims[] = $tmp->dim;
                $tmp = $tmp->var;
            } else {
                break;
            }
        }
        if (($baseVar = $this->stdContainerOperand($tmp)) === null) {
            $this->fatalError($expr, 'std::array expects a variable');
        }

        $dims = array_reverse($dims);
        $sizes = array_reverse($info['sizes']);
        if (count($dims) > count($sizes)) {
            $this->fatalError($expr, 'std::array access level exceeds array dimensions');
        }

        $nesting = [$this->stdContainerRef($baseVar)];
        foreach ($dims as $level => $dim) {
            $size = $sizes[$level];
            if ($this->isScalarInt($dim)) {
                if ($dim->value < 0 || $dim->value >= $size) {
                    $this->fatalError($dim, "std::array index out of bounds: index {$dim->value}, size {$size}");
                }
            }
            $nesting[] = '[' . Symbol::safeIndex($this->stdIndex($info, $dim), $size) . ']';
        }

        return implode('', $nesting);
    }

    protected function parseForeachStdContainer(Foreach_ $node, string $container): string
    {
        $info = $this->getStdContainerVarInfo($container);
        if (count($info['dimensions'] ?? []) > 1 && $this->isNativeObjectClass($info['class'] ?? '')) {
            $this->fatalError($node, 'A Native array row cannot be converted to a PHP array by foreach');
        }
        [$ref, $before, $after] = $this->captureStmtLines(fn() => $this->stdContainerRef($container));
        return $this->context->withStdContainerIteration($container, function () use ($node, $container, $ref, $before, $after): string {
            $iterator = $this->genTmpVarName();
            $code = $this->formatCapturedStmtLines($before) . $this->getIndent() . '{' . PHP_EOL;
            [$loop, $valueVar] = $this->withIndentedBlock(function () use ($node, $container, $iterator, $ref): array {
                $code = '';
                $info = $this->getStdContainerVarInfo($container);
                if (isset($info['receiver']) || isset($info['checkedBinding'])) {
                    $field = $this->genTmpVarName();
                    $code .= $this->getIndent() . "auto &$field = $ref;" . PHP_EOL;
                    $ref = $field;
                }
                if (!$this->isStdArray($container)) {
                    $guard = $this->genTmpVarName();
                    $code .= $this->getIndent() . "auto $guard = $ref.iterationGuard();" . PHP_EOL;
                }
                [$loop, $valueVar] = $this->parseStdContainerForeachLoop($node, $container, $iterator, $ref);
                return [$code . $this->getIndent() . $loop, $valueVar];
            });
            $this->context->forgetObjectDispatchClass($valueVar);
            return $code . $loop . PHP_EOL . $this->getIndent() . '}'
                . ($after ? PHP_EOL . rtrim($this->formatCapturedStmtLines($after)) : '');
        });
    }

    /** @return array{string, string} Rendered loop and its value binding. */
    private function parseStdContainerForeachLoop(Foreach_ $node, string $container, string $iterator, string $ref): array
    {
        $code = "for (auto $iterator = $ref.begin(); $iterator != $ref.end(); ++$iterator) {" . PHP_EOL;
        $info = $this->getStdContainerVarInfo($container);
        $sequence = $this->isStdVector($container) || $this->isStdArray($container);
        $key = $sequence ? "$iterator - $ref.begin()" : "{$iterator}->first";
        $value = $sequence ? "*$iterator" : "{$iterator}->second";
        return $this->renderStdForeachLoop($node, $info, $code, $key, $value);
    }

    /** Bind both materialized and streamed elements with the same checks and promotions. */
    private function renderStdForeachLoop(Foreach_ $node, array $info, string $code, string $key, string $value): array
    {
        [$assignments, $body, $valueVar] = $this->withIndentedBlock(function () use ($node, $info, $key, $value): array {
            if ($node->byRef) {
                $this->fatalError($node, 'Cannot use & with std container foreach');
            }
            $code = '';
            if ($node->keyVar) {
                $type = $info['keyType'] ?? Type::INT;
                $write = '';
                if ($this->isTypedForeachTarget($node->keyVar)) {
                    [$keyVar, $write] = $this->typedForeachBinding($node->keyVar, $type);
                } else {
                    $keyVar = $this->parseIdentifier($node->keyVar);
                    $this->checkVar($node, $keyVar, $type);
                }
                if (isset($info['keyStorage'])) {
                    $key = "static_cast<php::Int>($key)";
                }
                $code .= $this->getIndent() . "$keyVar = $key;" . PHP_EOL . $write;
            }

            $write = '';
            if ($this->isTypedForeachTarget($node->valueVar)) {
                if (count($info['dimensions'] ?? []) > 1 || $this->isNativeObjectClass($info['class'] ?? '')) {
                    $this->fatalError($node, 'Cannot store a fixed array row or Native object in a typed PHP array');
                }
                [$valueVar, $write] = $this->typedForeachBinding($node->valueVar, $info['type'], $info['class'] ?? '');
            } elseif ($this->isVarExpr($node->valueVar)) {
                $valueVar = $this->parseIdentifier($node->valueVar);
                $this->checkVar($node, $valueVar, $this->stdForeachValueType($info, $valueVar));
            } else {
                $this->fatalError($node, 'Cannot assign value to std container foreach');
            }
            if (count($info['dimensions'] ?? []) <= 1) {
                $value = $this->promoteStdValue($info, $value);
            }
            $code .= $this->getIndent() . "$valueVar = $value;" . PHP_EOL . $write;

            return [$code, $this->parseForeachBody($node), $valueVar];
        });
        $code .= $assignments;
        $code .= $this->parseBeforeStmtLines() . PHP_EOL;
        $code .= $body . PHP_EOL;
        $code .= $this->getIndent() . '}';
        return [$code, $valueVar];
    }

    /** A numeric operand consumes the property before the next expression. */
    private function copyStdElementProperty(Expr $expr): ?string
    {
        if ($this->isWasiTarget() || !$expr instanceof Expr\PropertyFetch || !$expr->name instanceof Node\Identifier
            || !$expr->var instanceof Expr\ArrayDimFetch || !$expr->var->var instanceof Expr\Variable
            || $expr->var->dim === null || ($info = $this->getStdContainerInfo($expr->var)) === null
            || $info['kind'] !== 'map' || $info['type'] !== Type::OBJECT
            || $this->isNativeObjectClass($info['class'] ?? '')) {
            return null;
        }
        $property = $this->findReadablePropertyDefinition($expr);
        if (!$property || !$property->isPublic() || $property->getter || $property->virtual
            || !in_array($property->type, [Type::INT, Type::FLOAT], true)) {
            return null;
        }
        $map = $this->stdContainerRef($this->stdDimensionBase($expr->var));
        $key = $this->stdIndex($info, $expr->var->dim);
        return 'typephp_copy_element_property(' . $map . '.offsetGet(' . $key . '), '
            . $this->getLiteralString($expr->name->toString()) . ', ' . $this->getPropertyAccessCache() . ')';
    }

    protected function parseStdContainerDimFetch(Expr\ArrayDimFetch $expr, bool $forUpdate = false): string
    {
        if (($array = $this->getStdArrayInfo($expr)) !== null) {
            if ($this->isNativeObjectClass($array['class'] ?? '')
                && $this->stdAccessDepth($expr) < count($array['dimensions'])) {
                $this->fatalError($expr, 'A Native array row cannot be converted to a PHP array');
            }
            $access = $this->parseStdArrayDimFetch($expr);
            return !$forUpdate && !$this->isArrayDimFetchUpdate($expr)
                && $this->stdAccessDepth($expr) === count($array['dimensions'])
                ? $this->promoteStdValue($array, $access) : $access;
        }

        $info = $this->getStdContainerInfo($expr);
        $tmp = $expr;
        $dims = [];
        while (true) {
            if ($this->isArrayDimFetch($tmp)) {
                $dims[] = $tmp->dim;
                $tmp = $tmp->var;
            } else {
                break;
            }
        }
        if (($container = $this->stdContainerOperand($tmp)) === null) {
            $this->fatalError($expr, 'std container expects a variable');
        }
        if (count($dims) !== 1) {
            $this->fatalError($expr, 'Nested std::vector/std::map/std::orderedMap access is not supported');
        }
        $dim = $dims[0];
        if ($dim === null) {
            $this->fatalError($expr, 'std container expects an index');
        }

        $key = $this->stdIndex($info, $dim);
        $method = $forUpdate && ($info['kind'] === 'map' || $info['kind'] === 'ordered_map')
            ? 'offsetGetForUpdate'
            : ($info['kind'] === 'map' && !$this->isArrayDimFetchUpdate($expr) ? 'readValue' : 'offsetGet');
        $args = $key;
        if ($method === 'offsetGetForUpdate') {
            $defaultValue = $this->getStdContainerDefaultValueExpr($info['type']);
            if ($defaultValue !== null) {
                $method = 'offsetGetForUpdateLazy';
                $args .= ', []() { return ' . $defaultValue . '; }';
            }
        }
        $access = $this->stdContainerRef($container) . '.' . $method . '(' . $args . ')';

        // readValue returns a snapshot, so ordered operands can keep the
        // declared scalar type even if the next operand mutates the map.
        if ($method === 'readValue' && $this->usesNativeScalarStorage($info['type'])
            && $this->getNativeType($info['type']) === $info['type']) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, $info['type']);
        }
        return $forUpdate || $this->isArrayDimFetchUpdate($expr) ? $access : $this->promoteStdValue($info, $access);
    }

    protected function parseStdContainerOffsetSet(Expr\ArrayDimFetch $expr, string $value): string
    {
        $info = $this->getStdContainerInfo($expr);
        if ($expr->dim === null) {
            $this->fatalError($expr, 'std container expects an index');
        }
        if (($container = $this->stdContainerOperand($expr->var)) === null) {
            $this->fatalError($expr, 'std container expects a variable');
        }
        $index = $this->stdIndex($info, $expr->dim);
        return $this->stdContainerRef($container) . '.offsetSet(' . $index . ', ' . $value . ')';
    }

    private function stdIndex(array $info, Expr $expr): string
    {
        $expected = $info['keyType'] ?? Type::INT;
        $actual = Type::getReferencedType($this->detectTypeOfExpr($expr));
        if ($this->isNull($expr) || ($actual !== $expected && $actual !== Type::VAR)) {
            $this->fatalError($expr, 'Std container key must have type ' . $expected);
        }
        $storage = $info['keyStorage'] ?? null;
        if (($field = $this->matchingStdField($expr, $storage)) !== null) {
            return $field;
        }
        $index = $this->parseExprAsValue($expr);
        if ($expected === Type::STR && $expr instanceof Expr\Variable
            && $this->hasLocalVar($index) && $this->getRawVarType($index) === Type::STR) {
            return $index;
        }
        if ($actual === Type::VAR || ($expected === Type::INT && $this->varIntTypes && $this->exprCanOverflowInt($expr))) {
            return $this->castStdStorage($storage, $this->checkedGenericValue($expected, '', $index));
        }
        return $this->convertStdContainerKey($info, $index);
    }

    protected function convertStdContainerKey(array $info, string $index): string
    {
        if (($info['keyType'] ?? Type::INT) === Type::STR) {
            return $this->convertStringExpr($index);
        }
        return $this->castStdStorage($info['keyStorage'] ?? null, $this->convertIntExpr($index));
    }

    protected function getStdContainerDefaultValueExpr(string $type): ?string
    {
        return match ($type) {
            Type::BIGINT => 'php::BigInt::newInstance(0)',
            Type::BIGFLOAT => 'php::BigFloat::newInstance(0)',
            Type::DECIMAL => 'php::Decimal::newInstance(0)',
            default => null,
        };
    }

    /** Return the one-array value-initializer overload, if this call uses it. */
    protected function getStdValueInitializer(Expr\StaticCall $expr): ?Expr\Array_
    {
        if (count($expr->args) !== 1) {
            return null;
        }
        $argument = $expr->args[0];
        $value = $argument->value;
        if (!$value instanceof Expr\Array_) {
            return null;
        }
        if ($argument->name !== null || $argument->unpack || $argument->byRef) {
            $this->fatalError($argument, 'Std container value initialization requires one positional array argument');
        }
        return $value;
    }

    /** @return array{type: string, class: ?string} */
    protected function inferStdInitializerValueType(NodeAbstract $expr, string $owner): array
    {
        $this->assertExprCanBeUsedAsValue($expr, $owner . ' value');
        // Native locals report their C++ pointer storage as their expression
        // type. Use the declared class for the same contract as Foo::class.
        $class = $this->detectClassOfExpr($expr);
        if ($this->isNativeObjectClass($class)) {
            return ['type' => Type::OBJECT, 'class' => $class];
        }
        $type = Type::getReferencedType($this->detectTypeOfExpr($expr));
        if ($type === Type::VAR) {
            $this->fatalError($expr, $owner . ' requires a statically known element type');
        }
        if (!in_array($type, [
            Type::INT,
            Type::FLOAT,
            Type::BOOL,
            Type::STR,
            Type::ARRAY,
            Type::OBJECT,
            Type::BIGINT,
            Type::BIGFLOAT,
            Type::DECIMAL,
            Type::STREAM,
            Type::BOX,
        ], true)) {
            $this->fatalError($expr, $owner . ' unsupported initializer value type');
        }
        if ($type === Type::INT && $this->varIntTypes && $this->exprCanOverflowInt($expr)) {
            $this->fatalError($expr, $owner . ' integer values that may widen require an explicit toInt() or native integer conversion');
        }
        return ['type' => $type, 'class' => $type === Type::OBJECT && $class !== '' ? $class : null];
    }

    /** @param 'positional'|'integer'|'map' $keyMode */
    protected function checkStdFlatInitializer(Expr\Array_ $array, string $owner, string $keyMode, array $declared): void
    {
        foreach ($array->items as $item) {
            if ($item->unpack || $item->byRef) {
                $this->fatalError($item, $owner . ' initializer does not support unpacking or references');
            }
            if ($keyMode === 'positional' && $item->key !== null) {
                $this->fatalError($item->key, $owner . ' initializer requires positional array elements');
            }
            if ($keyMode === 'map' && $item->key === null) {
                $this->fatalError($item, $owner . ' initializer requires an explicit key for every value');
            }
            if ($item->key !== null && $keyMode !== 'positional') {
                $actualKeyType = Type::getReferencedType($this->detectTypeOfExpr($item->key));
                if (!in_array($actualKeyType, [Type::INT, Type::STR], true)) {
                    $this->fatalError($item->key, $owner . ' initializer keys must have a statically known int or string type');
                }
                if ($actualKeyType === Type::INT && $this->varIntTypes && $this->exprCanOverflowInt($item->key)) {
                    $this->fatalError($item->key, $owner . ' integer keys that may widen require an explicit toInt() or native integer conversion');
                }
                if ($keyMode === 'integer' && $actualKeyType !== Type::INT) {
                    $this->fatalError($item->key, $owner . ' initializer keys must have type int');
                }
                if ($declared['keyType'] !== $actualKeyType) {
                    $this->fatalError($item->key, $owner . ' initializer keys must match the declared key type');
                }
            }
            $this->checkDeclaredStdValue($declared, $item->value, $owner);
            // List/Dict store zvals. Normalize integer literals and expressions
            // before emitting the array, including typed property defaults.
            if (in_array($declared['kind'], ['list', 'dict'], true) && $declared['type'] === Type::FLOAT
                && Type::getReferencedType($this->detectTypeOfExpr($item->value)) === Type::INT) {
                $item->value = $item->value instanceof Node\Scalar\Int_
                    ? new Node\Scalar\Float_((float) $item->value->value, $item->value->getAttributes())
                    : new Expr\Cast\Double($item->value, $item->value->getAttributes());
            }
        }
    }

    protected function parseStdContainerOffsetUnset(Expr\ArrayDimFetch $expr): string
    {
        if (($access = $this->temporaryContainerAccess($expr)) !== null) {
            return $this->withTemporaryContainer($access, fn(string $ref) =>
                $this->parseStdContainerOffsetUnset($this->temporaryDimension($ref, $access[2])));
        }
        if ($expr->dim === null) {
            $this->fatalError($expr, 'std container expects an index');
        }

        if ($this->isStdArrayExpr($expr)) {
            $info = $this->getStdArrayInfo($expr);
            $defaultValue = $this->getStdContainerDefaultValueExpr($info['type']);
            if ($defaultValue !== null) {
                return $this->parseStdArrayDimFetch($expr) . ' = ' . $defaultValue;
            }

            if (($container = $this->stdContainerOperand($expr->var)) !== null) {
                $parent = $this->stdContainerRef($container);
            } elseif ($this->isArrayDimFetch($expr->var)) {
                $parent = $this->parseStdArrayDimFetch($expr->var);
            } else {
                $this->fatalError($expr, 'std::array expects a variable');
            }
            $index = $this->stdIndex($info, $expr->dim);
            return $parent . '.offsetUnset(' . $index . ')';
        }

        $info = $this->getStdContainerInfo($expr);
        if ($info === null || ($container = $this->stdContainerOperand($expr->var)) === null) {
            $this->fatalError($expr, 'std container expects a variable');
        }
        $index = $this->stdIndex($info, $expr->dim);
        $defaultValue = $this->getStdContainerDefaultValueExpr($info['type']);
        if ($defaultValue !== null && $info['kind'] === 'vector') {
            return $this->stdContainerRef($container) . '.offsetSet(' . $index . ', ' . $defaultValue . ')';
        }
        return $this->stdContainerRef($container) . '.offsetUnset(' . $index . ')';
    }

    protected function getStdContainerElementType(string $type, ?string $class = null): string
    {
        if ($class !== null && $this->isNativeObjectClass($class)) {
            return $this->getNativeStorageType($class);
        }
        return match ($type) {
            Type::BIGINT, Type::BIGFLOAT, Type::DECIMAL, Type::STREAM, Type::BOX => Type::VAR,
            default => $type,
        };
    }

    protected function parseStdNativeType(NodeAbstract $expr, string $owner): string
    {
        if (!$this->isClassConstFetch($expr) || !$this->isNameExpr($expr->class) || !$this->isIdExpr($expr->name)
            || strcasecmp(ltrim($expr->class->toString(), '\\'), 'Type') !== 0) {
            $this->fatalError($expr, "An incorrect `{$owner}` definition");
        }
        return match ($expr->name->name) {
            'Int' => Type::INT,
            'Float' => Type::FLOAT,
            'Bool' => Type::BOOL,
            'BigInt' => Type::BIGINT,
            'BigFloat' => Type::BIGFLOAT,
            'Decimal' => Type::DECIMAL,
            default => $this->fatalError($expr, "An incorrect `{$owner}` definition"),
        };
    }

    protected function parseStdValueTypeInfo(NodeAbstract $expr, string $owner): array
    {
        if (!$this->isClassConstFetch($expr)) {
            $this->fatalError($expr, "{$owner} expects a Type constant or ClassName::class");
        }
        if (!$this->isNameExpr($expr->class) || !$this->isIdExpr($expr->name)) {
            $this->fatalError($expr, "An incorrect `{$owner}` definition");
        }
        $className = ltrim($expr->class->toString(), '\\');
        if (strcasecmp($className, 'Type') === 0) {
            if (($storage = $this->stdFixedWidthType($expr)) !== null) {
                return [
                    'type' => FixedWidthType::TYPES[$storage]['php'] === 'int' ? Type::INT : Type::FLOAT,
                    'class' => null,
                    'valueStorage' => $storage,
                ];
            }
            return [
                'type' => match ($expr->name->name) {
                    'Int', 'Float', 'Bool', 'BigInt', 'BigFloat', 'Decimal' => $this->parseStdNativeType($expr, $owner),
                    'String', 'Str' => Type::STR,
                    'Array' => Type::ARRAY,
                    'Object' => Type::OBJECT,
                    'Any' => Type::VAR,
                    'Stream' => Type::STREAM,
                    'Box' => Type::BOX,
                    default => $this->fatalError($expr, "An incorrect `{$owner}` definition"),
                },
                'class' => null,
            ];
        }
        if ($expr->name->name !== 'class') {
            $this->fatalError($expr, "{$owner} class value only supports ClassName::class");
        }
        $class = $this->parseStdClassValueType($expr, $owner);
        return ['type' => Type::OBJECT, 'class' => $class];
    }

    protected function parseStdClassValueType(Expr\ClassConstFetch $expr, string $owner): string
    {
        $class = $this->parseIdentifier($expr->class);
        if ($class === 'static') {
            $this->fatalError($expr, "{$owner} class value does not support static::class");
        }
        if ($class === 'self' || $class === 'this_') {
            if (!$this->classDef) {
                $this->fatalError($expr, "{$owner} class value cannot use self::class outside class scope");
            }
            $class = $this->getNamespacedClassName($this->class);
        } elseif ($class === 'parent') {
            if (!$this->classDef || !$this->classDef->extends) {
                $this->fatalError($expr, "{$owner} class value cannot use parent::class because current class does not extend any class");
            }
            $class = $this->getNamespacedClassName('\\' . $this->classDef->extends);
        } else {
            $class = $this->getNamespacedClassName($class);
        }
        $classDef = $this->getClassDef($class);
        if ($classDef !== null) {
            return $classDef->getNamespacedName(false);
        }
        // ClassDefs are prepared file by file, while a parameter in an earlier
        // file may already name a class declared later. The Native declaration
        // catalog is built up front and carries the canonical PHP name, so use
        // it to keep container type keys stable across translation units.
        $declared = $this->nativeClassDeclarations[strtolower(ltrim($class, '\\'))] ?? null;
        return $declared ?? strtolower($class);
    }

    private function castStdStorage(?string $storage, string $value): string
    {
        if ($storage === null) {
            return $value;
        }
        $cpp = FixedWidthType::TYPES[$storage]['cpp'];
        return "static_cast<$cpp>($value)";
    }

    private function promoteStdValue(array $info, string $value): string
    {
        return isset($info['valueStorage']) ? "static_cast<{$info['type']}>($value)" : $value;
    }

    /** Preserve normal property resolution and snapshot ordered operands before later side effects. */
    private function matchingStdField(NodeAbstract $expr, ?string $storage, bool $ordered = false): ?string
    {
        if ($storage === null || !$expr instanceof Expr\PropertyFetch
            || $this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        $cpp = FixedWidthType::TYPES[$storage]['cpp'];
        $property = $this->findReadablePropertyDefinition($expr, true);
        if ($property?->nativeStorageType !== $cpp || $property->getter !== null || $property->virtual) {
            return null;
        }
        $field = $this->parsePropertyFetch($expr, $cpp);
        if (!$ordered) {
            return $field;
        }
        $tmp = $this->addTmpVar($cpp);
        $this->addBeforeStmtLine("$tmp = $field;");
        return $tmp;
    }

    protected function convertStdValueExpr(array $info, NodeAbstract $expr): string
    {
        $class = $info['class'] ?? '';
        if ($class !== '' && !$this->isNativeObjectClass($class) && !$this->isWasiTarget()
            && $expr instanceof Expr\ArrayDimFetch && $this->context->getMaterializedExpression($expr) === null
            && $this->getLiteralArrayElement($expr) === null && $this->detectTypeOfExpr($expr) === Type::VAR
            && ($args = $this->getDirectArrayDimOperands($expr, true)) !== null
            && $this->getDirectArrayOperandType($expr->var, $args[0]) === Type::ARRAY) {
            return 'typephp_read_object_dim(' . $args[0] . ', ' . $args[1] . ', '
                . $this->getLocalClassEntryPtr($class) . ')';
        }
        $storage = $info['valueStorage'] ?? null;
        if (($field = $this->matchingStdField($expr, $storage)) !== null) {
            return $field;
        }
        $value = $this->convertParsedStdValueExpr($info, $expr, $this->parseExprAsValue($expr));
        return $this->castStdStorage($storage, $value);
    }

    protected function convertParsedStdValueExpr(array $info, NodeAbstract $expr, string $valueExpr): string
    {
        $class = $info['class'] ?? null;
        $targetType = $info['type'];
        $sourceType = Type::getReferencedType($this->detectTypeOfExpr($expr));
        if ($targetType !== Type::VAR && !$this->isNativeObjectClass($class ?? '')) {
            if ($this->isNull($expr) || ($sourceType !== Type::VAR && $sourceType !== $targetType
                && !($targetType === Type::FLOAT && $sourceType === Type::INT))) {
                $this->fatalError($expr, 'Std container value must have type ' . ($class ?? $targetType));
            }
            if ($class === null && ($sourceType === Type::VAR
                || ($targetType === Type::INT && $this->varIntTypes && $this->exprCanOverflowInt($expr)))) {
                return $this->checkedGenericValue($targetType, '', $valueExpr);
            }
        }
        if ($class === null) {
            if (in_array($targetType, [Type::BIGINT, Type::BIGFLOAT, Type::DECIMAL, Type::STREAM, Type::BOX], true)) {
                return $valueExpr;
            }
            return $this->convertExprFromType($targetType, $valueExpr);
        }
        if ($this->isNativeObjectClass($class)) {
            if ($this->isNull($expr)) {
                return $this->nativeNull($class);
            }
            $rightClass = $this->detectClassOfExpr($expr);
            if ($rightClass === '' || !$this->isObjectClassStaticallyAssignableTo($rightClass, $class)) {
                $actual = $rightClass === '' ? $this->detectTypeOfExpr($expr) : $rightClass;
                $this->fatalError(
                    $expr,
                    "Cannot assign value of type `{$actual}` to std container value of native class `{$class}`",
                );
            }
            return $valueExpr;
        }
        $rightClass = $this->detectClassOfExpr($expr);
        if ($rightClass !== '') {
            if (!$this->isObjectClassStaticallyAssignableTo($rightClass, $class)) {
                $this->fatalError($expr, "Cannot assign object of class `{$rightClass}` to std container value of class `{$class}`");
            }
            // A successful named construction already owns a non-null Object.
            // Other expressions can still contain null or a dynamic value.
            if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name
                && !$expr->class->isSpecialClassName() && $this->hasClass($rightClass)
                && strcasecmp(ltrim($rightClass, '\\'), ltrim($class, '\\')) === 0) {
                return $valueExpr;
            }
        }

        return 'php::toObject(' . $valueExpr . ', ' . $this->getClassEntryPtr($class) . ')';
    }

    protected function parseOrderedStdInitializerValue(array $info, NodeAbstract $expr): string
    {
        $storage = $info['valueStorage'] ?? null;
        if (($field = $this->matchingStdField($expr, $storage, true)) !== null) {
            return $field;
        }
        $value = $this->materializeRefReturnAsValue(
            $expr,
            $this->parseOrderedOperand($expr, false),
        );
        return $this->castStdStorage($storage, $this->convertParsedStdValueExpr($info, $expr, $value));
    }

    /** @param list<string> $statements */
    private function genStdValueInitializerExpression(string $var, array $info, array $statements): string
    {
        $boxed = !isset($info['localStorage']) && !$this->isNativeObjectClass($info['class'] ?? '');
        $code = ($boxed ? '[&]() -> php::Var {' : '[&]() {') . PHP_EOL;
        if (isset($info['bindingSlot'])) {
            $code = "{$info['bindingSlot']}_ref.replace([&]({$info['decl']} &{$var}_ref) {" . PHP_EOL;
        }
        $this->indentLevel++;
        if (isset($info['inline'])) {
            $code .= $this->getIndent() . $this->genStdBoxLocal($var, $info) . PHP_EOL;
        } elseif (isset($info['nativeDestination'])) {
            $code .= $this->getIndent() . "auto &{$var}_ref = {$info['nativeDestination']};" . PHP_EOL;
        }
        foreach ($statements as $statement) {
            $code .= $this->getIndent() . $statement . ';' . PHP_EOL;
        }
        if ($boxed) {
            $code .= $this->getIndent() . 'return ' . $var . ';' . PHP_EOL;
        }
        $this->indentLevel--;
        return $code . $this->getIndent() . (isset($info['bindingSlot']) ? '})' : '}()');
    }

    private function genStdArrayValueInitializer(string $var, array $info, array $entries): string
    {
        $statements = [];
        foreach ($entries as $entry) {
            $path = $entry['path'];
            $last = array_pop($path);
            $target = $var . '_ref';
            foreach ($path as $index) {
                $target .= '.offsetGet(' . $index . ')';
            }
            $value = $this->parseOrderedStdInitializerValue($info, $entry['value']);
            $statements[] = $target . '.offsetSet(' . $last . ', ' . $value . ')';
        }
        return $this->genStdValueInitializerExpression($var, $info, $statements);
    }

    private function genStdVectorValueInitializer(string $var, array $info, array $items): string
    {
        $statements = [];
        foreach ($items as $item) {
            $statements[] = $var . '_ref.push_back('
                . $this->parseOrderedStdInitializerValue($info, $item->value) . ')';
        }
        return $this->genStdValueInitializerExpression($var, $info, $statements);
    }

    private function genStdMapValueInitializer(string $var, array $info, array $items): string
    {
        $statements = [];
        if ($info['kind'] === 'map' && count($items) > 1) {
            $statements[] = $var . '_ref.reserve(' . count($items) . ')';
        }
        foreach ($items as $index => $item) {
            $storage = $info['keyStorage'] ?? null;
            $key = $item->key === null
                ? $this->castStdStorage($storage, (string) $index)
                : ($this->matchingStdField($item->key, $storage, true)
                    ?? $this->convertStdContainerKey($info, $this->parseOrderedOperand($item->key, false)));
            $value = $this->parseOrderedStdInitializerValue($info, $item->value);
            $statements[] = $var . '_ref.offsetSet(' . $key . ', ' . $value . ')';
        }
        return $this->genStdValueInitializerExpression($var, $info, $statements);
    }

    protected function parseStdBoxConversion(Expr\MethodCall $expr, array $info): string
    {
        if ($this->isVarExpr($expr->var)) {
            $this->assertStdContainerDoesNotEscapeNativeObjects($expr, $this->parseVariable($expr->var));
        }
        if ($this->isNativeObjectClass($this->detectClassOfExpr($expr->var))) {
            $this->fatalError($expr, 'Native objects cannot be recovered as boxed containers');
        }
        if ($this->isNativeObjectClass($info['class'] ?? '')) {
            $this->fatalError($expr, 'Std containers holding Native objects cannot be recovered from a Box');
        }
        $this->selectedBoxContract($expr->var, $info);
        // Evaluate the receiver at the call site and retain the Box even if
        // an element or property used to obtain it is subsequently replaced.
        $source = $this->isVarExpr($expr->var) && $this->isStdContainer($this->parseVariable($expr->var))
            ? $this->stdContainerOwner($this->parseVariable($expr->var)) : $this->parseExprAsValue($expr->var);
        return 'php::copyValue(' . $source . ')';
    }

    protected function parseStdMapKeyType(NodeAbstract $expr, string $owner): string
    {
        if (!$this->isClassConstFetch($expr) || !$this->isNameExpr($expr->class) || !$this->isIdExpr($expr->name)) {
            $this->fatalError($expr, "{$owner} expects int or string");
        }
        $className = ltrim($expr->class->toString(), '\\');
        $constName = $expr->name->name;
        if (strcasecmp($className, 'Type') === 0 && $constName === 'Int') {
            return Type::INT;
        }
        if (strcasecmp($className, 'Type') === 0 && in_array($constName, ['String', 'Str'], true)) {
            return Type::STR;
        }
        $this->fatalError($expr, "{$owner} key only supports int or string");
    }

    protected function getStdMapDecl(
        string $containerType,
        string $keyType,
        string $valueType,
        ?string $class = null,
    ): string
    {
        return $containerType . '<' . $keyType . ', '
            . $this->getStdContainerElementType($valueType, $class) . '>';
    }

    /**
     * Generate compile-time count for std containers.
     * Returns the C++ integer literal for the size, or false if not a std container.
     */
    /** Type queries must not emit a call or evaluate any index. */
    protected function temporaryContainerAccess(Expr $expr): ?array
    {
        $indices = [];
        $base = $expr;
        while ($base instanceof Expr\ArrayDimFetch) {
            $indices[] = $base->dim;
            $base = $base->var;
        }
        $info = match (true) {
            $base instanceof Expr\CallLike => $this->boxedContract($base),
            $base instanceof Expr\PropertyFetch, $base instanceof Expr\StaticPropertyFetch =>
                $this->findReadablePropertyDefinition($base)?->stdContainer,
            default => null,
        };
        if ($info === null) {
            return null;
        }
        return [$base, $info, array_reverse($indices)];
    }

    /**
     * Scope the owner and its borrowed reference to the consuming expression or loop.
     * @param callable(string): string $consume
     */
    protected function withTemporaryContainer(
        array $access,
        callable $consume,
        bool $loop = false,
        bool $void = false,
    ): string
    {
        [$base, $info] = $access;
        $owner = $this->genTmpVarName();
        $code = ($loop ? '{' : '[&]() {') . PHP_EOL;
        if (isset($info['nativeResult'])) {
            $ref = $owner . '_ref';
            [$value, $before, $after] = $this->captureStmtLines(
                fn() => $this->writeNativeContainerResult($base, $info, $ref),
            );
            $code .= $this->getIndent() . $this->genNativeStdContainerLocal($owner, $info) . PHP_EOL
                . $this->formatCapturedStmtLines($before)
                . $this->getIndent() . $value . ';' . PHP_EOL . $this->formatCapturedStmtLines($after);
        } else {
            // This temporary already validates the Box. Capture a conversion's
            // receiver once, without an extra checked Box and resource copy.
            if ($base instanceof Expr\MethodCall && $base->hasAttribute(GenericLowering::BOX_CONVERSION)) {
                [$ownerValue, $before, $after] = $this->captureStmtLines(fn() => $this->parseStdBoxConversion($base, $info));
            } else {
                [$value, $before, $after] = $this->parseExprWithCapturedStmts($base);
                $ownerValue = "php::copyValue($value)";
            }
            $info = $this->addStdTypeId($info);
            $ref = $this->genTmpVarName();
            $code .= $this->formatCapturedStmtLines($before)
                . $this->getIndent() . "php::Var $owner = $ownerValue;" . PHP_EOL . $this->formatCapturedStmtLines($after)
                . $this->getIndent() . "if (UNEXPECTED(!$owner.isBox())) { php::throwStdContainerTypeMismatch(); }" . PHP_EOL
                . $this->getIndent() . "auto &$ref = php::toStdContainer<{$info['decl']}>($owner, {$info['typeId']});" . PHP_EOL;
        }
        $this->context->registerStdAccessor($ref, $info, $ref);
        [$result, $pre, $post] = $this->captureStmtLines(fn() => $consume($ref));
        $code .= $this->formatCapturedStmtLines($pre);
        if ($loop) {
            return $code . $result . PHP_EOL . $this->formatCapturedStmtLines($post) . $this->getIndent() . '}';
        }
        // Native container results write to a caller slot. There is no C++
        // value to snapshot before releasing an inline callback's captures.
        if ($void && $post) {
            return $code . $this->getIndent() . $result . ';' . PHP_EOL
                . $this->formatCapturedStmtLines($post) . $this->getIndent() . '}()';
        }
        return $this->finishStdValueLambda($code, $result, $post);
    }

    private function finishStdValueLambda(string $code, string $result, array $post): string
    {
        // Lambda return type deduction copies elements before destroying the owner.
        if (!$post) {
            return $code . $this->getIndent() . "return $result; }()";
        }
        $tmp = $this->genTmpVarName();
        return $code . $this->getIndent() . "auto $tmp = $result;" . PHP_EOL
            . $this->formatCapturedStmtLines($post) . $this->getIndent() . "return $tmp; }()";
    }

    private function temporaryDimension(string $ref, array $indices): Expr
    {
        $expr = new Expr\Variable($ref);
        foreach ($indices as $index) {
            $expr = new Expr\ArrayDimFetch($expr, $index);
        }
        return $expr;
    }

    private function temporaryElement(string $ref, array $indices): string
    {
        $expr = $this->temporaryDimension($ref, $indices);
        $value = $this->parseStdContainerDimFetch($expr);
        // A vector<bool> element is a proxy into the owner's bit storage.
        return $this->isStdVector($ref) && $this->getStdContainerVarInfo($ref)['type'] === Type::BOOL
            ? "static_cast<php::Bool>($value)" : $value;
    }

    protected function genStdContainerCount(NodeAbstract $expr): string|false
    {
        $var = $this->stdContainerOperand($expr);
        if ($var !== null) {
            $info = $this->getStdContainerVarInfo($var);
            if ($this->isStdArray($var) && !isset($info['receiver']) && !isset($info['checkedBinding'])) {
                $sizes = array_reverse($info['sizes']);
                return $sizes[0] . $this->getPlatform()->getIntegerLiteralSuffix();
            }
            return $this->stdContainerRef($var) . '.size()';
        }

        if ($expr instanceof Expr && ($access = $this->temporaryContainerAccess($expr)) !== null
            && count($access[2]) < count($access[1]['dimensions'] ?? [1])) {
            // Only a confirmed Std container result can use the same terminal
            // as ->count(). Keep the owning temporary for non-fusible calls.
            if ($expr instanceof Expr\MethodCall) {
                $fused = $this->tryFuseStdTransforms(new Expr\MethodCall($expr, 'count'), 'count');
                if ($fused !== null) {
                    return $fused;
                }
            }
            $indices = $access[2];
            return $this->withTemporaryContainer($access, function (string $ref) use ($indices): string {
                $item = $indices ? $this->temporaryElement($ref, $indices) : $ref;
                return "static_cast<php::Int>($item.size())";
            });
        }

        // ArrayDimFetch: $array[idx1][idx2]...
        if ($this->isArrayDimFetch($expr)) {
            $tmp = $expr;
            $dimLevel = 0;
            while ($this->isArrayDimFetch($tmp)) {
                $dimLevel++;
                $tmp = $tmp->var;
            }
            if (($var = $this->stdContainerOperand($tmp)) !== null) {
                if ($this->isStdArray($var)) {
                    $info = $this->getStdContainerVarInfo($var);
                    $outerSizes = array_reverse($info['sizes']);
                    if ($dimLevel < count($outerSizes)) {
                        if (isset($info['receiver']) || isset($info['checkedBinding'])) {
                            return $this->parseStdArrayDimFetch($expr) . '.size()';
                        }
                        return $outerSizes[$dimLevel] . $this->getPlatform()->getIntegerLiteralSuffix();
                    }
                }
            }

        }

        return false;
    }
}
