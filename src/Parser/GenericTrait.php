<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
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
            $size = $call->args[0]->value;
            if ($kind !== 'vector' || !$this->isScalarInt($size) || $size->value < 0) {
                $this->fatalError($call, 'Expected an array initializer or a non-negative vector length');
            }
            $info['size'] = $size->value;
        }
        if ($initializer !== null) {
            if ($kind === 'array') {
                $entries = [];
                $this->checkStdArrayShape($info, $initializer, [], $entries);
            } else {
                $this->inferStdFlatInitializer($initializer, 'std::' . $kind, $kind === 'vector' ? 'positional' : 'map', $info);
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
        $name = $attribute->args[0]->value ?? null;
        if (!$name instanceof Node\Scalar\String_ || $function->generator || $function->returnsByRef) {
            $this->fatalError($node, 'Expected a container return by value on a non-generator');
        }
        $args = array_slice($attribute->args, 1);
        $kind = strtolower($name->value);
        if ($kind === 'stdlist' || $kind === 'stddict') {
            $info = $this->parseTypedArrayDefinition(substr($kind, 3), $args, $attribute);
            $storage = Type::ARRAY;
        } else {
            $contract = new Node\Attribute(new Node\Name($name->value), $args, $attribute->getAttributes());
            $info = $this->parseStdContract($contract);
            $storage = Type::VAR;
            if ($this->isNativeObjectClass($info['class'] ?? '')) {
                $this->fatalError($node, 'Containers holding Native objects cannot escape their GC root through a return');
            }
        }
        if ($function->returnType !== $storage) {
            $this->fatalError($node, 'Incompatible storage for a container return');
        }
        $function->containerReturn = $info;
        if (!$function->stub && $node->getStmts() !== null && !$this->endsWithContainerReturn($node->getStmts())) {
            $this->fatalError($node, 'All normal paths must return a matching container');
        }
    }

    /** Conservative proof. Loops and incomplete branches require an explicit final return. */
    private function endsWithContainerReturn(array $statements): bool
    {
        do {
            $last = array_pop($statements);
        } while ($last instanceof Node\Stmt\Nop);
        if ($last === null) {
            return false;
        }
        if ($last instanceof Node\Stmt\If_ && $last->else !== null) {
            foreach ([$last, ...$last->elseifs, $last->else] as $branch) {
                if (!$this->endsWithContainerReturn($branch->stmts)) {
                    return false;
                }
            }
            return true;
        }
        if ($last instanceof Node\Stmt\TryCatch) {
            if ($last->finally && $this->endsWithContainerReturn($last->finally->stmts)) {
                return true;
            }
            foreach ([$last, ...$last->catches] as $branch) {
                if (!$this->endsWithContainerReturn($branch->stmts)) {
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
                $attribute = $value->getAttribute(GenericLowering::FACTORY);
                $actual = $attribute ? $this->parseStdContract($attribute) : $this->calledContainerReturn($value);
            }
            if (!isset($actual['decl']) || !$this->isSameStdContainerInfo($expected, $actual)) {
                $this->fatalError($value, 'Return requires a matching ' . $expected['decl']);
            }
            if ($value instanceof Expr\Variable) {
                // Return the owning Var, never its borrowed C++ container reference.
                return 'return ' . ($actual['boxExpr'] ?? $this->parseVariable($value)) . ';';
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
        $result = $this->parseExprAsValue($call);
        $info['returned'] = true;
        $info = $this->registerStdStorage($var, $info);
        return "$var = $result;" . PHP_EOL . $this->getIndent()
            . "auto &{$var}_ref = php::toStdContainer<{$info['decl']}>($var, {$info['typeId']})";
    }
}
