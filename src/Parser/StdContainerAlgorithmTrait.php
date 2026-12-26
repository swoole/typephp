<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Resolve typed algorithm results before selecting the container return ABI. */
trait StdContainerAlgorithmTrait
{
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
            'filter' => Type::BOOL,
            'sort' => Type::INT,
            'reduce' => $params[0],
            default => $signature['result'],
        };
        if ($signature['result'] !== $expected || ($method === 'reduce'
            && ($signature['classes'][0] ?? '') !== ($classes[1] ?? ''))) {
            $this->fatalError($callback, "$method() callback return type must be " . self::CALLBACK_TYPES[$expected]);
        }
        return $signature;
    }

    private function stdAlgorithmResult(Expr\MethodCall $call, array $info): array
    {
        $method = strtolower($call->name->name);
        if (count($info['dimensions'] ?? []) > 1) {
            $this->fatalError($call, "$method() requires a one-dimensional array");
        }
        if ($method === 'map') {
            $signature = $this->stdAlgorithmSignature($call, $info);
            $class = $signature['classes'][0] ?? null;
            if ($class !== null) {
                $class = $this->getClassDef($class)?->getNamespacedName(false)
                    ?? $this->nativeClassDeclarations[$class] ?? $class;
            }
            $value = ['type' => $signature['result'], 'class' => $class];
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
        $uses = $this->collectClosureUses($expr);
        foreach ($uses as $use) {
            if ($use->byRef) {
                return null;
            }
        }
        return $this->buildNativeLocalClosureCapturePlan($uses, $expr);
    }

    private function stdAlgorithmCallback(Expr $expr, array $signature): string
    {
        $nativeType = $this->nativeCallbackType($signature);
        $inline = $expr instanceof Expr\ArrowFunction || $expr instanceof Expr\Closure;
        $direct = true;
        if ($nativeType !== null) {
            $target = $this->parseNativeCallbackValue($expr, $signature);
        } elseif ($inline && ($plan = $this->stdAlgorithmCapturePlan($expr)) !== null) {
            $target = $this->genLocalLambda($expr, $plan, $signature);
        } elseif ($expr instanceof Expr\Variable && $this->context->isNativeLocalClosure($this->parseVariable($expr))) {
            $target = $this->parseVariable($expr);
        } else {
            $target = $this->parseExprAsValue($expr);
            $direct = false;
        }

        // Snapshot the callable once, before evaluating the initial value of reduce().
        $name = $this->genTmpVarName();
        $this->addBeforeStmtLine("auto $name = $target;");
        if (!$direct || ($nativeType !== null && !$inline)) {
            $empty = $direct ? "!$name" : "$name.isNull()";
            $this->addBeforeStmtLine('if (UNEXPECTED(' . $empty . ')) php::throwError("Cannot call empty std::func");');
        }
        $params = [];
        $args = [];
        foreach ($signature['params'] as $i => $type) {
            $arg = 'arg' . $i;
            $params[] = "const auto &$arg";
            $class = $signature['classes'][$i + 1] ?? '';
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
        $callback = $this->stdAlgorithmCallback($call->args[0]->value, $signature);
        if ($method === 'sort') {
            return "php::stdSort<$element>($ref, $callback)";
        }
        if ($method === 'reduce') {
            $class = $signature['classes'][0] ?? null;
            $initial = $this->stdMethodValue(['type' => $signature['result'], 'class' => $class], $call->args[1]->value);
            if ($this->isNativeObjectClass($class ?? '')) {
                $initial = $this->requireNativeValue($class, $initial);
            }
            $type = $this->getStdContainerElementType($signature['result'], $class);
            return "php::stdReduce<$element, $type>($ref, $callback, $initial)";
        }
        $result = $this->stdMethodContainerResult($call, $info);
        $filter = $method === 'filter' ? 'true' : 'false';
        $native = isset($result['nativeResult']) && !$this->isNativeEnum($result['class']) ? 'true' : 'false';
        $source = "php::stdTransform<{$result['decl']}, $element, $filter, $native>($ref, $callback)";
        return $this->emitStdMethodContainerResult($call, $result, $source);
    }
}
