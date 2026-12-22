<?php

namespace TypePhp\NativeEnum;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeAbstract;
use TypePhp\Entity\ClassDef;
use TypePhp\Type;

/** Native enum values have nominal types but no pointer, GC slot or zval. */
trait NativeEnumTrait
{
    use NativeEnumGenerator;

    /** @var array<string,string> Lowercase to declared spelling, including later source files. */
    protected array $nativeEnumDeclarations = [];

    protected function isNativeEnum(string $class): bool
    {
        return $this->nativeEnumDeclarations && isset($this->nativeEnumDeclarations[strtolower(ltrim($class, '\\'))]);
    }

    protected function isNativePointerClass(string $class): bool
    {
        return $this->isNativeObjectClass($class) && !$this->isNativeEnum($class);
    }

    protected function nativeEnumType(string|ClassDef $class): string
    {
        if (is_string($class)) {
            $class = $this->nativeEnumDeclarations[strtolower(ltrim($class, '\\'))];
        }
        return 'typephp_enum_' . $this->getNativeObjectCppName($class);
    }

    protected function nativeNull(string $class): string
    {
        return $this->isNativeEnum($class) ? $this->nativeEnumType($class) . '{}' : 'nullptr';
    }

    protected function requireNativeValue(string $class, string $value): string
    {
        if ($this->isNativeEnum($class)) {
            return $this->nativeEnumType($class) . '_require(' . $value . ')';
        }
        return 'php::nativeRequireObject(' . $value . ', "' . addslashes($class) . '")';
    }

    protected function nativeEnumTarget(Node $node): string
    {
        if (!$this->nativeEnumDeclarations || !$node instanceof Node\Name) {
            return '';
        }
        $class = $this->parseIdentifier($node);
        $name = in_array(strtolower($class), ['self', 'static'], true)
            ? ($this->classDef?->getNamespacedName(false) ?? '')
            : $this->getNamespacedClassName($class);
        return $this->nativeEnumDeclarations[strtolower(ltrim($name, '\\'))] ?? '';
    }

    protected function nativeEnumExpressionClass(NodeAbstract $expr): string
    {
        if ((!$expr instanceof Expr\ClassConstFetch && !$expr instanceof Expr\StaticCall)
            || !$expr->name instanceof Node\Identifier || ($class = $this->nativeEnumTarget($expr->class)) === '') {
            return '';
        }
        $name = $expr->name->name;
        if ($expr instanceof Expr\StaticCall) {
            return $this->getClassDef($class)?->enumBackingType && in_array(strtolower($name), ['from', 'tryfrom'], true)
                ? $class : '';
        }
        $def = $this->getClassDef($class);
        return $def && (array_key_exists($name, $def->enumCases) || $this->isEnumCaseConstant($expr, $class, $name))
            ? $class : '';
    }

    protected function isNativeEnumComparison(Expr\BinaryOp $expr): bool
    {
        $left = $this->detectClassOfExpr($expr->left);
        $right = $this->detectClassOfExpr($expr->right);
        return ($this->isNativeEnum($left) && (strcasecmp($left, $right) === 0 || $this->isNull($expr->right)))
            || ($this->isNativeEnum($right) && $this->isNull($expr->left));
    }

    protected function nativeEnumCase(string $class, string $name): string
    {
        // Hex encoding preserves case sensitivity and avoids C++ macros and keywords.
        return $this->nativeEnumType($class) . '::k' . bin2hex($name);
    }

    protected function nativeEnumPropertyType(Expr\PropertyFetch $expr, string $class): string
    {
        if ($expr->name instanceof Node\Identifier) {
            if ($expr->name->name === 'name') {
                return Type::STR;
            }
            if ($expr->name->name === 'value' && ($backing = $this->getClass($class)->enumBackingType)) {
                return $backing === 'int' ? Type::INT : Type::STR;
            }
        }
        $this->fatalError($expr, "Invalid property on Native enum $class");
    }

