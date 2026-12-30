<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Parser;

use TypePhp\Exception\DynamicCall;
use TypePhp\Resolver\Reflection;
use TypePhp\Syntax\GenericLowering;
use TypePhp\Type;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeAbstract;

trait TypeDetectionTrait
{
    public function isTypedObject(string $object): bool
    {
        return isset($this->context->objects[$object]) || isset($this->context->stableObjects[$object]);
    }

    protected function isSuperGlobal(string $var): bool
    {
        if (isset($this->superGlobalVars[$var])) {
            return true;
        }
        return false;
    }

    protected function isBigIntLiteral(Node\Scalar $expr): bool
    {
        $rawValue = $expr->getAttribute('rawValue');
        if ($rawValue === null) {
            return false;
        }
        $clean = $this->stripNumericUnderscores($rawValue);
        // Must look like a decimal integer (no dot, no hex/oct/bin prefix, all digits)
        if (!preg_match('/^\d+$/', $clean)) {
            return false;
        }
        // 19+ decimal digits exceed int64 range
        return strlen(ltrim($clean, '0')) >= 19;
    }

    protected function isDecimalLiteral(Node\Scalar $expr): bool
    {
        if ($expr->getAttribute(self::ATTR_FORCE_FLOAT_LITERAL, false)) {
            return false;
        }
        $rawValue = $expr->getAttribute('rawValue');
        if ($rawValue === null) {
            return false;
        }
        $clean = $this->stripNumericUnderscores($rawValue);
        // Hex/octal/binary notation folds to its exact numeric value in Zend
        // (an overflowing hex literal becomes the exact double); only decimal
        // notation participates in the Decimal promotion. A hex literal whose
        // digits contain E would otherwise match the exponent test below.
        if (preg_match('/^[+-]?0[xXbBoO]/', $clean)) {
            return false;
        }
        // Must have a decimal point or exponent (not a pure integer)
        if (!preg_match('/[\.eE]/', $clean)) {
            return false;
        }
        // Documented rule: 16 or more significant digits promote to Decimal.
        // Exponent digits carry no precision, and neither do leading or
        // trailing mantissa zeros (999999999999999.0 has 15).
        if ($this->countSignificantMantissaDigits($clean) < 16) {
            return false;
        }
        // The promotion exists for literals that exceed double precision. A
        // literal the double reproduces exactly — every var_export/serialize
        // round-trip, PHP_FLOAT_EPSILON, ... — has lost nothing and stays a
        // native float.
        return !$this->floatLiteralRoundTripsExactly($clean);
    }

    /**
     * Count the significant decimal digits of a numeric literal's mantissa:
     * sign and exponent are ignored, leading zeros carry no precision, and
     * trailing mantissa zeros do not require more precision than the double.
     */
    protected function countSignificantMantissaDigits(string $literal): int
    {
        $mantissa = ltrim($literal, '+-');
        $mantissa = preg_split('/[eE]/', $mantissa)[0];
        $digits = str_replace('.', '', $mantissa);
        $digits = trim($digits, '0');
        return strlen($digits);
    }

    /**
     * Whether the decimal literal denotes exactly the value of its double
     * representation (i.e. converting to double loses nothing).
     */
    protected function floatLiteralRoundTripsExactly(string $literal): bool
    {
        $value = (float) $literal;
        if (!is_finite($value)) {
            // The double overflowed; Decimal preserves the written value.
            return false;
        }
        $shortest = $this->shortestFloatRepr($value);
        return $this->normalizeDecimalLiteral($literal) === $this->normalizeDecimalLiteral($shortest);
    }

    /**
     * Shortest decimal representation that parses back to exactly $value,
     * independent of the precision/serialize_precision ini settings.
     */
    protected function shortestFloatRepr(float $value): string
    {
        for ($precision = 0; $precision <= 17; $precision++) {
            $candidate = sprintf('%.' . $precision . 'e', $value);
            if ((float) $candidate === $value) {
                return $candidate;
            }
        }
        return sprintf('%.17e', $value);
    }

