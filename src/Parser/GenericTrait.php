<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Analysis\LocalStdContainerAnalyzer;
use TypePhp\Analysis\ReturnFlow;
use TypePhp\Entity\FunctionDef;
use TypePhp\Syntax\GenericLowering;
use TypePhp\Transform\CompileTimeAttribute;
use TypePhp\Type;

trait GenericTrait
{
    private function assertGenericOrigin(Node\Attribute $attribute): void
    {
        if (!$this->stubFile && !$attribute->getAttribute(GenericLowering::GENERATED)) {
            $this->fatalError($attribute, 'Use generic syntax instead of an internal TypePHP attribute');
        }
    }

    private function genStdBoxAllocation(array $info): string
    {
        $box = 'php::StdContainerBox<' . $info['decl'] . '>';
        $args = $info['typeId'] . (isset($info['size']) ? ', ' . $info['size'] : '');
        return "new $box($args)";
    }

    protected function genStdBoxDefault(array $info): string
    {
        $info = $this->addStdTypeId($info);
        if ($info['kind'] === 'array' && $this->getStdContainerDefaultValueExpr($info['type']) !== null) {
            return $this->genStdArrayValueInitializer('container', $info + ['inline' => true], []);
        }
        return $this->genStdBoxAllocation($info);
    }

    protected function genStdBoxLocal(string $var, array $info): string
    {
        $box = 'php::StdContainerBox<' . $info['decl'] . '>';
        $code = "php::Var $var = php::Var(" . $this->genStdBoxAllocation($info) . ');' . PHP_EOL
            . $this->getIndent() . "[[maybe_unused]] auto &{$var}_ref = $var.toBox<$box>()->container;";
        if (($info['kind'] === 'array' || isset($info['size']))
            && ($default = $this->getStdContainerDefaultValueExpr($info['type'])) !== null) {
            $code .= PHP_EOL . $this->getIndent() . "php::initializeStdContainer({$var}_ref, $default);";
        }
        return $code;
    }

    private function localStdStorage(string $var, Expr\StaticCall $call, array $info): ?string
    {
        if ($this->inGeneratorBody || !in_array($info['type'], [Type::INT, Type::FLOAT, Type::BOOL, Type::STR], true)) {
            return null;
        }
        return $this->context->localStdContainers($this->isContextBuiltinCall(...), $this->useFunctions)
            ->storageFor($this->unescapeVarName($var), $call, function (string $name): bool {
                $input = $this->escapeVarName($name);
                return $this->hasLocalVar($input) && $this->getRawVarType($input) === Type::ARRAY;
            }, $this->usesStdOwner(...));
    }

    /** Only accept paths which lower the whole variable through stdContainerOwner(). */
    private function usesStdOwner(Node $use, string|int $position): bool
    {
        if (is_int($position)) {
            if (!$use instanceof Expr\FuncCall && !$use instanceof Expr\MethodCall && !$use instanceof Expr\StaticCall) {
                return false;
            }
            $param = $this->resolveCalledFunctionDef($use)?->argInfoList[$position] ?? null;
            return $param !== null && !$param->byRef && !$param->variadic && $param->stdContainer !== null
                && $param->type === Type::VAR;
        }
        if ($use instanceof Node\Stmt\Return_) {
            return !$this->context->inClosure && isset($this->functionDef->containerReturn['decl']);
        }
        if ($use instanceof Expr\Assign && $position === 'expr'
            && ($use->var instanceof Expr\PropertyFetch || $use->var instanceof Expr\StaticPropertyFetch)) {
            $property = $this->findReadablePropertyDefinition($use->var, true);
            return $property?->stdContainer !== null && !$this->isStdContainerType($property->type);
        }
        return ($use instanceof Node\ArrayItem && $position === 'value' && !$use->byRef && !$use->unpack)
            || ($use instanceof Expr\MethodCall && $position === 'var' && $use->hasAttribute(GenericLowering::BOX_CONVERSION));
    }

