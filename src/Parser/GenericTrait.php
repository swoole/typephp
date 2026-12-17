<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use TypePhp\Entity\FunctionDef;
use TypePhp\Syntax\GenericLowering;
use TypePhp\Transform\CompileTimeAttribute;
use TypePhp\Type;

trait GenericTrait
{
    protected function genStdBoxLocal(string $var, array $info): string
    {
        $box = 'php::StdContainerBox<' . $info['decl'] . '>';
        $args = $info['typeId'] . (isset($info['size']) ? ', ' . $info['size'] : '');
        $code = "php::Var $var = php::Var(new $box($args));" . PHP_EOL
            . $this->getIndent() . "auto &{$var}_ref = $var.toBox<$box>()->container;";
        if (($info['kind'] === 'array' || isset($info['size']))
            && ($default = $this->getStdContainerDefaultValueExpr($info['type'])) !== null) {
            $code .= PHP_EOL . $this->getIndent() . "php::initializeStdContainer({$var}_ref, $default);";
        }
        return $code;
    }

    protected function parseGenericFactory(Expr\StaticCall $call, ?string $var = null): string
    {
        $kind = strtolower($call->name->toString());
        $initializer = $this->getStdValueInitializer($call);
        if ($kind === 'list' || $kind === 'dict') {
            $this->parseTypedArrayFactoryDefinition($kind, $call);
            return $initializer === null ? 'php::Array{}' : $this->parseArray($initializer);
        }

        $info = $this->parseStdContract($call->getAttribute(GenericLowering::FACTORY));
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

        if ($var === null) {
            if ($this->isNativeObjectClass($info['class'] ?? '')) {
                $this->fatalError($call, 'Containers holding Native objects require a named local or request slot');
            }
            $var = $this->genTmpVarName();
            $info = $this->addStdTypeId($info);
            $info['inline'] = true;
        } else {
            $this->registerStdStorage($var, $info);
            if ($initializer === null) {
                return '// ' . $info['decl'];
            }
        }
        return match ($kind) {
            'array' => $this->genStdArrayValueInitializer($var, $info, $entries ?? []),
            'vector' => $this->genStdVectorValueInitializer($var, $info, $initializer->items ?? []),
            default => $this->genStdMapValueInitializer($var, $info, $initializer->items ?? []),
        };
    }

    private function constructStdContainer(Expr\StaticCall $call, array $info, Expr $source, ?string $var): string
    {
        if ($this->isNativeObjectClass($info['class'] ?? '')) {
            $this->fatalError($call, 'Native containers cannot be constructed from an existing value');
        }
        $result = $this->stdContainerConstructionExpr($this->addStdTypeId($info), $source);
        return $var === null ? $result : $this->bindBoxedContainer($var, $info, $result);
    }

    private function containerCallContract(Expr\CallLike $call): ?array
    {
        $contract = $call->getAttribute(GenericLowering::FACTORY);
        return $contract !== null ? $this->parseStdContract($contract) : $this->calledContainerReturn($call);
    }

