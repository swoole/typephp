<?php
/**
 * This file is part of TypePHP.
 *
 * Resolves static and dynamic class constant fetches.
 */

namespace TypePhp\Parser;

use TypePhp\Type;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeAbstract;
use TypePhp\Entity\ClassDef;
use TypePhp\Entity\EnumCaseRef;
use TypePhp\Generator\Symbol;
use TypePhp\Resolver\Reflection;

trait ClassConstantFetchTrait
{
    /**
     * Return true when a class constant fetch can be evaluated at the hoisted
     * local declaration without changing PHP execution order. Only a literal
     * ::class name, constants owned by a statically known TypePHP class and
     * public scalar constants from an internal class/interface are eligible.
     * ZendVM lookup, late static binding and dynamic operands stay at their
     * original source position.
     */
    protected function isHoistSafeClassConstFetch(Expr\ClassConstFetch $expr): bool
    {
        if (!$this->isNameExpr($expr->class) || !$this->isIdExpr($expr->name)) {
            return false;
        }
        if ($this->resolvePythonModule($expr->class) !== null) {
            return false;
        }

        $class = $this->parseIdentifier($expr->class);
        if ($class === 'static') {
            return false;
        }
        if ($class === 'self' || $class === 'this_') {
            if (!$this->classDef) {
                return false;
            }
            $class = '\\' . $this->getFullClassName();
        } elseif ($class === 'parent') {
            if (!$this->classDef || !$this->classDef->extends) {
                return false;
            }
            $class = '\\' . $this->classDef->extends;
        }

        $class = $this->getNamespacedClassName($class);
        $const = $this->parseIdentifier($expr->name);
        if (strcasecmp($const, 'class') === 0) {
            return true;
        }
        if ($this->hasClass($class) || $this->hasInterface($class)) {
            if ($this->hasClass($class) && $this->getClass($class)->enum) {
                return false;
            }
            $nativeConst = $this->findNativeClassConst($expr, $class, $const);
            return $nativeConst !== false
                && !$this->classConstantValueRequiresRuntimeCall($nativeConst);
        }

        return $this->getInternalScalarClassConstant($class, $const) !== null;
    }

    private function classConstantValueRequiresRuntimeCall(string $value): bool
    {
        // get_str() is a pure accessor for the module's immutable literal pool,
        // so moving it into a hoisted local initializer preserves semantics.
        $value = preg_replace('/\bget_str\(\d+\)/', '', $value);
        return preg_match('/\b[A-Za-z_][A-Za-z0-9_:]*\s*\(/', $value ?? '') === 1;
    }

    /** @return array{mixed}|null */
    private function getInternalScalarClassConstant(string $class, string $const): ?array
    {
        if (!$this->isInternalClass($class) && !$this->isInternalInterface($class)) {
            return null;
        }

        $reflection = Reflection::getClass($class);
        $constant = $reflection?->getReflectionConstant($const);
        if ($constant === false || $constant === null || !$constant->isPublic()) {
            return null;
        }

        $value = $constant->getValue();
        return is_scalar($value) ? [$value] : null;
    }