    /**
     * Normalize a decimal literal to [sign, significant digits, exponent] so
     * two spellings of the same real number compare equal.
     *
     * @return array{string, string, int}|null
     */
    protected function normalizeDecimalLiteral(string $literal): ?array
    {
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d+))?$/', trim($literal), $m)) {
            return null;
        }
        $sign = $m[1] === '-' ? '-' : '+';
        $fraction = $m[3] ?? '';
        $exponent = (int) ($m[4] ?? 0) - strlen($fraction);
        $digits = ltrim($m[2] . $fraction, '0');
        $trimmed = rtrim($digits, '0');
        $exponent += strlen($digits) - strlen($trimmed);
        if ($trimmed === '') {
            return ['+', '', 0];
        }
        return [$sign, $trimmed, $exponent];
    }

    protected function isFloatStr(string $str): bool
    {
        return filter_var($str, FILTER_VALIDATE_FLOAT) !== false;
    }

    protected function isIntStr(string $str): bool
    {
        return filter_var($str, FILTER_VALIDATE_INT) !== false;
    }

    protected function isBoolStr(string $str): bool
    {
        return $str === 'true' || $str === 'false';
    }

    protected function isNativeType(string $type): bool
    {
        return in_array($type, [Type::INT, Type::FLOAT, Type::BOOL]);
    }

    protected function isNativeTypeVar(string $var): bool
    {
        return $this->isNativeType($this->getVarType($var));
    }

    protected function isInternalFunction(string $name): bool
    {
        $name = ltrim($name, '\\');

        return array_key_exists($name, $this->internalFunctions);
    }

    protected function isInternalClass(string $name): bool
    {
        return Reflection::isInternalClass($name);
    }

    protected function isNativeClass(string $name): bool
    {
        return $this->hasClass($name);
    }

    protected function isInterface(string $name): bool
    {
        return $this->hasInterface($name) or $this->isInternalInterface($name);
    }

    protected function isAbstractClass(string $name): bool
    {
        if ($this->isInternalClass($name)) {
            return Reflection::isAbstractClass($name);
        }
        if ($this->hasClass($name)) {
            $classDef = $this->getClass($name);
            return $classDef->isAbstract();
        }
        return false;
    }

    protected function isInternalInterface(string $name): bool
    {
        return Reflection::isInternalInterface($name);
    }

    protected function isInternalConstant(string $name): bool
    {
        return array_key_exists($name, $this->internalConstants);
    }

    protected function isAssignOpConcat(string $op): bool
    {
        return $op === '.=';
    }

    protected function isAssignOpPow(string $op): bool
    {
        return $op === '**=';
    }

    protected function isArrayVar($var): bool
    {
        return $this->isVarExpr($var) and $this->hasVar($var->name) and $this->getVarType($var->name) === Type::ARRAY;
    }

    private function specialExpressionType(NodeAbstract $expr): ?string
    {
        if ($this->nativeEnumDeclarations && $expr instanceof Expr\PropertyFetch
            && $this->isNativeEnum($enum = $this->detectClassOfExpr($expr->var))) {
            return $this->nativeEnumPropertyType($expr, $enum);
        }
        if ($expr->hasAttribute('owningStdRow')) {
            return Type::VAR;
        }
        if ($expr instanceof Variable && $expr->getAttribute('owningStdBox')) {
            return Type::VAR;
        }
        if ($expr instanceof Expr\MethodCall && $expr->hasAttribute(GenericLowering::CLOSURE_CONVERSION)) {
            return Type::OBJECT;
        }
        if ($expr instanceof Expr\StaticCall && \TypePhp\Transform\ThreadValidationVisitor::isFactory($expr)) {
            return Type::OBJECT;
        }
        if ($expr instanceof Expr\StaticCall && $expr->hasAttribute('typephpAsync')) {
            return Type::VAR;
        }
        if ($expr instanceof Expr\MethodCall && $this->isNamedMethod($expr->name)) {
            if (($container = $this->stdMethodReceiver($expr)) !== null) {
                return $this->stdMethodResultType($expr, $container);
            }
            if (strcasecmp($expr->name->toString(), 'jsonEncode') === 0
                && $this->hasImplicitNativeJsonEncode($this->detectClassOfExpr($expr->var))) {
                return Type::STR;
            }
            $keywordType = $this->findKeywordMethod($this->parseIdentifier($expr->name));
            if ($keywordType !== null) {
                return $keywordType;
            }
        }
        return $this->detectPythonOperatorReturnType($expr) ?? $this->detectPythonExpressionReturnType($expr);
    }

    private function unaryPlusType(Expr\UnaryPlus $expr): string
    {
        $constant = $this->constantUnaryPlusValue($expr);
        if ($constant !== null) {
            return is_float($constant) ? Type::FLOAT : Type::INT;
        }
        $innerType = $this->detectOperatorOperandType($expr->expr);
        return match ($innerType) {
            Type::BOOL => Type::INT,
            Type::INT, Type::FLOAT, Type::BIGINT, Type::BIGFLOAT, Type::DECIMAL => $innerType,
            default => Type::VAR,
        };
    }

    private function unaryMinusType(Expr\UnaryMinus $expr): string
    {
        $innerType = $this->detectTypeOfExpr($expr->expr);
        if (Type::getReferencedType($innerType) === Type::BOOL) {
            return Type::INT;
        }
        if (
            $this->varIntTypes
            && $innerType === Type::INT
            && $this->constantIntValue($expr->expr) === PHP_INT_MIN
        ) {
            return Type::FLOAT;
        }
        return $innerType;
    }

    private function matchExpressionType(Expr\Match_ $expr): string
    {
        if (empty($expr->arms)) {
            return Type::VAR;
        }
        $armTypes = [];
        foreach ($expr->arms as $arm) {
            if ($arm->body instanceof Expr\Throw_) {
                continue;
            }
            $armType = Type::getReferencedType($this->detectTypeOfExpr($arm->body));
            if ($this->varIntTypes && $armType === Type::INT && $this->exprCanOverflowInt($arm->body)) {
                $armType = Type::VAR;
            }
            $armTypes[] = $armType;
        }
        if (empty($armTypes)) {
            return Type::VAR;
        }
        $uniqueTypes = array_unique($armTypes);
        if (count($uniqueTypes) === 1) {
            return reset($uniqueTypes);
        }
        return Type::VAR;
    }

    private function isNumericBinaryOp(NodeAbstract $expr): bool
    {
        return $expr instanceof Expr\BinaryOp && match ($expr->getType()) {
            'Expr_BinaryOp_Plus', 'Expr_BinaryOp_Minus', 'Expr_BinaryOp_Mul', 'Expr_BinaryOp_Div',
            'Expr_BinaryOp_Mod', 'Expr_BinaryOp_Pow', 'Expr_BinaryOp_ShiftLeft', 'Expr_BinaryOp_ShiftRight',
            'Expr_BinaryOp_BitwiseAnd', 'Expr_BinaryOp_BitwiseOr', 'Expr_BinaryOp_BitwiseXor' => true,
            default => false,
        };
    }

    /**
     * Walk the original tree in postorder. A null marker schedules the parent
     * after both operands. Reassociating operators would change promotions,
     * overflow checks and array union semantics.
     */
    private function numericExpressionType(Expr\BinaryOp $root): string
    {
        $pending = [$root];
        $types = [];
        // varint needs constant values for overflow and division. Fold each
        // subtree once instead of recursively evaluating it again at its parent.
        $values = [];
        do {
            $node = array_pop($pending);
            if ($node === null) {
                $parent = array_pop($pending);
                $right = array_pop($types);
                $left = array_pop($types);
                $integerResult = null;
                if ($this->varIntTypes) {
                    $rightValue = array_pop($values);
                    $leftValue = array_pop($values);
                    $value = $this->constantBinaryValue($parent, $leftValue, $rightValue, false);
                    $values[] = $value;
                    if (is_int($leftValue) && is_int($rightValue)) {
                        $integerResult = $value;
                    }
                }
                $types[] = $this->numericResultType($parent, $left, $right, $integerResult);
            } elseif ($this->isNumericBinaryOp($node)) {
                $pending[] = $node;
                $pending[] = null;
                $pending[] = $node->right;
                $pending[] = $node->left;
            } else {
                $types[] = $this->detectTypeOfExpr($node);
                if ($this->varIntTypes) {
                    $values[] = $this->constantNumericValue($node, false);
                }
            }
        } while ($pending);

        return $types[0];
    }

    private function numericResultType(
        Expr\BinaryOp $expr,
        string $leftType,
        string $rightType,
        int|float|null $integerResult
    ): string {
        $exprType = $expr->getType();
        if ($exprType === 'Expr_BinaryOp_Plus'
            && Type::getReferencedType($this->detectOperatorOperandType($expr->left, $leftType)) === Type::ARRAY
            && Type::getReferencedType($this->detectOperatorOperandType($expr->right, $rightType)) === Type::ARRAY
        ) {
            return Type::ARRAY;
        }
        if ($leftType === Type::BIGFLOAT || $rightType === Type::BIGFLOAT) {
            return Type::BIGFLOAT;
        }
        if ($leftType === Type::DECIMAL || $rightType === Type::DECIMAL) {
            return Type::DECIMAL;
        }
        if ($leftType === Type::BIGINT || $rightType === Type::BIGINT) {
            return Type::BIGINT;
        }
        // A dynamic operand keeps the runtime result type. Inferring
        // Int from the other operand would truncate floating results
        // when ordered evaluation materializes this expression.
        if ($this->hasDynamicScalarOperand($leftType, $rightType)) {
            return Type::VAR;
        }
        if (in_array($exprType, [
            'Expr_BinaryOp_Mod', 'Expr_BinaryOp_ShiftLeft', 'Expr_BinaryOp_ShiftRight',
            'Expr_BinaryOp_BitwiseAnd', 'Expr_BinaryOp_BitwiseOr', 'Expr_BinaryOp_BitwiseXor',
        ], true) && $this->hasOnlyNativeScalarOperands($leftType, $rightType)) {
            return Type::INT;
        }
        if ($leftType === Type::FLOAT || $rightType === Type::FLOAT) {
            return Type::FLOAT;
        }
        if ($this->varIntTypes && $leftType === Type::INT && $rightType === Type::INT) {
            if (is_float($integerResult)) {
                return Type::FLOAT;
            }
            // The result of integer division depends on the actual operands.
            if ($exprType === 'Expr_BinaryOp_Div' && $integerResult === null) {
                return Type::VAR;
            }
        }
        if ($leftType === Type::INT || $rightType === Type::INT
            || ($leftType === Type::BOOL && $rightType === Type::BOOL)) {
            return Type::INT;
        }
        return Type::VAR;
    }

    private function functionExpressionType(Expr\FuncCall $expr): string
    {
        if ($expr->isFirstClassCallable()) {
            return Type::OBJECT;
        }
        if ($expr->name instanceof Expr && !$expr->name instanceof Expr\Variable
            && ($signature = $this->callbackValueSignature($expr->name)) !== null) {
            return $signature['result'];
        }
        if ($expr->name instanceof Expr\Variable && is_string($expr->name->name)
            && isset($this->context->callbackSignatures[$this->parseVariable($expr->name)])) {
            return $this->context->callbackSignatures[$this->parseVariable($expr->name)]['result'];
        }
        if ($expr->name instanceof Expr\Variable && is_string($expr->name->name)
            && $this->context->isNativeLocalClosure($this->parseVariable($expr->name))) {
            return $this->context->getNativeLocalClosureResult($this->parseVariable($expr->name))['type'];
        }
        if ($this->isNameExpr($expr->name)) {
            $name = $this->parseIdentifier($expr->name);
            $functionTarget = $this->resolveStaticFunctionCallTarget($expr->name);
            $nativeFunction = $this->findNativeFunction($functionTarget['nativeLookup']);
            if ($nativeFunction !== false) {
                return $this->getFunction($nativeFunction)->returnType;
            }
            // An unqualified call in a namespace may resolve to a
            // runtime-provided namespaced function before PHP falls
            // back to the global builtin. Its return representation is
            // therefore dynamic when no compiled function was found.
            if ($functionTarget['namespacedFallback']) {
                return Type::VAR;
            }
            $mathReturnType = $this->detectMathCallReturnType($functionTarget['lower'], $expr);
            if ($mathReturnType !== null) {
                return $mathReturnType;
            }
            if (in_array($name, self::STREAM_FUNCTIONS)) {
                return Type::STREAM;
            }
            if ($this->hasFunction($name)) {
                return $this->getFunction($name)->returnType;
            }
            return $this->detectFuncCallReturnType($name);
        }
        return Type::VAR;
    }

    private function methodExpressionType(Expr\MethodCall $expr): string
    {
        if ($this->isNamedMethod($expr->name)) {
            $method = $this->parseIdentifier($expr->name);
            if (($bufferMethod = $this->directBufferMethod($expr)) !== null) {
                return $bufferMethod[1];
            }
            // Class definition resolution (handles this_, typed VarExpr)
            $classDef = $this->resolveObjectClassDef($expr->var);
            if ($classDef !== null && $classDef->hasMethod($method)) {
                if (count($expr->args) === 1 and $this->isPlaceholderExpr($expr->args[0])) {
                    return Type::OBJECT;
                }
                if ($this->hasInaccessibleDeclaredMethod($classDef->getNamespacedName(false), $method)) {
                    return Type::VAR;
                }
                return $classDef->getMethod($method)->getReturnType();
            }
            if ($classDef === null && !$expr->var instanceof Expr\PropertyFetch) {
                // An interface property still lowers to a dynamic
                // call. Preserve its scalar storage inference while
                // detectClassOfExpr() carries object return contracts.
                $interfaceMethod = $this->resolveInterfaceMethod(
                    $this->detectClassOfExpr($expr->var),
                    $method,
                );
                if ($interfaceMethod !== null) {
                    if (count($expr->args) === 1 and $this->isPlaceholderExpr($expr->args[0])) {
                        return Type::OBJECT;
                    }
                    return $interfaceMethod->getReturnType();
                }
            }
            if ($this->isVarExpr($expr->var)) {
                $object = $this->parseIdentifier($expr->var);
                try {
                    $nativeFunc = $this->findNativeMethod($expr, $object, $method);
                    if ($nativeFunc) {
                        $funcDef = $this->getFunction($nativeFunc);
                        return $funcDef->returnType;
                    }
                } catch (DynamicCall) {
                    // Method inherited from internal class, can't resolve type statically
                }
                if ($this->isTypedObject($object)) {
                    return $this->detectMethodCallReturnType($this->getObjectType($object), $method);
                }
                $type = $this->getVarType($object);
            } else {
                $type = $this->detectTypeOfExpr($expr->var);
            }
            if ($type !== Type::VAR && !$this->checkArgType($type, Type::OBJECT)) {
                $retType = $this->detectUniversalMethodReturnType($type, $method);
                if ($retType !== null) {
                    return $retType;
                }
            }
        }
        return Type::VAR;
    }

    private function staticCallExpressionType(Expr\StaticCall $expr): string
    {
        if ($this->isNameExpr($expr->class) && $this->isIdExpr($expr->name)) {
            // First-class callable syntax creates a Closure, not a method return value
            if (count($expr->args) === 1 and $this->isPlaceholderExpr($expr->args[0])) {
                return Type::OBJECT;
            }
            $className = $this->parseIdentifier($expr->class);
            if (strtolower(ltrim($className, '\\')) === 'std') {
                $method = strtolower($this->parseIdentifier($expr->name));
                return match ($method) {
                    'int' => Type::INT,
                    'float' => Type::FLOAT,
                    'bool' => Type::BOOL,
                    'bigint' => Type::BIGINT,
                    'decimal' => Type::DECIMAL,
                    'bigfloat' => Type::BIGFLOAT,
                    'object', 'readbuffer', 'writebuffer' => Type::OBJECT,
                    'expected', 'unexpected' => Type::BOOL,
                    default => Type::VAR,
                };
            }
            if ($className === 'self') {
                $className = $this->getFullClassName();
            } elseif ($className === 'parent') {
                if ($this->classDef->extends) {
                    $className = $this->classDef->extends;
                } else {
                    return Type::VAR;
                }
            } elseif ($className === 'static') {
                return Type::VAR;
            } else {
                $className = $this->getNamespacedClassName($className);
            }
            if ($this->hasClass($className)) {
                $classDef = $this->getClass($className);
                $methodName = $this->parseIdentifier($expr->name);
                if ($classDef->hasMethod($methodName)) {
                    return $classDef->getMethod($methodName)->getReturnType();
                }
            }
        }
        return Type::VAR;
    }

    private function propertyExpressionType(Expr\PropertyFetch $expr): string
    {
        if ($this->isIdExpr($expr->name)) {
            // Class definition property type
            $propName = $this->parseIdentifier($expr->name);
            $classDef = $this->resolveObjectClassDef($expr->var);
            if ($classDef !== null && $classDef->hasProperty($propName)) {
                return $classDef->getProperty($propName)->type;
            }
            // Type inference must not lower a property read. Doing so can
            // hoist an unused attrInt() before the actual checked read.
            if ($classDef !== null && $this->isVarExpr($expr->var) && $expr->var->name === 'this'
                && $classDef->trait === null && $classDef->extends !== '') {
                $property = $this->findReadablePropertyDefinition($expr);
                if ($property !== null && !$property->nullable && !$property->virtual
                    && $property->getter === null && in_array($property->type, [Type::INT, Type::FLOAT], true)
                    && $this->usesNativeScalarStorage($property->type)
                    && $this->canHoistObjectProp('this_', $propName, $property)) {
                    return $property->type;
                }
            }
        }
        return Type::VAR;
    }

    private function staticPropertyExpressionType(Expr\StaticPropertyFetch $expr): string
    {
        if ($this->isIdExpr($expr->name)) {
            if (!$this->getNativePropertyDef($expr)) {
                $this->resolveNativeStaticPropertyFetch($expr);
            }
            $def = $this->getNativePropertyDef($expr);
            if ($def) {
                return $def->type;
            }
        }
        return Type::VAR;
    }

    private function dimensionExpressionType(Expr\ArrayDimFetch $expr): string
    {
        if (($access = $this->temporaryContainerAccess($expr)) !== null) {
            return count($access[2]) === count($access[1]['dimensions'] ?? [1]) ? $access[1]['type'] : Type::ARRAY;
        }
        if (($element = $this->getLiteralArrayElement($expr)) !== null) {
            return $element['type'];
        }
        if (($typedArray = $this->getTypedArrayReadDefinition($expr)) !== null) {
            return $typedArray['type'];
        }
        if (($element = $this->stdElementInfo($expr)) !== null) {
            return $element['type'];
        }
        return Type::VAR;
    }
}
