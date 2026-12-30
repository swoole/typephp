<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Syntax\FixedWidthType;
use TypePhp\Type;

/** Built-in methods shared by C++ Std containers and typed PHP arrays. */
trait StdContainerMethodTrait
{
    use StdContainerAlgorithmTrait;
    use StdJsonTrait;

    private const array STD_METHOD_ARITY = [
        'count' => 0, 'isempty' => 0, 'copy' => 0, 'jsonencode' => 0,
        'keyexists' => 1, 'contains' => 1, 'getordefault' => 2,
        'pop' => 0, 'remove' => 1, 'push' => 1, 'insert' => 2,
        'first' => 0, 'last' => 0, 'fill' => 1, 'resize' => 1, 'capacity' => 0,
        'keys' => 0, 'values' => 0,
        'swapremove' => 1, 'indexof' => 1, 'reverse' => 0, 'sort' => 0, 'slice' => 1,
        'filter' => 1, 'map' => 1, 'reduce' => 2,
        'sum' => 0, 'min' => 0, 'max' => 0, 'unique' => 0, 'column' => 1,
        'merge' => 1, 'appendall' => 1, 'removeif' => 1, 'transform' => 1,
    ];

    /** Resolve the receiver without emitting code or evaluating its arguments. */
    private function stdMethodReceiver(Expr\MethodCall $call): ?array
    {
        if (!$call->name instanceof Node\Identifier) {
            return null;
        }
        $method = strtolower($call->name->name);
        if (!isset(self::STD_METHOD_ARITY[$method])) {
            return null;
        }
        $receiver = $call->var;
        if ($receiver instanceof Expr\ArrayDimFetch) {
            return $this->getStdArrayDimFetchContainerInfo($receiver);
        }
        $info = $this->boxedContract($receiver) ?? $this->getTypedArrayDefinition($receiver)
            ?? $this->getTypedArrayPropertyDefinition($receiver);
        if ($info === null) {
            return null;
        }
        // Keep the existing PHP array methods (including push, keys and values)
        // and the optional strict flag of contains() on List and Dict.
        if (!isset($info['decl']) && (!in_array($method, [
            'count', 'isempty', 'keyexists', 'contains', 'getordefault', 'copy', 'pop', 'remove',
        ], true) || ($method === 'contains' && count($call->args) === 2))) {
            return null;
        }
        return $info;
    }

    private function stdMethodContainerResult(Expr\MethodCall $call, array $info): ?array
    {
        $method = strtolower($call->name->name);
        if (in_array($method, ['filter', 'map', 'slice', 'unique', 'merge'], true)) {
            $info = $this->stdAlgorithmResult($call, $info);
        } elseif ($method === 'column') {
            $info = $this->stdColumnResult($call, $info);
        } elseif ($method === 'keys' || $method === 'values') {
            if (!isset($info['keyType']) || !isset($info['decl'])) {
                return null;
            }
            $info = $this->stdVectorInfo($method === 'keys' ? [
                'type' => $info['keyType'], 'class' => null,
                'valueStorage' => $info['keyStorage'] ?? null,
            ] : [
                'type' => $info['type'], 'class' => $info['class'],
                'valueStorage' => $info['valueStorage'] ?? null,
            ]);
        } elseif (in_array($method, ['first', 'last', 'getordefault'], true) && $info['kind'] === 'array') {
            // A one-dimensional array returns an element. Preserve null
            // until the check, before assigning to the array-typed parameter.
            $row = $this->getNestedStdArrayInfo($info, 1);
            if ($row === null) {
                return null;
            }
            $info = $row;
        } elseif ($method !== 'copy') {
            return null;
        }
        if (!isset($info['decl'])) {
            return $info;
        }
        return $this->stdResultContract($info);
    }

    /** Copy the type, never the source's binding, allocation hints or owner. */
    private function stdResultContract(array $info): array
    {
        $result = array_intersect_key($info, array_flip([
            'kind', 'type', 'decl', 'class', 'keyType', 'keyStorage', 'valueStorage', 'sizes', 'dimensions', 'bytes',
        ]));
        if ($this->isNativeObjectClass($info['class'] ?? '')) {
            $result['nativeResult'] = true;
        }
        return $result;
    }

