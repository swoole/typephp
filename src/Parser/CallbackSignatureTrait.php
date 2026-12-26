<?php

namespace TypePhp\Parser;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeAbstract;
use TypePhp\Analysis\ReturnFlow;
use TypePhp\Context\FunctionContext;
use TypePhp\Entity\FunctionDef;
use TypePhp\Syntax\GenericLowering;
use TypePhp\Transform\CompileTimeAttribute;
use TypePhp\Type;

/** A fixed signature. Slot zero denotes the result and subsequent slots denote parameters. */
trait CallbackSignatureTrait
{
    use NativeCallbackTrait;

    protected function parseCallbackSignature(Node\Param $param): ?array
    {
        $attribute = CompileTimeAttribute::find($param, GenericLowering::SIGNATURE_ATTRIBUTE);
        if ($attribute === null) {
            return null;
        }
        if (!$param->type instanceof Node\Identifier || $param->type->name !== 'callable'
            || $param->byRef || $param->variadic || $param->default !== null || $param->isPromoted()) {
            $this->fatalError($param, 'std::func requires a simple callable parameter');
        }
        return $this->readCallbackSignature($attribute);
    }

    protected function parseCallbackProperty(Node\Stmt\Property $property): ?array
    {
        $attribute = CompileTimeAttribute::find($property, GenericLowering::SIGNATURE_ATTRIBUTE);
        if ($attribute === null) {
            return null;
        }
        if (!$property->type instanceof Node\Name\FullyQualified
            || strcasecmp($property->type->toString(), 'Closure') !== 0 || $property->hooks) {
            $this->fatalError($property, 'std::func requires a Closure property without hooks');
        }
        foreach ($property->props as $item) {
            if ($item->default !== null) {
                $this->fatalError($item, 'Initialize std::func properties by assignment');
            }
        }
        return $this->readCallbackSignature($attribute);
    }

    private function readCallbackSignature(Node\Attribute $attribute): array
    {
        $this->assertGenericOrigin($attribute);
        if (!$attribute->args) {
            $this->fatalError($attribute, 'Invalid std::func signature');
        }
        $types = [];
        $classes = [];
        foreach ($attribute->args as $index => $arg) {
            if ($arg->name !== null || $arg->unpack) {
                $this->fatalError($arg, 'Invalid std::func signature');
            }
            if ($arg->value instanceof Expr\ClassConstFetch && $arg->value->class instanceof Node\Name
                && $arg->value->name instanceof Node\Identifier && $arg->value->name->name === 'class') {
                $class = $this->callbackClass($arg->value->class->toCodeString());
                if ($class === '') {
                    $this->fatalError($arg, 'Unsupported std::func type ' . $arg->value->class->toCodeString());
                }
                $classes[$index] = $class;
                $types[] = Type::OBJECT;
                continue;
            }
            if (!$arg->value instanceof Node\Scalar\String_) {
                $this->fatalError($arg, 'Invalid std::func signature');
            }
            $name = $arg->value->value;
            $byRef = $index !== 0 && str_ends_with($name, '&');
            $types[] = $this->callbackType($arg->value, $byRef ? substr($name, 0, -1) : $name, $index === 0, $byRef);
        }
        $result = array_shift($types);
        $signature = ['params' => $types, 'result' => $result, 'classes' => $classes];
        if ($this->isNativeCallback($signature) && ($this->interfaceDef || ($this->classDef && !$this->classDef->nativeObject))) {
            $this->fatalError($attribute, 'A std::func with Native classes cannot cross a Zend class boundary');
        }
        return $signature;
    }

    private function callbackClass(string $name): string
    {
        $key = strtolower($name);
        if (in_array($key, self::CALLBACK_TYPES, true) || isset($this->zendTypeMap[$key])
            || in_array($key, ['static', 'never', 'null', 'resource', 'stream', 'box', 'any', 'bigint', 'bigfloat', 'decimal', 'true', 'false', 'iterable', 'callable'], true)) {
            return '';
        }
        $class = match ($key) {
            'self' => $this->classDef ? $this->getFullClassName() : '',
            'parent' => $this->classDef?->extends ?? '',
            default => str_starts_with($key, 'namespace\\')
                ? $this->namespace . '\\' . substr($name, 10)
                : $this->getNamespacedClassName($name),
        };
        return strtolower(ltrim($class, '\\'));
    }