    protected function parseGenericFactory(
        Expr\StaticCall $call,
        ?string $var = null,
        ?array $slot = null,
        ?string $nativeDestination = null,
    ): string {
        $kind = strtolower($call->name->toString());
        $initializer = $this->getStdValueInitializer($call);
        if ($kind === 'list' || $kind === 'dict') {
            $this->parseTypedArrayFactoryDefinition($kind, $call);
            return $initializer === null ? 'php::Array{}' : $this->parseArray($initializer);
        }

        $info = $slot ?? $this->parseStdContract($call->getAttribute(GenericLowering::FACTORY));
        if ($var !== null && $slot === null && $this->context->scopeLevel === 1
            && ($storage = $this->localStdStorage($var, $call, $info)) !== null) {
            $info['localStorage'] = $storage;
            if ($storage === LocalStdContainerAnalyzer::LAZY) {
                $info['checkedBinding'] = true;
                $slot = $this->registerStdStorage($var, $info);
            }
        }
        if ($call->args && $initializer === null) {
            $source = $call->args[0]->value;
            if ($kind !== 'vector' || !$this->isScalarInt($source) || $source->value < 0) {
                return $this->constructStdContainer($call, $info, $source, $var);
            }
            $info['size'] = $source->value;
        }
        if ($initializer !== null) {
            if ($kind === 'array') {
                $entries = [];
                $this->checkStdArrayShape($info, $initializer, [], $entries);
            } else {
                // A positional integer map uses the initializer positions as keys.
                // Do not mix implicit positions with explicitly keyed entries.
                $positional = $kind === 'vector'
                    || ($info['keyType'] === Type::INT && !isset($initializer->items[0]->key));
                $this->checkStdFlatInitializer($initializer, 'std::' . $kind, $positional ? 'positional' : 'map', $info);
            }
        }

        if ($nativeDestination !== null) {
            // The caller owns an empty rooted result. Populate it inside the
            // chosen arm, including any sized vector allocation.
            if ($initializer === null || !$initializer->items) {
                return isset($info['size']) ? "$nativeDestination.resize({$info['size']})" : "(void) $nativeDestination";
            }
            $info['nativeDestination'] = $nativeDestination;
            $var = $this->genTmpVarName();
        } elseif ($slot !== null) {
            if ($initializer === null || !$initializer->items) {
                if ($kind === 'vector' && !isset($info['size']) && $this->context->inContinuableLoop
                    && ($info['localStorage'] ?? null) !== LocalStdContainerAnalyzer::LAZY
                    && $this->context->nativeContainerStorage($this->isContextBuiltinCall(...))
                        ->canReuseVector($this->unescapeVarName($var), $call)) {
                    return "{$var}_ref.reuseEmptyVector()";
                }
                return "{$var}_ref.emplace(" . ($info['size'] ?? '') . ')';
            }
            // Fill the unpublished storage, retaining the old binding for
            // initializer expressions such as std::vector<Item>([$v[0]]).
            $info['bindingSlot'] = $var;
            $var = $this->genTmpVarName();
        } elseif ($var === null) {
            if ($this->isNativeObjectClass($info['class'] ?? '')) {
                $this->fatalError($call, 'Containers holding Native objects require a named local or request slot');
            }
            $var = $this->genTmpVarName();
            $info = $this->addStdTypeId($info);
            $info['inline'] = true;
        } else {
            $this->registerStdStorage($var, $this->localResultStorage($var, $call, $info));
            if ($initializer === null) {
                $hint = $call->getAttribute('aotMapCapacityHint');
                if ($kind === 'map' && is_array($hint) && ($count = $this->loopCapacity($hint)) !== null) {
                    $method = $hint['estimate'] ? 'reserveEstimate' : 'reserveHint';
                    return $this->stdContainerRef($var) . ".{$method}({$count})";
                }
                return '// ' . $info['decl'];
            }
        }
        return match ($kind) {
            'array' => $this->genStdArrayValueInitializer($var, $info, $entries ?? []),
            'vector' => $this->genStdVectorValueInitializer($var, $info, $initializer->items ?? []),
            default => $this->genStdMapValueInitializer($var, $info, $initializer->items ?? []),
        };
    }

    private function localResultStorage(string $var, Expr $value, array $info): array
    {
        $result = $this->functionDef?->containerReturn;
        if ($info['kind'] === 'array' && $value instanceof Expr\CallLike
            && !$this->context->inClosure && $this->context->scopeLevel === 1
            && isset($result['nativeResult']) && $this->isSameStdContainerInfo($info, $result)
            && $this->context->nativeContainerStorage($this->isContextBuiltinCall(...))
                ->canForwardArray($this->unescapeVarName($var), $value)) {
            $info['resultStorage'] = true;
        }
        return $info;
    }