    protected function parseClassConstFetch(Expr\ClassConstFetch $expr): string
    {
        if ($this->isBinFormatName($expr->class)) {
            $this->fatalError($expr, 'Std\\Bin constants require a direct typed buffer call');
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        if (!$this->isNameExpr($expr->class)) {
            $this->assertNotNativeObjectDynamicClassTarget($expr->class, $expr);
        }
        $this->rejectPythonModuleClassConstantFetch($expr);

        if (!$this->isIdExpr($expr->name)) {
            if ($this->nativeEnumTarget($expr->class) !== '') {
                $this->fatalError($expr, 'Dynamic Native enum case names are not supported');
            }
            return $this->parseDynamicClassConstNameFetch($expr);
        }

        if (!$this->isNameExpr($expr->class)) {
            return $this->parseDynamicClassConstFetch($expr);
        }

        $class = $this->parseIdentifier($expr->class);
        $self = false;
        if ($class === 'self' or $class === 'this_') {
            $self = true;
            // Trait methods are compiled only after their AST is composed into
            // the consuming class. During trait preprocessing, however, class
            // constant initializers still belong to the trait itself. Resolve
            // `self` lexically in both cases; rewriting it to `static` would
            // incorrectly require a method scope for expressions such as
            // `const B = [...self::A]`.
            $class = '\\' . $this->getFullClassName();
        } elseif ($class === 'parent') {
            if (!$this->classDef || !$this->classDef->extends) {
                $this->fatalError($expr, 'Cannot use "parent" outside a class or class does not extend any class');
            }
            // extends is already fully resolved. Keep the leading slash so the
            // current namespace is not applied again below.
            $class = '\\' . $this->classDef->extends;
            $self = true;
        }

        $const = $this->escapeString($this->parseIdentifier($expr->name));
        if ($class === 'static') {
            if ($this->classDef?->nativeObject) {
                $this->fatalError(
                    $expr,
                    'Native classes do not support late static binding; use `self::` or a concrete class name',
                );
            }
            if (!$this->methodDef) {
                $this->fatalError($expr, "The 'static' keyword can only be used as the class name in class methods");
            }
            if ($const === 'class') {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
                return $this->getCalledClassExpr();
            } else {
                return Symbol::constant() . '(' . $this->getCalledCeExpr() . ', ' . $this->getLiteralString($const) . ')';
            }
        }

        if ($self or $this->isNameExpr($expr->class)) {
            $class = $this->getNamespacedClassName($class);
        }
        if ($const === 'class') {
            if ($self or $this->isNameExpr($expr->class)) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
                return $this->getLiteralString($class);
            }
        }
        // Global Type descriptors are consumed by the attribute readers.
        // A project class with its own constants follows normal PHP lookup.
        if (strcasecmp($class, 'Type') === 0 && !$this->hasClass($class)) {
            $this->fatalError($expr, "Type::{$const} is only available in compile-time attributes");
        }
        if (($self or $this->isNameExpr($expr->class)) and $this->isIdExpr($expr->name)) {
            if ($this->hasClass($class)) {
                $classDef = $this->getClass($class);
                if ($classDef->nativeEnum) {
                    if (array_key_exists($const, $classDef->enumCases)) {
                        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::OBJECT);
                        return $this->nativeEnumCase($class, $const);
                    }
                    if ($classDef->hasConstant($const)) {
                        $constant = $classDef->getConstant($const);
                        if (!$this->checkAccessible($classDef, $constant->flags)) {
                            $this->fatalError($expr, "Inaccessible Native enum constant $class::$const");
                        }
                        $value = $this->evaluateCompileTimeClassConstant($expr, $classDef, $constant, $const, $classDef);
                        if ($value instanceof EnumCaseRef && $value->enumClass === $classDef->getNamespacedName(false)) {
                            return $this->nativeEnumCase($class, $value->caseName);
                        }
                        if (is_string($value) || is_int($value)) {
                            return is_int($value) ? $this->genIntegerLiteral($value) : $this->getLiteralString($value);
                        }
                    }
                    $this->fatalError($expr, "Unknown or unsupported Native enum constant $class::$const");
                }
                // zend_enum_get_case() assumes an existing case. Ordinary
                // enum constants must use normal constant resolution instead.
                // Unit enum cases have null values, so isset() is insufficient.
                if ($classDef->enum && array_key_exists($const, $classDef->enumCases)) {
                    $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::OBJECT);
                    if (!$this->isWasiTarget() && !$this->debug && !$this->noLiteralStrings
                        && ($slot = $this->localLoopCallCache('TypePhpEnumCaseCache')) !== null) {
                        return $slot . '.read(' . $this->getLocalClassEntryPtr($class) . ', '
                            . '[]() -> const php::Str & { return ' . $this->getLiteralString($const) . '; })';
                    }
                    $ce = $this->getClassEntryPtr($class);
                    return 'php::getEnumCase(' . $ce . ', ' . $this->getLiteralString($const) . ')';
                }
                if ($classDef->enum && !$this->hasDeclaredEnumConstant($classDef, $const)) {
                    $this->fatalError($expr, "Class constant `{$class}::{$const}` not found");
                }
            }
            if ($this->hasClass($class) || $this->hasInterface($class)) {
                $nativeConst = $this->findNativeClassConst($expr, $class, $const);
                if ($nativeConst !== false) {
                    $constant = $expr->getAttribute('nativeConst');
                    $expr->setAttribute(self::ATTR_LOWERED_TYPE, $constant?->loweredType);
                    return $nativeConst;
                }
            }
            $internalConst = $this->getInternalScalarClassConstant($class, $const);
            if ($internalConst !== null) {
                $value = $internalConst[0];
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, $this->getTypeFromZendType(gettype($value)));
                return $this->genInternalScalarConstantValue($internalConst[0]);
            }
            $ce = $this->getClassEntryPtr($class);
            return Symbol::constant() . '(' . $ce . ', ' . $this->getLiteralString($const) . ')';
        }
        $name = $class . '::' . $const;
        $name = $this->getLiteralString($name);
        return Symbol::constant() . '(' . $name . ')';
    }

    /** Query the same inline gate as lowering, without evaluating user code. */
    protected function detectStaticClassConstantStorageType(Expr\ClassConstFetch $expr): string
    {
        if (!$expr->class instanceof Node\Name || !$expr->name instanceof Node\Identifier) {
            return Type::VAR;
        }
        $class = $this->parseIdentifier($expr->class);
        if ($class === 'static') {
            return Type::VAR;
        }
        if ($class === 'self' || $class === 'this_') {
            $class = '\\' . $this->getFullClassName();
        } elseif ($class === 'parent') {
            if (!$this->classDef || !$this->classDef->extends) {
                return Type::VAR;
            }
            $class = '\\' . $this->classDef->extends;
        }
        $class = $this->getNamespacedClassName($class);
        if ($this->findNativeClassConst($expr, $class, $expr->name->toString()) === false) {
            return Type::VAR;
        }
        $constant = $expr->getAttribute('nativeConst');
        $type = $constant?->loweredType;
        return in_array($type, [Type::INT, Type::FLOAT, Type::BOOL, Type::STR], true) ? $type : Type::VAR;
    }

    private function hasDeclaredEnumConstant(ClassDef $class, string $name): bool
    {
        if ($class->hasConstant($name)) {
            return true;
        }
        // Existence must not depend on whether a value can be inlined. Enum
        // constants may also be inherited from implemented interfaces.
        foreach ($this->getClassImplementedInterfaces($class) as $interface) {
            if ($this->hasInterface($interface) && $this->getInterface($interface)->hasConstant($name)) {
                return true;
            }
            if ($this->isInternalInterface($interface) && Reflection::getClass($interface)?->hasConstant($name)) {
                return true;
            }
        }
        return false;
    }

    protected function parseDynamicClassConstFetch(Expr\ClassConstFetch $expr): string
    {
        $const = $this->escapeString($this->parseIdentifier($expr->name));

        // PhpParser represents `$this::CONST` as a dynamic class target even
        // though the receiver class is the class currently being compiled.
        // TypePHP class constants are compile-time data, so do not route this
        // common path through get_class(), string concatenation and ZendVM's
        // global constant table.
        if ($this->isVarExpr($expr->class)
            && $this->parseVariable($expr->class) === 'this_'
            && $this->classDef
            && $this->hasClass($this->getFullClassName())
        ) {
            $nativeConst = $this->findNativeClassConst(
                $expr,
                $this->getFullClassName(),
                $const,
            );
            if ($nativeConst !== false) {
                return $nativeConst;
            }
        }

        if ($const === 'class') {
            return 'php::fn::get_class(' . $this->materializeDynamicClassConstTarget($expr->class) . ')';
        }

        $scope = $this->methodDef && $this->classDef
            ? $this->getClassEntryPtr($this->getFullClassName())
            : 'nullptr';
        if (!$this->isWasiTarget() && !$this->debug && strcasecmp($const, 'class') !== 0
            && $expr->class instanceof Expr\Variable && is_string($expr->class->name)
            && $this->getDirectArrayOperandType($expr->class, $this->parseVariable($expr->class)) === Type::STR
            && $this->context->getMaterializedExpression($expr->class) === null
            && ($slot = $this->localLoopCallCache('TypePhpConstantCache')) !== null) {
            return $slot . '.read(' . $this->parseExprAsValue($expr->class) . ', '
                . $this->getLiteralString($const) . ', ' . $scope . ')';
        }
        $target = $this->materializeDynamicClassConstTarget($expr->class);
        return 'php::classConstant('
            . $target . ', '
            . $this->getLiteralString($const) . ', '
            . $scope
            . ')';
    }

    protected function parseDynamicClassConstNameFetch(Expr\ClassConstFetch $expr): string
    {
        $scope = $this->methodDef && $this->classDef
            ? $this->getClassEntryPtr($this->getFullClassName())
            : 'nullptr';

        if (!$this->isNameExpr($expr->class)) {
            // PHP evaluates the class target before the dynamic constant name.
            $target = $this->materializeDynamicClassConstOperand($expr->class, 'class constant target');
            $name = $this->materializeDynamicClassConstOperand($expr->name, 'class constant name');
            return 'php::classConstant(' . $target . ', ' . $name . ', ' . $scope . ')';
        }

        $class = $this->parseIdentifier($expr->class);
        if ($class === 'static') {
            if ($this->classDef?->nativeObject) {
                $this->fatalError(
                    $expr,
                    'Native classes do not support late static binding; use `self::` or a concrete class name',
                );
            }
            if (!$this->methodDef) {
                $this->fatalError($expr, "The 'static' keyword can only be used as the class name in class methods");
            }
            $ce = $this->getCalledCeExpr();
        } elseif ($class === 'self' or $class === 'this_') {
            $ce = $this->getClassEntryPtr($this->getFullClassName());
        } elseif ($class === 'parent') {
            if (!$this->classDef || !$this->classDef->extends) {
                $this->fatalError($expr, 'Cannot use "parent" outside a class or class does not extend any class');
            }
            $ce = $this->getClassEntryPtr($this->classDef->extends);
        } else {
            $ce = $this->getClassEntryPtr($this->getNamespacedClassName($class));
        }

        $name = $this->materializeDynamicClassConstOperand($expr->name, 'class constant name');
        return 'php::classConstant(' . $ce . ', ' . $name . ', ' . $scope . ')';
    }

    protected function materializeDynamicClassConstTarget(NodeAbstract $expr): string
    {
        return $this->materializeDynamicClassConstOperand($expr, 'class constant target');
    }

    protected function materializeDynamicClassConstOperand(NodeAbstract $expr, string $description): string
    {
        $this->assertExprCanBeUsedAsValue($expr, $description);
        [$value, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr);
        $tmpVar = $this->addTmpVar(Type::VAR);
        $this->appendCapturedStmtLinesToContext($beforeStmts);
        $this->addBeforeStmtLine($tmpVar . ' = ' . $value . ';');
        $this->appendCapturedStmtLinesToContext($afterStmts);
        return $tmpVar;
    }

}