    protected function isNativeCallback(?array $signature): bool
    {
        foreach ($signature['classes'] ?? [] as $class) {
            if ($this->isNativeObjectClass($class)) {
                return true;
            }
        }
        return false;
    }

    protected function callbackClassLiteral(?array $signature, int $slot): string
    {
        return isset($signature['classes'][$slot])
            ? ', ' . $this->genCharPtr($signature['classes'][$slot], true) : '';
    }

    private function callbackType(Node $node, string $name, bool $result, bool $byRef = false): string
    {
        $name = strtolower($name);
        if ($name === 'void' && $result) {
            return Type::VOID;
        }
        if (!in_array($name, ['int', 'string', 'bool', 'float', 'array', 'object', 'mixed'], true)) {
            $this->fatalError($node, 'Unsupported std::func type ' . $name);
        }
        $type = $this->zendTypeMap[$name];
        if (!$byRef) {
            return $type;
        }
        $reference = $type === Type::VAR ? Type::REF : Type::getReferenceType($type);
        if ($reference === null) {
            $this->fatalError($node, 'std::func cannot take a reference to ' . $name);
        }
        return $reference;
    }

    private const CALLBACK_TYPES = [
        Type::INT => 'int', Type::FLOAT => 'float', Type::BOOL => 'bool', Type::STR => 'string',
        Type::ARRAY => 'array', Type::OBJECT => 'object', Type::VAR => 'mixed', Type::VOID => 'void',
    ];

    private static function callbackTypeMask(string $type): string
    {
        return match (Type::getReferencedType($type)) {
            Type::INT => 'MAY_BE_LONG',
            Type::FLOAT => 'MAY_BE_DOUBLE',
            Type::BOOL => 'MAY_BE_BOOL',
            Type::STR => 'MAY_BE_STRING',
            Type::ARRAY => 'MAY_BE_ARRAY',
            Type::OBJECT => 'MAY_BE_OBJECT',
            Type::VAR, Type::REF => 'MAY_BE_ANY',
            Type::VOID => 'MAY_BE_VOID',
        };
    }

    protected function prepareCallbackReturn(Node\FunctionLike $node, FunctionDef $function): void
    {
        $attribute = CompileTimeAttribute::find($node, GenericLowering::SIGNATURE_ATTRIBUTE);
        if ($attribute === null) {
            return;
        }
        if ($function->generator || $function->returnsByRef || $function->containerReturn
            || !$node->returnType instanceof Node\Identifier || $node->returnType->name !== 'callable') {
            $this->fatalError($node, 'Invalid std::func return declaration');
        }
        $function->callbackReturn = $this->readCallbackSignature($attribute);
        if (!$function->stub && $node->getStmts() !== null && ReturnFlow::canFallThrough($node->getStmts())) {
            $this->fatalError($node, 'All normal paths must return a matching callback');
        }
    }

