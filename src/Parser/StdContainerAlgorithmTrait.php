<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Syntax\FixedWidthType;
use TypePhp\Transform\NativePropertyTypeLowering;
use TypePhp\Type;

/** Resolve typed algorithm results before selecting the container return ABI. */
trait StdContainerAlgorithmTrait
{
    use StdContainerFusionTrait;

    private function stdAlgorithmSignature(Expr\MethodCall $call, array $info): array
    {
        $method = strtolower($call->name->name);
        $callback = $call->args[0] ?? null;
        if (!$callback instanceof Node\Arg || ($method === 'reduce' && !(($call->args[1] ?? null) instanceof Node\Arg))) {
            $this->fatalError($call, "$method() requires a typed callback" . ($method === 'reduce' ? ' and initial value' : ''));
        }
        if (count($info['dimensions'] ?? []) > 1 || !isset(self::CALLBACK_TYPES[$info['type']])) {
            $this->fatalError($call, "$method() requires an element type supported by std::func");
        }
        $params = [$info['type']];
        $classes = [];
        if (($info['class'] ?? '') !== '') {
            $classes[1] = strtolower(ltrim($info['class'], '\\'));
        }
        if ($method === 'sort') {
            $params[] = $info['type'];
            if (isset($classes[1])) {
                $classes[2] = $classes[1];
            }
        }
        if ($method === 'reduce') {
            $initial = $call->args[1]->value;
            $class = $this->detectClassOfExpr($initial);
            $accumulator = $class !== '' ? Type::OBJECT : Type::getReferencedType($this->detectTypeOfExpr($initial));
            if (!isset(self::CALLBACK_TYPES[$accumulator]) || $accumulator === Type::VOID) {
                $this->fatalError($initial, 'Unsupported reduce() initial value');
            }
            array_unshift($params, $accumulator);
            if (isset($classes[1])) {
                $classes = [2 => $classes[1]];
            }
            if ($class !== '') {
                $classes[1] = strtolower(ltrim($class, '\\'));
            }
        }
        $signature = $this->callbackValueSignature($callback->value, ['params' => $params, 'classes' => $classes]);
        if ($signature === null || $signature['params'] !== $params || $signature['result'] === Type::VOID) {
            $this->fatalError($callback, "$method() requires a matching std::func signature");
        }
        foreach ($params as $index => $type) {
            if (($classes[$index + 1] ?? '') !== ($signature['classes'][$index + 1] ?? '')) {
                $this->fatalError($callback, "$method() callback parameter class must match the container or accumulator");
            }
        }
        $expected = match ($method) {
            'filter', 'removeif' => Type::BOOL,
            'sort' => Type::INT,
            'reduce', 'transform' => $params[0],
            default => $signature['result'],
        };
        if ($signature['result'] !== $expected || (in_array($method, ['reduce', 'transform'], true)
            && ($signature['classes'][0] ?? '') !== ($classes[1] ?? ''))) {
            $this->fatalError($callback, "$method() callback return type must be " . self::CALLBACK_TYPES[$expected]);
        }
        $widths = $callback->value->getAttribute(NativePropertyTypeLowering::INLINE_WIDTHS, []);
        if ($widths) {
            $this->checkInlineWidths($callback, $method, $info, $widths);
            $signature['widths'] = $widths;
        }
        return $signature;
    }

    private function checkInlineWidths(Node\Arg $callback, string $method, array $info, array $widths): void
    {
        if (isset($widths[0]) && !in_array($method, ['map', 'reduce', 'transform'], true)) {
            $this->fatalError($callback, "$method() cannot use a fixed-width return type");
        }
        if ($method === 'transform' && isset($widths[0]) && $widths[0] !== ($info['valueStorage'] ?? null)) {
            $this->fatalError($callback, 'transform() return storage must match container element storage');
        }
        if ($method === 'reduce' && ($widths[0] ?? null) !== ($widths[1] ?? null)) {
            $this->fatalError($callback, 'reduce() accumulator and return storage types must match');
        }
        foreach ($widths as $slot => $width) {
            $scalar = FixedWidthType::TYPES[$width]['php'] === 'int' ? Type::INT : Type::FLOAT;
            if ($this->getNativeType($scalar) !== $scalar) {
                $this->fatalError($callback, 'Fixed-width callbacks require native scalar arithmetic');
            }
            if ($slot === 0 || ($method === 'reduce' && $slot === 1)) {
                continue;
            }
            if (($info['valueStorage'] ?? null) !== $width) {
                $this->fatalError($callback, "Inline parameter $width must match container element storage");
            }
        }
    }