    private function constructStdContainer(Expr\StaticCall $call, array $info, Expr $source, ?string $var): string
    {
        if ($this->isNativeObjectClass($info['class'] ?? '')) {
            $this->fatalError($call, 'Native containers cannot be constructed from an existing value');
        }
        if ($var !== null && isset($info['localStorage'])) {
            $input = $this->parseVariable($source);
            $fill = isset($info['keyType']) ? 'fillStdMap' : 'fillStdSequence';
            if (isset($info['checkedBinding'])) {
                $info['bindingSlot'] = $var;
                $var = $this->genTmpVarName();
            } else {
                $this->registerStdStorage($var, $info);
            }
            $write = "php::detail::{$fill}<{$info['type']}>({$var}_ref, $input.array(), nullptr)";
            return isset($info['bindingSlot']) ? $this->genStdValueInitializerExpression($var, $info, [$write]) : $write;
        }
        $result = $this->stdContainerConstructionExpr($this->addStdTypeId($info), $source);
        return $var === null ? $result : $this->bindBoxedContainer($var, $info, $result);
    }

    private function containerCallContract(Expr\CallLike $call): ?array
    {
        $contract = $call->getAttribute(GenericLowering::FACTORY);
        return $contract !== null ? $this->parseStdContract($contract) : $this->calledContainerReturn($call);
    }

    /** Value-producing alternatives only. A throwing arm never supplies a value. */
    private function selectionValues(Expr $expr): ?array
    {
        $branches = match (true) {
            $expr instanceof Expr\Ternary => [$expr->if ?? $expr->cond, $expr->else],
            $expr instanceof Expr\Match_ => array_column($expr->arms, 'body'),
            $expr instanceof Expr\BinaryOp\Coalesce => $this->isNull($expr->left)
                ? [$expr->right] : [$expr->left, $expr->right],
            default => null,
        };
        if ($branches === null) {
            return null;
        }
        $values = [];
        foreach ($branches as $branch) {
            if (!$branch instanceof Expr\Throw_ && !$branch instanceof Expr\Exit_) {
                array_push($values, ...($this->selectionValues($branch) ?? [$branch]));
            }
        }
        return $values;
    }