    private function closureSignature(Expr\ArrowFunction|Expr\Closure $closure, ?array $target = null): ?array
    {
        if ($closure->byRef || $this->closureContainsYield($closure)) {
            return null;
        }
        $params = [];
        $classes = [];
        foreach ($closure->params as $i => $param) {
            if ($param->variadic || $param->default !== null) {
                return null;
            }
            if ($param->type === null && isset($target['params'][$i])) {
                $type = Type::getReferencedType($target['params'][$i]);
                $param->type = isset($target['classes'][$i + 1])
                    ? new Node\Name\FullyQualified($target['classes'][$i + 1])
                    : new Node\Identifier(self::CALLBACK_TYPES[$type === Type::REF ? Type::VAR : $type]);
            }
            if ($param->type instanceof Node\Name && !$param->byRef
                && ($class = $this->callbackClass($param->type->toCodeString())) !== '') {
                $classes[$i + 1] = $class;
                $params[] = Type::OBJECT;
                continue;
            }
            if (!$param->type instanceof Node\Identifier
                || !in_array(strtolower($param->type->name), self::CALLBACK_TYPES, true)) {
                return null;
            }
            $params[] = $this->callbackType($param, $param->type->name, false, $param->byRef);
        }
        if ($closure->returnType === null) {
            $inferred = $this->inferCallbackResult($closure, $params, $classes);
            if ($inferred === null) {
                return null;
            }
            [$result, $resultClass] = $inferred;
            // An untyped Zend closure cannot silently switch to a Native return ABI.
            if ($target === null && !$classes && $this->isNativeObjectClass($resultClass)) {
                return null;
            }
            // Use the existing entry and result checks even when the value escapes to Zend.
            $closure->returnType = $resultClass !== ''
                ? new Node\Name\FullyQualified($resultClass)
                : new Node\Identifier(self::CALLBACK_TYPES[$result]);
        }
        if ($closure->returnType instanceof Node\Name
            && ($class = $this->callbackClass($closure->returnType->toCodeString())) !== '') {
            $classes = [0 => $class] + $classes;
            $result = Type::OBJECT;
        } elseif ($closure->returnType instanceof Node\Identifier
            && in_array(strtolower($closure->returnType->name), self::CALLBACK_TYPES, true)) {
            $result = $this->callbackType($closure, $closure->returnType->name, true);
        } else {
            return null;
        }
        if ($closure instanceof Expr\Closure) {
            $returns = [];
            $this->collectCallbackReturns($closure->stmts, $returns);
            foreach ($returns as $value) {
                if ($result === Type::VOID && $value !== null) {
                    $this->fatalError($value, 'A void closure cannot return a value');
                }
                if ($result !== Type::VOID && $value === null) {
                    $this->fatalError($closure, 'A typed closure must return a value');
                }
            }
            if ($result !== Type::VOID && ReturnFlow::canFallThrough($closure->stmts)) {
                $this->fatalError($closure, 'All normal paths must return a value from a typed closure');
            }
        }
        return ['params' => $params, 'result' => $result, 'classes' => $classes];
    }

    /** @return array{string, string}|null Inferred storage type and optional class name. */
    private function inferCallbackResult(Expr\ArrowFunction|Expr\Closure $closure, array $params, array $classes): ?array
    {
        $scope = new FunctionContext();
        $scope->inClosure = true;
        $uses = $this->collectClosureUses($closure);
        foreach ($uses as $use) {
            $name = $this->parseVariable($use->var);
            $scope->localVars[$name] = $use->byRef ? Type::VAR : $this->getVarType($name);
            if (!$use->byRef && $this->isNativeObjectVar($name)) {
                $scope->bindNativeObjectClass($name, $this->getNativeObjectVarClass($name));
            }
            if (!$use->byRef && isset($this->context->callbackSignatures[$name])) {
                $scope->callbackSignatures[$name] = $this->context->callbackSignatures[$name];
            }
        }
        foreach ($closure->params as $i => $param) {
            $name = $this->parseVariable($param->var);
            $scope->localVars[$name] = Type::getReferencedType($params[$i]);
            if (isset($classes[$i + 1])) {
                $scope->declareObjectClass($name, $classes[$i + 1]);
                if ($this->isNativeObjectClass($classes[$i + 1])) {
                    $scope->bindNativeObjectClass($name, $classes[$i + 1]);
                }
            }
        }
        // Body inference must see the same `$this` binding as the real closure.
        // Without it, `fn() => $this->x = $v` is rejected as an undefined
        // variable while inferring the callback's return type, even though the
        // emitted closure binds `this_` from the enclosing method.
        if ($this->methodDef && !$this->classDef?->nativeObject && !$closure->static
            && !($this->methodDef->flags & Modifiers::STATIC)
            && (!$this->context->inClosure || isset($this->context->arguments['this_']))) {
            $scope->arguments['this_'] = Type::OBJECT;
            $scope->localVars['this_'] = Type::OBJECT;
        }
        return $this->withFunctionContext($scope, function () use ($closure): ?array {
            $returns = [];
            if ($closure instanceof Expr\ArrowFunction) {
                $returns[] = $closure->expr;
            } else {
                $this->inferStraightLineLocals($closure->stmts);
                $this->collectCallbackReturns($closure->stmts, $returns);
                if (ReturnFlow::canFallThrough($closure->stmts)) {
                    $returns[] = null;
                }
            }
            $result = null;
            $resultClass = '';
            foreach ($returns as $expr) {
                if ($expr instanceof Expr\Throw_ || $expr instanceof Expr\Exit_) {
                    continue;
                }
                $type = $expr === null ? Type::VOID : $this->inferCallbackValueType($expr);
                if ($type === Type::VAR || !isset(self::CALLBACK_TYPES[$type]) || ($result !== null && $result !== $type)) {
                    return null;
                }
                if ($type === Type::OBJECT) {
                    $class = strtolower(ltrim($this->detectDeclaredClassOfExpr($expr), '\\'));
                    if ($result !== null && $class !== $resultClass) {
                        return null;
                    }
                    $resultClass = $class;
                }
                $result = $type;
            }
            return $result === null ? null : [$result, $resultClass];
        });
    }