    private function stdContainerConstructionExpr(array $info, Expr $source): string
    {
        $decl = $info['decl'];
        $id = $info['typeId'];
        $operand = $this->stdContainerOperand($source);
        $known = match (true) {
            $operand !== null => $this->getStdContainerVarInfo($operand),
            $source instanceof Expr\CallLike => $this->containerCallContract($source),
            default => $this->getStdContainerExprInfo($source),
        };
        if (isset($known['decl'])) {
            if (!$this->isSameStdContainerInfo($info, $known)) {
                $this->fatalError($source, 'Cannot copy std container with different type');
            }
            // A call returns an owning Box. Locals and fixed array rows already
            // have a C++ reference and can use the copy constructor directly.
            if ($source instanceof Expr\CallLike) {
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
            $this->fatalError($node, 'Containers holding Native objects cannot escape their GC root through a return');
        }
        if ($function->returnType !== $storage) {
            $this->fatalError($node, 'Incompatible storage for a container return');
        }
        $function->containerReturn = $info;
        if (!$function->stub && $node->getStmts() !== null && !$this->endsWithReturn($node->getStmts())) {
            $this->fatalError($node, 'All normal paths must return a matching container');
        }
    }

    /** Prove that control cannot reach the end of the statement list. */
    private function endsWithReturn(array $statements): bool
    {
        do {
            $last = array_pop($statements);
        } while ($last instanceof Node\Stmt\Nop);
        if ($last === null) {
            return false;
        }
        if ($last instanceof Node\Stmt\While_ || $last instanceof Node\Stmt\Do_ || $last instanceof Node\Stmt\For_) {
            $condition = $last instanceof Node\Stmt\For_ ? ($last->cond[array_key_last($last->cond)] ?? null) : $last->cond;
            $unconditional = $condition === null
                || ($condition instanceof Expr\ConstFetch && strtolower($condition->name->toString()) === 'true')
                || ($condition instanceof Node\Scalar\Int_ && $condition->value !== 0);
            return $unconditional && !(new NodeFinder())->findFirstInstanceOf($last->stmts, Node\Stmt\Break_::class);
        }
        if ($last instanceof Node\Stmt\Switch_) {
            // Cases can fall through to the final arm. A break or continue
            // could bypass it, even if the case itself ends in a return.
            $default = false;
            foreach ($last->cases as $case) {
                $default = $default || $case->cond === null;
            }
            return $default && $this->endsWithReturn($last->cases[array_key_last($last->cases)]->stmts)
                && !(new NodeFinder())->findFirst($last->cases, static fn(Node $node): bool =>
                    $node instanceof Node\Stmt\Break_ || $node instanceof Node\Stmt\Continue_);
        }
        if ($last instanceof Node\Stmt\If_ && $last->else !== null) {
            foreach ([$last, ...$last->elseifs, $last->else] as $branch) {
                if (!$this->endsWithReturn($branch->stmts)) {
                    return false;
                }
            }
            return true;
        }
        if ($last instanceof Node\Stmt\TryCatch) {
            if ($last->finally && $this->endsWithReturn($last->finally->stmts)) {
                return true;
            }
            foreach ([$last, ...$last->catches] as $branch) {
                if (!$this->endsWithReturn($branch->stmts)) {
                    return false;
                }
            }
            return true;
        }
        return $last instanceof Node\Stmt\Return_ || ($last instanceof Node\Stmt\Expression
            && ($last->expr instanceof Expr\Throw_ || $last->expr instanceof Expr\Exit_));
    }

    protected function calledContainerReturn(Expr\CallLike $expr): ?array
    {
        if ($expr->isPartialFunctionApplication() || $expr->hasAttribute(GenericLowering::FACTORY)) {
            return null;
        }
        return $this->resolveCalledFunctionDef($expr)?->containerReturn;
    }

    protected function parseContainerReturn(Node\Stmt\Return_ $statement, array $expected): string
    {
        $value = $statement->expr;
        if ($value === null) {
            $this->fatalError($statement, 'A container return requires a value');
        }
        if (!isset($expected['decl'])) {
            if ($this->getTypedArrayDefinition($value) !== $expected) {
                $this->fatalError($value, 'Return requires an identical list/dict contract');
            }
        } else {
            $actual = null;
            if ($value instanceof Expr\Variable) {
                $actual = $this->getStdContainerExprInfo($value);
            } elseif ($value instanceof Expr\CallLike) {
                $actual = $this->containerCallContract($value);
            }
            if (!isset($actual['decl']) || !$this->isSameStdContainerInfo($expected, $actual)) {
                $this->fatalError($value, 'Return requires a matching ' . $expected['decl']);
            }
            if ($value instanceof Expr\Variable) {
                // Return the owning Var, never its borrowed C++ container reference.
                return 'return ' . $this->parseVariable($value) . ';';
            }
        }
        return 'return ' . $this->parseExprAsValue($value) . ';';
    }

    protected function bindReturnedContainer(string $var, Expr\CallLike $call, array $info, bool $statement): string
    {
        if (!$statement || $this->hasVar($var) || $this->context->scopeLevel > 1
            || $this->hasStaticVar($var) || $this->hasScopeGlobalVar($var)
            || isset($this->context->varTypeDegradations[$var])) {
            $this->fatalError($call, 'A returned Std container requires a new top-level local');
        }
        return $this->bindBoxedContainer($var, $info, $this->parseExprAsValue($call));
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
