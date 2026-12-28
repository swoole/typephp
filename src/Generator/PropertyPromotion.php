<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Generator;

use PhpParser\Node;
use TypePhp\Entity\ArgInfo;
use TypePhp\Entity\ClassDef;
use TypePhp\Type;

trait PropertyPromotion
{
    /** Only simple initializers can run without a Zend constructor frame. */
    private function simpleInitializers(ClassDef $class, Node\Stmt\ClassMethod $ctor): bool
    {
        $parameters = [];
        foreach ($ctor->params as $param) {
            if (!$param->var instanceof Node\Expr\Variable || !is_string($param->var->name)) {
                return false;
            }
            $parameters[$param->var->name] = true;
        }
        foreach ($ctor->stmts as $stmt) {
            if (!$stmt instanceof Node\Stmt\Expression || !$stmt->expr instanceof Node\Expr\Assign
                || !($left = $stmt->expr->var) instanceof Node\Expr\PropertyFetch
                || !$left->var instanceof Node\Expr\Variable || $left->var->name !== 'this'
                || !$left->name instanceof Node\Identifier || !$class->hasProperty($left->name->toString())) {
                return false;
            }
            $property = $class->getProperty($left->name->toString());
            if (!$property->isPublic() || $property->isStatic() || $property->isReadonly()
                || $property->isPrivateSet() || $property->isProtectedSet() || $property->virtual
                || $property->getter !== null || $property->setter !== null) {
                return false;
            }
            $value = $stmt->expr->expr;
            if ($value instanceof Node\Expr\New_ && $value->class instanceof Node\Name && !$value->args) {
                continue;
            }
            if (!$this->simpleInitializerValue($value, $parameters)) {
                return false;
            }
        }
        return true;
    }

    private function simpleInitializerValue(Node\Expr $value, array $parameters): bool
    {
        if ($value instanceof Node\Expr\BinaryOp\Plus || $value instanceof Node\Expr\BinaryOp\Minus
            || $value instanceof Node\Expr\BinaryOp\Mul) {
            return $this->simpleInitializerValue($value->left, $parameters)
                && $this->simpleInitializerValue($value->right, $parameters);
        }
        return $value instanceof Node\Scalar\Int_ || ($value instanceof Node\Expr\Variable
            && is_string($value->name) && isset($parameters[$value->name]));
    }

    /** Keep the original supplied arguments intact for Zend's fallback. */
    private function directConstructor(string $class, array $args, array &$defaults): ?string
    {
        if ($class === '' || !$this->hasClass($class) || $this->debug || $this->isWasiTarget()
            || $this->varIntTypes || $this->bigintTypes || $this->decimalTypes) {
            return null;
        }
        $def = $this->getClass($class);
        if ($def->extends !== '' || $def->trait || $def->usedTraits || $def->nativeObject
            || !$def->hasMethod('__construct')) {
            return null;
        }
        $ctor = $def->getMethod('__construct');
        $function = $ctor->functionDef;
        if (!$function || !$this->canGuardMethodSignature($function, count($function->argInfoList))
            || count($args) > count($function->argInfoList)
            || $ctor->node?->stmts === null || !$ctor->node->isPublic() || $ctor->node->attrGroups) {
            return null;
        }
        $initializers = $ctor->node->stmts !== [];
        if ($initializers && !$this->simpleInitializers($def, $ctor->node)) {
            return null;
        }
        foreach ($function->argInfoList as $i => $param) {
            if (!$this->isStrictScalarType($param->type)) {
                return null;
            }
            if (isset($args[$i])) {
                $arg = $args[$i];
                if (!$arg instanceof Node\Arg || $arg->name !== null || $arg->unpack || $arg->byRef) {
                    return null;
                }
            } else {
                $default = $ctor->node->params[$i]->default ?? null;
                if ($param->type !== Type::INT || !$default instanceof Node\Scalar\Int_) {
                    return null;
                }
                $defaults[] = $this->parseIdentifier($default);
            }
            if (!$param->property) {
                if (!$initializers) {
                    return null;
                }
                continue;
            }
            $name = $param->phpName ?: $this->unescapeVarName($param->name);
            if (!$def->hasProperty($name)) {
                return null;
            }
            $property = $def->getProperty($name);
            // Readonly promotion still runs the generated constructor and
            // Zend's scoped write handler, including one-time initialization.
            if (!$property->isPublic() || $property->isPrivateSet()
                || ($property->isProtectedSet() && !$property->isReadonly()) || $property->getter !== null || $property->setter !== null
                || $property->virtual || $property->type !== $param->type) {
                return null;
            }
        }
        $native = $this->getNativeName('__construct', $def->namespace, $def->name);
        if (!$this->hasFunction($native)) {
            return null;
        }
        $this->recordSymbolUse($this->file, $this->getClassDependencySymbol($class));
        $this->recordSymbolUse($this->file, $this->getNativeFunctionDependencySymbol($native));
        return self::PREFIX . $native;
    }

    protected function genPropertyPromotion(ArgInfo $argInfo): string
    {
        $propertyName = $argInfo->phpName ?: $this->unescapeVarName($argInfo->name);
        if ($this->classDef?->nativeObject) {
            $value = $this->getNativeObjectArgumentType($argInfo) !== null
                ? $argInfo->name
                : $this->convertExprFromType($argInfo->type, $argInfo->name);
            $property = $this->classDef->getProperty($propertyName);
            return 'this_.' . $this->getNativeObjectPropertyCppName($property, $this->classDef)
                . ' = ' . $value . ';' . PHP_EOL;
        }
        $scope = $this->class !== ''
            ? $this->getLocalClassEntryPtr($this->getFullClassName())
            : 'nullptr';
        // Each promoted property has a fixed name and its own Zend cache slot.
        // Trait scope is selected by the consuming class at runtime.
        if ($this->classDef !== null && !$this->classDef->trait && !$this->isWasiTarget()) {
            return 'typephp_write_property_cached(this_, ' . $this->getLiteralString($propertyName)
                . ', ' . $argInfo->name . ', ' . $scope . ', ' . $this->getPropertyAccessCache() . ');' . PHP_EOL;
        }
        return 'typephp_write_property_scoped(this_, ' . $this->genCharPtr($propertyName)
            . ', ' . $argInfo->name . ', ' . $scope . ');' . PHP_EOL;
    }
}