    private function inferCallbackValueType(Expr $expr): string
    {
        $type = Type::getReferencedType($this->detectTypeOfExpr($expr));
        // A nullable class uses object storage, but cannot satisfy an inferred
        // non-nullable object return contract when the closure escapes to Zend.
        if ($type === Type::OBJECT && ($this->resolveCalledFunctionDef($expr)?->returnNullable
            || $this->findReadablePropertyDefinition($expr)?->nullable)) {
            return Type::VAR;
        }
        return $type;
    }

    /** A straight-line prefix dominates the final return. Never leak facts across branches or aliases. */
    private function inferStraightLineLocals(array $statements): void
    {
        $last = array_pop($statements);
        if (!$last instanceof Node\Stmt\Return_) {
            return;
        }
        foreach ($statements as $stmt) {
            if (!$stmt instanceof Node\Stmt\Expression || !$stmt->expr instanceof Expr\Assign
                || !$this->isVarExpr($stmt->expr->var)) {
                return;
            }
        }
        foreach ($statements as $stmt) {
            $assign = $stmt->expr;
            $name = $this->parseVariable($assign->var);
            $this->context->localVars[$name] = $this->inferCallbackValueType($assign->expr);
        }
    }

    private function collectCallbackReturns(array $statements, array &$returns): void
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Node\Stmt\Return_) {
                $returns[] = $statement->expr;
                break;
            }
            if (!$statement instanceof Node\Stmt || $statement instanceof Node\FunctionLike
                || $statement instanceof Node\Stmt\ClassLike) {
                continue;
            }
            foreach ($statement->getSubNodeNames() as $key) {
                $child = $statement->$key;
                if ($child instanceof Node\Stmt || is_array($child)) {
                    $this->collectCallbackReturns(is_array($child) ? $child : [$child], $returns);
                }
            }
        }
    }

    protected function callbackValueSignature(Expr $value, ?array $target = null): ?array
    {
        if ($value instanceof Expr\ArrowFunction || $value instanceof Expr\Closure) {
            return $this->closureSignature($value, $target);
        }
        if ($value instanceof Expr\Variable && is_string($value->name)) {
            return $this->context->callbackSignatures[$this->parseVariable($value)] ?? null;
        }
        if ($value instanceof Expr\PropertyFetch || $value instanceof Expr\StaticPropertyFetch) {
            return $this->callbackPropertySignature($value);
        }
        if (($values = $this->selectionValues($value)) !== null) {
            $common = null;
            $unknown = false;
            foreach ($values as $branch) {
                $signature = $this->callbackValueSignature($branch, $target);
                if ($signature === null) {
                    $unknown = true;
                    continue;
                }
                if ($common !== null && $common !== $signature) {
                    $this->fatalError($branch, 'Conditional expression requires a matching callback signature');
                }
                $common = $signature;
            }
            return $unknown ? null : $common;
        }
        if ($value instanceof Expr\CallLike && !$value->isPartialFunctionApplication()) {
            $conversion = $value->getAttribute(GenericLowering::CLOSURE_CONVERSION);
            if ($conversion !== null) {
                return $this->callbackConversionSignature($value);
            }
            return $this->resolveCalledFunctionDef($value)?->callbackReturn;
        }
        return null;
    }

    /** Untyped closures can still agree on which arguments must be passed by reference. */
    private function recordCallbackReferences(string $name, Expr $value): void
    {
        $prior = $this->context->callbackReferenceLayouts[$name] ?? null;
        if (($prior === null && $this->hasVar($name)) || !$this->context->canRefineObjectBinding($name)) {
            return;
        }
        $common = $prior['params'] ?? null;
        foreach ($this->selectionValues($value) ?? [$value] as $branch) {
            if (!$branch instanceof Expr\Closure && !$branch instanceof Expr\ArrowFunction) {
                return;
            }
            $layout = [];
            foreach ($branch->params as $param) {
                if ($param->variadic || $param->default !== null) {
                    return;
                }
                $layout[] = $param->byRef ? Type::REF : Type::VAR;
            }
            if (!in_array(Type::REF, $layout, true) || ($common !== null && $common !== $layout)) {
                return;
            }
            $common = $layout;
        }
        if ($common !== null) {
            $this->context->callbackReferenceLayouts[$name] = ['params' => $common, 'writes' => ($prior['writes'] ?? 0) + 1];
        }
    }

    protected function dynamicCallbackReferences(Expr\FuncCall $call, string $name): ?array
    {
        $layout = $this->context->callbackReferenceLayouts[$name] ?? null;
        // All writes in the function must be accounted for, including aliases and loop targets.
        if ($layout === null || $layout['writes'] !== $this->context->getObjectBindingWriteCount($name)
            || count($call->args) !== count($layout['params'])) {
            return null;
        }
        foreach ($call->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->name || $arg->unpack || $this->isReferenceWrapperCall($arg->value)) {
                return null;
            }
        }
        return ['params' => $layout['params'], 'result' => Type::VAR];
    }

    protected function bindCallbackAssignment(Expr $left, Expr $value): void
    {
        if (!$left instanceof Expr\Variable || !is_string($left->name)) {
            return;
        }
        $name = $this->parseVariable($left);
        $this->recordCallbackReferences($name, $value);
        $expected = $this->context->callbackSignatures[$name] ?? null;
        if (!$expected && $this->hasVar($name) && !isset($this->context->unboundBranchLocals[$name])) {
            return;
        }
        unset($this->context->unboundBranchLocals[$name]);
        $signature = $this->callbackValueSignature($value, $expected);
        if ($expected && $signature !== $expected) {
            $this->fatalError($value, 'Assignment requires a matching callback signature');
        }
        if ($signature) {
            $this->context->callbackSignatures[$name] = $signature;
        }
    }

    protected function checkCallbackArgument(Node\Arg $arg, array $signature): void
    {
        if ($arg->unpack || $this->callbackValueSignature($arg->value, $signature) !== $signature) {
            $this->fatalError($arg, 'std::func requires a statically known matching callback signature');
        }
    }

    private function callbackConversionSignature(Expr $call): array
    {
        $expected = $this->readCallbackSignature($call->getAttribute(GenericLowering::CLOSURE_CONVERSION));
        if ($this->isNativeCallback($expected)) {
            $this->fatalError($call, 'toStdFunc cannot recover a signature containing Native classes from Zend');
        }
        return $expected;
    }

    protected function parseClosureConversion(Expr\MethodCall $call): string
    {
        $expected = $this->callbackConversionSignature($call);
        $known = $this->callbackValueSignature($call->var);
        if ($known !== null && $known !== $expected) {
            $this->fatalError($call, 'toStdFunc requires a matching callback signature');
        }
        $class = $this->detectClassOfExpr($call->var);
        if ($call->var instanceof Expr\Variable && is_string($call->var->name)) {
            $class = $this->getDeclaredObjectType($this->parseVariable($call->var)) ?: $class;
        }
        if (!in_array($this->detectTypeOfExpr($call->var), [Type::VAR, Type::REF, Type::OBJECT], true)
            || ($class !== '' && strcasecmp(ltrim($class, '\\'), 'Closure') !== 0)
            || ($call->var instanceof Expr\CallLike && $call->var->isFirstClassCallable())) {
            $this->fatalError($call, 'toStdFunc requires an anonymous Closure');
        }
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::OBJECT);
        return $this->checkedCallbackValue($expected, $this->parseExprAsValue($call->var));
    }

    protected function callbackSignatureInitializer(array $expected): string
    {
        $types = [];
        foreach ($expected['params'] as $index => $type) {
            $types[] = '{' . self::callbackTypeMask($type) . ', ' . $this->escapeBool(Type::isAnyRefType($type))
                . $this->callbackClassLiteral($expected, $index + 1) . '}';
        }
        return '{' . self::callbackTypeMask($expected['result']) . ', {' . implode(', ', $types) . '}'
            . $this->callbackClassLiteral($expected, 0) . '}';
    }

    private function emitCallbackSignature(array $expected): string
    {
        $signature = $this->genTmpVarName();
        $this->addBeforeStmtLine('static const php::ClosureSignature ' . $signature
            . $this->callbackSignatureInitializer($expected) . ';');
        return $signature;
    }

    private function checkedCallbackValue(array $expected, string $value): string
    {
        return $this->emitCallbackSignature($expected) . '.check(' . $value . ')';
    }

    private function checkedCallbackProperty(array $expected, string $value): string
    {
        return 'typephp_check_callback_property(' . $value . ', ' . $this->emitCallbackSignature($expected) . ')';
    }

    protected function callbackPropertySignature(NodeAbstract $expr): ?array
    {
        if ((!$expr instanceof Expr\PropertyFetch && !$expr instanceof Expr\StaticPropertyFetch)
            || !$expr->name instanceof Node\Identifier || $this->containsNullsafeChain($expr)) {
            return null;
        }
        if ($expr instanceof Expr\StaticPropertyFetch && $expr->class instanceof Node\Name
            && strtolower($expr->class->toString()) === 'static'
            && $this->classDef && !$this->classDef->trait) {
            $class = $this->getFullClassName();
            return $this->createPropertyAccessResolver()->findReadableProperty(
                $class, $expr->name->toString(), $class, true,
            )?->callbackSignature;
        }
        $def = $this->getNativePropertyDef($expr) ?? $this->findReadablePropertyDefinition($expr, true);
        return $def?->callbackSignature;
    }

    /** Supply contextual parameter types before the closure handler is generated. */
    private function checkCallbackPropertyAssignment(Expr $value, array $expected): void
    {
        foreach ($this->selectionValues($value) ?? [$value] as $branch) {
            if ($this->isNull($branch)) {
                continue;
            }
            $actual = $this->callbackValueSignature($branch, $expected);
            if ($actual !== null) {
                if ($actual !== $expected) {
                    $this->fatalError($branch, 'std::func property requires a matching callback signature');
                }
                continue;
            }
            $type = Type::getReferencedType($this->detectTypeOfExpr($branch));
            $class = $this->detectDeclaredClassOfExpr($branch);
            if (!in_array($type, [Type::VAR, Type::REF, Type::OBJECT], true)
                || ($class !== '' && strcasecmp(ltrim($class, '\\'), 'Closure') !== 0)
                || ($branch instanceof Expr\CallLike && $branch->isFirstClassCallable())) {
                $this->fatalError($branch, 'std::func property requires an anonymous Closure');
            }
        }
    }

    protected function parseSignedCallbackCall(Expr\FuncCall $call, string $name, array $signature): string
    {
        if (count($call->args) !== count($signature['params'])) {
            $this->fatalError($call, 'std::func argument count does not match its signature');
        }
        $hasReferences = false;
        foreach ($call->args as $index => $arg) {
            if (!$arg instanceof Node\Arg || $arg->name !== null || $arg->unpack || $arg->byRef
                || $this->isReferenceWrapperCall($arg->value)) {
                $this->fatalError($call, 'std::func requires positional arguments without explicit reference wrappers');
            }
            $parameter = $signature['params'][$index];
            $expected = $parameter === Type::REF ? Type::VAR : Type::getReferencedType($parameter);
            $actual = Type::getReferencedType($this->detectTypeOfExpr($arg->value));
            if (Type::isAnyRefType($parameter)) {
                $hasReferences = true;
                $this->checkCallbackReference($arg, $actual);
                // A Zend slot (e.g. an array element) is checked by the callback on entry.
                if ($actual === Type::VAR || $actual === Type::REF) {
                    continue;
                }
            }
            // A dynamic argument is checked at the closure entry. Statically
            // known types must match before the call is emitted.
            $class = $signature['classes'][$index + 1] ?? '';
            $given = $this->detectDeclaredClassOfExpr($arg->value);
            if ($this->isNativeObjectClass($given)) {
                $actual = Type::OBJECT;
            }
            if ($expected === Type::FLOAT && $actual === Type::INT && !Type::isAnyRefType($parameter)) {
                continue;
            }
            if (($expected !== Type::VAR && $this->isNull($arg->value))
                || ($expected !== Type::VAR && $actual !== $expected && !in_array($actual, [Type::VAR, Type::REF], true))
                || $this->isNativeObjectClass($given) !== $this->isNativeObjectClass($class)
                || ($class !== '' && ($this->isNativeObjectClass($class)
                    || ($given !== '' && $this->hasClass($given) && $this->hasClass($class)))
                    && !$this->isObjectClassStaticallyAssignableTo($given, $class))) {
                $this->fatalError($arg, 'std::func argument type does not match its signature');
            }
        }
        $native = $this->isNativeCallback($signature);
        if ($native) {
            $target = $this->parseNativeCallbackValue($call->name, $signature);
            $name = $this->addTmpVar($this->nativeCallbackType($signature));
            $this->addBeforeStmtLine($name . ' = ' . $target . ';');
            $this->addAfterStmtLine($name . ' = nullptr;');
        } elseif ($this->context->isNativeLocalClosure($name)) {
            return $this->parseNativeLocalClosureCall($call, $name);
        } elseif ($call->name instanceof Expr\Variable && $this->callArgumentsMayRebindTarget($call->args, $call->name)) {
            $name = $this->snapshotCallOperand($name);
        }
        // Check the captured target, not a property that an argument may
        // subsequently reset. Never invoke an empty std::function in C++.
        $empty = $native ? "!$name" : "$name.isNull()";
        $message = 'Cannot call empty std::func';
        if (($call->name instanceof Expr\PropertyFetch || $call->name instanceof Expr\StaticPropertyFetch)
            && $call->name->name instanceof Node\Identifier) {
            $message .= ' property $' . $call->name->name->toString();
        }
        $this->addBeforeStmtLine('if (UNEXPECTED(' . $empty . ')) php::throwError(' . $this->genCharPtr($message, true) . ');');
        $result = $signature['result'];
        $call->setAttribute(self::ATTR_LOWERED_TYPE, $result);
        if (!$hasReferences || $result === Type::VOID) {
            return $this->emitCallbackCall($call, $name, $signature);
        }

        // In $x = $fn($x), finish reference write-back before assigning the result.
        [$code, $before, $after] = $this->captureStmtLines(fn() => $this->emitCallbackCall($call, $name, $signature));
        $this->appendCapturedStmtLinesToContext($before);
        if (!$after) {
            return $code;
        }
        $class = $signature['classes'][0] ?? '';
        $temporary = $this->isNativeObjectClass($class) ? $this->addObjectTmpVar($class) : $this->addTmpVar($result);
        $this->materializeStatementTemporary($temporary, $code, $after);
        return $temporary;
    }

    private function emitCallbackCall(Expr\FuncCall $call, string $name, array $signature): string
    {
        if ($this->isNativeCallback($signature)) {
            return $this->context->withTypedRefBridgeScope(fn() => $this->emitNativeCallbackCall($call, $name, $signature));
        }
        $args = $call->args ? ', ' . $this->parseCallArgs($call->args, callbackParams: $signature['params']) : '';
        $code = 'typephp_call_cached(' . $name . ', ' . $this->getFunctionCallCache() . $args . ')';
        return $signature['result'] === Type::VOID ? '(void) ' . $code
            : $this->convertRuntimeCallResult($signature['result'], $code);
    }

    private function checkCallbackReference(Node\Arg $arg, string $type): void
    {
        $value = $arg->value;
        $this->assertImmutableMutationTarget($value);
        $this->assertReadonlyPropertyReferenceForbidden($value, $arg, false);
        $this->assertTypedArrayArgument($arg, null, true, false);
        $this->assertNativeObjectReferenceForbidden($value, $arg);
        if ($value instanceof Expr\ArrayDimFetch && $value->dim !== null && $value->var instanceof Expr\Variable) {
            $base = Type::getReferencedType($this->detectTypeOfExpr($value->var));
            if ($this->isStdContainerExpr($value) || !in_array($base, [Type::ARRAY, Type::VAR, Type::REF], true)) {
                $this->fatalError($arg, 'std::func element references require a PHP array');
            }
        } elseif (!$value instanceof Expr\PropertyFetch && !($value instanceof Expr\Variable && is_string($value->name))) {
            $this->fatalError($arg, 'std::func reference arguments must be writable variables, array elements or properties');
        }
        if ($type !== Type::VAR && $type !== Type::REF && Type::getReferenceType($type) === null) {
            $this->fatalError($arg, 'std::func cannot take a reference to ' . $type);
        }
    }
}