    /** Only whole, owning containers can cross the boxed ABI. */
    private function boxedContract(Expr $expr): ?array
    {
        if ($expr instanceof Expr\CallLike) {
            $info = $this->containerCallContract($expr);
            return isset($info['decl']) ? $info : null;
        }
        if ($this->isVarExpr($expr)) {
            return $this->getStdContainerExprInfo($expr);
        }
        if ($expr instanceof Expr\ArrayDimFetch) {
            return $this->stdRowContract($expr);
        }
        if ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\StaticPropertyFetch) {
            return $this->findReadablePropertyDefinition($expr, true)?->stdContainer;
        }
        return null;
    }

    private function containerTypeName(array $info): string
    {
        $element = $info['valueStorage'] ?? $info['class'] ?? match ($info['type']) {
            Type::STR => 'string',
            Type::VAR => 'any',
            default => strtolower(substr($info['type'], strlen('php::'))),
        };
        $kind = $info['kind'] === 'ordered_map' ? 'orderedMap' : $info['kind'];
        $args = isset($info['keyType'])
            ? ($info['keyStorage'] ?? $this->strictScalarTypeName($info['keyType'])) . ', ' . $element
            : $element;
        if (isset($info['dimensions'])) {
            $sizes = implode(', ', $info['dimensions']);
            $args .= count($info['dimensions']) === 1 ? ", $sizes" : ", [$sizes]";
        }
        return "std::$kind<$args>";
    }

    private function selectedBoxContract(Expr $expr, ?array $expected = null): ?array
    {
        $values = $this->selectionValues($expr) ?? [$expr];
        $common = null;
        $unknown = false;
        foreach ($values as $value) {
            $info = $this->boxedContract($value);
            if ($value instanceof Expr\ArrayDimFetch && $info !== null && !isset($info['nativeResult'])) {
                $value->setAttribute('owningStdRow', $info);
            }
            if ($info === null) {
                $unknown = true;
                if ($expected !== null && ($this->isNull($value)
                    || !in_array(Type::getReferencedType($this->detectTypeOfExpr($value)), [Type::VAR, Type::BOX, Type::REF], true))) {
                    $this->fatalError($value, 'Expected a matching std container of type ' . $this->containerTypeName($expected));
                }
                continue;
            }
            if ($expected !== null && !$this->isSameStdContainerInfo($expected, $info)) {
                $this->fatalError($value, 'Expected a matching std container of type ' . $this->containerTypeName($expected)
                    . ', got ' . $this->containerTypeName($info));
            }
            if ($common !== null && !$this->isSameStdContainerInfo($common, $info)) {
                $this->fatalError($value, 'Conditional expression requires matching std container types');
            }
            $common = $info;
        }
        if ($common !== null && $this->isNativeObjectClass($common['class'] ?? '')) {
            if ($unknown) {
                $this->fatalError($expr, 'Conditional expression requires matching Native container types');
            }
            return $this->stdResultContract($common);
        }
        if ((!$unknown || $expected !== null) && $common !== null && $values !== [$expr]) {
            // Selection must retain the owning Box, never a C++ reference or an array conversion.
            foreach ($values as $value) {
                $this->retainStdBoxValue($value);
            }
        }
        return $unknown ? null : $common;
    }

    protected function retainStdBoxValue(Expr $value): void
    {
        if ($this->isVarExpr($value) && $this->isStdContainer($this->parseVariable($value))) {
            $value->setAttribute('owningStdBox', true);
        } elseif ($value instanceof Expr\ArrayDimFetch && ($row = $this->stdRowContract($value)) !== null
            && !isset($row['nativeResult'])) {
            $value->setAttribute('owningStdRow', $row);
        }
    }

    private function checkGenericPropertyAssignment(Expr $left, Expr $right): void
    {
        $property = $this->findReadablePropertyDefinition($left, true);
        if ($property?->stdContainer !== null && !$this->isStdContainerType($property->type)) {
            $this->selectedBoxContract($right, $property->stdContainer);
            // A direct local must retain the same Box as a selected branch.
            $this->retainStdBoxValue($right);
        }
        if ($property?->typedArray === null) {
            return;
        }
        $expected = $property->typedArray;
        foreach ($this->selectionValues($right) ?? [$right] as $value) {
            if ($value instanceof Expr\Array_) {
                $this->checkStdFlatInitializer($value, 'std::' . $expected['kind'],
                    $expected['kind'] === 'list' ? 'integer' : 'map', $expected);
                continue;
            }
            $actual = $this->getTypedArrayDefinition($value) ?? $this->getTypedArrayPropertyDefinition($value);
            if ($actual !== null && $actual !== $expected) {
                $this->fatalError($value, 'Typed array property requires an identical list/dict contract');
            }
        }
    }

    private function stdContainerConstructionExpr(array $info, Expr $source): string
    {
        $decl = $info['decl'];
        $id = $info['typeId'];
        $operand = $this->stdContainerOperand($source);
        $known = match (true) {
            $operand !== null => $this->getStdContainerVarInfo($operand),
            $source instanceof Expr\ArrayDimFetch => $this->getStdContainerExprInfo($source),
            default => $this->selectedBoxContract($source),
        };
        if (isset($known['decl'])) {
            if (!$this->isSameStdContainerInfo($info, $known)) {
                $this->fatalError($source, 'Cannot copy std container with different type');
            }
            // A call returns an owning Box. Locals and fixed array rows already
            // have a C++ reference and can use the copy constructor directly.
            if ($operand === null && !$source instanceof Expr\ArrayDimFetch) {
                return "php::copyStdBox<{$decl}>({$id}, " . $this->parseExprAsValue($source) . ')';
            }
            $ref = $operand !== null ? $this->stdContainerRef($operand) : $this->parseStdContainerCopyExpr($source);
            return "php::copyStdContainer<{$decl}>({$id}, {$ref})";
        }

        $type = Type::getReferencedType($this->detectTypeOfExpr($source));
        if (!in_array($type, [Type::ARRAY, Type::VAR, Type::BOX], true)
            || $this->isNativeObjectClass($this->detectClassOfExpr($source))) {
            $this->fatalError($source, 'Expected an array or matching std container');
        }
        $value = $this->parseExprAsValue($source);
        if ($type === Type::BOX) {
            return "php::copyStdBox<{$decl}>({$id}, {$value})";
        }
        $element = $info['type'] === Type::STREAM ? 'php::StdStreamValue' : $info['type'];
        $class = empty($info['class']) ? '' : ', ' . $this->getClassEntryPtr($info['class']);
        return "php::makeStdContainer<{$decl}, {$element}>({$id}, {$value}{$class})";
    }

    private function checkStdArrayShape(array $info, Expr\Array_ $array, array $path, array &$entries): void
    {
        $level = count($path);
        if (count($array->items) !== $info['dimensions'][$level]) {
            $this->fatalError($array, 'std::array initializer does not match the declared dimensions');
        }
        foreach ($array->items as $index => $item) {
            if ($item->key !== null || $item->byRef || $item->unpack) {
                $this->fatalError($item, 'std::array requires positional values without references or unpacking');
            }
            $next = [...$path, $index];
            if (isset($info['dimensions'][$level + 1])) {
                if (!$item->value instanceof Expr\Array_) {
                    $this->fatalError($item, 'Expected a nested std::array initializer');
                }
                $this->checkStdArrayShape($info, $item->value, $next, $entries);
            } else {
                $this->checkDeclaredStdValue($info, $item->value, 'std::array');
                $entries[] = ['path' => $next, 'value' => $item->value];
            }
        }
    }

    /** Check an untrusted zval at the point where it enters typed storage. */
    protected function checkedGenericValue(string $type, string $class, string $code): string
    {
        $helper = match ($type) {
            Type::INT => 'php::toIntExact',
            Type::FLOAT => 'php::toFloatExact',
            Type::BOOL => 'php::toBoolExact',
            Type::STR => 'php::toStringExact',
            Type::ARRAY => 'php::toArrayExact',
            Type::OBJECT => 'php::toObjectExact',
            Type::STREAM => 'php::toStreamExact',
            Type::BIGINT, Type::BIGFLOAT, Type::DECIMAL, Type::BOX => 'php::toBoxExact<' . $type . '>',
            default => null,
        };
        if ($helper === null) {
            return $code;
        }
        $expectedClass = $class !== '' ? ', ' . $this->getClassEntryPtr($class) : '';
        return $helper . '(' . $code . $expectedClass . ')';
    }

    protected function checkDeclaredStdValue(array $info, Expr $expr, string $owner): void
    {
        if ($info['type'] === Type::VAR) {
            $this->assertExprCanBeUsedAsValue($expr, $owner . ' value');
            if ($this->isNativeObjectClass($this->detectClassOfExpr($expr))) {
                $this->fatalError($expr, 'Native objects cannot be stored as dynamic values');
            }
            return;
        }
        $actual = $this->inferStdInitializerValueType($expr, $owner);
        $class = $info['class'] ?? '';
        $source = $actual['class'] ?? '';
        if ($actual['type'] === Type::INT && $info['type'] === Type::FLOAT) {
            return;
        }
        if ($actual['type'] !== $info['type']
            || $this->isNativeObjectClass($class) !== $this->isNativeObjectClass($source)
            || ($class !== '' && ($source === '' || !$this->isObjectClassStaticallyAssignableTo($source, $class)))) {
            $this->fatalError($expr, $owner . ' initializer does not match the declared element type');
        }
    }

    protected function prepareContainerReturn(Node\FunctionLike $node, FunctionDef $function): void
    {
        $attribute = CompileTimeAttribute::find($node, GenericLowering::RETURN_ATTRIBUTE);
        if ($attribute === null) {
            return;
        }
        if ($function->generator || $function->returnsByRef) {
            $this->fatalError($node, 'Expected a container return by value on a non-generator');
        }
        $info = $this->parseStdContract($attribute);
        $storage = isset($info['decl']) ? Type::VAR : Type::ARRAY;
        if ($this->isNativeObjectClass($info['class'] ?? '')) {
            if (!$function->nativeOnly && !($node instanceof Node\Stmt\ClassMethod && $this->classDef?->nativeObject)) {
                $this->fatalError($node, 'Returning a container of Native objects requires a Native function or method with a caller-owned GC root');
            }
            $info['nativeResult'] = true;
        }
        if ($function->returnType !== $storage) {
            $this->fatalError($node, 'Incompatible storage for a container return');
        }
        $function->containerReturn = $info;
        if (!$function->stub && $node->getStmts() !== null && ReturnFlow::canFallThrough($node->getStmts())) {
            $this->fatalError($node, 'All normal paths must return a matching container');
        }
    }

    protected function nativeContainerResultType(FunctionDef $function): ?string
    {
        return isset($function->containerReturn['nativeResult']) ? $function->containerReturn['decl'] : null;
    }

    // Only a statically checked binding, return or argument may supply this
    // hidden destination. A call in a Zend value context has no such slot.
    protected function nativeResultArguments(Expr\CallLike $call, FunctionDef $function, string $args): string
    {
        if ($this->nativeContainerResultType($function) === null) {
            return $args;
        }
        $slot = $call->getAttribute('nativeContainerDestination');
        if ($slot === null) {
            $this->fatalError($call, 'A Native container result requires a matching typed destination');
        }
        return $slot . ($args === '' ? '' : ', ' . $args);
    }

    private function nativeContainerArm(Expr $body, callable $emit): string
    {
        // Keep materialized arguments and their cleanups local to the chosen arm.
        [$write, $before, $after] = $this->captureStmtLines(
            fn() => $body instanceof Expr\Throw_ || $body instanceof Expr\Exit_
                ? $this->parseExpr($body)
                : $emit($body),
        );
        return $this->formatCapturedStmtLines($before)
            . $this->getIndent() . $write . ';' . PHP_EOL
            . $this->formatCapturedStmtLines($after)
            . $this->getIndent() . 'return;' . PHP_EOL;
    }

    private function selectsNativeBinding(Expr $value): bool
    {
        if (!$value instanceof Expr\Match_ && !($value instanceof Expr\Ternary && $value->if !== null)) {
            return false;
        }
        foreach ($this->selectionValues($value) ?? [] as $arm) {
            if ($arm instanceof Expr\Variable) {
                return true;
            }
        }
        return false;
    }

    private function emitNativeSelection(Expr $value, callable $emit): string
    {
        $arm = fn(Expr $body) => $this->nativeContainerArm($body, $emit);
        if ($value instanceof Expr\Match_) {
            return $this->parseMatch($value, writeArm: $arm);
        }
        $condition = $this->genConditionWithCapturedStmts($value->cond, 'if ');
        $yes = $this->context->withStdBindings(
            $this->stdGuardBindings($value->cond, true),
            fn() => $this->withIndentedBlock(fn() => $arm($value->if)),
        );
        $no = $this->context->withStdBindings(
            $this->stdGuardBindings($value->cond, false),
            fn() => $this->withIndentedBlock(fn() => $arm($value->else)),
        );
        return '[&]() {' . PHP_EOL . $condition . $yes . $this->getIndent() . '} else {' . PHP_EOL
            . $no . $this->getIndent() . '}' . PHP_EOL . $this->getIndent() . '}()';
    }

    protected function writeNativeContainerResult(Expr $value, array $expected, ?string $slot = null): string
    {
        $returning = $slot === null;
        $slot ??= 'typephp_result';
        $selection = $value instanceof Expr\Match_ || ($value instanceof Expr\Ternary && $value->if !== null);
        // A failed nested return can reach another return in a local catch.
        // Keep a partially populated result out of the caller's storage.
        if ($returning && $this->context->scopeLevel > 1 && ($selection || $value instanceof Expr\CallLike)
            && ($expected['kind'] !== 'array' || $this->context->hasLocalExceptionHandler())) {
            return $this->withTemporaryContainer(
                [$value, $expected, []],
                static fn(string $ref): string => "(void) ($slot = std::move($ref))",
            );
        }
        if ($selection) {
            return $this->emitNativeSelection($value,
                fn(Expr $body) => $this->writeNativeContainerResult($body, $expected, $slot));
        }
        $actual = $value instanceof Expr\CallLike
            ? $this->containerCallContract($value)
            : ($value instanceof Expr\ArrayDimFetch ? $this->stdRowContract($value) : $this->getStdContainerExprInfo($value));
        if (!isset($actual['decl']) || !$this->isSameStdContainerInfo($expected, $actual)) {
            $this->fatalError($value, 'Return requires a matching ' . $this->containerTypeName($expected));
        }
        if ($value instanceof Expr\StaticCall && $value->hasAttribute(GenericLowering::FACTORY)) {
            return $this->parseGenericFactory($value, nativeDestination: $slot);
        }
        if (($enum = $this->nativeEnumCasesClass($value)) !== '') {
            return $this->writeNativeEnumCases($slot, $enum);
        }
        if ($value instanceof Expr\CallLike) {
            $call = clone $value;
            $call->setAttribute('nativeContainerDestination', $slot);
            return $this->parseExpr($call);
        }
        if ($value instanceof Expr\ArrayDimFetch) {
            return $this->emitStdRow($value, $actual, $slot);
        }
        $source = $this->parseStdContainerCopyExpr($value);
        // A finally block may still read the original local. Only the
        // compiler's private snapshot is consumable during cleanup.
        $canConsume = isset($actual['pendingReturn']) || ($returning && $this->context->scopeLevel === 1);
        if ($canConsume && $actual['kind'] !== 'array'
            && $this->isVarExpr($value) && !isset($actual['parameter']) && !isset($actual['accessor'])
            && $this->hasLocalVar($name = $this->parseVariable($value))
            && !$this->isStdContainerIterating($name)) {
            if (isset($actual['checkedBinding'])) {
                $label = $this->escapeString($this->unescapeVarName($name));
                return "{$name}_ref.returnInto($slot, \"$label\")";
            }
            return "$slot = std::move($source)";
        }
        // Borrowed containers and fixed arrays copy entries, never objects.
        return $slot . ' = ' . $source;
    }

    protected function calledContainerReturn(Expr\CallLike $expr): ?array
    {
        if ($expr->isPartialFunctionApplication() || $expr->hasAttribute(GenericLowering::FACTORY)) {
            return null;
        }
        if (($enum = $this->nativeEnumCasesClass($expr)) !== '') {
            return $this->stdVectorInfo(['type' => Type::OBJECT, 'class' => $enum, 'nativeResult' => true]);
        }
        if ($expr instanceof Expr\MethodCall && $expr->hasAttribute(GenericLowering::BOX_CONVERSION)) {
            return $this->parseStdContract($expr->getAttribute(GenericLowering::BOX_CONVERSION));
        }
        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier
            && in_array(strtolower($expr->name->name), [
                'copy', 'getordefault', 'first', 'last', 'keys', 'values', 'slice', 'filter', 'map',
                'unique', 'column', 'merge',
            ], true)
            && ($receiver = $this->stdMethodReceiver($expr)) !== null) {
            return $this->stdMethodContainerResult($expr, $receiver);
        }
        return $this->resolveCalledFunctionDef($expr)?->containerReturn;
    }

    protected function parseContainerReturn(Node\Stmt\Return_ $statement, array $expected): string
    {
        $value = $statement->expr;
        if ($value === null) {
            $this->fatalError($statement, 'A container return requires a value');
        }
        if (isset($expected['nativeResult'])) {
            if ($this->isVarExpr($value)
                && isset($this->context->getStdStorageInfo($this->parseVariable($value))['resultStorage'])) {
                return 'return;';
            }
            $copy = $this->writeNativeContainerResult($value, $expected);
            $this->addAfterStmtLine('return;');
            return $copy . ';';
        }
        if (!isset($expected['decl'])) {
            if ($this->getTypedArrayDefinition($value) !== $expected) {
                $this->fatalError($value, 'Return requires an identical list/dict contract');
            }
        } else {
            $actual = $this->selectedBoxContract($value);
            if (!isset($actual['decl']) || !$this->isSameStdContainerInfo($expected, $actual)) {
                $this->fatalError($value, 'Return requires a matching ' . $this->containerTypeName($expected));
            }
            if ($value instanceof Expr\Variable) {
                // Return the owning Var, never its borrowed C++ container reference.
                return 'return ' . $this->stdContainerOwner($this->parseVariable($value)) . ';';
            }
        }
        return 'return ' . $this->parseExprAsValue($value) . ';';
    }

    private function assertStdLocalCapture(Expr $expr, string $var): void
    {
        if (isset($this->context->varTypeDegradations[$var])) {
            $this->fatalError(
                $expr,
                "Std container variable `\${$var}` cannot be degraded to var for Closure reference capture",
            );
        }
    }

    protected function bindReturnedContainer(string $var, Expr $call, array $info, bool $statement): string
    {
        $this->assertStdLocalCapture($call, $var);
        if (!$statement || $this->hasStaticVar($var) || $this->hasScopeGlobalVar($var)) {
            $this->fatalError($call, 'A returned Std container requires a separate assignment to a non-static local');
        }
        // Selection arms may carry the source local's storage metadata.
        unset($info['checkedBinding'], $info['bindAtAssignment'], $info['accessor'], $info['receiver'], $info['localStorage'], $info['parameter']);
        $native = isset($info['nativeResult']);
        $binding = null;
        if ($this->hasVar($var)) {
            $binding = $this->context->getStdStorageInfo($var);
            if (!isset($binding['checkedBinding']) || !$this->isSameStdContainerInfo($binding, $info)) {
                $kind = $native ? 'Native' : 'boxed Std';
                $this->fatalError($call, "Rebinding requires a matching $kind container local");
            }
            $this->assertStdContainerStructureMutable($call, $var);
        }
        if ($native && ($call instanceof Expr\Variable || $this->selectsNativeBinding($call))) {
            if ($binding === null) {
                $info['checkedBinding'] = true;
                $this->registerStdStorage($var, $info);
            }
            if (!$call instanceof Expr\Variable) {
                return $this->emitNativeSelection($call,
                    fn(Expr $arm) => $this->bindReturnedContainer($var, $arm, $info, true));
            }
            $source = $this->parseVariable($call);
            $sourceInfo = $this->getStdContainerVarInfo($source);
            if (isset($sourceInfo['checkedBinding'])) {
                $label = $this->escapeString($this->unescapeVarName($source));
                return "{$var}_ref.share({$source}_ref, \"$label\")";
            }
            return "{$var}_ref.borrow(" . $this->stdContainerRef($source) . ')';
        }
        if (!$native && $call instanceof Expr\StaticCall && $call->hasAttribute(GenericLowering::FACTORY)) {
            if ($binding === null && ($storage = $this->localStdStorage($var, $call, $info)) !== null) {
                $info['checkedBinding'] = true;
                $info['localStorage'] = $storage;
                $binding = $this->registerStdStorage($var, $info);
            }
            if (isset($binding['localStorage'])) {
                return $this->parseGenericFactory($call, $var, $binding);
            }
        }
        if (!$native) {
            $result = match (true) {
                $call instanceof Expr\Variable => $this->stdContainerOwner($this->parseVariable($call)),
                $call instanceof Expr\ArrayDimFetch => $this->emitStdRow($call, $info),
                $call instanceof Expr\MethodCall && $call->hasAttribute(GenericLowering::BOX_CONVERSION)
                    => $this->parseStdBoxConversion($call, $info),
                $call instanceof Expr\PropertyFetch, $call instanceof Expr\StaticPropertyFetch
                    => 'php::copyValue(' . $this->parseExprAsValue($call) . ')',
                default => $this->parseExprAsValue($call),
            };
        }
        if ($binding === null) {
            if ($this->context->scopeLevel === 1 && !$this->context->needsStdBindingSlot($this->unescapeVarName($var))) {
                if (!$native) {
                    return $this->bindBoxedContainer($var, $info, $result);
                }
                $this->registerStdStorage($var, $this->localResultStorage($var, $call, $info));
                return $this->writeNativeContainerResult($call, $info, $this->stdContainerRef($var));
            }
            $info['checkedBinding'] = true;
            $binding = $this->registerStdStorage($var, $info);
        }
        if (!$native) {
            return "{$var}_ref.bind($var, $result, {$binding['typeId']})";
        }
        if ($call instanceof Expr\StaticCall && $call->hasAttribute(GenericLowering::FACTORY)) {
            return $this->parseGenericFactory($call, $var, $binding);
        }
        $dest = $this->genTmpVarName();
        $write = $this->writeNativeContainerResult($call, $info, $dest);
        return "{$var}_ref.replace([&]({$info['decl']} &$dest) { $write; })";
    }

    protected function bindBoxedContainer(string $var, array $info, string $result): string
    {
        $info['bindAtAssignment'] = true;
        $info = $this->registerStdStorage($var, $info);
        return "$var = $result;" . PHP_EOL . $this->getIndent()
            . "if (UNEXPECTED(!$var.isBox())) { php::throwStdContainerTypeMismatch(); }" . PHP_EOL . $this->getIndent()
            . "[[maybe_unused]] auto &{$var}_ref = php::toStdContainer<{$info['decl']}>($var, {$info['typeId']})";
    }
}
