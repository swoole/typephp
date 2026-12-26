<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Syntax\FixedWidthType;
use TypePhp\Type;

/** Built-in methods shared by C++ Std containers and typed PHP arrays. */
trait StdContainerMethodTrait
{
    private const array STD_METHOD_ARITY = [
        'count' => 0, 'isempty' => 0, 'copy' => 0,
        'keyexists' => 1, 'contains' => 1, 'getordefault' => 2,
        'pop' => 0, 'remove' => 1,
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
        // Preserve the optional strict flag of the existing PHP array method.
        if (!isset($info['decl']) && $method === 'contains' && count($call->args) === 2) {
            return null;
        }
        return $info;
    }

    private function stdMethodContainerResult(Expr\MethodCall $call, array $info): ?array
    {
        $method = strtolower($call->name->name);
        if ($method === 'getordefault' && $info['kind'] === 'array') {
            $info = $this->getNestedStdArrayInfo($info, 1);
            if ($info === null) {
                return null;
            }
        } elseif ($method !== 'copy') {
            return null;
        }
        if (!isset($info['decl'])) {
            return $info;
        }
        // Copy the type, never the source's binding, allocation hints or owner.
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
            'count' => Type::INT,
            'isempty', 'keyexists', 'contains' => Type::BOOL,
            'copy' => isset($info['decl']) ? Type::VAR : Type::ARRAY,
            'getordefault' => count($info['dimensions'] ?? []) > 1 ? Type::VAR : $info['type'],
            default => $info['type'],
        };
    }

    private function parseStdMethod(Expr\MethodCall $call, array $info): string
    {
        $method = strtolower($call->name->name);
        $arity = self::STD_METHOD_ARITY[$method];
        if ($call->isFirstClassCallable() || count($call->args) !== $arity) {
            $this->fatalError($call, "{$call->name}() expects $arity positional argument(s)");
        }
        foreach ($call->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef || $arg->name !== null) {
                $this->fatalError($call, 'Container methods require positional arguments');
            }
        }
        if ($method === 'pop' || $method === 'remove') {
            if ($info['kind'] !== 'vector') {
                $this->fatalError($call, "$method() requires std::vector");
            }
            $this->assertImmutableMutationTarget($call->var);
        }
        $type = $this->stdMethodResultType($call, $info);
        $call->setAttribute(self::ATTR_LOWERED_TYPE, $type);
        if (!isset($info['decl'])) {
            return $this->parseTypedArrayMethod($call, $method, $info);
        }
        $emit = function (string $name) use ($call, $method, $info): string {
            $ref = $call->var instanceof Expr\ArrayDimFetch
                ? $this->parseStdArrayDimFetch($call->var) : $this->stdContainerRef($name);
            if ($method === 'count' || $method === 'isempty') {
                return $method === 'count' ? "static_cast<php::Int>($ref.size())" : "($ref.size() == 0)";
            }
            if ($method === 'copy') {
                return $this->emitStdMethodContainerResult($call, $info, $ref);
            }
            if ($method === 'pop' || $method === 'remove') {
                $this->assertStdContainerStructureMutable($call, $name);
                $index = $method === 'pop' ? '' : $this->stdIndex($info, $call->args[0]->value);
                return $this->promoteStdValue($info, "$ref.$method($index)");
            }
            if ($method !== 'contains') {
                $key = $this->stdIndex($info, $call->args[0]->value);
                if ($method === 'keyexists') {
                    return "php::stdKeyExists($ref, $key)";
                }
                $key = $this->snapshotContainerKey($info, $key);
            }
            $value = $call->args[$method === 'contains' ? 0 : 1]->value;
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
                $this->assertExprCanBeUsedAsValue($value, 'container method argument');
                if (!$this->isNativeObjectClass($info['class'] ?? '')
                    && $this->isNativeObjectClass($this->detectClassOfExpr($value))) {
                    $this->fatalError($value, 'Native objects require a matching Native container');
                }
                $item = $this->convertStdValueExpr($info, $value);
                $element = $this->getStdContainerElementType($this->stdValueStorage($info), $info['class']);
            }
            if ($method === 'contains') {
                return "php::stdContains<$element>($ref, $item)";
            }
            $result = "php::stdGetOrDefault<$element>($ref, $key, $item)";
            return $row === null ? $this->promoteStdValue($info, $result)
                : $this->emitStdMethodContainerResult($call, $row, $result);
        };
        if ($call->var instanceof Expr\ArrayDimFetch) {
            return $emit($this->stdDimensionBase($call->var));
        }
        $name = $this->stdContainerOperand($call->var);
        return $name !== null ? $emit($name) : $this->withTemporaryContainer([$call->var, $info, []], $emit);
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