    private function stdAlgorithmResult(Expr\MethodCall $call, array $info, ?array $signature = null): array
    {
        $method = strtolower($call->name->name);
        if (count($info['dimensions'] ?? []) > 1) {
            $this->fatalError($call, "$method() requires a one-dimensional array");
        }
        if ($method === 'map') {
            $signature ??= $this->stdAlgorithmSignature($call, $info);
            $class = $signature['classes'][0] ?? null;
            if ($class !== null) {
                $class = $this->getClassDef($class)?->getNamespacedName(false)
                    ?? $this->nativeClassDeclarations[$class] ?? $class;
            }
            $value = ['type' => $signature['result'], 'class' => $class,
                'valueStorage' => $signature['widths'][0] ?? null];
        } else {
            $value = ['type' => $info['type'], 'class' => $info['class'], 'valueStorage' => $info['valueStorage'] ?? null];
        }
        return isset($info['keyType'])
            ? $this->stdMapInfo($info['kind'], $info['keyType'], $value, $info['keyStorage'] ?? null)
            : $this->stdVectorInfo($value);
    }

    private function stdAlgorithmCapturePlan(Expr\ArrowFunction|Expr\Closure $expr): ?array
    {
        // Keep the normal closure path when binding $this or taking references.
        if ((new \PhpParser\NodeFinder())->findFirst($expr,
            static fn(Node $node) => $node instanceof Expr\Variable && $node->name === 'this')) {
            return null;
        }
        $uses = [];
        $native = [];
        foreach ($this->collectClosureUses($expr) as $use) {
            if ($use->byRef || !is_string($use->var->name)) {
                return null;
            }
            $name = $this->parseVariable($use->var);
            if ($this->isNativeObjectVar($name)) {
                $native[$name] = $this->getNativeObjectVarClass($name);
            } else {
                $uses[] = $use;
            }
        }
        $plan = $this->buildNativeLocalClosureCapturePlan($uses, $expr);
        if ($plan === null) {
            return null;
        }
        foreach ($native as $name => $class) {
            // Only non-escaping callbacks may borrow a rooted snapshot. A later
            // reduce() argument can rebind the original variable before the loop.
            $root = $this->addObjectTmpVar($class);
            $this->addBeforeStmtLine("$root = $name;");
            $this->addAfterStmtLine("$root = " . $this->nativeNull($class) . ';');
            $snapshot = $root . '_capture';
            $plan['cpp'][] = "$snapshot = $root";
            $plan['bindings'][] = [
                'name' => $name, 'snapshot' => $snapshot, 'nativeClass' => $class,
                'type' => $this->getNativeStorageType($class),
                'immutable' => isset($this->context->immutableVars[$name]),
                'immutableObject' => isset($this->context->immutableObjectVars[$name]),
            ];
        }
        return $plan;
    }

    /** The algorithm guarantees input storage. The result follows the callback declaration. */
    private function stdInlineSlots(array $signature, string $element, bool $reduce): array
    {
        $width = $signature['widths'][0] ?? null;
        $storage = $width === null ? null : FixedWidthType::TYPES[$width]['cpp'];
        $params = [];
        $needsAdapter = false;
        foreach ($signature['params'] as $i => $type) {
            if (!in_array($type, [Type::INT, Type::FLOAT, Type::BOOL], true)) {
                continue;
            }
            if ($this->getNativeType($type) !== $type) {
                // Preserve the conversion to PHP scalars in alternative numeric modes.
                $needsAdapter = true;
                continue;
            }
            $params[$i] = $reduce && $i === 0 ? ($storage ?? $type) : $element;
        }
        $result = $signature['result'];
        if (!in_array($result, [Type::INT, Type::FLOAT, Type::BOOL], true) || $this->getNativeType($result) !== $result) {
            $result = null;
        }
        $direct = !$needsAdapter && ($result !== null || $this->isNativeObjectClass($signature['classes'][0] ?? ''));
        return ['params' => $params, 'result' => $result, 'storage' => $storage, 'direct' => $direct];
    }