    private function stdMethodResultType(Expr\MethodCall $call, array $info): string
    {
        return match (strtolower($call->name->name)) {
            'jsonencode' => Type::STR,
            'count', 'capacity', 'indexof', 'removeif' => Type::INT,
            'reverse', 'sort', 'appendall', 'transform' => Type::VOID,
            'slice', 'filter', 'map', 'unique', 'merge', 'column' => Type::VAR,
            'reduce' => $this->stdAlgorithmSignature($call, $info)['result'],
            'push', 'resize', 'fill' => Type::VOID,
            'insert' => $info['kind'] === 'vector' ? Type::VOID : Type::BOOL,
            'remove' => $info['kind'] === 'vector' ? $info['type'] : Type::BOOL,
            'keys', 'values' => Type::VAR,
            'isempty', 'keyexists', 'contains' => Type::BOOL,
            'copy' => isset($info['decl']) ? Type::VAR : Type::ARRAY,
            'first', 'last', 'getordefault' => count($info['dimensions'] ?? []) > 1 ? Type::VAR : $info['type'],
            default => $info['type'],
        };
    }

    private function stdMethodReceiverRef(Expr\MethodCall $call, string $name): string
    {
        if (!$call->var instanceof Expr\ArrayDimFetch) {
            return $this->stdContainerRef($name);
        }
        // Select the row before capturing callback variables or evaluating
        // bounds, whether the result is materialized or consumed directly.
        $row = $this->parseStdArrayDimFetch($call->var);
        $ref = $this->genTmpVarName();
        $this->addBeforeStmtLine("auto &$ref = $row;");
        return $ref;
    }