    protected function parseNativeEnumProperty(Expr\PropertyFetch $expr, string $class): string
    {
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $this->nativeEnumPropertyType($expr, $class));
        $property = $expr->name->name;
        $target = $expr->var;
        if ($target instanceof Expr\ClassConstFetch && $target->name instanceof Node\Identifier
            && array_key_exists($case = $target->name->name, $this->getClass($class)->enumCases)) {
            $value = $property === 'name' ? $case : $this->getClass($class)->enumCases[$case];
            return is_int($value) ? $this->genIntegerLiteral($value) : $this->getLiteralString($value);
        }
        return $this->nativeEnumType($class) . '_' . $property . '(' . $this->parseExprAsValue($target) . ')';
    }

    protected function parseNativeEnumCall(Expr\MethodCall|Expr\StaticCall $expr, string $class): string
    {
        if (!$expr->name instanceof Node\Identifier || $expr->isFirstClassCallable()) {
            $this->fatalError($expr, 'Native enum methods require a direct call');
        }
        $static = $expr instanceof Expr\StaticCall;
        $method = strtolower($expr->name->name);
        $enum = $this->getClass($class);
        $type = $this->nativeEnumType($enum);
        if ($static && $enum->enumBackingType && in_array($method, ['from', 'tryfrom'], true)) {
            if (count($expr->args) !== 1 || ($arg = $expr->args[0])->unpack || $arg->byRef
                || ($arg->name && $arg->name->name !== 'value')) {
                $this->fatalError($expr, "$class::$method() requires one backing value");
            }
            $expected = $enum->enumBackingType === 'int' ? Type::INT : Type::STR;
            $actual = $this->detectTypeOfExpr($arg->value);
            if ($this->isNativeObjectClass($this->detectClassOfExpr($arg->value))
                || !in_array($actual, [$expected, Type::VAR, Type::REF], true)) {
                $this->fatalError($arg, "$class::$method() requires " . $enum->enumBackingType);
            }
            $value = $this->parseExprAsValue($arg->value);
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::OBJECT);
            $lookup = $this->getLoweredExpressionType($arg->value) === $expected ? '_find' : '_checked';
            return $type . $lookup . '(' . $value . ', ' . ($method === 'from' ? 'true' : 'false') . ')';
        }
        if (!$enum->hasMethod($method) || (bool) ($enum->getMethod($method)->flags & Modifiers::STATIC) !== $static
            || !($fn = $this->getNativeMethod($expr, $class, $method))) {
            $this->fatalError($expr, "Invalid Native enum method $class::$method()");
        }
        $receiver = $type . '{}';
        if (!$static) {
            $receiver = $this->requireNativeValue($class, $this->parseExprAsValue($expr->var));
            if ($expr->args) {
                $tmp = $this->genTmpVarName();
                $this->addBeforeStmtLine("const auto $tmp = $receiver;");
                $receiver = $tmp;
            }
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $enum->getMethod($method)->functionDef->returnType);
        $args = $this->parseNativeCallArgs($expr->args, $fn);
        return self::PREFIX . $fn . '(' . $receiver . ($args !== '' ? ', ' . $args : '') . ')';
    }

    protected function nativeEnumCasesClass(Expr $expr): string
    {
        if (!$expr instanceof Expr\StaticCall || !$expr->name instanceof Node\Identifier
            || strcasecmp($expr->name->name, 'cases') !== 0 || ($class = $this->nativeEnumTarget($expr->class)) === '') {
            return '';
        }
        if ($expr->args) {
            $this->fatalError($expr, 'Native enum cases() takes no arguments');
        }
        return $class;
    }

    protected function bindNativeEnumCases(Expr $left, string $class, bool $unused): string
    {
        if (!$unused || !$this->isVarExpr($left) || $this->hasVar($var = $this->parseVariable($left))
            || $this->context->scopeLevel > 1 || isset($this->context->varTypeDegradations[$var])) {
            $this->fatalError($left, 'Native enum cases() requires a new local vector or direct foreach');
        }
        $this->registerStdStorage($var, $this->stdVectorInfo(['type' => Type::OBJECT, 'class' => $class]));
        $count = count($this->getClass($class)->enumCases);
        $index = $this->genTmpVarName();
        $type = $this->nativeEnumType($class);
        return "{$var}_ref.reserve($count); for (php::Int $index = 1; $index <= $count; ++$index) "
            . "{$var}_ref.push_back(static_cast<$type>($index))";
    }

    protected function parseNativeEnumForeach(Node\Stmt\Foreach_ $node, string $class): string
    {
        if ($node->byRef || !$this->isVarExpr($node->valueVar)
            || ($node->keyVar && !$this->isVarExpr($node->keyVar))) {
            $this->fatalError($node, 'Native enum iteration requires simple by-value variables');
        }
        $index = $this->genTmpVarName();
        $count = count($this->getClass($class)->enumCases);
        $type = $this->nativeEnumType($class);
        $code = $this->getIndent() . "for (php::Int $index = 0; $index < $count; ++$index) {" . PHP_EOL;
        $code .= $this->withIndentedBlock(function () use ($node, $index, $type, $class): string {
            $code = '';
            if ($node->keyVar) {
                $key = $this->parseIdentifier($node->keyVar);
                $this->checkVar($node, $key, Type::INT);
                $code .= $this->getIndent() . "$key = $index;" . PHP_EOL;
            }
            $var = $this->parseIdentifier($node->valueVar);
            $this->checkVar($node, $var, $this->getNativeStorageType($class));
            $this->addNativeObject($var, $class);
            return $code . $this->getIndent() . "$var = static_cast<$type>($index + 1);" . PHP_EOL
                . $this->parseForeachBody($node) . PHP_EOL;
        });
        return $code . $this->getIndent() . '}';
    }
}