    private function stdAlgorithmCallback(
        Expr $expr,
        array $signature,
        string $element,
        bool $reduce,
        bool $borrow = false,
    ): string {
        $nativeType = $this->nativeCallbackType($signature);
        $literal = $expr instanceof Expr\ArrowFunction || $expr instanceof Expr\Closure;
        $inline = null;
        $direct = true;
        if ($literal && ($plan = $this->stdAlgorithmCapturePlan($expr)) !== null) {
            $inline = $this->stdInlineSlots($signature, $element, $reduce);
            $target = $this->genLocalLambda($expr, $plan, $signature, $inline);
        } elseif (isset($signature['widths'])) {
            $this->fatalError($expr, 'Fixed-width callbacks require direct inlining with supported by-value captures');
        } elseif ($nativeType !== null) {
            $target = $this->parseNativeCallbackValue($expr, $signature);
        } elseif ($expr instanceof Expr\Variable && $this->context->isNativeLocalClosure($this->parseVariable($expr))) {
            $target = $this->parseVariable($expr);
        } else {
            $target = $this->parseExprAsValue($expr);
            $direct = false;
        }

        // Snapshot the callable once, before evaluating the initial value of reduce().
        $name = $this->genTmpVarName();
        $this->addBeforeStmtLine("auto $name = $target;");
        if ($inline['direct'] ?? false) {
            // The lambda owns both the input conversions and the declared return
            // checks. No per-element callable bridge or result conversion is needed.
            return $borrow ? $name : "std::move($name)";
        }
        if (!$direct || ($nativeType !== null && !$literal)) {
            $empty = $direct ? "!$name" : "$name.isNull()";
            $this->addBeforeStmtLine('if (UNEXPECTED(' . $empty . ')) php::throwError("Cannot call empty std::func");');
        }
        $params = [];
        $args = [];
        foreach ($signature['params'] as $i => $type) {
            $arg = 'arg' . $i;
            $params[] = "const auto &$arg";
            $class = $signature['classes'][$i + 1] ?? '';
            if ($inline !== null && (isset($inline['params'][$i]) || $this->isNativeObjectClass($class))) {
                $args[] = $arg;
                continue;
            }
            $args[] = $this->isNativeObjectClass($class) ? $this->requireNativeValue($class, $arg)
                : (in_array($type, [Type::INT, Type::FLOAT, Type::BOOL], true) ? "static_cast<$type>($arg)" : $arg);
        }
        $arguments = implode(', ', $args);
        $result = $direct ? "$name($arguments)"
            : 'typephp_call_cached(' . $name . ', ' . $this->getFunctionCallCache() . ', php::VarList{' . $arguments . '})';
        $class = $signature['classes'][0] ?? '';
        if (!$this->isNativeObjectClass($class)) {
            $result = $this->checkedGenericValue($signature['result'], $class, $result);
        }
        return '[&](' . implode(', ', $params) . ") { return $result; }";
    }

    private function stdColumnResult(Expr\MethodCall $call, array $info): array
    {
        $field = $call->args[0]->value ?? null;
        if (!$field instanceof Node\Scalar\String_) {
            $this->fatalError($call, 'column() requires a literal property name');
        }
        $class = $info['class'] ?? '';
        $property = $class === '' ? null
            : $this->createPropertyAccessResolver()->findReadableInstanceProperty($class, $field->value, '');
        if (count($info['dimensions'] ?? []) > 1 || $property === null || !$property->isPublic()
            || $property->nullable || $property->cxxType !== null
            || !in_array($property->type, [Type::BOOL, Type::INT, Type::FLOAT, Type::STR], true)) {
            $this->fatalError($call, 'column() requires a public non-nullable scalar instance property');
        }
        return $this->stdVectorInfo(['type' => $property->type, 'class' => null]);
    }

    private function emitStdColumn(Expr\MethodCall $call, array $info, string $ref, string $element): string
    {
        $result = $this->stdColumnResult($call, $info);
        // Reuse the same property access and null checks as a typed map() callback.
        $class = new Node\Name\FullyQualified(ltrim($info['class'], '\\'));
        $read = new Expr\ArrowFunction([
            'params' => [new Node\Param(new Expr\Variable('item'), null, $class)],
            'returnType' => new Node\Identifier(self::CALLBACK_TYPES[$result['type']]),
            'expr' => new Expr\PropertyFetch(new Expr\Variable('item'), $call->args[0]->value->value, $call->getAttributes()),
        ], $call->getAttributes());
        $map = new Expr\MethodCall($call->var, 'map', [new Node\Arg($read)], $call->getAttributes());
        $callback = $this->stdAlgorithmCallback($read, $this->stdAlgorithmSignature($map, $info), $element, false);
        $source = "php::stdTransform<{$result['decl']}, $element, false, false>($ref, $callback)";
        return $this->emitStdMethodContainerResult($call, $result, $source);
    }

    private function emitStdMerge(Expr\MethodCall $call, array $info, string $ref, bool $append): string
    {
        $other = $call->args[0]->value;
        $local = $this->getStdContainerExprInfo($other);
        $rhs = $local ?? $this->boxedContract($other);
        // Normalize one-dimensional arrays to vectors while retaining all storage widths.
        $result = $this->stdAlgorithmResult($call, $info);
        if ($rhs === null || !$this->isSameStdContainerInfo($result, $this->stdAlgorithmResult($call, $rhs))) {
            $this->fatalError($call, "{$call->name}() requires compatible Std containers with matching storage types");
        }
        $receiver = $this->genTmpVarName();
        $this->addBeforeStmtLine("auto &$receiver = $ref;");
        $emit = function (string $source) use ($call, $append, $receiver, $result): string {
            if ($append) {
                return "$receiver.appendAll($source)";
            }
            $merged = "php::stdMerge<{$result['decl']}>($receiver, $source)";
            return $this->emitStdMethodContainerResult($call, $result, $merged);
        };
        return $local !== null ? $emit($this->parseStdContainerCopyExpr($other))
            : $this->withTemporaryContainer([$other, $rhs, []], $emit,
                void: $append || $call->hasAttribute('nativeContainerDestination'));
    }