    private function stdMethodArgumentError(Expr\MethodCall $call, string $method): ?string
    {
        $arity = self::STD_METHOD_ARITY[$method];
        $maximum = match ($method) {
            'jsonencode' => 2,
            'sort', 'slice' => $arity + 1,
            default => $arity,
        };
        if ($call->isFirstClassCallable() || count($call->args) < $arity || count($call->args) > $maximum) {
            $expected = $method === 'jsonencode' ? '0 to 2'
                : ($maximum > $arity ? "$arity or $maximum" : (string) $arity);
            return "{$call->name}() expects $expected positional argument(s)";
        }
        foreach ($call->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef || $arg->name !== null) {
                return $method === 'jsonencode' ? 'jsonEncode() requires positional arguments'
                    : 'Container methods require positional arguments';
            }
        }
        return null;
    }

    private function parseStdMethod(Expr\MethodCall $call, array $info): string
    {
        $method = strtolower($call->name->name);
        $error = $this->stdMethodArgumentError($call, $method);
        if ($error !== null) {
            $this->fatalError($call, $error);
        }
        $kind = $info['kind'];
        $allowed = match ($method) {
            'push', 'pop', 'resize', 'capacity', 'swapremove', 'appendall' => ['vector'],
            'first', 'last', 'fill', 'reverse', 'sort', 'slice', 'indexof' => ['vector', 'array'],
            'keys', 'values' => ['map', 'ordered_map'],
            'insert', 'remove', 'removeif' => ['vector', 'map', 'ordered_map'],
            default => null,
        };
        if ($allowed !== null && !in_array($kind, $allowed, true)) {
            $kinds = str_replace('ordered_map', 'orderedMap', implode(' or std::', $allowed));
            $this->fatalError($call, "$method() requires std::$kinds");
        }
        $structural = in_array($method, [
            'push', 'pop', 'insert', 'remove', 'resize', 'swapremove', 'reverse', 'sort',
            'appendall', 'removeif', 'transform',
        ], true);
        if ($structural || $method === 'fill') {
            $this->assertImmutableMutationTarget($call->var);
        }
        $type = $this->stdMethodResultType($call, $info);
        $call->setAttribute(self::ATTR_LOWERED_TYPE, $type);
        if (!isset($info['decl'])) {
            return $this->parseTypedArrayMethod($call, $method, $info);
        }
        if ($method === 'jsonencode') {
            return $this->parseStdJsonEncode($call, $info);
        }
        if ($call->var instanceof Expr\MethodCall && in_array($method, self::STD_FUSION_METHODS, true)) {
            $fused = $this->tryFuseStdTransforms($call, $method);
            if ($fused !== null) {
                return $fused;
            }
        }
        $emit = function (string $name) use ($call, $method, $info, $structural): string {
            if ($structural) {
                $this->assertStdContainerStructureMutable($call, $name);
            }
            $ref = $this->stdMethodReceiverRef($call, $name);
            if (in_array($method, [
                'reverse', 'sort', 'slice', 'filter', 'map', 'reduce', 'sum', 'min', 'max',
                'unique', 'column', 'merge', 'appendall', 'removeif', 'transform',
            ], true)) {
                return $this->emitStdAlgorithm($call, $info, $ref, $method);
            }
            if ($method === 'swapremove') {
                $index = $this->stdIndex($info, $call->args[0]->value);
                return $this->promoteStdValue($info, "$ref.swapRemove($index)");
            }
            if ($method === 'count' || $method === 'isempty') {
                return $method === 'count' ? "static_cast<php::Int>($ref.size())" : "($ref.size() == 0)";
            }
            if ($method === 'copy') {
                return $this->emitStdMethodContainerResult($call, $info, $ref);
            }
            if ($method === 'keys' || $method === 'values') {
                $vector = $this->stdMethodContainerResult($call, $info);
                $keys = $method === 'keys' ? 'true' : 'false';
                $source = "php::stdMapProjection<{$vector['decl']}, $keys>($ref)";
                return $this->emitStdMethodContainerResult($call, $vector, $source);
            }
            if ($method === 'capacity') {
                return "static_cast<php::Int>($ref.capacity())";
            }
            if ($method === 'first' || $method === 'last') {
                $last = $method === 'last' ? 'true' : 'false';
                $result = "php::stdEndpoint<$last>($ref)";
                $row = $this->stdMethodContainerResult($call, $info);
                return $row === null ? $this->promoteStdValue($info, $result)
                    : $this->emitStdMethodContainerResult($call, $row, $result);
            }
            if ($method === 'pop') {
                return $this->promoteStdValue($info, "$ref.pop()");
            }
            if ($method === 'push' || $method === 'fill') {
                $item = $this->stdMethodValue($info, $call->args[0]->value);
                if ($method === 'push') {
                    return "$ref.push_back($item)";
                }
                $element = $this->getStdContainerElementType($this->stdValueStorage($info), $info['class']);
                return "php::stdFill<$element>($ref, $item)";
            }
            if (in_array($method, ['getordefault', 'keyexists', 'resize', 'remove', 'insert'], true)) {
                $key = $this->stdIndex($info, $call->args[0]->value);
                if ($method === 'keyexists') {
                    return "php::stdKeyExists($ref, $key)";
                }
                if ($method === 'resize' || $method === 'remove') {
                    $result = "$ref.$method($key)";
                    return $method === 'remove' && $info['kind'] === 'vector'
                        ? $this->promoteStdValue($info, $result) : $result;
                }
                $key = $this->snapshotContainerKey($info, $key);
                if ($method === 'insert') {
                    $item = $this->stdMethodValue($info, $call->args[1]->value);
                    return "$ref.insert($key, $item)";
                }
            }
            $value = $call->args[$method === 'getordefault' ? 1 : 0]->value;
            $row = $info['kind'] === 'array' ? $this->getNestedStdArrayInfo($info, 1) : null;
            if ($row !== null) {
                $actual = $this->getStdContainerExprInfo($value) ?? $this->boxedContract($value);
                if ($actual === null || !$this->isSameStdContainerInfo($row, $actual)) {
                    $this->fatalError($value, 'Expected a matching array row of type ' . $row['decl']);
                }
                $item = $value instanceof Expr\CallLike
                    ? $this->withTemporaryContainer([$value, $actual, []], fn(string $ref) => $ref)
                    : $this->parseStdContainerCopyExpr($value);
                $element = $row['decl'];
            } else {
                $item = $this->stdMethodValue($info, $value);
                $element = $this->getStdContainerElementType($this->stdValueStorage($info), $info['class']);
            }
            if ($method === 'indexof') {
                return "php::stdIndexOf<$element>($ref, $item)";
            }
            if ($method === 'contains') {
                return "php::stdContains<$element>($ref, $item)";
            }
            $result = "php::stdGetOrDefault<$element>($ref, $key, $item)";
            return $row === null ? $this->promoteStdValue($info, $result)
                : $this->emitStdMethodContainerResult($call, $row, $result);
        };
        return $this->withStdMethodReceiver(
            $call, $info, $emit, $type === Type::VOID || $call->hasAttribute('nativeContainerDestination'),
        );
    }

    private function withStdMethodReceiver(
        Expr\MethodCall $call,
        array $info,
        callable $emit,
        bool $void = false,
        bool $loop = false,
    ): string {
        if ($call->var instanceof Expr\ArrayDimFetch) {
            return $emit($this->stdDimensionBase($call->var));
        }
        $name = $this->stdContainerOperand($call->var);
        return $name !== null ? $emit($name) : $this->withTemporaryContainer(
            [$call->var, $info, []], $emit,
            loop: $loop, void: $void,
        );
    }

    private function stdMethodValue(array $info, Expr $value): string
    {
        $this->assertExprCanBeUsedAsValue($value, 'container method argument');
        if (!$this->isNativeObjectClass($info['class'] ?? '')
            && $this->isNativeObjectClass($this->detectClassOfExpr($value))) {
            $this->fatalError($value, 'Native objects require a matching Native container');
        }
        return $this->convertStdValueExpr($info, $value);
    }

    private function emitStdMethodContainerResult(Expr\MethodCall $call, array $info, string $source): string
    {
        if ($this->isNativeObjectClass($info['class'] ?? '')) {
            $slot = $call->getAttribute('nativeContainerDestination');
            if ($slot === null) {
                $this->fatalError($call, 'A Native container result requires a matching typed destination');
            }
            return "(void) ($slot = $source)";
        }
        $id = $this->addStdTypeId($info)['typeId'];
        return "php::copyStdContainer($id, $source)";
    }

    /** A default expression may modify the variable used as the key. */
    private function snapshotContainerKey(array $info, string $key): string
    {
        $type = isset($info['keyStorage']) ? FixedWidthType::TYPES[$info['keyStorage']]['cpp']
            : ($info['keyType'] ?? Type::INT);
        $tmp = $this->addTmpVar($type);
        $this->addBeforeStmtLine("$tmp = $key;");
        return $tmp;
    }

    private function parseTypedArrayMethod(Expr\MethodCall $call, string $method, array $info): string
    {
        $source = $this->parseOrderedOperand($call->var, false, $call->args !== []);
        $array = "php::toArray($source)";
        if ($method === 'copy') {
            return $array;
        }
        if ($method === 'count' || $method === 'isempty') {
            return $method === 'count' ? "static_cast<php::Int>($array.count())" : "($array.count() == 0)";
        }
        $first = $call->args[0]->value;
        if ($method === 'contains') {
            $value = $this->guardTypedArrayValue($info, $first, $this->parseExprAsValue($first));
            return "php::fn::in_array($value, $array, true)";
        }
        $key = $this->guardTypedArrayValue($info, $first, $this->parseExprAsValue($first), true);
        if ($method === 'keyexists') {
            return "$array.exists($key)";
        }
        $key = $this->snapshotContainerKey($info, $key);
        $fallback = $call->args[1]->value;
        $value = $this->guardTypedArrayValue($info, $fallback, $this->parseExprAsValue($fallback));
        return $this->checkedGenericValue($info['type'], $info['class'] ?? '',
            "php::typedArrayGetOrDefault($array, $key, $value)");
    }
}
