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

trait PropertyPromotion
{
    /**
     * Only a named, exact class with a promotion-only constructor can omit
     * the Zend call frame. Keep the ordinary argument lowering for fallback.
     */
    private function promotedConstructor(string $class, array $args): ?string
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
        if (!$function || !$this->canGuardMethodSignature($function, count($args))
            || $ctor->node?->stmts !== [] || !$ctor->node->isPublic() || $ctor->node->attrGroups) {
            return null;
        }
        foreach ($function->argInfoList as $i => $param) {
            $arg = $args[$i];
            if (!$arg instanceof Node\Arg || $arg->name !== null || $arg->unpack || $arg->byRef
                || !$param->property || !$this->isStrictScalarType($param->type)) {
                return null;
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