    private function emitStdAlgorithm(Expr\MethodCall $call, array $info, string $ref, string $method): string
    {
        if ($method === 'reverse') {
            return "php::stdReverse($ref)";
        }
        if ($method === 'sort' && !$call->args) {
            if (count($info['dimensions'] ?? []) > 1 || !in_array($info['type'], [Type::BOOL, Type::INT, Type::FLOAT, Type::STR], true)) {
                $this->fatalError($call, 'sort() requires a comparator for this element type');
            }
            return "php::stdSort($ref)";
        }
        $element = $this->getStdContainerElementType($this->stdValueStorage($info), $info['class']);
        if ($method === 'merge' || $method === 'appendall') {
            return $this->emitStdMerge($call, $info, $ref, $method === 'appendall');
        }
        if ($method === 'column') {
            return $this->emitStdColumn($call, $info, $ref, $element);
        }
        if (in_array($method, ['sum', 'min', 'max', 'unique'], true)) {
            $types = $method === 'sum' ? [Type::INT, Type::FLOAT] : [Type::INT, Type::FLOAT, Type::BOOL, Type::STR];
            if (count($info['dimensions'] ?? []) > 1 || !in_array($info['type'], $types, true)) {
                $this->fatalError($call, "$method() requires " . ($method === 'sum' ? 'numeric' : 'scalar') . ' elements');
            }
            if ($method === 'sum') {
                return "php::stdSum<{$info['type']}>($ref)";
            }
            if ($method === 'unique') {
                $result = $this->stdMethodContainerResult($call, $info);
                $source = "php::stdUnique<{$result['decl']}, $element>($ref)";
                return $this->emitStdMethodContainerResult($call, $result, $source);
            }
            $maximum = $method === 'max' ? 'true' : 'false';
            return $this->promoteStdValue($info, "php::stdExtremum<$element, $maximum>($ref)");
        }
        if ($method === 'slice') {
            $offset = $this->stdIndex($info, $call->args[0]->value);
            if (isset($call->args[1])) {
                $offset = $this->snapshotContainerKey($info, $offset);
                $offset .= ', ' . $this->stdIndex($info, $call->args[1]->value);
            }
            $result = $this->stdMethodContainerResult($call, $info);
            return $this->emitStdMethodContainerResult($call, $result, "php::stdSlice<$element>($ref, $offset)");
        }
        $signature = $this->stdAlgorithmSignature($call, $info);
        $callback = $this->stdAlgorithmCallback($call->args[0]->value, $signature, $element, $method === 'reduce');
        if ($method === 'removeif') {
            return "php::stdRemoveIf<$element>($ref, $callback)";
        }
        if ($method === 'transform') {
            return "php::stdTransformInPlace<$element>($ref, $callback)";
        }
        if ($method === 'sort') {
            return "php::stdSort<$element>($ref, $callback)";
        }
        if ($method === 'reduce') {
            return $this->emitStdReduce($call, $signature, $element, $ref, $callback);
        }
        $result = $this->stdMethodContainerResult($call, $info);
        $filter = $method === 'filter' ? 'true' : 'false';
        $native = isset($result['nativeResult']) && !$this->isNativeEnum($result['class']) ? 'true' : 'false';
        $source = "php::stdTransform<{$result['decl']}, $element, $filter, $native>($ref, $callback)";
        return $this->emitStdMethodContainerResult($call, $result, $source);
    }

    private function emitStdReduce(
        Expr\MethodCall $call,
        array $signature,
        string $element,
        string $ref,
        string $callback,
        bool $entries = false,
    ): string {
        $class = $signature['classes'][0] ?? null;
        $accumulator = ['type' => $signature['result'], 'class' => $class,
            'valueStorage' => $signature['widths'][0] ?? null];
        $initial = $this->stdMethodValue($accumulator, $call->args[1]->value);
        if ($this->isNativeObjectClass($class ?? '')) {
            $initial = $this->requireNativeValue($class, $initial);
        }
        $type = $this->getStdContainerElementType($this->stdValueStorage($accumulator), $class);
        $reduce = $entries ? "php::stdReduceEntries<$type>" : "php::stdReduce<$element, $type>";
        return $this->promoteStdValue($accumulator, "$reduce($ref, $callback, $initial)");
    }
}
